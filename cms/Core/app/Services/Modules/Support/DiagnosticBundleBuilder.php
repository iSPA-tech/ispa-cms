<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

namespace Cms\Core\Services\Modules\Support;

use App\Support\Modules\RuntimeModules;
use Cms\Core\Services\CoreUpgrade\CoreManifest;
use Cms\Core\Services\Modules\Install\ModuleCatalog;
use Cms\Core\Services\Platform\SiteStatusReport;
use Cms\Core\Services\Security\LogRedactor;
use Cms\Core\Services\Security\SecretTextMasker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use Throwable;

/**
 * Builds the masked diagnostic bundle a Webmaster may send to iSPA about one module.
 *
 * The bundle is a flat list of lines in three sections:
 * - `environment`: module version and source, Core version, PHP, Laravel, database engine, enabled modules
 *   (the same allowlisted facts as {@see SiteStatusReport});
 * - `log`: the newest error entries (ERROR and above) whose text touches the module namespace or folder, read from
 *   at most the last 2 MB of each of the three newest `laravel*.log` files, at most {@see self::MAX_LOG_ENTRIES};
 * - `failed_job`: failed queue jobs whose job class is in the module namespace, without the payload body.
 *
 * Every line is masked on the site before it is shown or sent, by {@see SecretTextMasker} (the masker the Webmaster
 * log viewer uses too): absolute paths are cut to the application root, the secret `.env` values, the app key, the
 * database passwords and the hub domain secret are masked wherever they appear, then IP addresses, e-mails, phones,
 * cards, credentials and the values of "password=", "token=", "\"secret\":" ... pairs.
 *
 * Each line carries an id derived from its masked content, so a rebuilt bundle keeps the same ids for the same lines
 * and {@see self::keep()} can select exactly the lines the Webmaster saw and kept; a line that appeared after the
 * preview has an id the Webmaster never sent, so it is dropped.
 *
 * @package Cms\Core\Services\Modules\Support
 * @author  iSPA Team
 * @since   8.0.0 (2026-11-15)
 */
class DiagnosticBundleBuilder
{
    /** Newest matching log entries kept. */
    public const int MAX_LOG_ENTRIES = 50;

    /** Newest failed jobs of the module kept. */
    public const int MAX_FAILED_JOBS = 20;

    /** Log files read (newest first). */
    public const int MAX_LOG_FILES = 3;

    /** Bytes read from the end of each log file. */
    public const int MAX_TAIL_BYTES = 2 * 1024 * 1024;

    /** Characters kept per line after masking. */
    public const int MAX_LINE_CHARS = SecretTextMasker::MAX_LINE_CHARS;

    /** `.env` values shorter than this are not masked as known values (too common to be secrets). */
    public const int MIN_KNOWN_VALUE_LENGTH = SecretTextMasker::MIN_KNOWN_VALUE_LENGTH;

    /** Failed-job rows scanned for the module namespace. */
    protected const int MAX_FAILED_SCAN = 200;

    /** Log levels kept. */
    protected const array ERROR_LEVELS = ['ERROR', 'CRITICAL', 'ALERT', 'EMERGENCY'];

    /** Start of a Laravel log entry: "[2026-11-14 10:15:30] production.ERROR: ". */
    protected const string ENTRY_HEADER = '/^\[\d{4}-\d{2}-\d{2}[ T][^\]]*\]\s+[^\s\]]+?\.([A-Z]+):/m';

    /**
     * Create the builder.
     *
     * @param LogRedactor   $redactor     Masks secrets and personal data.
     * @param ModuleCatalog $catalog      Installed state (version, source) of the module.
     * @param string|null   $logDirectory Folder of the Laravel log files (default storage/logs).
     * @param string|null   $envFile      The `.env` file whose values are masked (default the application's).
     * @param string|null   $basePath     Application root the versions are read from (default base_path()).
     * @param SecretTextMasker|null $masker The shared masker (default one built from `$redactor` and `$envFile`).
     *
     * @author iSPA Team
     * @since  8.0.0 (2026-11-15)
     */
    public function __construct(
        protected LogRedactor $redactor,
        protected ModuleCatalog $catalog,
        protected ?string $logDirectory = null,
        protected ?string $envFile = null,
        protected ?string $basePath = null,
        protected ?SecretTextMasker $masker = null,
    ) {
        $this->masker ??= new SecretTextMasker($this->redactor, $this->envFile);
    }

