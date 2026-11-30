<?php

namespace App\Services\Dolibarr;

use App\Models\DolibarrConfiguration;
use DOMDocument;
use DOMXPath;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class DolibarrApi
{
    /**
     * Validate Dolibarr credentials, request an API token and discover exposed operations.
     *
     * @return array{
     *     valid: bool,
     *     description: string,
     *     setup_url: string,
     *     discovered_apis: array<int, string>,
     *     important_apis: array<int, string>,
     *     discovered_api_count: int,
     *     important_api_count: int
     * }
     */
    public function inspectConfiguration(DolibarrConfiguration $configuration): array
    {
        try {
            $token = $this->accessToken($configuration);
        } catch (RuntimeException $exception) {
            return $this->failureResult($exception->getMessage());
        }

        try {
            $explorerResponse = $this->request(
                $this->authorizedReadClient($configuration, $token),
                'get',
                '/api/index.php/explorer',
                operation: 'inspect_explorer',
                configuration: $configuration,
            );
        } catch (ConnectionException $exception) {
            return $this->failureResult($this->describeFailure($exception, 'inspect_explorer', $configuration, false));
        }

        if (! $explorerResponse->successful()) {
            return $this->failureResult($this->responseDescription($explorerResponse->status(), $explorerResponse->body()));
        }

        $discoveredApis = $this->discoverApis($explorerResponse->body());

        if ($discoveredApis === [] && str_contains($explorerResponse->body(), 'Dolibarr REST API Explorer')) {
            $discoveredApis = $this->discoverReadableApis($configuration, $token);
        }

        $importantApis = $this->importantApis($discoveredApis);

        return [
            'valid' => true,
            'description' => $discoveredApis !== []
                ? sprintf('Dolibarr respondio correctamente y se detectaron %d operaciones.', count($discoveredApis))
                : 'Dolibarr respondio correctamente.',
            'setup_url' => $this->setupUrl(),
            'discovered_apis' => $discoveredApis,
            'important_apis' => $importantApis,
            'discovered_api_count' => count($discoveredApis),
            'important_api_count' => count($importantApis),
        ];
    }

    /**
     * Retrieve the API token for the configured Dolibarr user.
     */
    public function accessToken(DolibarrConfiguration $configuration): string
    {
        if (blank($configuration->api_login) || blank($configuration->api_password) || blank($configuration->api_url)) {
            throw new RuntimeException('Guarda el login, la contrasena y la URL antes de continuar.');
        }

        $baseUrl = $this->apiBaseUrl($configuration);

        try {
            $tokenResponse = $this->request(
                $this->readHttpClient($baseUrl),
                'post',
                '/api/index.php/login',
                $this->loginPayload($configuration),
                'login',
                $configuration,
                $baseUrl,
            );
        } catch (ConnectionException $exception) {
            throw new RuntimeException($this->describeFailure($exception, 'login', $configuration, false), 0, $exception);
        }

        if (! $tokenResponse->successful()) {
            throw new RuntimeException($this->loginFailureDescription($tokenResponse->status(), $tokenResponse->body()));
        }

        $token = $this->extractToken($tokenResponse);

        if (blank($token)) {
            throw new RuntimeException('Dolibarr no devolvio un token de acceso valido.');
        }

        return $token;
    }

    /**
     * Search customers using the connected Dolibarr instance.
     *
     * @return array{count: int, customers: array<int, array<string, mixed>>}
     */
    public function customers(DolibarrConfiguration $configuration, string $search = '', int $limit = 20): array
    {
        $token = $this->accessToken($configuration);
        $response = $this->request(
            $this->authorizedReadClient($configuration, $token),
            'get',
            '/api/index.php/thirdparties',
            [
                'limit' => min(max($limit, 1), 100),
            ],
            'list_customers',
            $configuration,
        );

        if (! $response->successful()) {
            throw new RuntimeException($this->responseDescription($response->status(), $response->body()));
        }

        $customers = [];

        foreach ($this->normalizeListPayload($response->json()) as $item) {
            if ($search !== '' && ! $this->matchesSearch($search, $item, [
                'name',
                'nom',
                'ref',
                'code_client',
                'city',
                'town',
            ])) {
                continue;
            }

            $customers[] = $this->normalizeCustomerRecord($item);

            if (count($customers) >= $limit) {
                break;
            }
        }

        return [
            'count' => count($customers),
            'customers' => $customers,
        ];
    }

    /** @return array<string, mixed> */
    public function financeRecords(DolibarrConfiguration $configuration, string $type, int $page = 0, int $limit = 20, ?int $recordId = null): array
    {
        $endpoints = [
            'contracts' => 'contracts',
            'expenses' => 'expensereports',
            'bank_accounts' => 'bankaccounts',
            'bank_movements' => 'bankaccounts',
            'invoice_payments' => 'invoices',
        ];

        if (! array_key_exists($type, $endpoints)) {
            throw new RuntimeException('Tipo de consulta financiera no admitido.');
        }

        if (in_array($type, ['bank_movements', 'invoice_payments'], true) && ($recordId === null || $recordId < 1)) {
            throw new RuntimeException('Se requiere un identificador valido para esta consulta.');
        }

        $page = max(0, min(1000, $page));
        $limit = max(1, min(25, $limit));
        $token = $this->accessToken($configuration);
        $path = match ($type) {
            'bank_movements' => '/api/index.php/bankaccounts/'.$recordId.'/lines',
            'invoice_payments' => '/api/index.php/invoices/'.$recordId.'/payments',
            default => '/api/index.php/'.$endpoints[$type],
        };
        $response = $this->request(
            $this->authorizedReadClient($configuration, $token),
            'get',
            $path,
            ['limit' => $limit, 'page' => $page],
            'finance_'.$type,
            $configuration,
        );

        if (! $response->successful()) {
            throw new RuntimeException($this->responseDescription($response->status(), $response->body()));
        }

        $payload = $response->json();
        if (! is_array($payload) || ! array_is_list($payload)) {
            throw new RuntimeException('Dolibarr devolvio una respuesta financiera inesperada.');
        }

        $recordFields = match ($type) {
            'contracts' => ['id', 'ref', 'socid', 'fk_soc', 'status', 'statut', 'date_contrat', 'total_ht', 'total_ttc', 'multicurrency_code'],
            'expenses' => ['id', 'ref', 'status', 'statut', 'date_debut', 'date_fin', 'date_valid', 'date_approve', 'paid', 'total_ht', 'total_ttc', 'multicurrency_code'],
            'bank_accounts' => ['id', 'ref', 'label', 'status', 'statut', 'currency_code', 'account_currency_code', 'balance', 'date_solde'],
            'bank_movements' => ['id', 'ref', 'datec', 'dateo', 'datev', 'amount', 'amount_main_currency', 'fk_account', 'rappro'],
            'invoice_payments' => ['amount', 'type', 'date', 'ref', 'fk_bank_line'],
        };
        $lineFields = ['id', 'fk_product', 'product_ref', 'product_label', 'type_fees_code', 'type_fees_libelle', 'date', 'date_start', 'date_start_real', 'date_end', 'qty', 'total_ht', 'total_ttc'];

        $localPagination = in_array($type, ['bank_movements', 'invoice_payments'], true);
        $validRecords = array_values(array_filter($payload, 'is_array'));
        $pageRecords = $localPagination ? array_slice($validRecords, $page * $limit, $limit) : $validRecords;

        $records = array_map(static function (array $record) use ($recordFields, $lineFields, $type): array {
            $result = Arr::only($record, $recordFields);

            if (in_array($type, ['contracts', 'expenses'], true) && is_array($record['lines'] ?? null)) {
                $result['lines'] = array_map(
                    static fn (array $line): array => Arr::only($line, $lineFields),
                    array_values(array_filter($record['lines'], 'is_array')),
                );
            }

            return $result;
        }, $pageRecords);

        return [
            'source' => 'Dolibarr',
            'retrieved_at' => now()->toIso8601String(),
            'type' => $type,
            'page' => $page,
            'limit' => $limit,
            'count' => count($records),
            'may_have_more' => $localPagination ? count($validRecords) > ($page + 1) * $limit : count($payload) >= $limit,
            'pagination_source' => $localPagination ? 'local' : 'dolibarr',
            'records' => $records,
        ];
    }

    /**
     * Get a single customer/third party by ID.
     *
     * @return array{customer: array<string, mixed>}
     */
    public function customer(DolibarrConfiguration $configuration, int $customerId): array
    {
        $token = $this->accessToken($configuration);
        $response = $this->request(
            $this->authorizedReadClient($configuration, $token),
            'get',
            sprintf('/api/index.php/thirdparties/%d', $customerId),
            operation: 'get_customer_by_id',
            configuration: $configuration,
        );

        if (! $response->successful()) {
            throw new RuntimeException($this->responseDescription($response->status(), $response->body()));
        }

        return [
            'customer' => $this->normalizeCustomerRecord($this->normalizeObjectPayload($response->json())),
        ];
    }

    /**
     * Search products or services using the connected Dolibarr instance.
     *
     * @return array{count: int, products: array<int, array<string, mixed>>}
     */
    public function searchProducts(DolibarrConfiguration $configuration, string $search = '', int $limit = 20): array
    {
        $token = $this->accessToken($configuration);
        $response = $this->request(
            $this->authorizedReadClient($configuration, $token),
            'get',
            '/api/index.php/products',
            [
                'limit' => min(max($limit, 1), 100),
            ],
            'search_products',
            $configuration,
        );

        if (! $response->successful()) {
            throw new RuntimeException($this->responseDescription($response->status(), $response->body()));
        }

        $products = [];

        foreach ($this->normalizeListPayload($response->json()) as $item) {
            if ($search !== '' && ! $this->matchesSearch($search, $item, [
                'ref',
                'label',
                'description',
                'description_short',
            ])) {
                continue;
            }

            $products[] = $this->normalizeProductRecord($item);

            if (count($products) >= $limit) {
                break;
            }
        }

        return [
            'count' => count($products),
            'products' => $products,
        ];
    }

    /**
     * Get a single product or service by ID.
     *
     * @return array{product: array<string, mixed>}
     */
    public function product(DolibarrConfiguration $configuration, int $productId): array
    {
        $token = $this->accessToken($configuration);
        $response = $this->request(
            $this->authorizedReadClient($configuration, $token),
            'get',
            sprintf('/api/index.php/products/%d', $productId),
            operation: 'get_product_by_id',
            configuration: $configuration,
        );

        if (! $response->successful()) {
            throw new RuntimeException($this->responseDescription($response->status(), $response->body()));
        }

        return [
            'product' => $this->normalizeProductRecord($this->normalizeObjectPayload($response->json())),
        ];
    }

    /**
     * List recent customer invoices from the connected Dolibarr instance.
     *
     * @return array{count: int, invoices: array<int, array<string, mixed>>}
     */
    public function invoices(DolibarrConfiguration $configuration, string $search = '', int $limit = 20): array
    {
        $token = $this->accessToken($configuration);
        $response = $this->request(
            $this->authorizedReadClient($configuration, $token),
            'get',
            '/api/index.php/invoices',
            [
                'limit' => min(max($limit, 1), 100),
            ],
            'list_invoices',
            $configuration,
        );

        if (! $response->successful()) {
            throw new RuntimeException($this->responseDescription($response->status(), $response->body()));
        }

        $invoices = [];

        foreach ($this->normalizeListPayload($response->json()) as $item) {
            if ($search !== '' && ! $this->matchesSearch($search, $item, [
                'ref',
                'ref_client',
                'label',
                'socname',
                'customer_name',
                'thirdparty_name',
            ])) {
                continue;
            }

            $invoices[] = [
                'id' => $this->toInteger(data_get($item, 'id') ?? data_get($item, 'rowid')),
                'ref' => (string) (data_get($item, 'ref') ?? ''),
                'reference' => (string) (data_get($item, 'ref_client') ?? ''),
                'customerName' => (string) (data_get($item, 'socname') ?? data_get($item, 'customer_name') ?? data_get($item, 'thirdparty_name') ?? ''),
                'date' => data_get($item, 'date') ?? data_get($item, 'datef') ?? data_get($item, 'date_facture'),
                'totalTtc' => data_get($item, 'total_ttc') ?? data_get($item, 'totalTTC') ?? data_get($item, 'total'),
                'totalHt' => data_get($item, 'total_ht') ?? data_get($item, 'totalHT'),
                'status' => data_get($item, 'status') ?? data_get($item, 'statut'),
                'statusLabel' => data_get($item, 'status_label') ?? data_get($item, 'label_status'),
                'paid' => $this->toBoolean(data_get($item, 'paid') ?? data_get($item, 'paye')),
            ];

            if (count($invoices) >= $limit) {
                break;
            }
        }

        usort($invoices, static function (array $left, array $right): int {
            $leftDate = strtotime((string) ($left['date'] ?? '')) ?: 0;
            $rightDate = strtotime((string) ($right['date'] ?? '')) ?: 0;

            if ($leftDate !== $rightDate) {
                return $rightDate <=> $leftDate;
            }

            return (int) ($right['id'] ?? 0) <=> (int) ($left['id'] ?? 0);
        });

        return [
            'count' => count($invoices),
            'invoices' => $invoices,
        ];
    }

    /**
     * Get the details of a single invoice.
     *
     * @return array{invoice: array<string, mixed>, lines: array<int, array<string, mixed>>, line_count: int}
     */
    public function invoice(DolibarrConfiguration $configuration, int $invoiceId): array
    {
        $token = $this->accessToken($configuration);
        $response = $this->request(
            $this->authorizedReadClient($configuration, $token),
            'get',
            sprintf('/api/index.php/invoices/%d', $invoiceId),
            operation: 'get_invoice',
            configuration: $configuration,
        );

        if (! $response->successful()) {
            throw new RuntimeException($this->responseDescription($response->status(), $response->body()));
        }

        $payload = $this->normalizeInvoicePayload($response->json());
        $lines = $this->normalizeInvoiceLines($payload);

        return [
            'invoice' => $this->normalizeInvoiceRecord($payload),
            'lines' => $lines,
            'line_count' => count($lines),
        ];
    }

    /**
     * Get only the lines of a single invoice.
     *
     * @return array{invoice_id: int, lines: array<int, array<string, mixed>>, line_count: int}
     */
    public function invoiceLines(DolibarrConfiguration $configuration, int $invoiceId): array
    {
        $token = $this->accessToken($configuration);
        $response = $this->request(
            $this->authorizedReadClient($configuration, $token),
            'get',
            sprintf('/api/index.php/invoices/%d/lines', $invoiceId),
            operation: 'get_invoice_lines',
            configuration: $configuration,
        );

        if (! $response->successful()) {
            throw new RuntimeException($this->responseDescription($response->status(), $response->body()));
        }

        $lines = array_map(
            fn (array $line): array => $this->normalizeInvoiceLineRecord($line),
            $this->normalizeListPayload($response->json()),
        );

        return [
            'invoice_id' => $invoiceId,
            'lines' => $lines,
            'line_count' => count($lines),
        ];
    }

    /**
     * Search invoices using the connected Dolibarr instance.
     *
     * @param  array{
     *     search?: string,
     *     status?: string,
     *     thirdparty_ids?: string,
     *     date_from?: string,
     *     date_to?: string,
     *     limit?: int,
     *     page_size?: int
     * }  $filters
     * @return array{count: int, invoices: array<int, array<string, mixed>>, filters: array<string, mixed>}
     */
    public function searchInvoices(DolibarrConfiguration $configuration, array $filters = []): array
    {
        $token = $this->accessToken($configuration);
        $search = trim((string) ($filters['search'] ?? ''));
        $statusFilter = $this->normalizeInvoiceStatusFilter((string) ($filters['status'] ?? ''));
        $thirdpartyIds = trim((string) ($filters['thirdparty_ids'] ?? ''));
        $dateFrom = $this->normalizeDateFilter((string) ($filters['date_from'] ?? ''));
        $dateTo = $this->normalizeDateFilter((string) ($filters['date_to'] ?? ''));
        $limit = max(1, min(100, (int) ($filters['limit'] ?? 20)));
        $pageSize = max(1, min(100, (int) ($filters['page_size'] ?? 100)));
        $sqlFilters = $this->buildInvoiceSqlFilters($dateFrom, $dateTo);

        $invoices = [];
        $page = 0;

        while (count($invoices) < $limit) {
            $query = array_filter([
                'sortfield' => 't.rowid',
                'sortorder' => 'DESC',
                'limit' => $pageSize,
                'page' => $page,
                'thirdparty_ids' => $thirdpartyIds !== '' ? $thirdpartyIds : null,
                'status' => $statusFilter,
                'sqlfilters' => $sqlFilters !== '' ? $sqlFilters : null,
            ], static fn (mixed $value): bool => $value !== null && $value !== '');

            $response = $this->request(
                $this->authorizedReadClient($configuration, $token),
                'get',
                '/api/index.php/invoices',
                $query,
                'search_invoices',
                $configuration,
            );

            if (! $response->successful()) {
                throw new RuntimeException($this->responseDescription($response->status(), $response->body()));
            }

            $pageInvoices = $this->normalizeListPayload($response->json());

            if ($pageInvoices === []) {
                break;
            }

            foreach ($pageInvoices as $item) {
                $invoice = $this->normalizeInvoiceRecord($item);

                if (! $this->invoiceMatchesSearch($invoice, $search)) {
                    continue;
                }

                $invoices[] = $invoice;

                if (count($invoices) >= $limit) {
                    break 2;
                }
            }

            if (count($pageInvoices) < $pageSize) {
                break;
            }

            $page++;
        }

        return [
            'count' => count($invoices),
            'invoices' => $invoices,
            'filters' => [
                'search' => $search !== '' ? $search : null,
                'status' => $statusFilter,
                'thirdparty_ids' => $thirdpartyIds !== '' ? $thirdpartyIds : null,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
        ];
    }

    /**
     * Update the state of an invoice.
     *
     * @param  array{status: string|int, close_code?: string, close_note?: string}  $data
     * @return array{updated: bool, invoice_id: int, status: int, status_label: string, close_code: string|null, close_note: string|null, invoice: array<string, mixed>, lines: array<int, array<string, mixed>>, line_count: int}
     */
    public function updateInvoice(DolibarrConfiguration $configuration, int $invoiceId, array $data): array
    {
        $token = $this->accessToken($configuration);
        $status = $this->normalizeInvoiceStatusCode($data['status'] ?? null);

        if ($status === null) {
            throw new RuntimeException('El status de la factura es obligatorio para actualizarla.');
        }

        $payload = array_filter([
            'id' => $invoiceId,
            'status' => $status,
            'close_code' => filled($data['close_code'] ?? null) ? (string) $data['close_code'] : null,
            'close_note' => filled($data['close_note'] ?? null) ? (string) $data['close_note'] : null,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        $response = $this->request(
            $this->authorizedClient($configuration, $token),
            'put',
            sprintf('/api/index.php/invoices/%d', $invoiceId),
            $payload,
            'update_invoice',
            $configuration,
        );

        if (! $response->successful()) {
            throw new RuntimeException($this->responseDescription($response->status(), $response->body()));
        }

        $invoice = $this->invoice($configuration, $invoiceId);

        return [
            'updated' => true,
            'invoice_id' => $invoiceId,
            'status' => $status,
            'status_label' => $this->invoiceStatusLabel($status),
            'close_code' => filled($data['close_code'] ?? null) ? (string) $data['close_code'] : null,
            'close_note' => filled($data['close_note'] ?? null) ? (string) $data['close_note'] : null,
            ...$invoice,
        ];
    }

    /**
     * Create a draft customer invoice and optionally add invoice lines.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function createInvoice(DolibarrConfiguration $configuration, array $data): array
    {
        $token = $this->accessToken($configuration);
        $customerId = $this->toInteger($data['customer_id'] ?? null);

        if ($customerId === null) {
            throw new RuntimeException('El customer_id es obligatorio para crear una factura.');
        }

        $invoiceDate = filled($data['invoice_date'] ?? null)
            ? (string) $data['invoice_date']
            : now()->toDateString();

        $payload = array_filter([
            'socid' => $customerId,
            'fk_soc' => $customerId,
            'type' => 0,
            'date' => $invoiceDate,
            'datefacture' => $invoiceDate,
            'ref_client' => filled($data['reference'] ?? null) ? (string) $data['reference'] : null,
            'note_private' => filled($data['note_private'] ?? null) ? (string) $data['note_private'] : null,
            'note_public' => filled($data['note_public'] ?? null) ? (string) $data['note_public'] : null,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        $response = $this->request(
            $this->authorizedClient($configuration, $token),
            'post',
            '/api/index.php/invoices',
            $payload,
            'create_invoice',
            $configuration,
        );

        if (! $response->successful()) {
            throw new RuntimeException($this->responseDescription($response->status(), $response->body()));
        }

        $invoiceId = $this->extractIdentifier($response);

        if ($invoiceId === null) {
            throw new RuntimeException('Dolibarr no devolvio el ID de la factura creada.');
        }

        $lineItems = [];
        $lines = is_array($data['lines'] ?? null) ? $data['lines'] : [];

        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }

            $linePayload = array_filter([
                'desc' => (string) ($line['description'] ?? ''),
                'qty' => $line['quantity'] ?? 1,
                'subprice' => $line['unit_price'] ?? null,
                'tva_tx' => $line['tax_rate'] ?? 0,
                'fk_product' => $this->toInteger($line['product_id'] ?? null),
            ], static fn (mixed $value): bool => $value !== null && $value !== '');

            $lineResponse = $this->request(
                $this->authorizedClient($configuration, $token),
                'post',
                sprintf('/api/index.php/invoices/%d/lines', $invoiceId),
                $linePayload,
                'create_invoice_line',
                $configuration,
            );

            if (! $lineResponse->successful()) {
                throw new RuntimeException($this->responseDescription($lineResponse->status(), $lineResponse->body()));
            }

            $lineItems[] = $this->extractIdentifier($lineResponse);
        }

        return [
            'invoice_id' => $invoiceId,
            'customer_id' => $customerId,
            'invoice_date' => $invoiceDate,
            'line_count' => count($lineItems),
            'line_ids' => array_values(array_filter($lineItems)),
            'status' => 'draft',
        ];
    }

    /**
     * Return the endpoints most relevant for the first invoice automation flow.
     *
     * @param  array<int, string>  $discoveredApis
     * @return array<int, string>
     */
    public function importantApis(array $discoveredApis): array
    {
        $priorityOrder = [
            'login',
            'thirdparties',
            'products',
            'invoices',
            'proposals',
            'orders',
            'users',
        ];

        $importantApis = [];

        foreach ($priorityOrder as $apiName) {
            if (in_array($apiName, $discoveredApis, true)) {
                $importantApis[] = $apiName;
            }
        }

        return $importantApis;
    }

    /**
     * Return safe read-only endpoint probes for the discovered Dolibarr modules.
     *
     * @param  array<int, string>  $discoveredApis
     * @return array<int, array{name: string, label: string, method: string, path: string, query: array<string, mixed>, mcp_tools: array<int, string>}>
     */
    public function endpointCatalog(array $discoveredApis): array
    {
        $knownEndpoints = [
            'login' => [
                'label' => 'Login/token',
                'method' => 'POST',
                'path' => '/api/index.php/login',
                'query' => [],
                'mcp_tools' => [],
            ],
            'explorer' => [
                'label' => 'API explorer',
                'method' => 'GET',
                'path' => '/api/index.php/explorer',
                'query' => [],
                'mcp_tools' => [],
            ],
            'accountancy' => [
                'label' => 'Contabilidad',
                'path' => '/api/index.php/accountancy/exportdata',
                'query' => [],
                'mcp_tools' => [],
            ],
            'agendaevents' => [
                'label' => 'Agenda y eventos',
                'path' => '/api/index.php/agendaevents',
                'query' => ['limit' => 5],
                'mcp_tools' => [],
            ],
            'bankaccounts' => [
                'label' => 'Cuentas bancarias',
                'path' => '/api/index.php/bankaccounts',
                'query' => ['limit' => 5],
                'mcp_tools' => [],
            ],
            'contacts' => [
                'label' => 'Contactos',
                'path' => '/api/index.php/contacts',
                'query' => ['limit' => 5],
                'mcp_tools' => [],
            ],
            'contracts' => [
                'label' => 'Contratos',
                'path' => '/api/index.php/contracts',
                'query' => ['limit' => 5],
                'mcp_tools' => [],
            ],
            'documents' => [
                'label' => 'Documentos',
                'path' => '/api/index.php/documents',
                'query' => ['modulepart' => 'facture', 'limit' => 5],
                'mcp_tools' => [],
            ],
            'donations' => [
                'label' => 'Donaciones',
                'path' => '/api/index.php/donations',
                'query' => ['limit' => 5],
                'mcp_tools' => [],
            ],
            'expensereports' => [
                'label' => 'Gastos',
                'path' => '/api/index.php/expensereports',
                'query' => ['limit' => 5],
                'mcp_tools' => [],
            ],
            'interventions' => [
                'label' => 'Intervenciones',
                'path' => '/api/index.php/interventions',
                'query' => ['limit' => 5],
                'mcp_tools' => [],
            ],
            'thirdparties' => [
                'label' => 'Clientes y terceros',
                'path' => '/api/index.php/thirdparties',
                'query' => ['limit' => 5],
                'mcp_tools' => ['get_customers', 'get_customer_by_id'],
            ],
            'products' => [
                'label' => 'Productos y servicios',
                'path' => '/api/index.php/products',
                'query' => ['limit' => 5],
                'mcp_tools' => ['search_products', 'get_product_by_id'],
            ],
            'invoices' => [
                'label' => 'Facturas',
                'path' => '/api/index.php/invoices',
                'query' => ['limit' => 5],
                'mcp_tools' => ['get_invoices', 'search_invoices', 'get_invoice_by_id', 'get_invoice_lines', 'create_invoice', 'update_invoice'],
            ],
            'members' => [
                'label' => 'Miembros',
                'path' => '/api/index.php/members',
                'query' => ['limit' => 5],
                'mcp_tools' => [],
            ],
            'orders' => [
                'label' => 'Pedidos',
                'path' => '/api/index.php/orders',
                'query' => ['limit' => 5],
                'mcp_tools' => [],
            ],
            'proposals' => [
                'label' => 'Propuestas comerciales',
                'path' => '/api/index.php/proposals',
                'query' => ['limit' => 5],
                'mcp_tools' => [],
            ],
            'projects' => [
                'label' => 'Proyectos',
                'path' => '/api/index.php/projects',
                'query' => ['limit' => 5],
                'mcp_tools' => [],
            ],
            'recruitments' => [
                'label' => 'Reclutamiento',
                'path' => '/api/index.php/recruitments',
                'query' => ['limit' => 5],
                'mcp_tools' => [],
            ],
            'salaries' => [
                'label' => 'Salarios',
                'path' => '/api/index.php/salaries',
                'query' => ['limit' => 5],
                'mcp_tools' => [],
            ],
            'setup' => [
                'label' => 'Configuracion Dolibarr',
                'path' => '/api/index.php/setup/dictionary',
                'query' => ['limit' => 5],
                'mcp_tools' => [],
            ],
            'status' => [
                'label' => 'Estado API',
                'path' => '/api/index.php/status',
                'query' => [],
                'mcp_tools' => [],
            ],
            'stockmovements' => [
                'label' => 'Movimientos de stock',
                'path' => '/api/index.php/stockmovements',
                'query' => ['limit' => 5],
                'mcp_tools' => [],
            ],
            'subscriptions' => [
                'label' => 'Suscripciones',
                'path' => '/api/index.php/subscriptions',
                'query' => ['limit' => 5],
                'mcp_tools' => [],
            ],
            'supplierinvoices' => [
                'label' => 'Facturas de proveedor',
                'path' => '/api/index.php/supplierinvoices',
                'query' => ['limit' => 5],
                'mcp_tools' => [],
            ],
            'supplierorders' => [
                'label' => 'Pedidos de proveedor',
                'path' => '/api/index.php/supplierorders',
                'query' => ['limit' => 5],
                'mcp_tools' => [],
            ],
            'tasks' => [
                'label' => 'Tareas',
                'path' => '/api/index.php/tasks',
                'query' => ['limit' => 5],
                'mcp_tools' => [],
            ],
            'tickets' => [
                'label' => 'Tickets',
                'path' => '/api/index.php/tickets',
                'query' => ['limit' => 5],
                'mcp_tools' => [],
            ],
            'users' => [
                'label' => 'Usuarios',
                'path' => '/api/index.php/users',
                'query' => ['limit' => 5],
                'mcp_tools' => [],
            ],
            'warehouses' => [
                'label' => 'Almacenes',
                'path' => '/api/index.php/warehouses',
                'query' => ['limit' => 5],
                'mcp_tools' => [],
            ],
        ];

        $catalog = [];

        foreach ($knownEndpoints as $name => $endpoint) {
            if ($name === 'login') {
                continue;
            }

            $catalog[$name] = [
                'name' => $name,
                'label' => $endpoint['label'],
                'method' => $endpoint['method'] ?? 'GET',
                'path' => $endpoint['path'],
                'query' => $endpoint['query'],
                'mcp_tools' => $endpoint['mcp_tools'],
            ];
        }

        foreach ($discoveredApis as $api) {
            $name = mb_strtolower(trim($api));

            if ($name === '' || $name === 'login' || isset($catalog[$name])) {
                continue;
            }

            $endpoint = [
                'label' => ucfirst($name),
                'method' => 'GET',
                'path' => sprintf('/api/index.php/%s', $name),
                'query' => ['limit' => 5],
                'mcp_tools' => [],
            ];

            $catalog[$name] = [
                'name' => $name,
                'label' => $endpoint['label'],
                'method' => $endpoint['method'] ?? 'GET',
                'path' => $endpoint['path'],
                'query' => $endpoint['query'],
                'mcp_tools' => $endpoint['mcp_tools'],
            ];
        }

        return array_values($catalog);
    }

    /**
     * Probe a safe read-only Dolibarr endpoint with the configured team credentials.
     *
     * @param  array<string, mixed>  $query
     * @return array{ok: bool, method: string, path: string, status: int, duration_ms: int, content_type: string|null, body_preview: mixed, body_size: int}
     */
    public function probeEndpoint(DolibarrConfiguration $configuration, string $path, array $query = [], ?string $token = null): array
    {
        $path = $this->normalizeProbePath($path);
        $query = $this->sanitizeProbeQuery($query);
        $startedAt = microtime(true);

        if ($path === '/api/index.php/login') {
            $response = $this->readHttpClient($this->apiBaseUrl($configuration))
                ->post($path, $this->loginPayload($configuration));

            $method = 'POST';
        } else {
            $token = filled($token) ? (string) $token : $this->accessToken($configuration);
            $response = $this->authorizedReadClient($configuration, $token)->get($path, $query);
            $method = 'GET';
        }

        return [
            'ok' => $response->successful(),
            'method' => $method,
            'path' => $path,
            'status' => $response->status(),
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'content_type' => $response->header('Content-Type'),
            'body_preview' => $this->responsePreview($response),
            'body_size' => strlen($response->body()),
        ];
    }

    /**
     * Build the Dolibarr login payload expected by Suite REST API.
     *
     * @return array{login: string|null, password: string|null, entity: string, reset: int}
     */
    private function loginPayload(DolibarrConfiguration $configuration): array
    {
        return [
            'login' => $configuration->api_login,
            'password' => $configuration->api_password,
            'entity' => (string) config('services.dolibarr.entity', '1'),
            'reset' => (int) config('services.dolibarr.reset', 0),
        ];
    }

    /**
     * Translate a connection exception into a friendly message.
     */
    public function describeFailure(
        Throwable $exception,
        string $operation = 'unknown',
        ?DolibarrConfiguration $configuration = null,
        bool $shouldLog = true,
    ): string {
        if ($shouldLog) {
            $this->logConnectionFailure($exception, $operation, $configuration);
        }

        return 'No se pudo conectar con Dolibarr. Revisa la URL base y que la API REST este activa.';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function request(
        PendingRequest $client,
        string $method,
        string $path,
        array $data = [],
        string $operation = 'unknown',
        ?DolibarrConfiguration $configuration = null,
        ?string $baseUrl = null,
    ): Response {
        $startedAt = microtime(true);
        $normalizedMethod = strtolower($method);

        try {
            $response = match ($normalizedMethod) {
                'get' => $client->get($path, $data),
                'post' => $client->post($path, $data),
                'put' => $client->put($path, $data),
                default => throw new RuntimeException(sprintf('Unsupported Dolibarr HTTP method [%s].', $method)),
            };
        } catch (ConnectionException $exception) {
            $this->logConnectionFailure(
                $exception,
                $operation,
                $configuration,
                $path,
                $normalizedMethod,
                $baseUrl,
                $startedAt,
            );

            throw $exception;
        }

        if (! $response->successful()) {
            $this->logHttpFailure($response, $operation, $configuration, $path, $normalizedMethod, $baseUrl, $startedAt);
        }

        return $response;
    }

    private function logConnectionFailure(
        Throwable $exception,
        string $operation,
        ?DolibarrConfiguration $configuration,
        string $path = '',
        string $method = 'get',
        ?string $baseUrl = null,
        ?float $startedAt = null,
    ): void {
        Log::warning('Dolibarr API connection failed.', [
            ...$this->logContext($operation, $configuration, $path, $method, $baseUrl, $startedAt),
            'category' => 'connection',
            'exception' => $exception::class,
            'error' => $this->sanitizeLogText($exception->getMessage()),
        ]);
    }

    private function logHttpFailure(
        Response $response,
        string $operation,
        ?DolibarrConfiguration $configuration,
        string $path,
        string $method,
        ?string $baseUrl,
        float $startedAt,
    ): void {
        Log::warning('Dolibarr API returned an error response.', [
            ...$this->logContext($operation, $configuration, $path, $method, $baseUrl, $startedAt),
            'category' => $this->failureCategory($response->status()),
            'status' => $response->status(),
            'body_preview' => str($this->sanitizeLogText($response->body()))->limit(500)->toString(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function logContext(
        string $operation,
        ?DolibarrConfiguration $configuration,
        string $path,
        string $method,
        ?string $baseUrl,
        ?float $startedAt,
    ): array {
        $resolvedBaseUrl = $baseUrl
            ?? ($configuration instanceof DolibarrConfiguration ? $this->apiBaseUrl($configuration) : null);

        return array_filter([
            'operation' => $operation,
            'team_id' => $configuration?->team_id,
            'base_url' => $resolvedBaseUrl,
            'host' => is_string($resolvedBaseUrl) ? parse_url($resolvedBaseUrl, PHP_URL_HOST) : null,
            'method' => strtoupper($method),
            'path' => $path !== '' ? $path : null,
            'duration_ms' => $startedAt !== null ? (int) round((microtime(true) - $startedAt) * 1000) : null,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');
    }

    private function failureCategory(int $status): string
    {
        return match (true) {
            in_array($status, [401, 403], true) => 'authentication',
            $status === 404 => 'configuration',
            $status === 408 || $status === 429 => 'availability',
            $status >= 500 => 'api',
            default => 'unexpected_response',
        };
    }

    private function normalizeProbePath(string $path): string
    {
        $path = trim($path);

        if ($path === '') {
            throw new RuntimeException('Selecciona un endpoint de Dolibarr para probar.');
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            $parsedPath = parse_url($path, PHP_URL_PATH);
            $path = is_string($parsedPath) ? $parsedPath : '';
        }

        $path = '/'.ltrim($path, '/');

        if (! str_starts_with($path, '/api/index.php/')) {
            throw new RuntimeException('Solo se pueden probar endpoints internos de /api/index.php.');
        }

        if (str_contains($path, '..')) {
            throw new RuntimeException('El endpoint solicitado no es valido.');
        }

        return $path;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, scalar|null>
     */
    private function sanitizeProbeQuery(array $query): array
    {
        $safeQuery = [];

        foreach ($query as $key => $value) {
            if (! is_string($key) || ! preg_match('/^[a-zA-Z0-9_.-]+$/', $key)) {
                continue;
            }

            if (in_array(mb_strtolower($key), ['login', 'password', 'token', 'api_key', 'apikey', 'dolapikey'], true)) {
                continue;
            }

            if (! is_scalar($value) && $value !== null) {
                continue;
            }

            $safeQuery[$key] = is_string($value)
                ? mb_substr($value, 0, 250)
                : $value;
        }

        return $safeQuery;
    }

    private function responsePreview(Response $response): mixed
    {
        $json = $response->json();

        if (is_array($json)) {
            return $this->limitPreviewPayload($json);
        }

        return str($this->sanitizeLogText($response->body()))->limit(2000)->toString();
    }

    private function limitPreviewPayload(mixed $payload): mixed
    {
        if (is_array($payload)) {
            if (array_is_list($payload)) {
                return array_slice(array_map(fn (mixed $item): mixed => $this->limitPreviewPayload($item), $payload), 0, 5);
            }

            $limited = [];

            foreach (array_slice($payload, 0, 20, true) as $key => $value) {
                $limited[$key] = $this->limitPreviewPayload($value);
            }

            return $limited;
        }

        if (is_string($payload)) {
            return mb_substr($this->sanitizeLogText($payload), 0, 500);
        }

        return $payload;
    }

    private function sanitizeLogText(string $value): string
    {
        $value = preg_replace('/([?&](?:password|pass|token|api_key|apikey|key)=)[^&\s]+/i', '$1[redacted]', $value) ?? $value;

        return preg_replace('/(DOLAPIKEY["\']?\s*[:=]\s*["\']?)[^"\'\s,}]+/i', '$1[redacted]', $value) ?? $value;
    }

    private function httpClient(string $baseUrl): PendingRequest
    {
        return Http::baseUrl($baseUrl)
            ->acceptJson()
            ->timeout(15)
            ->connectTimeout(5);
    }

    private function authorizedClient(DolibarrConfiguration $configuration, string $token): PendingRequest
    {
        return $this->httpClient($this->apiBaseUrl($configuration))
            ->withHeaders([
                'DOLAPIKEY' => $token,
            ]);
    }

    private function readHttpClient(string $baseUrl): PendingRequest
    {
        return $this->httpClient($baseUrl)->retry(
            [250, 750],
            when: static fn (Throwable $exception): bool => $exception instanceof ConnectionException,
        );
    }

    private function authorizedReadClient(DolibarrConfiguration $configuration, string $token): PendingRequest
    {
        return $this->readHttpClient($this->apiBaseUrl($configuration))
            ->withHeaders([
                'DOLAPIKEY' => $token,
            ]);
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('services.dolibarr.base_url', 'http://localhost'), '/');
    }

    private function apiBaseUrl(DolibarrConfiguration $configuration): string
    {
        return $this->normalizeBaseUrl($configuration->api_url ?: $this->baseUrl());
    }

    private function setupUrl(): string
    {
        return 'https://wiki.dolibarr.org/index.php/Module_Web_Services_API_REST_(developer)';
    }

    private function normalizeBaseUrl(string $url): string
    {
        $normalizedUrl = rtrim($url, '/');

        foreach ([
            '/api/index.php/explorer',
            '/api/index.php',
        ] as $suffix) {
            if (str_ends_with($normalizedUrl, $suffix)) {
                return rtrim(substr($normalizedUrl, 0, -strlen($suffix)), '/');
            }
        }

        return $normalizedUrl;
    }

    /**
     * @return array<int, string>
     */
    private function discoverApis(string $html): array
    {
        if (trim($html) === '') {
            return [];
        }

        $document = new DOMDocument;

        libxml_use_internal_errors(true);
        $document->loadHTML($html);
        libxml_clear_errors();

        $xpath = new DOMXPath($document);
        $nodes = $xpath->query('//body//*[self::h1 or self::h2 or self::h3 or self::h4 or self::summary or self::a]');

        if ($nodes === false) {
            return [];
        }

        $discoveredApis = [];

        foreach ($nodes as $node) {
            $label = $this->normalizeDiscoveryLabel($node->textContent ?? '');

            if ($label === null) {
                continue;
            }

            $discoveredApis[$label] = true;

            if (count($discoveredApis) >= 20) {
                break;
            }
        }

        return array_keys($discoveredApis);
    }

    private function normalizeDiscoveryLabel(string $label): ?string
    {
        $normalizedLabel = trim(preg_replace('/\s+/u', ' ', $label) ?? '');

        if ($normalizedLabel === '') {
            return null;
        }

        $normalizedLower = mb_strtolower($normalizedLabel);

        if (in_array($normalizedLower, [
            'show/hide',
            'list operations',
            'expand operations',
            'copy as markdown',
            'copy',
            'explore',
            'dolibarr rest api explorer',
        ], true)) {
            return null;
        }

        return mb_strlen($normalizedLabel) >= 3 ? $normalizedLabel : null;
    }

    /** @return array<int, string> */
    private function discoverReadableApis(DolibarrConfiguration $configuration, string $token): array
    {
        $available = [];

        foreach (['thirdparties', 'products', 'invoices'] as $api) {
            try {
                $response = $this->authorizedReadClient($configuration, $token)
                    ->get('/api/index.php/'.$api, ['limit' => 1]);

                if ($response->successful() && is_array($response->json())) {
                    $available[] = $api;
                }
            } catch (Throwable) {
                continue;
            }
        }

        return $available;
    }

    private function extractToken(Response $response): ?string
    {
        $json = $response->json();

        if (is_string($json) && trim($json) !== '') {
            return trim($json);
        }

        if (is_array($json)) {
            $token = data_get($json, 'success.token')
                ?? data_get($json, 'token')
                ?? data_get($json, 'api_token')
                ?? data_get($json, 'data.token');

            if (is_string($token) && trim($token) !== '') {
                return trim($token);
            }
        }

        $body = trim($response->body());

        return $body !== '' ? trim($body, "\" \n\r\t") : null;
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @return array<int, array<string, mixed>>
     */
    private function normalizeListPayload(mixed $payload): array
    {
        if (! is_array($payload)) {
            return [];
        }

        foreach (['result', 'data'] as $key) {
            if (isset($payload[$key]) && is_array($payload[$key])) {
                $payload = $payload[$key];
                break;
            }
        }

        if (array_is_list($payload)) {
            return array_values(array_filter($payload, 'is_array'));
        }

        return [];
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeObjectPayload(mixed $payload): array
    {
        if (! is_array($payload)) {
            return [];
        }

        foreach (['result', 'data'] as $key) {
            if (isset($payload[$key]) && is_array($payload[$key])) {
                $payload = $payload[$key];
                break;
            }
        }

        if (array_is_list($payload)) {
            $first = array_values(array_filter($payload, 'is_array'))[0] ?? [];

            return is_array($first) ? $first : [];
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function normalizeCustomerRecord(array $payload): array
    {
        return [
            'id' => $this->toInteger(data_get($payload, 'id') ?? data_get($payload, 'rowid')),
            'name' => (string) (data_get($payload, 'name') ?? data_get($payload, 'nom') ?? data_get($payload, 'label') ?? ''),
            'reference' => (string) (data_get($payload, 'ref') ?? data_get($payload, 'code_client') ?? ''),
            'email' => data_get($payload, 'email'),
            'phone' => data_get($payload, 'phone') ?? data_get($payload, 'phone_pro'),
            'city' => data_get($payload, 'city') ?? data_get($payload, 'town'),
            'country' => data_get($payload, 'country') ?? data_get($payload, 'country_code'),
            'taxId' => data_get($payload, 'idprof1') ?? data_get($payload, 'tva_intra'),
            'isCustomer' => $this->toBoolean(data_get($payload, 'customer') ?? data_get($payload, 'client')),
            'isSupplier' => $this->toBoolean(data_get($payload, 'supplier')),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function normalizeProductRecord(array $payload): array
    {
        return [
            'id' => $this->toInteger(data_get($payload, 'id') ?? data_get($payload, 'rowid')),
            'ref' => (string) (data_get($payload, 'ref') ?? ''),
            'label' => (string) (data_get($payload, 'label') ?? data_get($payload, 'description') ?? ''),
            'description' => data_get($payload, 'description'),
            'price' => data_get($payload, 'price'),
            'priceTtc' => data_get($payload, 'price_ttc'),
            'taxRate' => data_get($payload, 'tva_tx') ?? data_get($payload, 'tax_rate'),
            'type' => data_get($payload, 'type'),
            'status' => data_get($payload, 'status') ?? data_get($payload, 'statut'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeInvoicePayload(mixed $payload): array
    {
        if (! is_array($payload)) {
            return [];
        }

        foreach (['result', 'data'] as $key) {
            if (isset($payload[$key]) && is_array($payload[$key])) {
                $payload = $payload[$key];
                break;
            }
        }

        if (array_is_list($payload)) {
            $first = array_values(array_filter($payload, 'is_array'))[0] ?? [];

            return is_array($first) ? $first : [];
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function normalizeInvoiceRecord(array $payload): array
    {
        return [
            'id' => $this->toInteger(data_get($payload, 'id') ?? data_get($payload, 'rowid')),
            'ref' => (string) (data_get($payload, 'ref') ?? ''),
            'reference' => (string) (data_get($payload, 'ref_client') ?? ''),
            'customerId' => $this->toInteger(data_get($payload, 'socid') ?? data_get($payload, 'fk_soc')),
            'customerName' => (string) (data_get($payload, 'socname') ?? data_get($payload, 'customer_name') ?? data_get($payload, 'thirdparty_name') ?? ''),
            'date' => data_get($payload, 'date') ?? data_get($payload, 'datef') ?? data_get($payload, 'date_facture'),
            'dateCreation' => data_get($payload, 'date_creation') ?? data_get($payload, 'datec'),
            'dateValidation' => data_get($payload, 'date_validation') ?? data_get($payload, 'datev'),
            'totalTtc' => data_get($payload, 'total_ttc') ?? data_get($payload, 'totalTTC') ?? data_get($payload, 'total'),
            'totalHt' => data_get($payload, 'total_ht') ?? data_get($payload, 'totalHT'),
            'status' => $this->toInteger(data_get($payload, 'status') ?? data_get($payload, 'statut')),
            'statusLabel' => data_get($payload, 'status_label') ?? data_get($payload, 'label_status'),
            'paid' => $this->toBoolean(data_get($payload, 'paid') ?? data_get($payload, 'paye')),
            'closeCode' => data_get($payload, 'close_code'),
            'closeNote' => data_get($payload, 'close_note'),
            'notePrivate' => data_get($payload, 'note_private'),
            'notePublic' => data_get($payload, 'note_public'),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function normalizeInvoiceLines(array $payload): array
    {
        $lines = data_get($payload, 'lines');

        if (! is_array($lines)) {
            return [];
        }

        $normalizedLines = [];

        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }

            $normalizedLines[] = $this->normalizeInvoiceLineRecord($line);
        }

        return $normalizedLines;
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function normalizeInvoiceLineRecord(array $line): array
    {
        return [
            'id' => $this->toInteger(data_get($line, 'id') ?? data_get($line, 'rowid')),
            'description' => (string) (data_get($line, 'desc') ?? data_get($line, 'description') ?? data_get($line, 'label') ?? ''),
            'quantity' => data_get($line, 'qty') ?? data_get($line, 'quantity'),
            'unitPrice' => data_get($line, 'subprice') ?? data_get($line, 'unit_price'),
            'totalTtc' => data_get($line, 'total_ttc') ?? data_get($line, 'totalTTC') ?? data_get($line, 'total'),
            'totalHt' => data_get($line, 'total_ht') ?? data_get($line, 'totalHT'),
            'taxRate' => data_get($line, 'tva_tx') ?? data_get($line, 'tax_rate'),
            'productId' => $this->toInteger(data_get($line, 'fk_product') ?? data_get($line, 'product_id')),
        ];
    }

    private function invoiceMatchesSearch(array $invoice, string $search): bool
    {
        if ($search === '') {
            return true;
        }

        return $this->matchesSearch($search, $invoice, [
            'ref',
            'reference',
            'customerName',
            'statusLabel',
            'closeCode',
            'closeNote',
        ]);
    }

    private function normalizeInvoiceStatusFilter(string $status): ?int
    {
        $normalized = mb_strtolower(trim($status));

        if ($normalized === '') {
            return null;
        }

        return match ($normalized) {
            '0', 'draft', 'borrador' => 0,
            '1', 'validated', 'validada', 'validado', 'unpaid', 'open', 'abierta' => 1,
            '2', 'paid', 'pagada', 'pagado' => 2,
            '3', 'cancelled', 'canceled', 'anulada', 'anulado' => 3,
            default => null,
        };
    }

    private function normalizeInvoiceStatusCode(mixed $status): ?int
    {
        $normalized = mb_strtolower(trim((string) $status));

        if ($normalized === '') {
            return null;
        }

        return match ($normalized) {
            '0', 'draft', 'borrador' => 0,
            '1', 'validated', 'validada', 'validado' => 1,
            '2', 'paid', 'pagada', 'pagado' => 2,
            '3', 'cancelled', 'canceled', 'anulada', 'anulado' => 3,
            default => is_numeric($normalized) ? (int) $normalized : null,
        };
    }

    private function invoiceStatusLabel(int $status): string
    {
        return match ($status) {
            0 => 'Draft',
            1 => 'Validated',
            2 => 'Paid',
            3 => 'Cancelled',
            default => 'Unknown',
        };
    }

    private function normalizeDateFilter(string $value): ?string
    {
        $trimmed = trim($value);

        if ($trimmed === '') {
            return null;
        }

        try {
            return Carbon::parse($trimmed)->format('Ymd');
        } catch (Throwable) {
            return null;
        }
    }

    private function buildInvoiceSqlFilters(?string $dateFrom, ?string $dateTo): string
    {
        $clauses = [];

        if ($dateFrom !== null) {
            $clauses[] = sprintf("(t.datef:>=:'%s')", $dateFrom);
        }

        if ($dateTo !== null) {
            $clauses[] = sprintf("(t.datef:<=:'%s')", $dateTo);
        }

        return implode(' and ', $clauses);
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<int, string>  $fields
     */
    private function matchesSearch(string $search, array $item, array $fields): bool
    {
        $normalizedSearch = mb_strtolower(trim($search));

        if ($normalizedSearch === '') {
            return true;
        }

        foreach ($fields as $field) {
            $value = data_get($item, $field);

            if (is_scalar($value) && str_contains(mb_strtolower((string) $value), $normalizedSearch)) {
                return true;
            }
        }

        return false;
    }

    private function toInteger(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }

        if (is_float($value)) {
            return (int) $value;
        }

        return null;
    }

    private function toBoolean(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (bool) $value;
        }

        if (is_string($value)) {
            return in_array(mb_strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
        }

        return false;
    }

    private function extractIdentifier(Response $response): ?int
    {
        $json = $response->json();

        $candidate = is_array($json)
            ? data_get($json, 'id')
                ?? data_get($json, 'result.id')
                ?? data_get($json, 'data.id')
            : null;

        if (is_int($candidate)) {
            return $candidate;
        }

        if (is_string($candidate) && is_numeric($candidate)) {
            return (int) $candidate;
        }

        $body = trim($response->body());

        return is_numeric($body) ? (int) $body : null;
    }

    /**
     * @return array{valid: bool, description: string, setup_url: string, discovered_apis: array<int, string>, important_apis: array<int, string>, discovered_api_count: int, important_api_count: int}
     */
    private function failureResult(string $description): array
    {
        return [
            'valid' => false,
            'description' => $description,
            'setup_url' => $this->setupUrl(),
            'discovered_apis' => [],
            'important_apis' => [],
            'discovered_api_count' => 0,
            'important_api_count' => 0,
        ];
    }

    private function loginFailureDescription(int $status, string $body): string
    {
        if (in_array($status, [401, 403], true)) {
            return 'El login o la contrasena de Dolibarr no son validos.';
        }

        return $body !== '' ? $body : 'Dolibarr no pudo autenticar las credenciales.';
    }

    private function responseDescription(int $status, string $body): string
    {
        if (in_array($status, [401, 403], true)) {
            return 'Dolibarr no autorizo el acceso con el token obtenido.';
        }

        return $body !== '' ? $body : 'Dolibarr no respondio correctamente.';
    }
}
