<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\GetCustomerById;
use App\Mcp\Tools\GetCustomers;
use App\Mcp\Tools\GetFinanceRecords;
use App\Mcp\Tools\GetInvoiceById;
use App\Mcp\Tools\GetInvoiceLines;
use App\Mcp\Tools\GetInvoices;
use App\Mcp\Tools\GetProductById;
use App\Mcp\Tools\SearchInvoices;
use App\Mcp\Tools\SearchProducts;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('DevQuick Finance')]
#[Version('0.1.0')]
#[Instructions('Consulta datos empresariales de Dolibarr en modo de solo lectura. Distingue datos reales de estimaciones, indica los datos y periodos faltantes y nunca inventes saldos, movimientos ni condiciones financieras. Las facturas no equivalen a pagos o flujo de caja. Separa las finanzas personales de las empresariales.')]
class Finance extends Server
{
    protected array $tools = [
        GetCustomers::class,
        GetCustomerById::class,
        GetInvoices::class,
        GetInvoiceById::class,
        GetInvoiceLines::class,
        SearchInvoices::class,
        SearchProducts::class,
        GetProductById::class,
        GetFinanceRecords::class,
    ];
}
