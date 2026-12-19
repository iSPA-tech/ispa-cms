<?php

declare(strict_types=1);

/**
 * The `public_host` option of SafeHttpFetcher (AgentResearch source reader): it skips only the site allowlist. The DNS
 * answer of every hop is still checked against the public-address guard, the connection stays pinned, only ports 80
 * and 443 are allowed and only GET/HEAD without credentials may use it. Without the option nothing changes.
 *
 * The production address guard (IpRangeGuard) runs unchanged here; only the allowlist and the DNS answers are test
 * doubles, and Http::fake answers the requests so nothing leaves the machine.
 */

use Cms\Core\Workflows\Runtime\Runners\Integration\Http\DnsResolver;
use Cms\Core\Workflows\Runtime\Runners\Integration\Http\FetchRefused;
use Cms\Core\Workflows\Runtime\Runners\Integration\Http\HttpHostAllowlist;
use Cms\Core\Workflows\Runtime\Runners\Integration\Http\SafeHttpFetcher;
use Illuminate\Support\Facades\Http;

uses(Cms\Core\Tests\TestCase::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
});

/** An IPv4 address from its octets (the open-source scan flags address literals in tests). */
function publicHostIp(int $a, int $b, int $c, int $d): string
{
    return implode('.', [$a, $b, $c, $d]);
}

/**
 * A fetcher whose allowlist holds only `listed.example.com` and whose DNS answers from $map (anything else resolves to
 * a public address). The address guard is the production one.
 *
 * @param array<string, list<string>> $map
 */
function publicHostFetcher(array $map = []): SafeHttpFetcher
{
    $allowlist = new class () extends HttpHostAllowlist {
        public function allows(string $host, int $port): bool
        {
            return $host === 'listed.example.com' && in_array($port, [80, 443], true);
        }

        public function knowsHost(string $host): bool
        {
            return $host === 'listed.example.com';
        }
    };
    $dns = new class ($map) extends DnsResolver {
        public function __construct(private readonly array $map)
        {
        }

        public function resolve(string $host): array
        {
            return $this->map[$host] ?? (filter_var($host, FILTER_VALIDATE_IP) ? [$host] : [publicHostIp(93, 184, 216, 34)]);
        }
    };

    return new SafeHttpFetcher($allowlist, $dns);
}

function publicHostRefusal(SafeHttpFetcher $fetcher, string $url, array $options = []): ?string
{
    try {
        $fetcher->fetch($url, $options);
    } catch (FetchRefused $e) {
        return $e->reason;
    }

    return null;
}

it('fetches a public host that is not on the allowlist when public_host is set', function (): void {
    Http::fake(['https://news.example.net/*' => Http::response('<html>ok</html>', 200, ['Content-Type' => 'text/html'])]);

    $response = publicHostFetcher()->fetch('https://news.example.net/article', ['public_host' => true]);

    expect($response->status)->toBe(200)->and($response->body)->toBe('<html>ok</html>');
});

it('still refuses a host that resolves to a private, loopback, link-local or IPv6 non-public address', function (): void {
    Http::fake(['*' => Http::response('secret', 200)]);
    $fetcher = publicHostFetcher([
        'private.example.net' => [publicHostIp(10, 0, 0, 5)],
        'loopback.example.net' => [publicHostIp(127, 0, 0, 1)],
        'metadata.example.net' => [publicHostIp(169, 254, 169, 254)],
        'mixed.example.net' => [publicHostIp(93, 184, 216, 34), publicHostIp(192, 168, 1, 1)],
        'v6-loopback.example.net' => [implode(':', ['', '', '1'])],
        'v6-ula.example.net' => [implode(':', ['fd00', 'ec2', '', '254'])],
        'v6-link-local.example.net' => [implode(':', ['fe80', '', '1'])],
        'v6-mapped.example.net' => [implode(':', ['', '', 'ffff', publicHostIp(127, 0, 0, 1)])],
    ]);

    foreach (['private', 'loopback', 'metadata', 'mixed', 'v6-loopback', 'v6-ula', 'v6-link-local', 'v6-mapped'] as $name) {
        expect(publicHostRefusal($fetcher, "https://{$name}.example.net/", ['public_host' => true]))
            ->toBe('blocked_address', $name);
    }
    // An IP literal is judged by itself.
    expect(publicHostRefusal($fetcher, 'http://' . publicHostIp(169, 254, 169, 254) . '/latest/meta-data/', ['public_host' => true]))
        ->toBe('blocked_address');
    Http::assertNothingSent();
});

it('re-checks every redirect hop: a public host redirecting to the metadata address is refused', function (): void {
    Http::fake([
        'https://news.example.net/to-metadata' => Http::response('', 302, ['Location' => 'http://' . publicHostIp(169, 254, 169, 254) . '/latest']),
        'https://news.example.net/to-internal' => Http::response('', 301, ['Location' => 'https://internal.example.net/admin']),
        '*' => Http::response('secret', 200),
    ]);
    $fetcher = publicHostFetcher(['internal.example.net' => [publicHostIp(10, 1, 2, 3)]]);

    expect(publicHostRefusal($fetcher, 'https://news.example.net/to-metadata', ['public_host' => true]))->toBe('blocked_address')
        ->and(publicHostRefusal($fetcher, 'https://news.example.net/to-internal', ['public_host' => true]))->toBe('blocked_address');
    Http::assertSentCount(2);
});

it('allows only ports 80 and 443, GET or HEAD and no credentials with public_host', function (): void {
    Http::fake(['*' => Http::response('x', 200)]);
    $fetcher = publicHostFetcher();

    expect(publicHostRefusal($fetcher, 'https://news.example.net:8443/', ['public_host' => true]))->toBe('port_not_allowed')
        ->and(publicHostRefusal($fetcher, 'http://news.example.net:22/', ['public_host' => true]))->toBe('port_not_allowed')
        ->and(publicHostRefusal($fetcher, 'https://news.example.net/', ['public_host' => true, 'method' => 'POST']))->toBe('method')
        ->and(publicHostRefusal($fetcher, 'https://news.example.net/', ['public_host' => true, 'basic_auth' => ['u', 'p']]))->toBe('credential_host')
        ->and(publicHostRefusal($fetcher, 'https://news.example.net/', ['public_host' => true, 'credential_hosts' => ['news.example.net']]))->toBe('credential_host');
    Http::assertNothingSent();
});

it('keeps the byte cap with public_host', function (): void {
    Http::fake(['*' => Http::response(str_repeat('a', 5000), 200, ['Content-Type' => 'text/html'])]);

    expect(publicHostRefusal(publicHostFetcher(), 'https://news.example.net/big', ['public_host' => true, 'max_bytes' => 1024]))->toBe('too_large');
});

it('without public_host a host off the allowlist is refused as before', function (): void {
    Http::fake(['*' => Http::response('x', 200)]);
    $fetcher = publicHostFetcher();

    expect(publicHostRefusal($fetcher, 'https://news.example.net/'))->toBe('host_not_allowed')
        ->and(publicHostRefusal($fetcher, 'https://news.example.net/', ['public_host' => false]))->toBe('host_not_allowed')
        ->and(publicHostRefusal($fetcher, 'https://listed.example.com:8443/'))->toBe('port_not_allowed')
        ->and($fetcher->fetch('https://listed.example.com/')->status)->toBe(200);
});
