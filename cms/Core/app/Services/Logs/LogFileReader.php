<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

namespace Cms\Core\Services\Logs;

use Cms\Core\Services\Security\SecretTextMasker;

/**
 * Reads the tail of the application's own log files for the Webmaster log viewer.
 *
 * Which files: only regular `*.log` files directly inside the log directory ({@see self::files()}). A caller never
 * gives a path: it names a file, the name must equal one of the listed names, and the listed file is the one opened.
 * An entry whose real location is outside the directory (a symbolic link to another place) is not listed, so it cannot
 * be read.
 *
 * How much: one call reads at most {@see self::MAX_BYTES} bytes ending at the end of the file, or at the byte offset
 * of an earlier answer ("load older"), and keeps at most {@see self::MAX_LINES} lines of them; the file is never
 * loaded whole. The window always starts at the first line of a log entry when it holds one, so an entry is not split
 * between two answers (only an entry longer than a whole window is: its lines then come as header-less text).
 *
 * What comes back: log entries (a header line "[time] channel.LEVEL: ..." with its continuation lines, such as a
 * stack trace), newest first, every one masked by {@see SecretTextMasker}. The level filter and the text search run on
 * the server over the window read; the search looks at the masked text, so it cannot be used to probe for a secret.
 *
 * @package Cms\Core\Services\Logs
 * @author  iSPA Team
 * @since   8.0.0 (2026-12-06)
 */
class LogFileReader
{
    /** Bytes read from a file in one call. */
    public const int MAX_BYTES = 512 * 1024;

    /** Lines kept from one call (the newest ones of the bytes read). */
    public const int MAX_LINES = 2000;

    /** Characters kept of one entry after masking (a long stack trace keeps its head). */
    public const int MAX_ENTRY_CHARS = 20000;

    /** Files listed (the most recently written ones). */
    public const int MAX_FILES = 200;

    /** Longest search text. */
    public const int MAX_SEARCH_CHARS = 200;

    /** Log levels, least to most severe; a level filter keeps that level and every more severe one. */
    public const array LEVELS = ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'];

    /** Start of a Laravel log entry: "[2026-11-14 10:15:30] production.ERROR: ". */
    protected const string ENTRY_HEADER = '/^\[\d{4}-\d{2}-\d{2}[ T][^\]]*\]\s+[^\s\]]+?\.([A-Za-z]+):/';

    /**
     * Create the reader.
     *
     * @param SecretTextMasker $masker    Masks every entry before it is returned.
     * @param string|null      $directory The log directory (default storage/logs).
     *
     * @author iSPA Team
     * @since  8.0.0 (2026-12-06)
     */
    public function __construct(
        protected SecretTextMasker $masker,
        protected ?string $directory = null,
    ) {
    }

    /**
     * The log files a Webmaster may read, most recently written first.
     *
     * @return list<array{name: string, size: int, modified_at: string}>
     *
     * @author iSPA Team
     * @since  8.0.0 (2026-12-06)
     */
    public function files(): array
    {
        $files = array_map(
            static fn (array $file): array => ['name' => $file['name'], 'size' => $file['size'], 'modified_at' => date(DATE_ATOM, $file['mtime'])],
            $this->listing(),
        );

        return array_slice($files, 0, self::MAX_FILES);
    }

    /**
     * Read one window of a listed file.
     *
     * @param string      $name   A name exactly as {@see self::files()} lists it.
     * @param int|null    $before Read the window that ends at this byte offset (the `from` of an earlier answer); null
     *                            reads the end of the file.
     * @param string|null $level  Keep entries of this level and above ({@see self::LEVELS}); null keeps every entry.
     * @param string|null $search Keep entries whose masked text contains this text (case-insensitive).
     *
     * @return array{file: array{name: string, size: int, modified_at: string}, from: int, to: int, has_older: bool, scanned: int, entries: list<array{offset: int, level: ?string, lines: int, text: string}>}|null
     *         Null when the name is not a listed file or the file cannot be opened.
     *
     * @author iSPA Team
     * @since  8.0.0 (2026-12-06)
     */
    public function read(string $name, ?int $before = null, ?string $level = null, ?string $search = null): ?array
    {
        $file = null;
        foreach ($this->listing() as $listed) {
            if ($listed['name'] === $name) {
                $file = $listed;
                break;
            }
        }
        if ($file === null) {
            return null;
        }

        $handle = @fopen($file['path'], 'rb');
        if ($handle === false) {
            return null;
        }
        try {
            $size = (int) (fstat($handle)['size'] ?? 0);
            $end = $before === null ? $size : max(0, min($before, $size));
            $start = max(0, $end - self::MAX_BYTES);
            $chunk = '';
            if ($end > $start && fseek($handle, $start) === 0) {
                $chunk = (string) stream_get_contents($handle, $end - $start);
            }
        } finally {
            fclose($handle);
        }

        [$start, $entries] = $this->entries($chunk, $start);

        $known = $this->masker->knownValues();
        $minLevel = $level === null ? null : array_search(strtolower($level), self::LEVELS, true);
        $search = $search === null ? '' : mb_substr(trim($search), 0, self::MAX_SEARCH_CHARS);
        $kept = [];
        foreach ($entries as $entry) {
            if ($minLevel !== null && $minLevel !== false) {
                $rank = $entry['level'] === null ? false : array_search($entry['level'], self::LEVELS, true);
                if ($rank === false || $rank < $minLevel) {
                    continue;
                }
            }
            $text = $this->masker->maskWith(implode("\n", $entry['lines']), $known, self::MAX_ENTRY_CHARS);
            if ($search !== '' && mb_stripos($text, $search) === false) {
                continue;
            }
            $kept[] = ['offset' => $entry['offset'], 'level' => $entry['level'], 'lines' => count($entry['lines']), 'text' => $text];
        }

        return [
            'file' => ['name' => $file['name'], 'size' => $size, 'modified_at' => date(DATE_ATOM, $file['mtime'])],
            'from' => $start,
            'to' => $end,
            'has_older' => $start > 0,
            'scanned' => count($entries),
            'entries' => array_reverse($kept),
        ];
    }

