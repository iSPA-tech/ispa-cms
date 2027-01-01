<?php

declare(strict_types=1);

namespace Cms\Core\Services\Modules\Install;

use App\Support\Modules\DatabaseActivator;
use App\Support\Modules\RuntimeModules;
use App\Support\Modules\RuntimePrecedence;
use Cms\Core\Services\Modules\Packages\PackageVerificationException;
use Cms\Core\Services\Modules\Packages\ReleaseManifest;
use Cms\Core\Services\Modules\Packages\RuntimeAssets;
use Cms\Core\Services\Modules\Packages\RuntimePlacement;
use Cms\Core\Services\Modules\Packages\SafeExtractor;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The files of a module upgrade: the new version beside the live one, and the switch between them.
 *
 * {@see self::place()} puts the new version in `.versions/<Name>-<version>` and builds a candidate view: a folder
 * `.candidate-<id>` whose links show every module as it is live and this one in its new version. Only the updater's own
 * child processes look through that view, so they migrate with the new code while the site runs the old.
 * {@see self::activate()} points the live link at the new version, one atomic rename. The old version stays where it
 * is until the next upgrade: a request or job that started before the switch goes on loading its own files.
 *
 * The state is a plain array, kept in the update record, so another process can finish or undo what a dead one began;
 * every step can be repeated.
 *
 * @phpstan-type CandidateState array{name: string, old_version: string, new_version: string, runtime: string, link_target: ?string, handover: bool, assets: bool, view: string}
 */
final class ModuleCandidate
{
    /**
     * What an upgrade of this module will place where. Nothing is touched; kept in the update record before
     * {@see self::place()}, so a process that dies in the middle of it can be cleaned up after.
     *
     * @param string|null $releaseVersion version of the release copy when this is the first runtime copy of a release module
     *
     * @return CandidateState
     *
     * @throws PackageVerificationException
     */
    public static function describe(ReleaseManifest $manifest, string $runtimeRoot, string $oldVersion, ?string $releaseVersion, string $id): array
    {
        $runtime = rtrim($runtimeRoot, '/');
        $live = $runtime . '/' . $manifest->name;
        $target = is_link($live) ? (string) readlink($live) : null;
        if ($target === self::relative($manifest->name, $manifest->version)) {
            throw new PackageVerificationException(RuntimePlacement::TARGET_EXISTS, 'version folder is the live one');
        }

        return [
            'name' => $manifest->name,
            'old_version' => $releaseVersion ?? $oldVersion,
            'new_version' => $manifest->version,
            'runtime' => $runtime,
            'link_target' => $target,
            'handover' => $releaseVersion !== null,
            'assets' => $manifest->frontend !== null,
            'view' => '.candidate-' . $id,
        ];
    }

    /**
     * Put the new version beside the live one and build the view of it. Undoes itself on failure.
     *
     * @param CandidateState $state
     *
     * @return int|null number of front-end files published
     *
     * @throws PackageVerificationException
     */
    public static function place(array $state, string $stagedDir): ?int
    {
        $staged = rtrim($stagedDir, '/');
        $target = self::newFolder($state);
        foreach ($state['handover'] ? [RuntimePlacement::VERSIONS_FOLDER] : [RuntimePlacement::VERSIONS_FOLDER, ModuleInstaller::PREVIOUS_FOLDER] as $folder) {
            $dir = $state['runtime'] . '/' . $folder;
            if (@lstat($dir) !== false ? (is_link($dir) || ! is_dir($dir)) : (! @mkdir($dir, 0755) && ! is_dir($dir))) {
                throw new PackageVerificationException(ModuleInstaller::ERROR_UPGRADE_PLACE, 'cannot prepare the versions or previous folder');
            }
        }
        // Left by an upgrade that ended without cleaning up. This process holds the run lock and the folder is not
        // live, so nothing uses it.
        self::remove($target, $state['runtime'] . '/' . RuntimePlacement::VERSIONS_FOLDER);

        try {
            $files = $state['assets'] ? RuntimeAssets::publish($state['name'], $state['new_version'], $staged . '/' . ReleaseManifest::FRONTEND_BUILD_DIR) : null;
            if (! @rename($staged, $target)) {
                throw new PackageVerificationException(ModuleInstaller::ERROR_UPGRADE_PLACE, 'cannot move the new version into the versions folder');
            }
            self::makeView($state);

            return $files;
        } catch (Throwable $e) {
            self::discard($state);
            throw $e instanceof PackageVerificationException ? $e : new PackageVerificationException(ModuleInstaller::ERROR_UPGRADE_PLACE, 'upgrade placement failed unexpectedly');
        }
    }

    /**
     * Environment of a child process that sees the new version. Caches of the live site are left alone: this process
     * reads and writes its own.
     *
     * @param CandidateState $state
     *
     * @return array<string, string>
     */
    public static function environment(array $state): array
    {
        $cache = $state['runtime'] . '/' . $state['view'] . '/cache';

        return [RuntimeModules::VIEW_ENV => $state['view']] + self::ownCaches($cache);
    }

