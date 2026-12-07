<?php

/*
|--------------------------------------------------------------------------
| Security response headers
|--------------------------------------------------------------------------
|
| Sent by App\Http\Middleware\SecurityHeaders on every response Laravel
| serves (public site, API, admin deep links under /iPanel). A header the
| response already carries (set by a controller, a module middleware or a
| reverse proxy in front of PHP) is never overwritten or doubled.
|
| A response that already sends its own Content-Security-Policy (embeddable
| widgets such as the Mass-time embed, signed Widget previews, webmail)
| owns its framing rule: it gets neither X-Frame-Options nor the
| report-only policy below.
|
| Set an env value to an empty string to leave that one header out.
| SECURITY_HEADERS_ENABLED=false turns the whole middleware off.
|
*/

// The site's own address and its asset host (ASSET_URL, a CDN) count as "self" even when the page is reached
// through another host name.
$origin = static function (?string $url): string {
    $parts = parse_url((string) $url);

    return isset($parts['scheme'], $parts['host'])
        ? $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '')
        : '';
};
$self = trim(implode(' ', array_unique(array_filter(["'self'", $origin(env('APP_URL')), $origin(env('ASSET_URL'))]))));

$csp = implode('; ', [
    "default-src {$self}",
    // Blade pages carry inline scripts and Alpine (standard build needs eval);
    // captcha providers, Google Tag Manager and the two CDNs the views use.
    "script-src {$self} 'unsafe-inline' 'unsafe-eval' https://www.google.com https://www.gstatic.com https://www.recaptcha.net https://js.hcaptcha.com https://*.hcaptcha.com https://challenges.cloudflare.com https://www.googletagmanager.com https://cdn.jsdelivr.net https://unpkg.com",
    "style-src {$self} 'unsafe-inline' https://fonts.googleapis.com https://fonts.bunny.net https://cdn.jsdelivr.net https://*.hcaptcha.com",
    "font-src {$self} data: https://fonts.gstatic.com https://fonts.bunny.net",
    // Media comes from the site, object storage/CDNs and editors' pasted URLs.
    "img-src {$self} data: blob: https:",
    "media-src {$self} blob: https:",
    // The admin talks to the hub, AI providers and object storage uploads.
    "connect-src {$self} https: wss:",
    "frame-src {$self} https://www.google.com https://maps.google.com https://www.youtube.com https://www.youtube-nocookie.com https://player.vimeo.com https://challenges.cloudflare.com https://*.hcaptcha.com https://www.facebook.com https://embedsocial.com",
    "worker-src {$self} blob:",
    "object-src 'none'",
    "base-uri 'self'",
    "form-action 'self' https:",
    "frame-ancestors 'self'",
]);

$list = static fn (?string $value): array => array_values(array_filter(array_map('trim', explode(',', (string) $value))));

return [

    'enabled' => (bool) env('SECURITY_HEADERS_ENABLED', true),

    'x_content_type_options' => env('SECURITY_HEADERS_X_CONTENT_TYPE_OPTIONS', 'nosniff'),

    'referrer_policy' => env('SECURITY_HEADERS_REFERRER_POLICY', 'strict-origin-when-cross-origin'),

    // No product page uses camera, microphone, location, payment or USB.
    'permissions_policy' => env(
        'SECURITY_HEADERS_PERMISSIONS_POLICY',
        'camera=(), microphone=(), geolocation=(), payment=(), usb=()'
    ),

    // SAMEORIGIN keeps the admin able to frame the site on the same origin.
    'x_frame_options' => env('SECURITY_HEADERS_X_FRAME_OPTIONS', 'SAMEORIGIN'),

    // Paths (Request::is() patterns, e.g. "partner/embed/*") that other sites
    // may frame: they get no X-Frame-Options and no frame-ancestors.
    'frame_exempt_paths' => $list(env('SECURITY_HEADERS_FRAME_EXEMPT_PATHS', '')),

    'csp' => [
        'policy' => env('SECURITY_HEADERS_CSP', $csp),
        // false: Content-Security-Policy-Report-Only (browsers only log);
        // true: Content-Security-Policy (browsers block).
        'enforce' => (bool) env('SECURITY_HEADERS_CSP_ENFORCE', false),
        // Optional endpoint that collects violation reports (report-uri).
        'report_uri' => env('SECURITY_HEADERS_CSP_REPORT_URI', ''),
    ],

];
