<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureFinanceMcpAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) config('mcp.finance_token', '');
        $teamSlug = trim((string) config('mcp.finance_team_slug', ''));

        if ($token === '' || $teamSlug === '') {
            return response()->json(['error' => 'Finance MCP is not configured.'], 503);
        }

        $providedToken = $request->bearerToken();

        if (! is_string($providedToken) || ! hash_equals($token, $providedToken)) {
            return response()->json(['error' => 'Unauthorized.'], 401)
                ->header('WWW-Authenticate', 'Bearer');
        }

        $request->attributes->set('finance_mcp_access', true);

        return $next($request);
    }
}