    /**
     * Environment of a child process in which a module that is still switched off counts as enabled.
     *
     * @param string $dir an existing folder for this process alone
     *
     * @return array<string, string>
     */
    public static function enabledEnvironment(string $name, string $dir): array
    {
        $environment = [DatabaseActivator::ENABLE_ENV => $name] + self::ownCaches($dir);
        if (config('modules.activator') === 'file') {
            // A site that keeps its statuses in modules_statuses.json: the child reads a copy with this module on.
            $statuses = json_decode((string) @file_get_contents((string) config('modules.activators.file.statuses-file')), true);
            file_put_contents($dir . '/statuses.json', (string) json_encode([$name => true] + (is_array($statuses) ? $statuses : [])));
            $environment['MODULES_STATUSES_FILE'] = $dir . '/statuses.json';
        }

        return $environment;
    }

    /**
     * @return array<string, string>
     */
    private static function ownCaches(string $dir): array
    {
        return [
            'APP_CONFIG_CACHE' => $dir . '/config.php',
            'APP_ROUTES_CACHE' => $dir . '/routes-v7.php',
            'APP_EVENTS_CACHE' => $dir . '/events.php',
            'APP_SERVICES_CACHE' => $dir . '/services.php',
        ];
    }

    /**
     * Whether a site with this candidate live would run it, not a release copy of the module.
     *
     * @param CandidateState $state
     *
     * @throws PackageVerificationException MODULE_HANDOVER_NOT_PREFERRED
     */
    public static function assertPreferred(array $state, string $basePath): void
    {
        $decision = RuntimeModules::through($state['view'], static function () use ($basePath, $state): array {
            RuntimePrecedence::forget();

            return RuntimePrecedence::decide($basePath, $state['name']);
        });
        RuntimePrecedence::forget();
        if (! $decision['runtime']) {
            Log::warning('Module handover: the new runtime copy would not run.', ['module' => $state['name'], 'reason' => $decision['reason']]);
            throw new PackageVerificationException(ModuleInstaller::ERROR_HANDOVER_NOT_PREFERRED, 'the new runtime copy is not preferred: ' . $decision['reason']);
        }
    }

    /**
     * Make the new version live.
     *
     * @param CandidateState $state
     *
     * @throws PackageVerificationException MODULE_UPGRADE_PLACE_FAILED; the old version is live then
     */
    public static function activate(array $state): void
    {
        $live = $state['runtime'] . '/' . $state['name'];
        $relative = self::relative($state['name'], $state['new_version']);
        if (is_link($live) && readlink($live) === $relative) {
            return;
        }
        if (! is_dir(self::newFolder($state))) {
            throw new PackageVerificationException(ModuleInstaller::ERROR_UPGRADE_PLACE, 'the new version folder is missing');
        }
        $previous = self::previousFolder($state);
        if ($state['link_target'] === null && ! $state['handover']) {
            // A module copied in as a plain folder: it has to leave its place before the link can take it.
            if (@lstat($live) !== false && ! @rename($live, $previous)) {
                throw new PackageVerificationException(ModuleInstaller::ERROR_UPGRADE_PLACE, 'cannot move the old version to the previous folder');
            }
        } elseif ($state['link_target'] !== null && @lstat($previous) === false) {
            @symlink('../' . $state['link_target'], $previous);
        }
        self::point($state['runtime'], $state['name'], $relative);
        self::outdateCompiledViews(self::newFolder($state));
        clearstatcache(true);
    }

