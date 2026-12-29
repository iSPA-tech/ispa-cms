<?php

use App\Http\Middleware\HttpsProtocol;
use Illuminate\Http\Request;

uses(Tests\TestCase::class);

/*
 * The redirect from HTTP to HTTPS follows the environment of the application. With a cached configuration Laravel does
 * not load `.env`, so the process variable APP_ENV is empty; every case here runs without it.
 */

beforeEach(function (): void {
    $this->processEnvironment = getenv('APP_ENV');
    putenv('APP_ENV');
});

afterEach(function (): void {
    putenv($this->processEnvironment === false ? 'APP_ENV' : 'APP_ENV=' . $this->processEnvironment);
});

/** Send one request through the middleware of a site that runs in `$environment`. */
function throughHttpsProtocol(string $environment, string $url, array $server = [])
{
    app()->detectEnvironment(static fn (): string => $environment);
    // As the kernel does: the redirect takes its host from the bound request.
    $request = Request::create($url, 'GET', [], [], [], $server);
    app()->instance('request', $request);

    return (new HttpsProtocol())->handle($request, static fn () => response('ok'));
}

it('redirects plain HTTP to HTTPS on production when the configuration is cached', function (): void {
    $response = throughHttpsProtocol('production', 'http://example.com/articles?page=2');

    expect($response->getStatusCode())->toBe(302)
        ->and($response->headers->get('Location'))->toBe('https://example.com/articles?page=2');
});

it('leaves a local site on plain HTTP', function (): void {
    expect(throughHttpsProtocol('local', 'http://example.com/articles')->getContent())->toBe('ok');
});

it('leaves an HTTPS request alone', function (): void {
    expect(throughHttpsProtocol('production', 'https://example.com/articles')->getContent())->toBe('ok');
});

it('does not send a visitor in circles when a proxy in front of the site already serves HTTPS', function (): void {
    $response = throughHttpsProtocol('production', 'http://example.com/articles', [
        'REMOTE_ADDR' => '203.0.113.10',
        'HTTP_X_FORWARDED_PROTO' => 'https',
    ]);

    expect($response->getContent())->toBe('ok');
});

// The first value of a list is the visitor; what follows was added by proxies behind the first one.
it('reads the first value when several proxies wrote the header', function (string $header, int $status): void {
    $response = throughHttpsProtocol('production', 'http://example.com/articles', [
        'REMOTE_ADDR' => '203.0.113.10',
        'HTTP_X_FORWARDED_PROTO' => $header,
    ]);

    expect($response->getStatusCode())->toBe($status);
})->with([['https, http', 200], ['HTTPS,http', 200], ['http, https', 302]]);

it('still redirects when the proxy says that the visitor came over HTTP', function (): void {
    $response = throughHttpsProtocol('production', 'http://example.com/articles', [
        'REMOTE_ADDR' => '203.0.113.10',
        'HTTP_X_FORWARDED_PROTO' => 'http',
    ]);

    expect($response->getStatusCode())->toBe(302);
});

/*
 * A new site runs on `production`. Whoever tries it on the own machine (`php artisan serve`, `./ispa start`) has no
 * certificate there, so a development address stays on plain HTTP.
 */
it('leaves a development address on plain HTTP on production', function (string $host): void {
    expect(throughHttpsProtocol('production', "http://{$host}/iPanel/")->getContent())->toBe('ok');
})->with(['localhost', 'localhost:8000', '127.0.0.1:8000', '[::1]:8000', 'my-site.localhost', 'my-site.test']);

it('redirects a public address that only looks like a development address', function (string $host): void {
    expect(throughHttpsProtocol('production', "http://{$host}/")->getStatusCode())->toBe(302);
})->with(['localhost.example.com', 'mytest', 'test.example.com', '203.0.113.10']);
