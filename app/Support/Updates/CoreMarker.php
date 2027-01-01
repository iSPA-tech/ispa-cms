<?php

declare(strict_types=1);

namespace App\Support\Updates;

/**
 * Reads the marker every Core updater leaves in `storage/app/ispa` from just before it replaces files until the new
 * version passed its health check.
 *
 * The first update to a Core that knows {@see UpdateGate} is run by an updater that does not: it swaps the files,
 * takes its own page down and only then migrates. The new files are already the ones being served at that point, so
 * they protect themselves: until their finishing steps have said that the database is ready, the gate counts as
 * closed. An updater that knows the gate has a record of its own, which counts before this marker.
 */
final class CoreMarker
{
    public const KIND = 'core-marker';

    /** Written by the updater ({@see \Cms\Core\Services\CoreUpgrade\CoreUpgradePreflight::STATE_FILE}). */
    public const FILE = 'storage/app/ispa/core-upgrade-state.json';

    /** Written by the new version's finishing steps; holds the hash of the marker it answers. */
    public const READY_FILE = 'storage/app/ispa/core-upgrade-ready';

    /**
     * @return array<string, mixed>|null a closed record, or null
     */
    public static function record(?string $basePath = null): ?array
    {
        $base = $basePath ?? base_path();
        $path = $base . '/' . self::FILE;
        if (! is_file($path)) {
            return null;
        }
        $raw = (string) @file_get_contents($path);
        $ready = $base . '/' . self::READY_FILE;
        if ($raw === '' || (is_file($ready) && hash_equals(sha1($raw), trim((string) @file_get_contents($ready))))) {
            return null;
        }

        return ['id' => sha1($raw), 'token' => '', 'kind' => self::KIND, 'gate' => UpdateRecord::GATE_CLOSED, 'phase' => 'core', 'data' => []];
    }

    /** The database now fits this code: let requests and workers in. Does nothing without a marker. */
    public static function ready(?string $basePath = null): void
    {
        $base = $basePath ?? base_path();
        $raw = is_file($base . '/' . self::FILE) ? (string) @file_get_contents($base . '/' . self::FILE) : '';
        if ($raw !== '') {
            @file_put_contents($base . '/' . self::READY_FILE, sha1($raw));
        }
    }
}