    /**
     * Build the masked bundle for one installed module.
     *
     * @param string $name Module name (validated by the route).
     *
     * @return array{module: string, generated_at: string, lines: list<array{id: string, section: string, key: ?string, text: string}>, counts: array{environment: int, log: int, failed_job: int}}
     *
     * @author iSPA Team
     * @since  8.0.0 (2026-11-15)
     */
    public function build(string $name): array
    {
        $known = $this->masker->knownValues();
        $lines = [];
        $seen = [];
        $add = function (string $section, ?string $key, string $raw) use (&$lines, &$seen, $known): void {
            $text = $this->masker->maskWith($raw, $known);
            $id = substr(hash('sha256', $section . "\n" . ($key ?? '') . "\n" . $text), 0, 16);
            if (!isset($seen[$id])) {
                $seen[$id] = true;
                $lines[] = ['id' => $id, 'section' => $section, 'key' => $key, 'text' => $text];
            }
        };

        foreach ($this->environment($name) as $key => $value) {
            $add('environment', $key, $value);
        }
        foreach ($this->logEntries($name) as $entry) {
            $add('log', null, $entry);
        }
        foreach ($this->failedJobs($name) as $job) {
            $add('failed_job', null, $job);
        }

        $counts = ['environment' => 0, 'log' => 0, 'failed_job' => 0];
        foreach ($lines as $line) {
            $counts[$line['section']]++;
        }

        return [
            'module' => $name,
            'generated_at' => Carbon::now()->toIso8601String(),
            'lines' => $lines,
            'counts' => $counts,
        ];
    }

    /**
     * Keep only the lines whose id is listed; unknown ids are ignored.
     *
     * @param array{lines: list<array{id: string}>} $bundle A bundle from {@see self::build()}.
     * @param list<string>                          $ids    Line ids the Webmaster kept.
     *
     * @return list<array{id: string, section: string, key: ?string, text: string}>
     *
     * @author iSPA Team
     * @since  8.0.0 (2026-11-15)
     */
    public function keep(array $bundle, array $ids): array
    {
        $wanted = array_fill_keys(array_map('strval', $ids), true);

        return array_values(array_filter($bundle['lines'], static fn (array $line): bool => isset($wanted[$line['id']])));
    }

    /**
     * Mask free text written by the Webmaster (subject, description) with the same rules as the bundle lines.
     *
     * @param string $text Free text.
     *
     * @return string The masked text.
     *
     * @author iSPA Team
     * @since  8.0.0 (2026-11-15)
     */
    public function mask(string $text): string
    {
        return $this->masker->mask($text);
    }

    /**
     * Allowlisted environment facts: module version and source, Core, PHP, Laravel, database engine, enabled modules.
     *
     * @return array<string, string>
     */
    protected function environment(string $name): array
    {
        $state = $this->catalog->installedState($name);
        $report = [];
        try {
            $report = app(SiteStatusReport::class)->build();
        } catch (Throwable) {
            // Keep the facts read below.
        }

        $enabled = [];
        foreach (is_array($report['modules'] ?? null) ? $report['modules'] : [] as $module) {
            if (($module['enabled'] ?? false) === true && is_string($module['name'] ?? null)) {
                $enabled[] = $module['name'] . (is_string($module['version'] ?? null) ? ' ' . $module['version'] : '');
            }
        }

        return [
            'module_version' => (string) ($state['installed_version'] ?? 'unknown'),
            'module_source' => (string) ($state['source'] ?? $state['installed']),
            'module_enabled' => $state['enabled'] ? 'yes' : 'no',
            'core_version' => $this->packageVersion() ?? (string) ($report['app_version'] ?? config('ispa-cms.app_version') ?? 'unknown'),
            'core_module_version' => $this->coreModuleVersion(),
            'release' => (string) ($report['release'] ?? $report['revision'] ?? 'unknown'),
            'php_version' => PHP_VERSION,
            'laravel_version' => app()->version(),
            'database' => $this->databaseEngine(),
            'enabled_modules' => $enabled === [] ? 'none' : implode(', ', $enabled),
        ];
    }

