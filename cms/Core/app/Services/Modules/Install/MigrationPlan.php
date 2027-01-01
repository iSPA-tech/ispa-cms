<?php

declare(strict_types=1);

namespace Cms\Core\Services\Modules\Install;

use Cms\Core\Services\Modules\Packages\DestructiveMigrationScanner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Nwidart\Modules\Facades\Module as ModuleFacade;
use Throwable;

/**
 * Which migrations of a module version are still to run, and what the site may do while they run.
 *
 * Safety of one migration:
 *  - `online`: the version that is live now keeps working before, during and after it. Either its author says so
 *    (`migrations.online` in module.json), or its source proves it ({@see MigrationSafety}).
 *  - `compatible`: must not run beside the live version, but that version works with the result
 *    (`migrations.compatible`).
 *  - `closed`: everything else. The site is closed for it, and when it fails halfway neither version is known to fit.
 * A migration that drops or renames something is always `closed`, whatever module.json says, and so is every
 * declaration of a module that is not iSPA's own. Not declared means not known, never harmless.
 */
final class MigrationPlan
{
    public const ONLINE = 'online';

    public const COMPATIBLE = 'compatible';

    public const CLOSED = 'closed';

    /** Where a module keeps its migrations. */
    public const FOLDER = 'database/migrations';

    /**
     * @param array<string, string> $pending migration name (without `.php`) => safety, in the order they run
     */
    private function __construct(public readonly array $pending)
    {
    }

    /**
     * @param bool $trusted false ignores what module.json declares (a partner's module)
     */
    public static function of(string $moduleDir, bool $trusted = true): self
    {
        $manifest = json_decode((string) @file_get_contents($moduleDir . '/module.json'), true);
        $declared = is_array($manifest) && is_array($manifest['migrations'] ?? null) ? $manifest['migrations'] : [];
        $online = self::names($declared[self::ONLINE] ?? []);
        $compatible = self::names($declared[self::COMPATIBLE] ?? []);

        $safety = new MigrationSafety(static fn (string $table): bool => Schema::hasTable($table));
        $pending = [];
        foreach (self::notRun(self::files($moduleDir)) as $name => $file) {
            $pending[$name] = match (true) {
                $safety->unnoticed($file) => self::ONLINE,
                ! $trusted || DestructiveMigrationScanner::scan($file) !== [] => self::CLOSED,
                in_array($name, $online, true) => self::ONLINE,
                in_array($name, $compatible, true) => self::COMPATIBLE,
                default => self::CLOSED,
            };
        }

        return new self($pending);
    }

    /**
     * What a Core update runs: the pending migrations of everything the new release holds, and those of the modules this
     * site runs from elsewhere. A Core update migrates them all in one go.
     *
     * @param string $tree the unpacked release
     */
    public static function ofSite(string $tree): self
    {
        $pending = self::of($tree)->pending;
        $shipped = [];
        foreach (glob($tree . '/cms/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $shipped[basename($dir)] = true;
            $pending += self::of($dir)->pending;
        }
        foreach (ModuleFacade::allEnabled() as $module) {
            if (! isset($shipped[$module->getName()])) {
                // Whose it is, is not known here, so what it declares does not count.
                $pending += self::of($module->getPath(), false)->pending;
            }
        }
        ksort($pending);

        return new self($pending);
    }

    /** Whether the live version has to stop while these migrations run. */
    public function needsClosedSite(): bool
    {
        return array_diff($this->pending, [self::ONLINE]) !== [];
    }

    /**
     * Whether the version that was live before may go on after the migrations named in $touched ran, fully or in part.
     *
     * @param list<string> $touched
     * @param array<string, string> $pending as kept in the update record
     */
    public static function oldVersionFits(array $touched, array $pending): bool
    {
        foreach ($touched as $name) {
            if (($pending[$name] ?? self::CLOSED) === self::CLOSED) {
                return false;
            }
        }

        return true;
    }

    /**
     * Migration files of a module folder: name => path, in run order.
     *
     * @return array<string, string>
     */
    public static function files(string $moduleDir): array
    {
        $files = [];
        foreach (glob($moduleDir . '/' . self::FOLDER . '/*.php') ?: [] as $file) {
            $files[basename($file, '.php')] = $file;
        }
        ksort($files);

        return $files;
    }

    /**
     * @param array<string, string> $files
     *
     * @return array<string, string> those the database has no record of
     */
    public static function notRun(array $files): array
    {
        try {
            $ran = DB::table((string) (config('database.migrations.table') ?? 'migrations'))->pluck('migration')->all();
        } catch (Throwable) {
            $ran = [];
        }

        return array_diff_key($files, array_flip(array_map('strval', $ran)));
    }

    /**
     * @return list<string>
     */
    private static function names(mixed $list): array
    {
        return array_values(array_map(static fn (string $n): string => preg_replace('/\.php$/', '', $n) ?? $n, array_filter((array) $list, 'is_string')));
    }
}
