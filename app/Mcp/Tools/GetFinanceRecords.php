<?php

namespace App\Mcp\Tools;

use App\Services\Dolibarr\DolibarrApi;
use App\Services\Dolibarr\DolibarrTeamResolver;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use RuntimeException;

#[Name('get_finance_records')]
#[Description('Read Dolibarr contracts, expense reports, bank accounts, bank movements or invoice payments. Only match a payment to a bank movement by its explicit fk_bank_line. Bank balances may be unreconciled; expenses and invoices are not cash payments. Never infer missing data.')]
#[IsReadOnly]
class GetFinanceRecords extends Tool
{
    public function __construct(
        private DolibarrApi $dolibarrApi,
        private DolibarrTeamResolver $teamResolver,
    ) {}

    public function handle(Request $request): Response|ResponseFactory
    {
        try {
            $result = $this->dolibarrApi->financeRecords(
                $this->teamResolver->resolve($request),
                (string) $request->get('type', ''),
                (int) $request->get('page', 0),
                (int) $request->get('limit', 20),
                $request->get('record_id') !== null ? (int) $request->get('record_id') : null,
            );
        } catch (RuntimeException $exception) {
            return Response::error($exception->getMessage());
        }

        return Response::structured($result);
    }

    /** @return array<string, JsonSchema> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'team_slug' => $schema->string()->description('Optional team slug, ignored for finance access.')->nullable(),
            'type' => $schema->string()->description('One of contracts, expenses, bank_accounts, bank_movements or invoice_payments.')->required(),
            'record_id' => $schema->integer()->description('Required account ID for bank_movements or invoice ID for invoice_payments.')->nullable(),
            'page' => $schema->integer()->description('Zero-based page number.')->default(0),
            'limit' => $schema->integer()->description('Maximum records per page, at most 25.')->default(20),
        ];
    }
}
