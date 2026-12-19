<?php

return [
    'enabled' => (bool) env('AUDIT_MCP_ENABLED', false),
    'issuer' => rtrim((string) env('AUDIT_MCP_ISSUER', env('APP_URL', 'http://localhost')), '/'),
    'client_id' => env('AUDIT_MCP_CLIENT_ID', 'sharkads-chatgpt'),
    'client_secret' => env('AUDIT_MCP_CLIENT_SECRET'),
    'redirect_uris' => array_values(array_filter(array_map('trim', explode(',', (string) env('AUDIT_MCP_REDIRECT_URIS', 'https://chatgpt.com/connector_platform_oauth_redirect'))))),
    'provider_reads' => (bool) env('AUDIT_MCP_PROVIDER_READS', true),
];
