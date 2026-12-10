<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

namespace Cms\Core\Services\Modules\Install;

use App\Support\Modules\ArtisanSubprocess;
use Closure;
use Cms\Core\Services\Admin\AdminRuntimeConfig;
use Cms\Core\Services\CoreUpgrade\CoreAdminSourceOverlay;
use Cms\Core\Services\CoreUpgrade\CoreRunnerTick;
use Cms\Core\Services\Toolchain\AdminPaths;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

/**
 * Rebuilds the Vue admin on a deployed site through the deploy script `.github/deployment/admin-rebuild.sh`.
 *
 * The script ships inside every release and is run as `bash <script> <php> <site base dir>` (argv array, never a shell
 * string) from the release folder with the clean environment of {@see ArtisanSubprocess}. The site base dir is the
 * folder that holds `current`, `releases/` and `runtime/`; it is only known when this release lives in `releases/`.
 * Success needs exit code 0 and a final line `ADMIN_BUILD_OK <output dir>`. When the code belongs to the update runner
 * (another Unix user), the runner runs it ({@see self::rebuildThroughRunner()}), on a deployed site as on a flat one.
 */
class AdminRebuilder
{
    /** The site is not a deployed release, or the release has no rebuild script. */
    public const ERROR_NOT_DEPLOYED = 'MODULE_ADMIN_BUILD_NOT_DEPLOYED';

    /** The build script failed or did not report success. */
    public const ERROR_FAILED = 'MODULE_ADMIN_BUILD_FAILED';

    /** Seconds the build may run. */
    public const TIMEOUT = 2400;

    /** Seconds between two looks at the update runner while it builds the admin for this process. */
    public const RUNNER_POLL_SECONDS = 5;

    /**
     * Seconds the update runner has to take an admin build request (it looks every minute). Together with TIMEOUT
     * it stays under the module install job's time limit (`core.module_packages.job_timeout`, 2700 s).
     */
    public const RUNNER_PICKUP_SECONDS = 180;

    private const SCRIPT = '.github/deployment/admin-rebuild.sh';

    private readonly ArtisanSubprocess $artisan;

    private readonly Closure $sleep;

    private readonly Closure $clock;

