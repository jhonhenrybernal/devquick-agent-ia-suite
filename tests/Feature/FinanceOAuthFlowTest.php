<?php

use App\Enums\TeamRole;
use App\Http\Middleware\EnsureFinanceOAuthAccess;
use App\Http\Middleware\ValidateFinanceOAuthRedirect;
use App\Mcp\Servers\Finance;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;
use Laravel\Passport\Passport;

beforeEach(function () {
    config(['mcp.finance_oauth_enabled' => true]);
    Mcp::oauthRoutes();
    Route::post('/oauth/register', OAuthRegisterController::class)->middleware(ValidateFinanceOAuthRedirect::class);
    Mcp::web('/mcp/finance-flow-test', Finance::class)->middleware(['auth:api', EnsureFinanceOAuthAccess::class]);
});

test('registration restricts redirect destinations to chatgpt callbacks', function (string $redirect) {
    $this->postJson('/oauth/register', ['redirect_uris' => [$redirect]])
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_redirect_uri');
})->with([
    'another host' => 'https://example.com/connector/oauth/123',
    'deceptive host' => 'https://chatgpt.com.example.com/connector/oauth/123',
    'unrelated path' => 'https://chatgpt.com/unrelated',
    'query injection' => 'https://chatgpt.com/connector/oauth/123?next=https://example.com',
]);

test('registration rejects multiple redirect destinations', function () {
    $this->postJson('/oauth/register', ['redirect_uris' => [
        'https://chatgpt.com/connector/oauth/example',
        'https://example.com/callback',
    ]])->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');
});

test('the stable chatgpt callback can be registered', function () {
    $this->postJson('/oauth/register', [
        'client_name' => 'Test client',
        'redirect_uris' => ['https://chatgpt.com/connector_platform_oauth_redirect'],
    ])->assertCreated()->assertJsonPath('scope', 'mcp:use');
});

test('a real authorization code and pkce token protect the finance server', function () {
    $keyDirectory = storage_path('framework/testing/finance-oauth-'.bin2hex(random_bytes(8)));
    File::ensureDirectoryExists($keyDirectory);
    $privateKey = openssl_pkey_new(['private_key_bits' => 2048]);
    expect($privateKey)->not->toBeFalse();
    openssl_pkey_export($privateKey, $privatePem);
    $publicPem = openssl_pkey_get_details($privateKey)['key'];
    file_put_contents($keyDirectory.'/oauth-private.key', $privatePem);
    file_put_contents($keyDirectory.'/oauth-public.key', $publicPem);
    Passport::loadKeysFrom($keyDirectory);

    try {
        $team = Team::factory()->create();
        $owner = User::factory()->create();
        $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
        config(['mcp.finance_team_slug' => $team->slug]);
        Passport::authorizationView('oauth-authorize');

        $redirect = 'https://chatgpt.com/connector/oauth/test-client';
        $client = $this->postJson('/oauth/register', ['client_name' => 'Test client', 'redirect_uris' => [$redirect]])
            ->assertCreated()->json('client_id');
        $verifier = str_repeat('a', 64);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $query = http_build_query([
            'client_id' => $client,
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'scope' => 'mcp:use',
            'state' => 'test-state',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ]);

        $this->actingAs($owner)->get('/oauth/authorize?'.$query)->assertOk()
            ->assertSee('Autorizar acceso financiero')
            ->assertSee('Test client');
        $approvalToken = session('authToken');
        $approved = $this->post('/oauth/authorize', ['auth_token' => $approvalToken])->assertRedirect();
        parse_str((string) parse_url($approved->headers->get('Location'), PHP_URL_QUERY), $parameters);
        expect($parameters['state'])->toBe('test-state')->and($parameters['code'])->not->toBeEmpty();

        $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client,
            'redirect_uri' => $redirect,
            'code_verifier' => str_repeat('b', 64),
            'code' => $parameters['code'],
        ])->assertStatus(400);

        $accessToken = $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client,
            'redirect_uri' => $redirect,
            'code_verifier' => $verifier,
            'code' => $parameters['code'],
        ])->assertOk()->json('access_token');

        $this->app['auth']->forgetGuards();
        $otherTeam = Team::factory()->create();
        config(['mcp.finance_team_slug' => $otherTeam->slug]);
        $this->withToken($accessToken)->postJson('/mcp/finance-flow-test', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list',
        ])->assertForbidden();

        config(['mcp.finance_team_slug' => $team->slug]);
        $response = $this->withToken($accessToken)->postJson('/mcp/finance-flow-test', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list',
        ])->assertOk();
        $names = collect($response->json('result.tools'))->pluck('name')->all();
        expect($names)->toContain('get_finance_records')->not->toContain('create_invoice', 'update_invoice');
    } finally {
        Passport::loadKeysFrom(storage_path());
        File::deleteDirectory($keyDirectory);
    }
});
