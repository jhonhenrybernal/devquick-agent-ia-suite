<?php

use App\Mcp\Servers\Finance;
use App\Mcp\Tools\GetFinanceRecords;
use App\Models\DolibarrConfiguration;
use App\Services\Dolibarr\DolibarrApi;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Server\Transport\FakeTransporter;

test('finance records return a bounded page with only relevant fields', function (string $type, string $endpoint) {
    Http::preventStrayRequests();
    Http::fake([
        '*/api/index.php/login*' => Http::response(['token' => 'token']),
        '*/api/index.php/'.$endpoint.'*' => Http::response([[
            'id' => 1,
            'ref' => 'R-1',
            'total_ttc' => '120.50',
            'note_private' => 'confidential',
            'account_number' => 'sensitive',
            'lines' => [['id' => 2, 'total_ttc' => '120.50', 'note_private' => 'confidential']],
        ]]),
    ]);

    $configuration = new DolibarrConfiguration([
        'api_login' => 'reader',
        'api_password' => 'secret',
        'api_url' => 'https://dolibarr.example.com',
    ]);

    $result = app(DolibarrApi::class)->financeRecords($configuration, $type, 2, 100);

    expect($result['source'])->toBe('Dolibarr')
        ->and($result['count'])->toBe(1)
        ->and($result['limit'])->toBe(25)
        ->and($result['may_have_more'])->toBeFalse()
        ->and($result['records'][0])->not->toHaveKey('note_private')
        ->and($result['records'][0])->not->toHaveKey('account_number');

    if ($type !== 'bank_accounts') {
        expect($result['records'][0]['total_ttc'])->toBe('120.50')
            ->and($result['records'][0]['lines'][0])->not->toHaveKey('note_private');
    }

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/api/index.php/'.$endpoint)
        && $request->method() === 'GET'
        && $request['limit'] === 25
        && $request['page'] === 2);
})->with([
    ['contracts', 'contracts'],
    ['expenses', 'expensereports'],
    ['bank_accounts', 'bankaccounts'],
]);

test('finance records reject unknown types without contacting dolibarr', function () {
    Http::preventStrayRequests();

    expect(fn () => app(DolibarrApi::class)->financeRecords(new DolibarrConfiguration, 'invoices/1', 0, 20))
        ->toThrow(RuntimeException::class);

    Http::assertNothingSent();
});

test('movement and payment pages remain bounded when dolibarr ignores pagination', function (string $type, string $path) {
    Http::preventStrayRequests();
    Http::fake([
        '*/api/index.php/login*' => Http::response(['token' => 'token']),
        '*/api/index.php/'.$path.'*' => Http::response([
            ['id' => 1, 'amount' => '10', 'fk_bank_line' => 101, 'num' => 'private'],
            ['id' => 2, 'amount' => '20', 'fk_bank_line' => 102, 'num' => 'private'],
            ['id' => 3, 'amount' => '30', 'fk_bank_line' => 103, 'num' => 'private'],
        ]),
    ]);
    $configuration = new DolibarrConfiguration([
        'api_login' => 'reader',
        'api_password' => 'secret',
        'api_url' => 'https://dolibarr.example.com',
    ]);

    $result = app(DolibarrApi::class)->financeRecords($configuration, $type, 1, 1, 7);

    expect($result['count'])->toBe(1)
        ->and($result['pagination_source'])->toBe('local')
        ->and($result['may_have_more'])->toBeTrue()
        ->and($result['records'][0]['amount'])->toBe('20')
        ->and($result['records'][0])->not->toHaveKey('num');

    if ($type === 'invoice_payments') {
        expect($result['records'][0]['fk_bank_line'])->toBe(102);
    }
})->with([
    ['bank_movements', 'bankaccounts/7/lines'],
    ['invoice_payments', 'invoices/7/payments'],
]);

test('a movement or payment query requires an identifier before contacting dolibarr', function () {
    Http::preventStrayRequests();

    expect(fn () => app(DolibarrApi::class)->financeRecords(new DolibarrConfiguration, 'bank_movements'))
        ->toThrow(RuntimeException::class);

    Http::assertNothingSent();
});

test('the finance server exposes the read-only finance records tool', function () {
    $tools = (new Finance(new FakeTransporter))->createContext()->tools();
    $tool = $tools->first(fn ($item): bool => $item instanceof GetFinanceRecords);

    expect($tool)->not->toBeNull()
        ->and($tool->name())->toBe('get_finance_records');
});