    /**
     * A page rendered while the new files were already unpacked left a compiled view that is newer than them, and Blade
     * would go on using it: the path is the same, only the file behind it changed.
     */
    private static function outdateCompiledViews(string $folder): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (str_ends_with($file->getFilename(), '.blade.php') && ! $file->isLink()) {
                @touch($file->getPathname());
            }
        }
    }

    /**
     * Drop the new version and everything made for it; the live version is made sure of first.
     *
     * @param CandidateState $state
     */
    public static function discard(array $state): void
    {
        $live = $state['runtime'] . '/' . $state['name'];
        $previous = self::previousFolder($state);
        try {
            $onNew = is_link($live) && readlink($live) === self::relative($state['name'], $state['new_version']);
            if ($state['handover']) {
                if ($onNew) {
                    @unlink($live); // The release copy runs again.
                }
            } elseif ($state['link_target'] !== null) {
                if ($onNew || @lstat($live) === false) {
                    self::point($state['runtime'], $state['name'], $state['link_target']);
                }
                if (is_link($previous)) {
                    @unlink($previous);
                }
            } elseif (! is_link($previous) && is_dir($previous) && ($onNew || @lstat($live) === false)) {
                if ($onNew) {
                    @unlink($live);
                }
                @rename($previous, $live);
            }
            self::remove(self::newFolder($state), $state['runtime'] . '/' . RuntimePlacement::VERSIONS_FOLDER);
        } catch (Throwable $e) {
            Log::error('Module upgrade could not put the previous version back.', ['module' => $state['name'], 'exception' => $e::class]);
        }
        if ($state['assets'] && ! RuntimeAssets::remove($state['name'], $state['new_version'])) {
            Log::error('Module upgrade could not remove the new front-end asset version.', ['module' => $state['name'], 'version' => $state['new_version']]);
        }
        self::dropView($state);
        clearstatcache(true);
    }

    /**
     * After the upgrade succeeded: remove the view, every version folder but the new and the one before it, and the
     * published assets of the versions that went.
     *
     * @param CandidateState $state
     */
    public static function clean(array $state): void
    {
        self::dropView($state);
        $versions = [$state['new_version'], $state['old_version']];
        $keep = array_map(static fn (string $version): string => $state['name'] . '-' . $version, $versions);
        foreach ([RuntimePlacement::VERSIONS_FOLDER, ModuleInstaller::PREVIOUS_FOLDER] as $folder) {
            $root = $state['runtime'] . '/' . $folder;
            foreach (@scandir($root) ?: [] as $entry) {
                if (preg_match('/^' . preg_quote($state['name'], '/') . '-\d[\w.]*$/', $entry) === 1 && ! in_array($entry, $keep, true)) {
                    self::remove($root . '/' . $entry, $root);
                }
            }
        }
        foreach (RuntimeAssets::versions($state['name']) as $version) {
            if (! in_array($version, $versions, true) && ! RuntimeAssets::remove($state['name'], $version)) {
                Log::warning('Module upgrade could not remove an old front-end asset version.', ['module' => $state['name'], 'version' => $version]);
            }
        }
    }

    /**
     * @param CandidateState $state
     */
    public static function newFolder(array $state): string
    {
        return $state['runtime'] . '/' . self::relative($state['name'], $state['new_version']);
    }

    /**
     * @param CandidateState $state
     */
    private static function previousFolder(array $state): string
    {
        return $state['runtime'] . '/' . ModuleInstaller::PREVIOUS_FOLDER . '/' . $state['name'] . '-' . $state['old_version'];
    }

    private static function relative(string $name, string $version): string
    {
        return RuntimePlacement::VERSIONS_FOLDER . '/' . $name . '-' . $version;
    }

    /**
     * @param CandidateState $state
     *
     * @throws PackageVerificationException
     */
    private static function makeView(array $state): void
    {
        $view = $state['runtime'] . '/' . $state['view'];
        self::dropView($state);
        $made = @mkdir($view, 0755) && @mkdir($view . '/cache', 0755)
            && @symlink('../' . RuntimePlacement::VERSIONS_FOLDER, $view . '/' . RuntimePlacement::VERSIONS_FOLDER)
            && @symlink(self::relative($state['name'], $state['new_version']), $view . '/' . $state['name']);
        foreach ($made ? RuntimeModules::names($state['runtime']) : [] as $other) {
            if ($other === $state['name']) {
                continue;
            }
            $live = $state['runtime'] . '/' . $other;
            $target = is_link($live) ? (string) readlink($live) : '';
            $made = $made && @symlink(str_starts_with($target, RuntimePlacement::VERSIONS_FOLDER . '/') ? $target : '../' . $other, $view . '/' . $other);
        }
        if (! $made) {
            throw new PackageVerificationException(ModuleInstaller::ERROR_UPGRADE_PLACE, 'cannot prepare a view of the new version');
        }
    }

    /**
     * @param CandidateState $state
     */
    private static function dropView(array $state): void
    {
        self::remove($state['runtime'] . '/' . $state['view'], $state['runtime']);
    }

    private static function remove(string $path, string $root): void
    {
        if (is_link($path)) {
            @unlink($path);
        } elseif (is_dir($path)) {
            SafeExtractor::removeTree($path, $root);
        }
    }

    /**
     * Atomically point `<runtime>/<name>` at $relative through a temporary link.
     *
     * @throws PackageVerificationException MODULE_UPGRADE_PLACE_FAILED
     */
    private static function point(string $runtime, string $name, string $relative): void
    {
        $temp = $runtime . '/.' . $name . '.link-' . bin2hex(random_bytes(6));
        if (! @symlink($relative, $temp)) {
            throw new PackageVerificationException(ModuleInstaller::ERROR_UPGRADE_PLACE, 'cannot create the module link');
        }
        if (! @rename($temp, $runtime . '/' . $name)) {
            @unlink($temp);
            throw new PackageVerificationException(ModuleInstaller::ERROR_UPGRADE_PLACE, 'cannot publish the module link');
        }
    }
}
