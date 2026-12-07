<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds the baseline security headers (config/security-headers.php) to every response Laravel serves.
 *
 * Never overwrites or doubles a header the response already has, so a controller, a module middleware or a reverse
 * proxy that set one keeps its value. A response with its own Content-Security-Policy (embeddable widgets, signed
 * Widget previews, webmail) owns its framing rule and gets neither X-Frame-Options nor the report-only policy; paths in
 * `frame_exempt_paths` get no framing rule either. Runs outermost in the global stack, so it sees the final response.
 *
 * The static admin shell `public/iPanel/index.html` is served by the web server, not by Laravel: its headers come from
 * the web server (INSTALL.md, "Security headers").
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (!config('security-headers.enabled', true)) {
            return $response;
        }

        $this->add($response, 'X-Content-Type-Options', config('security-headers.x_content_type_options'));
        $this->add($response, 'Referrer-Policy', config('security-headers.referrer_policy'));
        $this->add($response, 'Permissions-Policy', config('security-headers.permissions_policy'));

        if ($response->headers->has('Content-Security-Policy') || $this->frameExempt($request)) {
            return $response;
        }

        $this->add($response, 'X-Frame-Options', config('security-headers.x_frame_options'));

        $policy = trim((string) config('security-headers.csp.policy'));
        if ($policy !== '') {
            $reportUri = trim((string) config('security-headers.csp.report_uri'));
            if ($reportUri !== '') {
                $policy .= '; report-uri ' . $reportUri;
            }
            $name = config('security-headers.csp.enforce')
                ? 'Content-Security-Policy'
                : 'Content-Security-Policy-Report-Only';
            $this->add($response, $name, $policy);
        }

        return $response;
    }

    private function add(Response $response, string $name, mixed $value): void
    {
        $value = trim((string) $value);
        if ($value !== '' && !$response->headers->has($name)) {
            $response->headers->set($name, $value);
        }
    }

    private function frameExempt(Request $request): bool
    {
        $paths = (array) config('security-headers.frame_exempt_paths', []);

        return $paths !== [] && $request->is(...$paths);
    }
}
