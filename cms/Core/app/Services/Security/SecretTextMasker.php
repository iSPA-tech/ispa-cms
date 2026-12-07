<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

namespace Cms\Core\Services\Security;

use App\Support\Modules\RuntimeModules;
use Cms\Core\Services\Platform\HubCredentials;
use Dotenv\Dotenv;
use Throwable;

/**
 * Masks secrets and personal data in free text taken from the site's own logs before a person reads it or it leaves
 * the site. One masker for the module diagnostic bundle ({@see \Cms\Core\Services\Modules\Support\DiagnosticBundleBuilder})
 * and the Webmaster log viewer ({@see \Cms\Core\Services\Logs\LogFileReader}), so both hide the same things.
 *
 * Order of the passes ({@see self::maskWith()}): absolute paths are cut to the application root; every known secret
 * value is masked wherever it appears ({@see self::knownValues()}: the secret `.env` values, the app key, the database
 * passwords, the hub domain secret); then the pattern passes of {@see LogRedactor}: credentials inside URLs and DSNs,
 * `Cookie` / `Set-Cookie` headers, well-known token shapes (JWT, provider API keys), IP addresses, e-mails, phones,
 * cards, Bearer/Basic credentials, and the values of pairs whose key names a secret ("password=", "token:",
 * "\"api_key\":", "session=", "dsn=", "key=<token>").
 *
 * A `.env` value counts as secret by its key name or by its shape (, {@see self::secretParts}): every value of
 * a key named like a secret, and any other value that looks like a token (letters mixed with digits, symbols, long
 * numbers, random-case words, URLs with credentials, a query or a token-like path segment). Ordinary settings (names,
 * hosts, database names, paths, time zones, drivers, plain URLs, short numbers) stay readable, so the text is not full
 * of masked words. When unsure, a value is treated as secret.
 *
 * What still passes: a secret that is in no `.env` value, has no telling key beside it and no known shape (for example
 * a customer's name inside an exception message). The reader stays the last check.
 *
 * @package Cms\Core\Services\Security
 * @author  iSPA Team
 * @since   8.0.0 (2026-12-06)
 */
class SecretTextMasker
{
    /** Characters kept per text after masking. */
    public const int MAX_LINE_CHARS = 6000;

    /** Raw characters of one entry that are masked; the rest is dropped before masking (only the masked head is kept). */
    public const int MAX_RAW_CHARS = 65536;

    /** `.env` values shorter than this are not masked as known values (too common to be secrets). */
    public const int MIN_KNOWN_VALUE_LENGTH = 6;

    /** Well-known `.env` values that are not secrets (engine, driver and mode names); they stay readable in a bundle. */
    protected const array HARMLESS_ENV_VALUES = [
        'mysql', 'pgsql', 'sqlite', 'redis', 'file', 'sync', 'local', 'production', 'true', 'false', 'null',
        'utf8', 'utf8mb4', 'utf8mb4_unicode_ci', 'utf8mb4_general_ci', 'argon2i', 'argon2id', 's3', 'http2',
    ];

    /** Path segments of a URL value at least this long are checked for a token shape (shorter ones are "api", "v2"). */
    protected const int MIN_URL_TOKEN_LENGTH = 16;

    /** A bare number with at least this many digits is treated as an id or account number and masked. */
    protected const int MIN_SECRET_NUMBER_DIGITS = 9;

    /** A word inside a value with spaces is checked for a token shape from this length on. */
    protected const int MIN_SPACED_TOKEN_LENGTH = 12;

    /** A `.env` key whose name says it holds a secret: its value is always masked, whatever the value looks like. */
    protected const string SECRET_ENV_KEY = '/pass|secret|token|key|auth|credential|salt|dsn|private|cert/i';

    /**
     * Create the masker.
     *
     * @param LogRedactor $redactor Pattern masks (personal data, credentials, pairs, IP addresses).
     * @param string|null $envFile  The `.env` file whose values are masked (default the application's).
     *
     * @author iSPA Team
     * @since  8.0.0 (2026-12-06)
     */
    public function __construct(
        protected LogRedactor $redactor,
        protected ?string $envFile = null,
    ) {
    }

    /**
     * Mask one text with the current known values.
     *
     * @param string $text Free text.
     *
     * @return string The masked text.
     *
     * @author iSPA Team
     * @since  8.0.0 (2026-12-06)
     */
    public function mask(string $text): string
    {
        return $this->maskWith($text, $this->knownValues());
    }

