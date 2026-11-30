<?php

use App\Http\Middleware\EnsureFinanceOAuthAccess;
use App\Http\Middleware\ValidateFinanceOAuthRedirect;
use App\Mcp\Servers\Dolibarr as DolibarrMcpServer;
use App\Mcp\Servers\Finance as FinanceMcpServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;

$mcpRoute = Mcp::web('/mcp/dolibarr', DolibarrMcpServer::class);

$mcpRoute->middleware('mcp.shared-token');

if (config('mcp.finance_oauth_enabled')) {
    Mcp::oauthRoutes();

    Route::post('oauth/register', OAuthRegisterController::class)
        ->middleware([ValidateFinanceOAuthRedirect::class, 'throttle:10,1']);

    Mcp::web('/mcp/finance', FinanceMcpServer::class)
        ->middleware(['auth:api', EnsureFinanceOAuthAccess::class, 'throttle:60,1']);
} else {
    Mcp::web('/mcp/finance', FinanceMcpServer::class)
        ->middleware([EnsureFinanceOAuthAccess::class, 'throttle:60,1']);
}
