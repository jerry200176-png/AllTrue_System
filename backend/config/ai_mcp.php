<?php

// #6223 AI connector. OFF by default.
return [
    'enabled' => (bool) env('MCP_ENABLED', false),
    // Comma-separated User ids that may connect, e.g. MCP_ALLOWED_USER_IDS=12,57. Empty = nobody.
    'allowed_user_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('MCP_ALLOWED_USER_IDS', ''))))),
    // Dynamically registered clients may only redirect to these hosts (plus localhost for desktop apps); add more with MCP_REDIRECT_HOSTS.
    'redirect_hosts' => ['claude.ai', 'chatgpt.com', 'chat.openai.com', ...array_values(array_filter(array_map('trim', explode(',', (string) env('MCP_REDIRECT_HOSTS', '')))))],
    'code_ttl_seconds' => 60,
    'access_ttl_minutes' => 60,
    'refresh_ttl_days' => 30,
];