    /**
     * Cut absolute paths to the application root, then mask known values, URL credentials, cookie headers, token
     * shapes, IP addresses and the other patterns.
     *
     * @param string       $text     Free text.
     * @param list<string> $known    Known secret values ({@see self::knownValues()}), read once for many texts.
     * @param int          $maxChars Characters kept after masking; a longer text ends with " …".
     *
     * @return string The masked text.
     */
    public function maskWith(string $text, array $known, int $maxChars = self::MAX_LINE_CHARS): string
    {
        // Log files may hold broken UTF-8; the patterns and the JSON answer need valid text.
        $text = mb_scrub($text, 'UTF-8');
        if (mb_strlen($text) > self::MAX_RAW_CHARS) {
            // Drop the token cut in half at the boundary, so no fragment of a secret escapes the known-value match.
            $text = (string) preg_replace('/\S*$/u', '', mb_substr($text, 0, self::MAX_RAW_CHARS));
        }
        $text = $this->relativePaths($text);
        $text = $this->redactor->redactKnownValues($text, $known);
        // Before the pair pass: it would mask only the first cookie of a header and the password part of a DSN value.
        $text = $this->redactor->redactUrlCredentials($text);
        $text = $this->redactor->redactCookieHeaders($text);
        $text = $this->redactor->redactTokenShapes($text);
        $text = $this->redactor->redactIps($text);
        $text = $this->redactor->redactString($text);
        // After redactString, so "Authorization: Bearer <token>" loses the token before the pair value is masked.
        $text = $this->redactor->redactKeyValuePairs($text);

        return mb_strlen($text) > $maxChars ? mb_substr($text, 0, $maxChars) . ' …' : $text;
    }

    /**
     * Replace the application root and the runtime module folder (plain and JSON-escaped) with short labels.
     */
    protected function relativePaths(string $text): string
    {
        $map = [];
        // RuntimeModules::path() is null on a site without a runtime-modules folder.
        foreach ([[RuntimeModules::path() ?? '', 'runtime-modules'], [base_path(), '']] as [$path, $label]) {
            $path = rtrim($path, '/\\');
            if ($path === '') {
                continue;
            }
            $map[$path . '/'] = $label === '' ? '' : $label . '/';
            $map[str_replace('/', '\/', $path) . '\/'] = $label === '' ? '' : $label . '\/';
        }

        return strtr($text, $map);
    }

    /**
     * Secret values to mask (each at least {@see self::MIN_KNOWN_VALUE_LENGTH} characters): the secret `.env` values
     * and their secret parts ({@see self::secretParts()}), the app key, the database passwords and the hub domain
     * secret (which may live in the database, not `.env`).
     *
     * @return list<string>
     */
    public function knownValues(): array
    {
        $values = [];
        foreach ($this->envPairs() as $key => $value) {
            array_push($values, ...$this->secretParts((string) $key, $value));
        }
        $values[] = config('app.key');
        foreach ((array) config('database.connections', []) as $connection) {
            $values[] = is_array($connection) ? ($connection['password'] ?? null) : null;
        }
        try {
            $values[] = app(HubCredentials::class)->secret();
        } catch (Throwable) {
        }

        $known = [];
        foreach ($values as $value) {
            if (is_string($value) && mb_strlen($value) >= self::MIN_KNOWN_VALUE_LENGTH) {
                $known[$value] = true;
            }
        }

        // A numeric string becomes an integer array key; cast back so an all-digit secret is still masked.
        return array_map('strval', array_keys($known));
    }

