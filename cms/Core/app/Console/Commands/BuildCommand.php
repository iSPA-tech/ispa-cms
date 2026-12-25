<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

namespace Cms\Core\Console\Commands;

use Cms\Core\Services\Admin\AdminRuntimeConfig;
use Cms\Core\Services\Toolchain\AdminPaths;
use Cms\Core\Services\Toolchain\ProcessRunner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * `./ispa build`: builds the site assets and/or the Vue admin on this machine, then writes the admin run-time config
 * and the marker that tells upgrades a local build exists (spec 5.3).
 *
 * A failed step leaves the admin that was there in place, writes no marker and does not touch config.js: the admin is
 * built into a folder under storage/ and copied to public/iPanel only after the build succeeded. (Vite empties its
 * output folder and can write a bundle with an unresolved import before it reports the error.)
 */
class BuildCommand extends Command
{
    protected $signature = 'cms:build {--site : Build the site assets only} {--admin : Build the Vue admin only}';

    protected $description = 'Build the site assets and the Vue admin on this machine (ispa build).';

    /**
     * Run the selected builds.
     */
    public function handle(ProcessRunner $runner, AdminPaths $paths, AdminRuntimeConfig $adminConfig): int
    {
        $both = ! $this->option('site') && ! $this->option('admin');
        $site = $both || (bool) $this->option('site');
        $admin = $both || (bool) $this->option('admin');

        $adminRoot = null;
        if ($admin) {
            $adminRoot = $paths->root();
            if ($adminRoot === null) {
                return $this->failWith('The admin sources were not found (looked for admin/package.json and ../base-admin/package.json).', $site
                    ? 'Build only the site with `./ispa build --site`, or put the admin sources in the admin/ folder.'
                    : 'Put the admin sources in the admin/ folder.');
            }
        }

        if ($runner->run(['pnpm', '--version'], null, [], true) !== 0) {
            return $this->failWith('pnpm was not found.', 'Install Node.js 20+ and pnpm (`corepack enable`), then run `pnpm install` and try again.');
        }

        $version = (string) config('ispa-cms.app_version', '');

        if ($site && ! $this->installWhenMissing($runner, $paths->base(), $paths->base())) {
            return $this->failWith('Installing the node packages failed.', 'Read the error above, run `pnpm install` in '.$paths->base().', then try again.');
        }

        if ($site && $runner->run(['pnpm', 'build'], $paths->base(), []) !== 0) {
            return $this->failWith('The site build failed.', 'Read the error above, run `pnpm install` if packages are missing, then try again.');
        }

        if ($admin && $adminRoot !== null && ! $this->installWhenMissing($runner, $adminRoot, $paths->base())) {
            return $this->failWith('Installing the admin node packages failed.', 'Read the error above, run `pnpm install` in '.$adminRoot.', then try again. The admin that was there is still in place.');
        }

        if ($admin && $adminRoot !== null) {
            $output = storage_path('app/ispa/admin-build-'.getmypid());
            File::deleteDirectory($output);
            $env = [
                'ADMIN_BUILD_OUTPUT_DIR' => $output,
                'ADMIN_RUNTIME_MODULES' => $paths->runtimeModules(),
                'NODE_ENV' => 'production',
                'VITE_NODE_ENV' => 'production',
                'VITE_BUILD_VERSION' => $version.'-'.date('YmdHis'),
                // Vite reads process env before .env files, so an empty value stops a local .env.local of the admin
                // from baking owner values; the admin reads the site values from config.js (empty falls through).
                'VITE_BASE_URL' => '',
                'VITE_DOMAIN' => '',
                'VITE_PROTOCOL' => '',
                'VITE_SECURE_COOKIE' => '',
                'VITE_APP_ADMIN_AUTH_KEY' => '',
                'VITE_CMS_API_URL' => '',
            ];
            try {
                if ($runner->run(['pnpm', '--dir', $adminRoot, 'build'], $paths->base(), $env) !== 0 || ! is_file($output.'/index.html')) {
                    return $this->failWith('The admin build failed.', 'Read the error above, run `pnpm install` if packages are missing, then try again. The admin that was there is still in place.');
                }
                if (! $this->publishAdmin($output, public_path('iPanel'))) {
                    return $this->failWith('The new admin could not be copied to public/iPanel.', 'Check the free disk space and that this user can write to public/iPanel, then try again. The admin that was there still answers.');
                }
            } finally {
                File::deleteDirectory($output);
            }

            $adminConfig->write();
        }

        $this->writeMarker($site, $admin, $version);
        $this->components->info('Build finished'.($admin ? '; admin config written to public/iPanel/config.js' : '').'.');

        return self::SUCCESS;
    }

