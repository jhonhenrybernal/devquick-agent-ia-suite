<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ValidateFinanceOAuthRedirect
{
    public function handle(Request $request, Closure $next): Response
    {
        $redirects = $request->input('redirect_uris');

        if (! is_array($redirects) || count($redirects) !== 1 || ! is_string($redirects[0] ?? null)) {
            return response()->json(['error' => 'invalid_redirect_uri'], 400);
        }

        $redirect = $redirects[0];
        $isStableCallback = $redirect === 'https://chatgpt.com/connector_platform_oauth_redirect';
        $isSpecificCallback = preg_match('#\Ahttps://chatgpt\.com/connector/oauth/[A-Za-z0-9._~-]+\z#D', $redirect) === 1;

        if (! $isStableCallback && ! $isSpecificCallback) {
            return response()->json(['error' => 'invalid_redirect_uri'], 400);
        }

        return $next($request);
    }
}