    /**
     * The installed iSPA CMS package version (`core-manifest.json`), or null on a site without one.
     */
    protected function packageVersion(): ?string
    {
        try {
            return CoreManifest::installed($this->basePath ?? base_path())?->version;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The Core module.json version: a technical contract counter for iSPA support, not the product version.
     */
    protected function coreModuleVersion(): string
    {
        $file = ($this->basePath ?? base_path()) . '/cms/Core/module.json';
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $version = is_array($data) ? ($data['version'] ?? null) : null;

        return is_string($version) && $version !== '' ? $version : 'unknown';
    }

    /**
     * Database driver and server version ("mysql 10.6.18-MariaDB"), or "unknown".
     */
    protected function databaseEngine(): string
    {
        try {
            $connection = DB::connection();
            $version = null;
            try {
                $version = $connection->getPdo()->getAttribute(PDO::ATTR_SERVER_VERSION);
            } catch (Throwable) {
            }

            return trim($connection->getDriverName() . ' ' . (is_string($version) ? $version : ''));
        } catch (Throwable) {
            return 'unknown';
        }
    }

    /**
     * Newest error entries that touch the module, newest first.
     *
     * @return list<string>
     */
    protected function logEntries(string $name): array
    {
        $needles = $this->moduleNeedles($name);
        $entries = [];

        foreach ($this->logFiles() as $file) {
            $chunk = $this->tail($file);
            if ($chunk === '' || preg_match_all(self::ENTRY_HEADER, $chunk, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) === false) {
                continue;
            }
            for ($i = count($m) - 1; $i >= 0; $i--) {
                if (!in_array($m[$i][1][0], self::ERROR_LEVELS, true)) {
                    continue;
                }
                $start = $m[$i][0][1];
                $end = isset($m[$i + 1]) ? $m[$i + 1][0][1] : strlen($chunk);
                $entry = rtrim(substr($chunk, $start, $end - $start));
                if ($this->touches($entry, $needles)) {
                    $entries[] = $entry;
                    if (count($entries) >= self::MAX_LOG_ENTRIES) {
                        return $entries;
                    }
                }
            }
        }

        return $entries;
    }

    /**
     * The newest `laravel*.log` files (by modification time).
     *
     * @return list<string>
     */
    protected function logFiles(): array
    {
        $files = glob(rtrim($this->logDirectory ?? storage_path('logs'), '/') . '/laravel*.log') ?: [];
        $files = array_values(array_filter($files, 'is_file'));
        usort($files, static fn (string $a, string $b): int => (@filemtime($b) ?: 0) <=> (@filemtime($a) ?: 0));

        return array_slice($files, 0, self::MAX_LOG_FILES);
    }

    /**
     * The last {@see self::MAX_TAIL_BYTES} bytes of a file ("" when unreadable).
     */
    protected function tail(string $file): string
    {
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return '';
        }
        try {
            $size = (int) @filesize($file);
            if ($size > self::MAX_TAIL_BYTES) {
                fseek($handle, $size - self::MAX_TAIL_BYTES);
            }

            return (string) stream_get_contents($handle, self::MAX_TAIL_BYTES);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Strings that mark an entry as touching the module: its namespace and its release or runtime folder.
     *
     * @return list<string>
     */
    protected function moduleNeedles(string $name): array
    {
        $needles = ['Cms\\' . $name . '\\', '/cms/' . $name . '/'];
        $runtime = rtrim(RuntimeModules::path() ?? '', '/');
        if ($runtime !== '') {
            $needles[] = $runtime . '/' . $name . '/';
        }

        return $needles;
    }

    /**
     * Whether an entry mentions one of the needles, also in its JSON-escaped spelling.
     *
     * @param list<string> $needles
     */
    protected function touches(string $entry, array $needles): bool
    {
        $plain = str_replace(['\\\\', '\\/'], ['\\', '/'], $entry);
        foreach ($needles as $needle) {
            if (str_contains($entry, $needle) || str_contains($plain, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Failed jobs whose job class is in the module namespace: time, class, queue and exception; never the payload.
     *
     * @return list<string>
     */
    protected function failedJobs(string $name): array
    {
        $table = config('queue.failed.table', 'failed_jobs');
        $prefix = 'Cms\\' . $name . '\\';
        $jobs = [];

        try {
            if (!is_string($table) || !Schema::hasTable($table)) {
                return [];
            }
            $rows = DB::table($table)->select(['queue', 'payload', 'exception', 'failed_at'])
                ->orderByDesc('failed_at')->limit(self::MAX_FAILED_SCAN)->get();
        } catch (Throwable) {
            return [];
        }

        foreach ($rows as $row) {
            $payload = json_decode((string) $row->payload, true);
            $class = is_array($payload) ? ($payload['data']['commandName'] ?? $payload['displayName'] ?? null) : null;
            if (!is_string($class) || !str_starts_with($class, $prefix)) {
                continue;
            }
            $jobs[] = $row->failed_at . ' ' . $class . ' (queue ' . $row->queue . '): ' . (string) $row->exception;
            if (count($jobs) >= self::MAX_FAILED_JOBS) {
                break;
            }
        }

        return $jobs;
    }
}
