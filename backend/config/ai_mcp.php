<?php

// #6223 AI connector. OFF by default.
return [
    'enabled' => (bool) env('MCP_ENABLED', false),
    // Comma-separated User ids that may connect, e.g. MCP_ALLOWED_USER_IDS=12,57. Empty = nobody.
    'allowed_user_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('MCP_ALLOWED_USER_IDS', ''))))),
    'code_ttl_seconds' => 60,
    'access_ttl_minutes' => 60,
    'refresh_ttl_days' => 30,
];