    /**
     * Put a finished admin build in place of the current one: first every other file, then index.html (renamed over
     * the old one), and only then the files the new build no longer has go away. Asset names carry a hash, so the old
     * admin keeps working until index.html changes, also when a copy fails half-way. config.js stays: it holds the
     * site values and is not part of a build.
     *
     * @return bool False when a file could not be written
     */
    private function publishAdmin(string $build, string $target): bool
    {
        try {
            File::ensureDirectoryExists($target);
            $new = [];
            foreach (File::allFiles($build, true) as $file) {
                $path = $file->getRelativePathname();
                $new[$path] = true;
                if ($path === 'index.html' || $path === 'config.js') {
                    continue;
                }
                File::ensureDirectoryExists(dirname($target.'/'.$path));
                if (! @copy($file->getPathname(), $target.'/'.$path)) {
                    return false;
                }
            }

            $index = $target.'/index.html.tmp'.getmypid();
            if (! @copy($build.'/index.html', $index) || ! @rename($index, $target.'/index.html')) {
                @unlink($index);

                return false;
            }
        } catch (Throwable) {
            return false;
        }

        foreach (File::allFiles($target, true) as $file) {
            $path = $file->getRelativePathname();
            if ($path !== 'config.js' && ! isset($new[$path])) {
                @unlink($file->getPathname());
            }
        }

        return true;
    }

    /**
     * Install the node packages of a folder when its Vite is missing (a site that never ran `pnpm install`: the module
     * install job rebuilds the admin with this command and nobody is there to run it) or when the lockfile changed
     * after the last install (a core update that adds a package). `pnpm install --frozen-lockfile` from the lockfile;
     * in the release layout the root workspace holds the site and admin/, so one install covers both.
     *
     * @return bool False when the install failed
     */
    private function installWhenMissing(ProcessRunner $runner, string $dir, string $base): bool
    {
        $stale = $this->lockfileChanged($dir, $base);
        if (is_file($dir.'/node_modules/.bin/vite') && ! $stale) {
            return true;
        }

        $this->components->info(($stale ? 'The lockfile changed since the last install' : 'Node packages are missing')
            .' in '.$dir.'; running pnpm install.');

        // CI=true: no prompt without a terminal. NODE_ENV unset: production would skip the dev dependencies (Vite).
        return $runner->run(['pnpm', 'install', '--frozen-lockfile'], $dir, ['CI' => 'true', 'NODE_ENV' => false]) === 0;
    }

    /**
     * Whether the lockfile that governs the folder (its own, else the workspace root's) is newer than the record pnpm
     * writes on each install (`node_modules/.modules.yaml` beside it), or has no such record. No lockfile: false.
     */
    private function lockfileChanged(string $dir, string $base): bool
    {
        $lockDir = is_file($dir.'/pnpm-lock.yaml') ? $dir : $base;
        $lock = $lockDir.'/pnpm-lock.yaml';
        if (! is_file($lock)) {
            return false;
        }
        $installed = $lockDir.'/node_modules/.modules.yaml';
        clearstatcache(true, $lock);
        clearstatcache(true, $installed);

        return ! is_file($installed) || filemtime($lock) > filemtime($installed);
    }

    /**
     * Print the problem and its fix, return the failure code.
     */
    private function failWith(string $problem, string $fix): int
    {
        $this->components->error($problem);
        $this->line('Fix: '.$fix);

        return self::FAILURE;
    }

    /**
     * Record what was built here. A later partial build keeps the flags of the earlier one.
     */
    private function writeMarker(bool $site, bool $admin, string $version): void
    {
        $path = storage_path('app/ispa/custom-build.json');
        $old = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        $old = is_array($old) ? $old : [];

        File::ensureDirectoryExists(dirname($path));
        File::put($path, json_encode([
            'site' => $site || ($old['site'] ?? false) === true,
            'admin' => $admin || ($old['admin'] ?? false) === true,
            'built_at' => date('c'),
            'version' => $version,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    }
}
