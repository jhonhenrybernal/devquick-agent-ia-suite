<?php

return [

    'redirect_domains' => ['https://chatgpt.com'],

    'shared_token' => env('MCP_SHARED_TOKEN'),

    'team_slug' => env('MCP_TEAM_SLUG'),

    'finance_token' => env('MCP_FINANCE_TOKEN'),

    'finance_team_slug' => env('MCP_FINANCE_TEAM_SLUG'),

    'finance_oauth_enabled' => env('MCP_FINANCE_OAUTH_ENABLED', false),

    'finance_dolibarr_login' => env('MCP_FINANCE_DOLIBARR_LOGIN'),

    'finance_dolibarr_password' => env('MCP_FINANCE_DOLIBARR_PASSWORD'),

    'discovery_timeout' => (int) env('MCP_DISCOVERY_TIMEOUT', 15),

    'discovery_attempts' => (int) env('MCP_DISCOVERY_ATTEMPTS', 2),

    'tool_timeout' => (int) env('MCP_TOOL_TIMEOUT', 90),

    'tools_cache_ttl' => (int) env('MCP_TOOLS_CACHE_TTL', 600),

    'tools_stale_cache_ttl' => (int) env('MCP_TOOLS_STALE_CACHE_TTL', 86400),

];
