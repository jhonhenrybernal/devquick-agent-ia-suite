<?php

use App\Enums\TeamRole;
use App\Http\Middleware\EnsureFinanceMcpAccess;
use App\Http\Middleware\EnsureFinanceOAuthAccess;
use App\Mcp\Servers\Finance;
use App\Mcp\Tools\CreateInvoice;
use App\Mcp\Tools\UpdateInvoice;
use App\Models\Team;
use App\Models\User;
use App\Services\Dolibarr\DolibarrTeamResolver;
use Illuminate\Http\Request as HttpRequest;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Mcp\Server\Transport\FakeTransporter;
use Laravel\Passport\Contracts\ScopeAuthorizable;
use Laravel\Passport\Passport;

test('finance access requires a configured team and a bearer token', function () {
    $middleware = app(EnsureFinanceMcpAccess::class);
    $next = fn () => response('ok');

    config(['mcp.finance_token' => '', 'mcp.finance_team_slug' => 'team']);
    expect($middleware->handle(HttpRequest::create('/'), $next)->getStatusCode())->toBe(503);

    config(['mcp.finance_token' => 'secret', 'mcp.finance_team_slug' => '']);
    expect($middleware->handle(HttpRequest::create('/'), $next)->getStatusCode())->toBe(503);

    config(['mcp.finance_team_slug' => 'team']);
    expect($middleware->handle(HttpRequest::create('/?token=secret'), $next)->getStatusCode())->toBe(401);
    expect($middleware->handle(HttpRequest::create('/', 'GET', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer wrong']), $next)->getStatusCode())->toBe(401);

    $request = HttpRequest::create('/', 'GET', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer secret']);
    expect($middleware->handle($request, $next)->getStatusCode())->toBe(200)
        ->and($request->attributes->get('finance_mcp_access'))->toBeTrue();
});

test('finance tools cannot select another team', function () {
    $allowed = Team::factory()->create();
    $other = Team::factory()->create();
    $configuration = $allowed->dolibarrConfiguration()->create(['api_login' => 'reader']);
    $other->dolibarrConfiguration()->create(['api_login' => 'other']);

    config([
        'mcp.finance_team_slug' => $allowed->slug,
        'mcp.finance_dolibarr_login' => 'finance-reader',
        'mcp.finance_dolibarr_password' => 'reader-password',
    ]);
    request()->attributes->set('finance_mcp_access', true);

    $resolved = app(DolibarrTeamResolver::class)->resolve(new McpRequest(['team_slug' => $other->slug]));

    expect($resolved->id)->toBe($configuration->id)
        ->and($resolved->api_login)->toBe('finance-reader')
        ->and($configuration->fresh()->api_login)->toBe('reader');
});

test('finance access rejects missing or shared dolibarr credentials', function () {
    $team = Team::factory()->create();
    $team->dolibarrConfiguration()->create(['api_login' => 'shared-admin']);
    request()->attributes->set('finance_mcp_access', true);
    config(['mcp.finance_team_slug' => $team->slug, 'mcp.finance_dolibarr_login' => '', 'mcp.finance_dolibarr_password' => '']);

    expect(fn () => app(DolibarrTeamResolver::class)->resolve(new McpRequest))->toThrow(RuntimeException::class);

    config(['mcp.finance_dolibarr_login' => 'SHARED-ADMIN', 'mcp.finance_dolibarr_password' => 'secret']);
    expect(fn () => app(DolibarrTeamResolver::class)->resolve(new McpRequest))->toThrow(RuntimeException::class);
});

test('finance server excludes invoice write tools', function () {
    $server = new Finance(new FakeTransporter);
    $tools = $server->createContext()->tools()->map(fn ($tool) => $tool::class)->all();

    expect($tools)->not->toContain(CreateInvoice::class, UpdateInvoice::class)
        ->and($tools)->not->toBeEmpty();
});

test('finance oauth requires the configured team owner and mcp scope', function () {
    $team = Team::factory()->create();
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $token = Mockery::mock(ScopeAuthorizable::class);
    $token->shouldReceive('can')->with('mcp:use')->andReturn(true);
    $owner->withAccessToken($token);
    $other->withAccessToken($token);

    $middleware = app(EnsureFinanceOAuthAccess::class);
    $next = fn () => response('ok');
    $request = HttpRequest::create('/');
    $request->setUserResolver(fn () => $owner);
    config(['mcp.finance_oauth_enabled' => false, 'mcp.finance_team_slug' => $team->slug]);
    expect($middleware->handle($request, $next)->getStatusCode())->toBe(503);

    config(['mcp.finance_oauth_enabled' => true]);
    expect($middleware->handle($request, $next)->getStatusCode())->toBe(200)
        ->and($request->attributes->get('finance_mcp_access'))->toBeTrue();

    $otherRequest = HttpRequest::create('/');
    $otherRequest->setUserResolver(fn () => $other);
    expect($middleware->handle($otherRequest, $next)->getStatusCode())->toBe(403);

    $owner->withAccessToken(null);
    expect($middleware->handle(HttpRequest::create('/')->setUserResolver(fn () => $owner), $next)->getStatusCode())->toBe(403);
});

test('finance endpoint stays disabled even when a legacy token is provided', function () {
    config(['mcp.finance_oauth_enabled' => false, 'mcp.finance_token' => 'legacy']);

    $this->withToken('legacy')->postJson('/mcp/finance', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list',
    ])->assertStatus(503);
});

test('oauth protects the finance route and exposes only read tools to the owner', function () {
    $team = Team::factory()->create();
    $owner = User::factory()->create();
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    config(['mcp.finance_oauth_enabled' => true, 'mcp.finance_team_slug' => $team->slug]);

    Mcp::web('/mcp/finance-oauth-test', Finance::class)
        ->middleware(['auth:api', EnsureFinanceOAuthAccess::class]);
    $payload = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'];

    $this->postJson('/mcp/finance-oauth-test', $payload)->assertUnauthorized();

    Passport::actingAs($owner, ['mcp:use']);
    $response = $this->postJson('/mcp/finance-oauth-test', $payload)->assertOk();
    $names = collect($response->json('result.tools'))->pluck('name')->all();
    expect($names)->toContain('get_finance_records')
        ->not->toContain('create_invoice', 'update_invoice');
});