    /**
     * The parts of one `.env` value to mask: the whole value when its key is named like a secret or the value is
     * secret-shaped, plus the secret parts of a URL or spaced value (password, query values, token-like path segment or
     * word), so such a part is masked when a log prints it alone. Empty for an ordinary setting.
     *
     * @param string $key   The `.env` key.
     * @param string $value Its value.
     *
     * @return list<string>
     *
     * @author iSPA Team
     * @since  8.0.0 (2026-11-16)
     */
    protected function secretParts(string $key, string $value): array
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return [];
        }
        if (preg_match(self::SECRET_ENV_KEY, $key) === 1) {
            return [$value];
        }
        if (str_contains($trimmed, '://')) {
            $parts = $this->secretUrlParts($trimmed);

            return $parts === [] ? [] : [$value, ...$parts];
        }
        if (preg_match('/\s/u', $trimmed) === 1) {
            $words = array_values(array_filter(
                preg_split('/\s+/u', $trimmed) ?: [],
                fn (string $word): bool => mb_strlen($word) >= self::MIN_SPACED_TOKEN_LENGTH && $this->secretShaped($word),
            ));

            return $words === [] ? [] : [$value, ...$words];
        }

        return $this->secretShaped($trimmed) ? [$value] : [];
    }

    /**
     * Secret parts of a URL value; empty for a plain URL (scheme, host, port and an ordinary path). A URL with a user,
     * password, query or fragment, or with a token-like path segment, is secret; an unparsable one too.
     *
     * @return list<string> The parts to mask besides the whole value (may be empty when the value itself is secret).
     */
    protected function secretUrlParts(string $url): array
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return [$url];
        }
        $secret = false;
        $found = [];
        foreach (['user', 'pass', 'fragment'] as $part) {
            if (isset($parts[$part])) {
                $secret = true;
                $found[] = rawurldecode((string) $parts[$part]);
            }
        }
        if (isset($parts['query'])) {
            $secret = true;
            parse_str((string) $parts['query'], $query);
            array_walk_recursive($query, static function (mixed $item) use (&$found): void {
                $found[] = (string) $item;
            });
        }
        foreach (explode('/', (string) ($parts['path'] ?? '')) as $segment) {
            $segment = rawurldecode($segment);
            if ((preg_match('/^\d+$/', $segment) === 1 && strlen($segment) >= self::MIN_SECRET_NUMBER_DIGITS)
                || (mb_strlen($segment) >= self::MIN_URL_TOKEN_LENGTH && $this->secretShaped($segment))) {
                $secret = true;
                $found[] = $segment;
            }
        }

        return $secret ? ($found === [] ? [$url] : $found) : [];
    }

    /**
     * Whether one bare value (no spaces, not a URL) looks like a token rather than an ordinary setting.
     *
     * Ordinary: a well-known word, a number shorter than {@see self::MIN_SECRET_NUMBER_DIGITS} digits, a version or
     * IPv4-like dotted number (IPs are masked later anyway), an absolute path, an e-mail (masked later anyway), a host
     * name, or a word made of letters with `_ - . / :` and at most one lower-to-upper case change ("Asia/Ho_Chi_Minh",
     * "probe_cms", "iSPA"). Everything else is a token: letters mixed with digits, any other symbol, a long number,
     * random-case letters or a letter run of 24 or more.
     */
    protected function secretShaped(string $value): bool
    {
        if (in_array(strtolower($value), self::HARMLESS_ENV_VALUES, true)) {
            return false;
        }
        if (preg_match('/^-?\d+$/', $value) === 1) {
            return strlen(ltrim($value, '-')) >= self::MIN_SECRET_NUMBER_DIGITS;
        }
        if (preg_match('/^\d+(?:\.\d+)+$/', $value) === 1
            || preg_match('#^/[A-Za-z0-9_.\-/]*$#', $value) === 1
            || filter_var($value, FILTER_VALIDATE_EMAIL) !== false
            || preg_match('/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i', $value) === 1) {
            return false;
        }
        if (preg_match('/^[A-Za-z][A-Za-z_\-.\/:]*$/', $value) !== 1) {
            return true;
        }

        return preg_match_all('/\p{Ll}\p{Lu}/u', $value) >= 2 || preg_match('/[A-Za-z]{24,}/', $value) === 1;
    }

    /**
     * Key and value pairs of the `.env` file (Dotenv parser; a line-based fallback when the file does not parse).
     *
     * @return array<string, string>
     */
    protected function envPairs(): array
    {
        $file = $this->envFile ?? app()->environmentFilePath();
        $content = is_file($file) ? (string) @file_get_contents($file) : '';
        if ($content === '') {
            return [];
        }

        try {
            return array_filter(Dotenv::parse($content), 'is_string');
        } catch (Throwable) {
            preg_match_all('/^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_.]*)\s*=\s*(.*)$/m', $content, $m);

            return array_combine($m[1], array_map(static fn (string $raw): string => trim(trim($raw), '"\''), $m[2])) ?: [];
        }
    }
}
