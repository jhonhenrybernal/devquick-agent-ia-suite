<?php

namespace App\Http\Middleware;

use App\Enums\TeamRole;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureFinanceOAuthAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $teamSlug = trim((string) config('mcp.finance_team_slug', ''));

        if (! config('mcp.finance_oauth_enabled') || $teamSlug === '') {
            return response()->json(['error' => 'Finance MCP is not configured.'], 503);
        }

        $user = $request->user('api');

        if (! $user instanceof User || ! $user->tokenCan('mcp:use') || ! $user->teams()
            ->where('slug', $teamSlug)
            ->wherePivot('role', TeamRole::Owner->value)
            ->exists()) {
            return response()->json(['error' => 'Forbidden.'], 403);
        }

        $request->attributes->set('finance_mcp_access', true);

        return $next($request);
    }
}