    /**
     * Split a window into log entries, oldest first, and move its start to a line (and, when it holds one, an entry)
     * boundary.
     *
     * @param string $chunk The bytes read.
     * @param int    $start Byte offset of the chunk in the file.
     *
     * @return array{0: int, 1: list<array{offset: int, level: ?string, lines: list<string>}>} The start of the window
     *         that is really returned, and its entries.
     */
    protected function entries(string $chunk, int $start): array
    {
        if ($chunk === '') {
            return [$start, []];
        }
        // A window that starts inside the file starts inside a line: that line belongs to the older window.
        if ($start > 0 && ($cut = strpos($chunk, "\n")) !== false) {
            $start += $cut + 1;
            $chunk = substr($chunk, $cut + 1);
        }

        $lines = [];
        $offset = $start;
        foreach (explode("\n", $chunk) as $line) {
            $lines[] = [$offset, $line];
            $offset += strlen($line) + 1;
        }
        if ($lines !== [] && end($lines)[1] === '') {
            array_pop($lines);
        }
        if (count($lines) > self::MAX_LINES) {
            $lines = array_slice($lines, -self::MAX_LINES);
        }
        if ($lines === []) {
            return [$start, []];
        }
        $cutInside = $lines[0][0] > 0;

        $entries = [];
        $current = null;
        foreach ($lines as [$lineOffset, $line]) {
            $line = rtrim($line, "\r");
            if (preg_match(self::ENTRY_HEADER, $line, $m) === 1) {
                if ($current !== null) {
                    $entries[] = $current;
                }
                $level = strtolower($m[1]);
                $current = ['offset' => $lineOffset, 'level' => in_array($level, self::LEVELS, true) ? $level : null, 'lines' => [$line]];
            } elseif ($current !== null) {
                $current['lines'][] = $line;
            } else {
                // Lines before the first header: the rest of an entry that started earlier, or a file with no headers.
                $entries[] = ['offset' => $lineOffset, 'level' => null, 'lines' => [$line], 'orphan' => true];
            }
        }
        if ($current !== null) {
            $entries[] = $current;
        }

        // Leading lines of an entry that began before the window go with the older window, where the entry is whole.
        // A window with no header at all (one huge entry, or a log in another format) is returned as it is.
        $firstHeader = null;
        foreach ($entries as $index => $entry) {
            if (!isset($entry['orphan'])) {
                $firstHeader = $index;
                break;
            }
        }
        if ($firstHeader !== null && $firstHeader > 0 && $cutInside) {
            $entries = array_slice($entries, $firstHeader);
        } elseif ($firstHeader === null || $firstHeader > 0) {
            $entries = $this->joinOrphans($entries);
        }

        return [$entries[0]['offset'], array_map(
            static fn (array $entry): array => ['offset' => $entry['offset'], 'level' => $entry['level'], 'lines' => $entry['lines']],
            $entries,
        )];
    }

    /**
     * Join the leading header-less lines into one entry.
     *
     * @param list<array<string, mixed>> $entries
     *
     * @return list<array<string, mixed>>
     */
    protected function joinOrphans(array $entries): array
    {
        $joined = null;
        $rest = [];
        foreach ($entries as $entry) {
            if (isset($entry['orphan'])) {
                $joined ??= ['offset' => $entry['offset'], 'level' => null, 'lines' => []];
                $joined['lines'][] = $entry['lines'][0];
            } else {
                $rest[] = $entry;
            }
        }

        return $joined === null ? $rest : [$joined, ...$rest];
    }

    /**
     * Regular `*.log` files whose real location is the log directory itself, most recently written first.
     *
     * @return list<array{name: string, path: string, size: int, mtime: int}>
     */
    protected function listing(): array
    {
        $directory = realpath($this->directory ?? storage_path('logs'));
        if ($directory === false || !is_dir($directory)) {
            return [];
        }

        $files = [];
        foreach (@scandir($directory) ?: [] as $name) {
            if (!str_ends_with($name, '.log')) {
                continue;
            }
            // realpath() follows links: a link out of the directory, or to something that is not a log file, is left out.
            $real = realpath($directory . DIRECTORY_SEPARATOR . $name);
            if ($real === false || dirname($real) !== $directory || !str_ends_with($real, '.log') || !is_file($real)) {
                continue;
            }
            $files[] = ['name' => $name, 'path' => $real, 'size' => (int) @filesize($real), 'mtime' => (int) @filemtime($real)];
        }
        usort($files, static fn (array $a, array $b): int => [$b['mtime'], $a['name']] <=> [$a['mtime'], $b['name']]);

        return $files;
    }
}
