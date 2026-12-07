<?php

namespace Tests\Feature;

use App\Http\Middleware\HttpsProtocol;
use App\Http\Middleware\Localization;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

/**
 * Baseline security headers of App\Http\Middleware\SecurityHeaders (config/security-headers.php): sent on public pages,
 * API responses and the admin shell; left out of framing rules on routes that set their own CSP or are exempted; never
 * doubled or overwritten; switchable by config.
 */
final class SecurityHeadersTest extends TestCase
{
    private ?string $viewDir = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([HttpsProtocol::class, Localization::class]);

        Route::middleware('web')->get('/__security-headers/page', fn () => response('<!doctype html><title>page</title>'));
        Route::middleware('api')->get('/api/__security-headers/ping', fn () => response()->json(['ok' => true]));
        Route::middleware('web')->get('/__security-headers/embed', fn () => response('embed')
            ->header('Content-Security-Policy', 'frame-ancestors *'));
        Route::middleware('web')->get('/__security-headers/partner/frame', fn () => response('partner'));
        Route::middleware('web')->get('/__security-headers/proxied', fn () => response('proxied')
            ->header('X-Frame-Options', 'DENY')
            ->header('Referrer-Policy', 'no-referrer'));
    }

    protected function tearDown(): void
    {
        if ($this->viewDir !== null) {
            File::deleteDirectory($this->viewDir);
        }
        parent::tearDown();
    }

    public function test_a_public_page_gets_every_baseline_header_and_a_report_only_policy(): void
    {
        $response = $this->get('/__security-headers/page')->assertOk();

        $this->assertBaseline($response);
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $policy = (string) $response->headers->get('Content-Security-Policy-Report-Only');
        $this->assertStringContainsString("default-src 'self'", $policy);
        $this->assertStringContainsString("frame-ancestors 'self'", $policy);
        $this->assertFalse($response->headers->has('Content-Security-Policy'), 'CSP ships report-only by default');
    }

    public function test_an_api_response_gets_the_baseline_headers(): void
    {
        $response = $this->getJson('/api/__security-headers/ping')->assertOk();

        $this->assertBaseline($response);
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
    }

    public function test_the_admin_shell_deep_link_gets_the_baseline_headers(): void
    {
        // The real shell includes public/iPanel/index.html (a build output); stand in for it.
        $this->viewDir = storage_path('framework/testing/security-headers-views');
        File::ensureDirectoryExists($this->viewDir);
        File::put($this->viewDir . '/admin.blade.php', '<!doctype html><div id="app"></div>');
        View::getFinder()->prependLocation($this->viewDir);

        // The shell's view composer reads the languages table; give it the session values it caches instead.
        $this->withSession(['language-locale-' . config('app.locale') => (object) ['path' => config('app.locale')], 'language-locales' => []]);

        $response = $this->get('/iPanel/posts')->assertOk();

        $this->assertBaseline($response);
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $this->assertTrue($response->headers->has('Content-Security-Policy-Report-Only'));
    }

    public function test_a_route_with_its_own_policy_keeps_its_framing_rule(): void
    {
        $response = $this->get('/__security-headers/embed')->assertOk();

        $response->assertHeader('Content-Security-Policy', 'frame-ancestors *');
        $this->assertFalse($response->headers->has('X-Frame-Options'));
        $this->assertFalse($response->headers->has('Content-Security-Policy-Report-Only'));
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_an_exempted_path_gets_no_framing_rule(): void
    {
        config(['security-headers.frame_exempt_paths' => ['__security-headers/partner/*']]);

        $response = $this->get('/__security-headers/partner/frame')->assertOk();

        $this->assertFalse($response->headers->has('X-Frame-Options'));
        $this->assertFalse($response->headers->has('Content-Security-Policy-Report-Only'));
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_headers_already_set_are_neither_overwritten_nor_doubled(): void
    {
        $response = $this->get('/__security-headers/proxied')->assertOk();

        $this->assertSame(['DENY'], $response->headers->all('x-frame-options'));
        $this->assertSame(['no-referrer'], $response->headers->all('referrer-policy'));
        $this->assertSame(['nosniff'], $response->headers->all('x-content-type-options'));
    }

    public function test_the_policy_can_be_enforced_and_given_a_report_endpoint(): void
    {
        config(['security-headers.csp.enforce' => true, 'security-headers.csp.report_uri' => '/csp-report']);

        $response = $this->get('/__security-headers/page')->assertOk();

        $this->assertStringEndsWith('; report-uri /csp-report', (string) $response->headers->get('Content-Security-Policy'));
        $this->assertFalse($response->headers->has('Content-Security-Policy-Report-Only'));
    }

    public function test_the_switches_turn_headers_off(): void
    {
        config(['security-headers.x_frame_options' => '', 'security-headers.csp.policy' => '']);
        $response = $this->get('/__security-headers/page')->assertOk();
        $this->assertFalse($response->headers->has('X-Frame-Options'));
        $this->assertFalse($response->headers->has('Content-Security-Policy-Report-Only'));
        $response->assertHeader('X-Content-Type-Options', 'nosniff');

        config(['security-headers.enabled' => false]);
        $response = $this->get('/__security-headers/page')->assertOk();
        foreach (['X-Content-Type-Options', 'Referrer-Policy', 'Permissions-Policy', 'X-Frame-Options'] as $name) {
            $this->assertFalse($response->headers->has($name), $name . ' must be off');
        }
    }

    private function assertBaseline($response): void
    {
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->assertStringContainsString('camera=()', (string) $response->headers->get('Permissions-Policy'));
    }
}
