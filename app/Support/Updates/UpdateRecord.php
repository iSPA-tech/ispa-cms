<?php

declare(strict_types=1);

namespace App\Support\Updates;

use RuntimeException;

/**
 * The one record of the update that is changing this site right now (a module or the Core), and the generation of the
 * code that is live.
 *
 * The record is a small JSON file in `storage/framework`, not a table row: it is read before the application boots,
 * while the database is being migrated, and by the next process after a crash. It is replaced by rename, so a reader
 * never sees half of it. Its `gate` says who may run code of this site meanwhile ({@see UpdateGate}); its `phase` and
 * `data` say where the update stands, so another process can carry it on ({@see UpdateRun}).
 *
 * The generation is a random id written each time the live code changes. A long-lived process compares it with the one
 * it started under and stops when they differ.
 *
 * Dependency-free: bootstrap/app.php uses it before configuration exists.
 */
final class UpdateRecord
{
    public const FILE = 'ispa-update.json';

    public const GENERATION_FILE = 'ispa-update-generation';

    /** The update is preparing or cleaning up; the site works normally. */
    public const GATE_OPEN = 'open';

    /** Workers, the scheduler and commands wait; visitors are still served. */
    public const GATE_BACKGROUND = 'background';

    /** The new code is being switched on: a request waits a moment instead of being refused. */
    public const GATE_ACTIVATING = 'activating';

    /** Nothing but the update itself runs. */
    public const GATE_CLOSED = 'closed';

    /** The update stopped where neither version is known to be safe; a person decides ({@see UpdateGate::HELD_PATHS}). */
    public const GATE_HELD = 'held';

    /** Folder override for tests. */
    private static ?string $dir = null;

    public static function dir(?string $basePath = null): string
    {
        return self::$dir ?? ($basePath ?? base_path()) . '/storage/framework';
    }

    /** Use another folder (tests only); null goes back to `storage/framework`. */
    public static function useDir(?string $dir): void
    {
        self::$dir = $dir;
    }

    public static function path(?string $basePath = null): string
    {
        return self::dir($basePath) . '/' . self::FILE;
    }

    /**
     * The record, or null when no update is at work. A file that cannot be read as a record counts as a closed site:
     * something started an update here and its state is unknown.
     *
     * @return array<string, mixed>|null
     */
    public static function read(?string $basePath = null): ?array
    {
        $path = self::path($basePath);
        if (! is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if ($raw === false && ! file_exists($path)) {
            return null; // Finished between the two calls.
        }
        $record = json_decode((string) $raw, true);

        return is_array($record) && is_string($record['id'] ?? null) && is_string($record['gate'] ?? null)
            ? $record
            : ['id' => '', 'token' => '', 'kind' => 'unknown', 'name' => '', 'from' => null, 'to' => null, 'gate' => self::GATE_CLOSED, 'phase' => 'unreadable', 'data' => []];
    }

    /**
     * @param array<string, mixed> $record
     *
     * @throws RuntimeException when the record cannot be stored; the caller must not go on then
     */
    public static function write(array $record, ?string $basePath = null): void
    {
        self::replace(self::path($basePath), json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public static function clear(?string $basePath = null): void
    {
        $path = self::path($basePath);
        if (is_file($path) && ! @unlink($path) && is_file($path)) {
            throw new RuntimeException('The update record cannot be removed: ' . $path);
        }
    }

    /** Id of the code that is live; empty when no update has run here yet. */
    public static function generation(?string $basePath = null): string
    {
        $path = self::dir($basePath) . '/' . self::GENERATION_FILE;

        return is_file($path) ? trim((string) @file_get_contents($path)) : '';
    }

    /** Say that the live code changed. */
    public static function newGeneration(?string $basePath = null): string
    {
        $id = bin2hex(random_bytes(8));
        self::replace(self::dir($basePath) . '/' . self::GENERATION_FILE, $id);

        return $id;
    }

    /** Seconds since the live code changed, or null when it never did. */
    public static function generationAge(?string $basePath = null): ?int
    {
        $time = @filemtime(self::dir($basePath) . '/' . self::GENERATION_FILE);

        return $time === false ? null : time() - $time;
    }

    private static function replace(string $path, string $content): void
    {
        $temp = $path . '.tmp-' . bin2hex(random_bytes(6));
        if (@file_put_contents($temp, $content) !== strlen($content)) {
            @unlink($temp);
            throw new RuntimeException('The update state cannot be written: ' . $path);
        }
        // The web user and the command-line user can differ; both read it, and either may replace it through the folder.
        @chmod($temp, 0644);
        if (! @rename($temp, $path)) {
            @unlink($temp);
            throw new RuntimeException('The update state cannot be written: ' . $path);
        }
    }
}
