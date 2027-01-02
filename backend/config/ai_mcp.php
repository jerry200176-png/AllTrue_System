<?php

// #6223 AI connector.
// Pilot (Founder 2026-12-14): 興隆(17), 木柵(16), 新店(9), 大安(15) directors + super_admin.
// Instant kill-switch: MCP_ENABLED=false returns 404 on every /oauth/* and /mcp route.
return [
    'enabled' => (bool) env('MCP_ENABLED', true),
    // Comma-separated User ids explicitly allowed regardless of campus list, e.g. MCP_ALLOWED_USER_IDS=12,57.
    'allowed_user_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('MCP_ALLOWED_USER_IDS', ''))))),
    // Comma-separated Campus ids whose directors may connect ("*" = all campuses, "" = none).
    // Pilot default: 9 新店, 15 大安, 16 木柵, 17 興隆.
    'allowed_director_campus_ids' => trim((string) env('MCP_ALLOWED_DIRECTOR_CAMPUS_IDS', '9,15,16,17')),
    // Allow super_admin accounts (type = 'S') to connect with the same read-only tools.
    'allow_super_admin' => (bool) env('MCP_ALLOW_SUPER_ADMIN', true),
    // Dynamically registered clients may only redirect to these exact callback URLs (a trailing * = prefix), plus localhost for desktop apps.
    // Add more with MCP_REDIRECT_URLS (comma-separated). ChatGPT: a server that does not send `iss` back gets the per-connection path (developers.openai.com/plugins/build/auth, read 2026-12-25).
    'redirect_urls' => ['https://claude.ai/api/mcp/auth_callback', 'https://claude.com/api/mcp/auth_callback',
        'https://chatgpt.com/connector_platform_oauth_redirect', 'https://chatgpt.com/connector/oauth/*',
        'https://agent.meta.ai/api/hatch/oauth/callback', // Meta Muse: one fixed path; Meta publishes no page for it, seen in other servers' refusal reports (read 2026-12-29, #6797)
        ...array_values(array_filter(array_map('trim', explode(',', (string) env('MCP_REDIRECT_URLS', '')))))],
    'code_ttl_seconds' => 60,
    'access_ttl_minutes' => 60,
    'refresh_ttl_days' => 30,
];
