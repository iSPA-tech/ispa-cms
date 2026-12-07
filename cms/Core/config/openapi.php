<?php

return [
    // Route URIs documented by `cms:openapi` and the spec endpoint: the versioned admin and public API groups.
    'uri_pattern' => '#^api/v[0-9.x]+/(admin|public)(/|$)#',

    // Serve the generated document at GET api/v2/admin/openapi.json to Webmasters. Off by default.
    'endpoint_enabled' => (bool) env('CMS_OPENAPI_ENDPOINT', false),

    // Seconds the served document stays cached (keyed by the Core version).
    'cache_seconds' => 3600,
];
