<?php

declare(strict_types=1);

/**
 * Core address allow list helper: clean-up of typed input, validation of addresses and ranges, and matching.
 */

use Cms\Core\Support\IpAllowList;

test('normalize splits text on lines, commas and spaces, trims, lower-cases and drops duplicates', function (): void {
    expect(IpAllowList::normalize(" 203.0.113.5\n2001:DB8::1, 203.0.113.5  10.0.0.0/8\n\n"))
        ->toBe(['203.0.113.5', '2001:db8::1', '10.0.0.0/8'])
        ->and(IpAllowList::normalize(null))->toBe([])
        ->and(IpAllowList::normalize(['  10.0.0.1 ', '', ['nested'], 7]))->toBe(['10.0.0.1', '7']);
});

test('isValid accepts addresses and ranges only', function (string $entry, bool $valid): void {
    expect(IpAllowList::isValid($entry))->toBe($valid);
})->with([
    ['203.0.113.5', true],
    ['2001:db8::1', true],
    ['203.0.113.0/24', true],
    ['0.0.0.0/0', true],
    ['2001:db8::/32', true],
    ['203.0.113.0/33', false],
    ['2001:db8::/129', false],
    ['203.0.113.0/', false],
    ['203.0.113.0/-1', false],
    ['office', false],
    ['203.0.113', false],
    ['', false],
]);

test('validate returns the entries that are neither an address nor a range', function (): void {
    expect(IpAllowList::validate(['203.0.113.5', 'office', '10.0.0.0/40', '10.0.0.0/8']))->toBe(['office', '10.0.0.0/40']);
});

test('contains matches exact addresses and ranges and nothing else', function (): void {
    $list = ['203.0.113.5', '198.51.100.0/24', '2001:db8::/32'];

    expect(IpAllowList::contains($list, '203.0.113.5'))->toBeTrue()
        ->and(IpAllowList::contains($list, '198.51.100.77'))->toBeTrue()
        ->and(IpAllowList::contains($list, '2001:db8:1::9'))->toBeTrue()
        ->and(IpAllowList::contains($list, '203.0.113.6'))->toBeFalse()
        ->and(IpAllowList::contains($list, '198.51.101.1'))->toBeFalse()
        ->and(IpAllowList::contains($list, '2001:db9::1'))->toBeFalse()
        ->and(IpAllowList::contains($list, null))->toBeFalse()
        ->and(IpAllowList::contains($list, 'not-an-address'))->toBeFalse()
        ->and(IpAllowList::contains([], '203.0.113.5'))->toBeFalse()
        ->and(IpAllowList::contains(['office', 5, null], '203.0.113.5'))->toBeFalse();
});
