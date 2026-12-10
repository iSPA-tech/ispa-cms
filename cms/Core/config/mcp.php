<?php

return [
    // Model Context Protocol server (POST api/v2/mcp): lets an external AI agent read the site's registered resources
    // with the rights of the staff account its token belongs to. Tri-state: unset lets the Webmaster's switch in the
    // admin decide (off by default), `true` keeps it on and `false` keeps it off whatever the switch says
    // (Cms\Core\Mcp\McpSwitch). While off the endpoint answers 404.
    'enabled' => env('CMS_MCP_ENABLED'),

    // Requests one token may send per minute (every JSON-RPC message counts).
    'rate_limit_per_minute' => (int) env('CMS_MCP_RATE_LIMIT', 60),

    // Rows a list tool returns when the caller names no page size, and the most it ever returns.
    'default_page_size' => 20,
    'max_page_size' => (int) env('CMS_MCP_MAX_PAGE_SIZE', 50),

    // Largest tool result in bytes (JSON). A longer list is cut and marked `truncated`; a longer record is refused.
    'max_response_bytes' => (int) env('CMS_MCP_MAX_RESPONSE_BYTES', 262144),

    // Largest request body in bytes.
    'max_request_bytes' => 65536,

    // Browser origins allowed to call the endpoint besides the site's own (comma separated, for example a locally
    // run MCP inspector). A request without an Origin header (every non-browser client) is not affected.
    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('CMS_MCP_ALLOWED_ORIGINS', ''))))),

    // Milliseconds a client may keep `server/discover` and `tools/list` results (per token, never shared).
    'cache_ttl_ms' => 60000,
];