    /**
     * @param ArtisanSubprocess|null $artisan  PHP binary and clean environment provider
     * @param string|null            $basePath Release folder (default: base_path()); tests pass a temp dir
     * @param int|null               $euid     Effective uid of this process (default posix_geteuid(); tests pass one)
     * @param Closure|null           $sleep    Waits the given seconds while the update runner builds (tests pass one)
     * @param Closure|null           $clock    Current Unix time (tests pass one)
     */
    public function __construct(
        ?ArtisanSubprocess $artisan = null,
        private readonly ?string $basePath = null,
        private readonly ?int $euid = null,
        ?Closure $sleep = null,
        ?Closure $clock = null,
    ) {
        $this->artisan = $artisan ?? new ArtisanSubprocess();
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * Run the admin build.
     *
     * @return array{ok: bool, errorCode: string|null, outputDir: string|null, message: string}
     */
    public function rebuild(): array
    {
        $release = realpath($this->basePath ?? base_path());
        if ($release !== false && basename(dirname($release)) !== 'releases') {
            return $this->rebuildLocally($release);
        }

        if ($release === false) {
            return $this->failure(self::ERROR_NOT_DEPLOYED, 'This site is not running from a deployed release; the admin cannot be rebuilt here.');
        }

        $script = realpath($release . '/' . self::SCRIPT);
        if ($script === false || ! is_file($script)) {
            return $this->failure(self::ERROR_NOT_DEPLOYED, 'This release has no admin rebuild script.');
        }

        // A deployed site whose code belongs to the update runner: the web user cannot write the admin workspace, the
        // builds or the release's public/iPanel (ispa.tech 2026-12-10, `ln: ... admin/.env: Permission denied`), so
        // the runner, the code owner, runs the script.
        if ($this->runnerOwnsCode($release)) {
            return $this->rebuildThroughRunner($release);
        }

        // During a core update from the admin, the rebuild reads runtime/admin-workspace/admin: lay the package's admin
        // source over it first. Done here too (not only in CoreUpgrader) because the update that installs this code is
        // still run by the previous CoreUpgrader, which reaches only this class, loaded fresh after the swap.
        $upgradeTree = CoreAdminSourceOverlay::runningUpgradeTree($release);
        if ($upgradeTree !== null) {
            try {
                (new CoreAdminSourceOverlay())->apply($upgradeTree, $release);
            } catch (Throwable $e) {
                Log::warning('The core package admin source was not copied before the rebuild.', ['error' => $e->getMessage()]);
            }
        }

        $result = Process::path($release)
            ->env($this->artisan->environment($this->artisan->inheritedEnvironment()))
            ->timeout(self::TIMEOUT)
            ->run(['bash', $script, $this->artisan->phpBinary(), dirname($release, 2)]);

        if ($result->exitCode() === 0 && preg_match('/^ADMIN_BUILD_OK (\S.*)$/m', $result->output(), $match) === 1) {
            $this->writeConfig($release);

            return ['ok' => true, 'errorCode' => null, 'outputDir' => trim($match[1]), 'message' => 'The admin was rebuilt.'];
        }

        Log::warning('Admin rebuild failed.', [
            'exit_code' => $result->exitCode(),
            'stderr' => ArtisanSubprocess::truncate($result->errorOutput()),
        ]);

        return $this->failure(self::ERROR_FAILED, 'The admin build failed; see the server log.');
    }

    /**
     * A site that is not a deployed release (a `composer create-project` or workspace checkout): build the admin
     * here with `cms:build --admin` when the admin sources, `node` and `pnpm` are all present (spec 5.3). Otherwise
     * the site stays "not deployed" and the caller warns as before.
     *
     * On a site whose code belongs to the update runner (another Unix user), this process cannot write the build
     * (`admin/components.d.ts`, `public/iPanel`), so the runner builds it ({@see self::rebuildThroughRunner()}).
     *
     * @return array{ok: bool, errorCode: string|null, outputDir: string|null, message: string}
     */
    private function rebuildLocally(string $base): array
    {
        if ($this->runnerOwnsCode($base)) {
            return $this->rebuildThroughRunner($base);
        }

        $finder = new ExecutableFinder();
        $ready = (new AdminPaths($base))->root() !== null
            && $finder->find('node') !== null
            && $finder->find('pnpm') !== null;

        if (! $ready) {
            return $this->failure(self::ERROR_NOT_DEPLOYED, 'This site is not running from a deployed release; the admin cannot be rebuilt here.');
        }

        $result = Process::path($base)
            ->env($this->artisan->environment($this->artisan->inheritedEnvironment()))
            ->timeout(self::TIMEOUT)
            ->run([$this->artisan->phpBinary(), $base.'/artisan', 'cms:build', '--admin']);

        if ($result->exitCode() === 0) {
            return ['ok' => true, 'errorCode' => null, 'outputDir' => $base.'/public/iPanel', 'message' => 'The admin was rebuilt.'];
        }

        Log::warning('Local admin build failed.', [
            'exit_code' => $result->exitCode(),
            'stderr' => ArtisanSubprocess::truncate($result->errorOutput()),
        ]);

        return $this->failure(self::ERROR_FAILED, 'The admin build failed; see the server log.');
    }

    /**
     * Whether the code of this site belongs to the update runner and not to this process: the runner's fresh
     * heartbeat names another uid, and that uid owns the base folder (the web user of a site set up with a code owner,
     * demo.ispa.tech 2026-12-08). On simple hosting the web user owns the code and builds here.
     */
    private function runnerOwnsCode(string $base): bool
    {
        $euid = $this->euid ?? (function_exists('posix_geteuid') ? posix_geteuid() : null);
        $heartbeat = CoreRunnerTick::freshHeartbeat($base, ($this->clock)());
        $owner = @fileowner($base);

        return $euid !== null && $heartbeat !== null && $owner !== false
            && $heartbeat['uid'] === $owner && $heartbeat['uid'] !== $euid;
    }

    /**
     * Ask the update runner to build the admin and wait for its result: the runner takes the request within a minute
     * and writes the result before it lets its lock go. Fails when another request already waits (it is left alone),
     * when the runner stops or stays busy for {@see self::RUNNER_PICKUP_SECONDS} before taking the request, when the
     * request goes away without a result (a runner that does not know admin builds refuses it), and when the build
     * runs longer than {@see self::TIMEOUT} seconds plus a minute from the moment the runner took it.
     *
     * A core update request written in the same instant can still replace this one (both writers rename into the same
     * file); the admin build then fails here and the Webmaster retries it.
     *
     * @return array{ok: bool, errorCode: string|null, outputDir: string|null, message: string}
     */
    private function rebuildThroughRunner(string $base): array
    {
        $tick = new CoreRunnerTick($base);
        if ($tick->hasRequestFile()) {
            return $this->failure(self::ERROR_FAILED, 'The update runner has another request waiting; retry the admin rebuild after it.');
        }
        $id = (string) Str::uuid();
        try {
            CoreRunnerTick::writeRequest($base, CoreRunnerTick::ACTION_ADMIN_BUILD, $id, null, PHP_VERSION, ($this->clock)());
        } catch (Throwable $e) {
            Log::warning('The admin rebuild was not handed to the update runner.', ['error' => $e->getMessage()]);

            return $this->failure(self::ERROR_FAILED, 'The admin rebuild could not be handed to the update runner; see the server log.');
        }

        // Until the runner takes the request it has RUNNER_PICKUP_SECONDS; once taken, the build gets its own TIMEOUT.
        $deadline = ($this->clock)() + self::RUNNER_PICKUP_SECONDS;
        $taken = false;
        while (true) {
            $result = CoreRunnerTick::readAdminBuildResult($base, $id);
            if ($result === null) {
                $now = ($this->clock)();
                $waiting = ($tick->readRequest()['task_uuid'] ?? null) === $id;
                if ($waiting && CoreRunnerTick::freshHeartbeat($base, $now) === null) {
                    $tick->removeRequest($id);

                    return $this->runnerFailure('The update runner stopped before it took the admin rebuild.');
                }
                if (! $waiting && ! CoreRunnerTick::lockHeld($base)) {
                    // The runner writes the result before it lets the lock go: one more look.
                    $result = CoreRunnerTick::readAdminBuildResult($base, $id)
                        ?? ['ok' => false, 'error_code' => null, 'gone' => true];
                } else {
                    if (! $waiting && ! $taken) {
                        $taken = true;
                        $deadline = $now + self::TIMEOUT + 60;
                    }
                    if ($now >= $deadline) {
                        $tick->removeRequest($id);

                        return $this->runnerFailure($taken
                            ? 'The update runner did not finish the admin rebuild in time.'
                            : 'The update runner stayed busy and did not take the admin rebuild.');
                    }
                }
            }
            if ($result !== null) {
                CoreRunnerTick::removeAdminBuildResult($base, $id);
                if ($result['ok']) {
                    return ['ok' => true, 'errorCode' => null, 'outputDir' => $base.'/public/iPanel', 'message' => 'The admin was rebuilt by the update runner.'];
                }
                if (isset($result['gone'])) {
                    return $this->runnerFailure('The update runner ended without a result for the admin rebuild.');
                }
                $code = $result['error_code'] === self::ERROR_NOT_DEPLOYED ? self::ERROR_NOT_DEPLOYED : self::ERROR_FAILED;
                Log::warning('The update runner could not rebuild the admin.', ['error_code' => $result['error_code']]);

                return $this->failure($code, 'The update runner could not rebuild the admin; see the server log.');
            }
            ($this->sleep)(self::RUNNER_POLL_SECONDS);
        }
    }

    /**
     * Failure of the hand-over itself, logged for the site operator.
     *
     * @return array{ok: bool, errorCode: string|null, outputDir: string|null, message: string}
     */
    private function runnerFailure(string $message): array
    {
        Log::warning('Admin rebuild through the update runner failed.', ['reason' => $message]);

        return $this->failure(self::ERROR_FAILED, $message);
    }

    /**
     * Write config.js into the rebuilt admin. `<release>/public/iPanel` points at the new build once the script has
     * switched the pointer, so this lands inside it. Not fatal: the admin falls back to the browser location.
     */
    private function writeConfig(string $release): void
    {
        try {
            (new AdminRuntimeConfig())->write($release.'/public/iPanel/config.js');
        } catch (\Throwable $e) {
            Log::warning('Admin config.js could not be written after the rebuild.', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Failure result.
     *
     * @return array{ok: bool, errorCode: string|null, outputDir: string|null, message: string}
     */
    private function failure(string $code, string $message): array
    {
        return ['ok' => false, 'errorCode' => $code, 'outputDir' => null, 'message' => $message];
    }
}
