<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

namespace Cms\Core\Support;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Parsing, validation and matching of an address allow list: plain IPv4/IPv6 addresses and `ip/prefix` ranges.
 *
 * Core-owned copy, started from `Cms\Webmail\Support\IpAllowList` (normalize, validate, isValid) with `contains` and a
 * size cap added. The Webmail and MailHub copies stay as they are until the three are merged.
 *
 * @package Cms\Core\Support
 */
class IpAllowList
{
    /** Most entries one list may hold. */
    public const MAX_ENTRIES = 50;

    /**
     * Turn user input (array, or a string split on commas/newlines/whitespace) into a clean list:
     * trimmed, lower-cased, no empties, de-duplicated, original order kept.
     *
     * @param array<int, mixed>|string|null $input
     * @return array<int, string>
     */
    public static function normalize(array|string|null $input): array
    {
        if ($input === null) {
            return [];
        }

        $items = is_array($input) ? $input : (preg_split('/[\s,]+/', $input) ?: []);
        $out = [];
        foreach ($items as $item) {
            if (! is_scalar($item)) {
                continue;
            }
            $value = strtolower(trim((string) $item));
            if ($value !== '') {
                $out[$value] = $value;
            }
        }

        return array_values($out);
    }

    /**
     * Return the entries of the list that are neither a valid IP nor a valid `ip/prefix` range.
     *
     * @param array<int, mixed> $list
     * @return array<int, string>
     */
    public static function validate(array $list): array
    {
        return array_values(array_filter(array_map('strval', $list), static fn (string $entry): bool => ! self::isValid($entry)));
    }

    /**
     * True for a plain IPv4/IPv6 address or an `ip/prefix` range (prefix 0-32 for IPv4, 0-128 for IPv6).
     *
     * @param string $entry One list entry.
     * @return bool
     */
    public static function isValid(string $entry): bool
    {
        if (! str_contains($entry, '/')) {
            return filter_var($entry, FILTER_VALIDATE_IP) !== false;
        }

        [$ip, $prefix] = explode('/', $entry, 2);
        if (! preg_match('/^\d{1,3}$/', $prefix)) {
            return false;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return (int) $prefix <= 32;
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false && (int) $prefix <= 128;
    }

    /**
     * True when the address is one of the entries or lies inside one of the ranges. Invalid entries and an invalid
     * address never match.
     *
     * @param array<int, mixed> $list Normalized list.
     * @param string|null $ip Address to look for.
     * @return bool
     */
    public static function contains(array $list, ?string $ip): bool
    {
        if ($ip === null || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        foreach ($list as $entry) {
            if (is_string($entry) && self::isValid($entry) && IpUtils::checkIp($ip, $entry)) {
                return true;
            }
        }

        return false;
    }
}
