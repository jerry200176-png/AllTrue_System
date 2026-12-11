<?php

// #6223 AI connector. OFF by default.
return [
    'enabled' => (bool) env('MCP_ENABLED', false),
    // Comma-separated User ids that may connect, e.g. MCP_ALLOWED_USER_IDS=12,57. Empty = nobody.
    'allowed_user_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('MCP_ALLOWED_USER_IDS', ''))))),
    // Dynamically registered clients may only redirect to these exact callback URLs (a trailing * = prefix), plus localhost for desktop apps.
    // Add more with MCP_REDIRECT_URLS (comma-separated). ponytail: ChatGPT paths are from memory of OpenAI's connector docs; check on the pilot.
    'redirect_urls' => ['https://claude.ai/api/mcp/auth_callback', 'https://claude.com/api/mcp/auth_callback',
        'https://chatgpt.com/connector_platform_oauth_redirect', 'https://chatgpt.com/connector/oauth/*',
        ...array_values(array_filter(array_map('trim', explode(',', (string) env('MCP_REDIRECT_URLS', '')))))],
    'code_ttl_seconds' => 60,
    'access_ttl_minutes' => 60,
    'refresh_ttl_days' => 30,
];
