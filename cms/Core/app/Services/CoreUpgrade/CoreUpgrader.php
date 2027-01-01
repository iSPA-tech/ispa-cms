<?php

namespace Cms\Core\Services\CoreUpgrade;

use Cms\Core\Services\Modules\Install\ModuleVersionConstraint;
use App\Support\Modules\RuntimeModules;
use App\Support\Modules\RuntimePrecedence;
use App\Support\Updates\CoreMarker;
use App\Support\Updates\UpdateBusyException;
use App\Support\Updates\UpdateGate;
use App\Support\Updates\UpdateRecord;
use App\Support\Updates\UpdateRun;
use Cms\Core\Console\Commands\UpdateMigrateCommand;
use Cms\Core\Events\AuditLogEvent;
use Cms\Core\Models\BackgroundTask;
use Cms\Core\Models\Backup\Backup;
use Cms\Core\Services\BackgroundTasks\BackgroundTaskRecorder;
use Cms\Core\Services\Backup\BackupGate;
use Cms\Core\Services\Backup\BackupRequiredException;
use Cms\Core\Services\Modules\Install\MigrationPlan;
use Cms\Core\Services\Modules\Install\ModuleInstaller;
use Cms\Core\Services\Modules\Packages\PackageVerificationException;
use Cms\Core\Services\Modules\Packages\PackageVerifier;
use Cms\Core\Services\Modules\Packages\ReleaseManifest;
use Cms\Core\Services\Modules\Packages\SafeExtractor; use Cms\Core\Services\Scheduler\SchedulerHeartbeat;
use Cms\Core\Services\Toolchain\ProcessRunner;
use Nwidart\Modules\Facades\Module as ModuleFacade;
use Symfony\Component\Process\PhpExecutableFinder;
use Throwable;

/**
 * The core upgrade engine (spec 5.5), shared by `cms:core-upgrade` and the admin job.
 *
 * Every path it writes lies under the injected base path; nothing here reads `base_path()` except as the default
 * of that parameter. Flow of run(): preflight, update record ({@see UpdateRun}), signed download, safe unzip into
 * `.ispa-runner/upgrade-staging/<to>`, DB backup (BackupGate, reason `pre_core_upgrade`), tar backup of every core file
 * that changes, close the site, state file, swap, the new version's own steps (migrations first), open the site, health
 * check, new manifest, cleanup.
 *
 * M7.7: from the first replaced file until the database fits the new code no request, worker, scheduler or command runs;
 * the new version opens the site itself ({@see CoreUpgradeFinisher}). A failure puts the old files back when they are
 * known to work with the migrations that ran; otherwise the site is held closed for a person. A process that died is
 * carried on from its record by resume(), started by the upgrade runner; one killed in the middle of the swap leaves
 * {@see CoreRescue}, which puts the files back without booting anything. Migrations are never reversed.
 *
 * Flat install: files replaced in place, `vendor/` swapped by rename. Release layout (a `current` symlink beside
 * or above the base): the base is copied to a new release folder (shared `storage`, `runtime`, `.env` stay linked),
 * the upgrade is applied there and `current` is switched atomically; the old release stays as the backup.
 *
 * CI-deployed release (deploy-origin manifest, written by the deploy hook): upgraded in place inside the live release
 * like a flat install (the deploy script refuses non-numeric release folders, and earlier releases are its rollback),
 * with the narrower file plan of {@see CoreFileSwapper::plan()}; refused when the package's Core is older than the
 * release's (CORE_PACKAGE_OLDER). PHP packages the release lacks or runs older: Composer installs the package's set in
 * staging and vendor/ and composer.lock are swapped like a flat install's; without Composer, or when
 * that would drop or downgrade a package of the site, CORE_NEEDS_DEPLOY. The placed manifest stays a deploy manifest.
 *
 * Staging and backups live in `<base>/.ispa-runner/` (runner-only, 0700), never in the shared `storage/` tree: no
 * folder on the path from the base to a staged or backed-up file is writable by anyone but the code owner. Before any
 * work the base and that folder are checked ({@see CoreRunnerTick::codeDirShared()}); a base others could write
 * refuses with CORE_CODE_DIR_SHARED. The trusted state is `.ispa-runner/core-upgrade-state.json` (0600); only a marker
 * without paths goes to `storage/app/ispa` for the admin. The backup tar path is never read from a file: it is
 * always `.ispa-runner/upgrade-backups/<run>/files.tar`, `<run>` being one checked segment of the private state.
 */
class CoreUpgrader
{
    /** Kind of the update record ({@see UpdateRun}) of a Core update. */
    public const RUN_KIND = 'core';

    private readonly string $base;

    /** The update at work; null until {@see self::run()} has the run lock. */
    private ?UpdateRun $update = null;

    /** @var list<string> Non-fatal warnings of the last run() */
    private array $warnings = [];

    /** Safety backup the web side took for the next run() ({@see self::usePreparedBackup()}); used once. */
    private ?string $preparedBackupUuid = null;

    /** The Composer command found for this run: false until looked up, null when there is none. */
    private string|null|false $composerBinary = false;

    /** Whether the CI-deployed release's vendor/ holds its dev packages too: a Composer sync keeps that mode. */
    private bool $composerDev = false;

    /**
     * Packages the package's lock adds that the site lacks, when the site runs newer versions of others: Composer then
     * starts from the site's own composer.lock in staging and adds only these ({@see self::prepareDeployVendor()}).
     *
     * @var list<string>
     */
    private array $siteLockAdds = [];

    /** Runner-only folder under the base that holds staging, backups and the upgrade state. */
    /** Failure codes the new version's finishing steps may report; any other becomes CORE_UPGRADE_FAILED. */
    private const FINISH_FAILURE_CODES = ['CORE_MIGRATE_FAILED', 'CORE_PERMISSIONS_FAILED', 'CORE_UPGRADE_FAILED', UpdateBusyException::STILL_WORKING];

    public const RUNNER_DIR = '.ispa-runner';

    /** Hint the CLI prints after a failed upgrade. */
    public const RESTORE_HINT = 'The files were put back. Migrations are not reversed: if the new version already migrated the database and you need the old data shape, restore the database backup';

    public function __construct(
        ?string $base = null,
        private readonly ?CoreUpgradePreflight $preflightService = null,
        private readonly ?CorePackageSource $source = null,
        private readonly ?PackageVerifier $verifier = null,
        private readonly ?BackupGate $backupGate = null,
        private readonly ?ProcessRunner $runner = null,
        private readonly ?CoreHealthCheck $health = null,
        private readonly ?BackgroundTaskRecorder $recorder = null,
    ) {
        $this->base = rtrim($base ?? base_path(), '/\\');
    }

    /**
     * Warnings of the last run() (for the CLI to print).
     *
     * @return list<string>
     */
    public function warnings(): array
    {
        return $this->warnings;
    }

    public function basePath(): string
    {
        return $this->base;
    }

    /**
     * Use the safety backup the web side took for this request (`cms:core-upgrade-backup`) instead of taking one in
     * run(). The runner is the code owner and may not reach the web user's backup folders; the web user always can.
     * run() still checks the backup ({@see BackupGate::prepared()}) and takes its own when it does not qualify.
     */
    public function usePreparedBackup(?string $uuid): void
    {
        $this->preparedBackupUuid = $uuid;
    }

    /**
     * @throws CoreUpgradeException
     */
    public function installed(): CoreManifest
    {
        try {
            $manifest = CoreManifest::installed($this->base);
        } catch (\InvalidArgumentException $e) {
            throw new CoreUpgradeException('CORE_NO_MANIFEST', 'core-manifest.json is not valid: '.$e->getMessage());
        }

        return $manifest ?? throw new CoreUpgradeException('CORE_NO_MANIFEST', 'This site was not installed from a core package (core-manifest.json is missing), so it cannot upgrade itself.');
    }

    public function preflight(?string $targetVersion, bool $forAdmin = false, bool $overwriteModified = false): \Cms\Core\Services\Modules\Install\PreflightResult
    {
        return $this->preflightService()->check($this->installed(), $targetVersion, $forAdmin, $overwriteModified);
    }

    /**
     * Download, verify and unzip the target and report what an upgrade would do. Changes nothing under the base.
     *
     * @return array{from: string, to: string, write: int, remove: int, replace: list<string>, skipped: list<string>, blocking: list<string>}
     */
    public function dryRun(string $targetVersion, bool $overwriteModified = false): array
    {
        $installed = $this->installed();
        $staging = $this->stagingPath($targetVersion);
        $this->assertCodeDir();
        try {
            [, $new] = $this->fetch($targetVersion, $staging);
            $result = $this->preflightService()->check($installed, $targetVersion, false, $overwriteModified, null, $new);
            $plan = (new CoreFileSwapper($this->base))->plan($installed, $new, $this->treeOf($staging), $this->customDependencies($installed));

            return [
                'from' => $installed->version, 'to' => $new->version,
                'write' => count($plan['write']), 'remove' => count($plan['remove']),
                'replace' => $plan['replace'], 'skipped' => $plan['skipped'], 'blocking' => $result->blockingCodes(),
            ];
        } finally {
            $this->cleanStaging($staging);
        }
    }

    /**
     * Run the upgrade.
     *
     * @param list<string> $extraPhpVersions Other PHP versions that run this site (e.g. the web user's when the runner upgrades), checked by the preflight.
     *
     * @throws CoreUpgradeException When refused or failed; files are already reverted when this is thrown after the swap.
     */
    public function run(string $targetVersion, bool $overwriteModified, ?BackgroundTask $task = null, ?int $userId = null, array $extraPhpVersions = []): void
    {
        $started = microtime(true);
        $this->warnings = [];
        $installed = $this->installed();
        $staging = $this->stagingPath($targetVersion);
        $backupUuid = null;
        $state = null;

        try {
            $this->assertCodeDir();
            $this->progress($task, 3, 'checking');
            $this->assertPreflight($this->preflightService()->check($installed, $targetVersion, false, $overwriteModified, null, null, $extraPhpVersions));
            // The installed version again with the overwrite confirmed is a repair: the original files of that version
            // replace the ones changed on this site (the admin's "Restore the original files").
            $repair = $overwriteModified && ModuleVersionConstraint::compare($targetVersion, $installed->version) === 0;
            if (! $repair && ModuleVersionConstraint::compare($targetVersion, $installed->version) <= 0) {
                throw new CoreUpgradeException('CORE_NOT_NEWER', "Version {$targetVersion} is not newer than the installed {$installed->version}.");
            }

            $this->update = $this->beginUpdate($installed->version, $targetVersion, $task, $userId);

            // The package and its refusals (modules, deploy packages) come before the safety backup: a refused package
            // never costs a database dump (2026-12-08: a CI-deployed site dumped 1.1 GB, then CORE_NEEDS_DEPLOY).
            $this->progress($task, 8, 'download');
            [$signed, $new] = $this->fetch($targetVersion, $staging);
            $customDeps = $this->customDependencies($installed);
            $this->assertPreflight($this->preflightService()->check($installed, $targetVersion, false, $overwriteModified, $signed->zipSize, $new, $extraPhpVersions));
            $this->assertModulesKeepTheirPlace($staging, $installed->fromDeploy());
            $tree = $this->treeOf($staging);
            // A CI-deployed release whose PHP packages are missing or older than the package's: Composer installs the
            // package's set into staging now, so a refusal or a Composer failure still costs no backup.
            $composerSync = $installed->fromDeploy() && $this->deployComposerSync($staging, $targetVersion);
            if ($composerSync) {
                $this->progress($task, 12, 'composer');
                $this->prepareDeployVendor($new, $tree, $targetVersion);
            }

            $prepared = $this->preparedBackupUuid !== null
                ? $this->backupGate()->prepared($this->preparedBackupUuid, Backup::REASON_PRE_CORE_UPGRADE)
                : null;
            $this->preparedBackupUuid = null;
            if ($prepared !== null) {
                $this->progress($task, 20, 'backup_prepared');
                $backupUuid = (string) $prepared->uuid;
            } else {
                $this->progress($task, 20, 'backup');
                $this->assertBackupWritable();
                try {
                    $backupUuid = (string) $this->backupGate()->ensure(Backup::REASON_PRE_CORE_UPGRADE, $userId)->uuid;
                } catch (BackupRequiredException $e) {
                    $noSpace = $e->reason() === 'BACKUP_NO_SPACE';
                    throw new CoreUpgradeException($noSpace ? 'CORE_BACKUP_NO_SPACE' : 'CORE_BACKUP_FAILED', $noSpace
                        ? 'There is not enough free disk space for the database backup, so nothing was changed.'
                        : 'The database backup failed, so nothing was changed.');
                }
            }

            $layout = $installed->fromDeploy() ? null : $this->releaseLink();
            if ($customDeps) {
                $this->resolveCustomDependencies($new, $tree);
            }
            $swapDir = $layout === null ? $this->base : $this->base.'-core-'.$new->version;
            $plan = (new CoreFileSwapper($this->base))->plan($installed, $new, $tree, $customDeps, $composerSync);
            $stamp = date('YmdHis');
            $from = $installed->version;
            $tar = $layout === null ? $this->backupsRoot().'/'.$from.'-'.$new->version.'/files.tar' : null;

            $this->progress($task, 40, 'backup_files');
            if ($tar !== null) {
                $this->privateDir($this->runnerDir(), 'CORE_STATE_INVALID');
                $this->privateDir($this->backupsRoot(), 'CORE_STATE_INVALID');
                $this->privateDir(dirname($tar), 'CORE_STATE_INVALID');
                (new CoreFileSwapper($this->base))->backup($plan, $tar);
            }

            // What the new version does to the database, read from its own files before anything of them runs.
            $safety = MigrationPlan::ofSite($tree);
            $this->update->remember(['pending' => $safety->pending]);
            if ($layout === null || $safety->needsClosedSite()) {
                $this->closeSite($task);
            }

            $added = array_values(array_filter($plan['write'], fn (string $p): bool => ! is_file($this->base.'/'.$p)));
            $state = [
                'from' => $from, 'to' => $new->version, 'layout' => $layout === null ? 'flat' : 'release',
                'started_at' => date('c'), 'stamp' => $stamp, 'run' => $tar === null ? null : basename(dirname($tar)), 'backup_uuid' => $backupUuid,
                'added' => $added, 'staging' => $staging, 'deploy' => $installed->fromDeploy(),
                // For the process that carries this update on when this one dies.
                'written' => $installed->fromDeploy() ? $plan['write'] : [], 'custom_deps' => $customDeps, 'composer_sync' => $composerSync, 'composer_dev' => $this->composerDev,
                'aside_planned' => array_map(static fn (string $p): array => ['path' => $p, 'old' => $p.'.old-'.$stamp], $plan['replace']),
            ];

            $this->progress($task, 55, 'replace');
            if ($layout === null) {
                $this->writeState($state);
                $this->update->phase(UpdateRun::PLACING);
                CoreRescue::write($this->base, (string) $tar, $state['aside_planned'], $added);
            } else {
                $state += ['previous_release' => $this->base, 'new_release' => $swapDir, 'link' => $layout['link']];
                $this->writeState($state);
                $this->update->phase(UpdateRun::PLACING);
                CoreFileSwapper::copyRelease($this->base, $swapDir, $this->sharedNames(), [self::RUNNER_DIR]);
                // Again, now into the new release too: after the switch the CLI and the runner run from there.
                $this->writeState($state);
            }
            $this->assertOwnStaging($staging);
            $swapper = new CoreFileSwapper($swapDir);
            if ($layout === null) {
                // In place, visitors would get PHP errors until finish() has a loadable vendor/ again.
                (new CoreUpdatingPage($this->base))->show();
            }
            $swapper->apply($plan, $tree, $stamp, $new->checked);
            CoreRescue::drop($this->base);
            $this->update->phase(UpdateRun::PLACED);

            $this->completeUpgrade($state, $installed, $new, $task, $userId, $started);
        } catch (Throwable $e) {
            throw $this->giveUp($state, $e instanceof CoreUpgradeException ? $e : $this->wrap($e, $backupUuid), $installed->version, $targetVersion, $task, $userId);
        }
    }

    /**
     * Carry on an update whose process died, or a held one a person decided about ({@see UpdateRun}). Until the new
     * version's migrations started the old files go back; from then on the way is forward, with the code on disk, which
     * is the new version. Run by any other user than the code owner it leaves the update to the upgrade runner.
     *
     * @param bool $reopen a person chose the version before, although migrations of the new one ran
     */
    public function resume(UpdateRun $run, bool $reopen = false): void
    {
        $lock = CoreRunnerTick::acquireLock($this->base);
        try {
            $this->assertCodeDir();
            $state = $lock === null ? null : $this->readState();
        } catch (CoreUpgradeException) {
            CoreRunnerTick::releaseLock($lock);
            $lock = null;
        }
        if ($lock === null) {
            // Still held, when it was: a Webmaster can look at it until the code owner takes it.
            $run->postpone();

            return;
        }
        $run->shut();
        try {
            $this->carryOn($run, $state, $reopen);
        } finally {
            CoreRunnerTick::releaseLock($lock);
        }
    }

    /**
     * Finish the update of an updater that kept no record (every version up to 2026.12.23) and died after the new version
     * had found its database ready ({@see CoreMarker}). The site runs the new version already, and only the last steps
     * and the paperwork are missing: every step is repeated, as {@see self::resume()} does. The caller holds the runner
     * lock.
     *
     * Such an updater put the old files back after any failure, also a late one. When the files are not all those of the
     * new version, it died doing that, and this answers false with nothing changed.
     *
     * @param BackgroundTask|null $task the task of that update, when the admin started it
     *
     * @throws CoreUpgradeException
     */
    public function takeOver(?BackgroundTask $task): bool
    {
        $this->assertCodeDir();
        $state = $this->readState();
        $to = (string) ($state['to'] ?? '');
        $tree = $this->treeOf($this->stagingPath($to));
        if (! is_file($tree.'/'.CoreManifest::FILE)) {
            return false;
        }
        $new = CoreManifest::fromFile($tree.'/'.CoreManifest::FILE);
        $left = (new CoreFileSwapper($this->base))->plan($this->installed(), $new, $tree, true);
        if ($new->version !== $to || $left['write'] !== [] || $left['remove'] !== []) {
            return false;
        }
        $run = UpdateRun::begin(self::RUN_KIND, ReleaseManifest::CORE_NAME, (string) $state['from'], $to, [
            'task' => $task?->uuid, 'user' => $task?->started_by, 'staging' => $this->stagingPath($to), 'taken_over' => true,
        ], $this->base);
        $this->carryOn($run, $state, false);

        return true;
    }

    /**
     * {@see self::resume()} once this process is known to be the code owner and holds the runner lock.
     *
     * @param array<string, mixed>|null $state
     */
    private function carryOn(UpdateRun $run, ?array $state, bool $reopen): void
    {
        $umask = umask(0022);
        $this->update = $run;
        [$from, $to] = [(string) $run->record()['from'], (string) $run->record()['to']];
        $userId = $run->data('user');
        $task = $run->data('task') === null ? null : BackgroundTask::query()->where('uuid', (string) $run->data('task'))->first();
        try {
            if ($state === null) {
                // Not written yet, or gone already: the files are those of one version, and nothing is left to undo.
                CoreRescue::drop($this->base);
                $this->cleanStaging((string) $run->data('staging'));
                if ($run->isPhase(UpdateRun::LIVE)) {
                    $this->succeed($task, ['from' => $from, 'to' => $to]);
                } else {
                    $this->fail($task, new CoreUpgradeException('CORE_RUNNER_DIED', 'The updater stopped before the new version was in place; the site runs the version before.'));
                }
                $run->finish();

                return;
            }
            $interrupted = new CoreUpgradeException((string) ($run->goingBack() ?? $run->record()['held_code'] ?? 'CORE_RUNNER_DIED'), 'The update stopped halfway; the files of the version before were put back.', $state['backup_uuid'] ?? null);
            if (! $run->isPhase(UpdateRun::LIVE) && ($reopen || $run->goingBack() !== null || $this->beforeMigrations())) {
                $this->goBack($state, $interrupted, $from, $to, $task, $userId);

                return;
            }
            try {
                $this->composerDev = ($state['composer_dev'] ?? false) === true;
                $this->completeUpgrade($state, $this->installed(), CoreManifest::fromFile($this->treeOf($this->stagingPath($to)).'/'.CoreManifest::FILE), $task, $userId, microtime(true));
            } catch (Throwable $e) {
                $this->giveUp($state, $e instanceof CoreUpgradeException ? $e : $this->wrap($e, $state['backup_uuid'] ?? null), $from, $to, $task, $userId);
            }
        } finally {
            umask($umask);
        }
    }

    /**
     * One update of a site at a time, a Core update or a module's; the record is what another process carries on from.
     *
     * @throws CoreUpgradeException
     */
    private function beginUpdate(string $from, string $to, ?BackgroundTask $task, ?int $userId): UpdateRun
    {
        try {
            $run = UpdateRun::begin(self::RUN_KIND, ReleaseManifest::CORE_NAME, $from, $to, ['task' => $task?->uuid, 'user' => $userId, 'staging' => $this->stagingPath($to)], $this->base);
        } catch (UpdateBusyException $e) {
            throw new CoreUpgradeException($e->errorCode, $e->getMessage());
        }
        // Loaded now: after the swap an unloaded class would come from the new version's files.
        array_map('class_exists', [MigrationPlan::class, UpdateMigrateCommand::class, CoreMarker::class, ModuleInstaller::class, SchedulerHeartbeat::class]);

        return $run;
    }

    /**
     * Stop everything that runs the code about to be replaced, and keep it stopped until the new version's database is
     * ready. Refused, with nothing changed, while a job or a request does not end.
     *
     * @throws CoreUpgradeException
     */
    private function closeSite(?BackgroundTask $task): void
    {
        $this->progress($task, 50, 'closing');
        try {
            $this->update->close();
        } catch (UpdateBusyException $e) {
            throw new CoreUpgradeException($e->errorCode, $e->getMessage());
        }
    }

    /**
     * From the new files in place to a finished update: the new version's steps, the health check, the manifest and the
     * cleanup. Every step can be repeated, so this is also what {@see self::resume()} runs.
     *
     * @param array<string, mixed> $state
     *
     * @throws CoreUpgradeException
     */
    private function completeUpgrade(array $state, CoreManifest $installed, CoreManifest $new, ?BackgroundTask $task, ?int $userId, float $started): void
    {
        $run = $this->update;
        $staging = $this->stagingPath((string) $state['to']);
        $release = ($state['layout'] ?? 'flat') === 'release';
        [, $root, $link] = $release ? $this->validReleaseState($state) : ['', $this->base, ''];
        $deploy = ! $release && ($state['deploy'] ?? false) === true;
        $composerSync = ($state['composer_sync'] ?? false) === true;
        $backupUuid = $state['backup_uuid'] ?? null;

        if (! $run->isPhase(UpdateRun::LIVE)) {
            $this->progress($task, 70, 'migrate');
            if (! $run->isPhase(UpdateRun::SYNCED)) {
                $run->phase(UpdateRun::MIGRATING);
            }
            $this->warnings = $this->finish($root, $composerSync || ($state['custom_deps'] ?? false) === true, $deploy, $composerSync);
            // In place, the new version opened the site itself as soon as its database and caches were ready.
            $run->reload();
            $run->phase(UpdateRun::SYNCED);
            if ($release) {
                $this->placeManifest($staging, $root);
                $run->activating();
                $this->switchLink($link, $root);
                $run->switched();
            }
            $run->open();

            $this->progress($task, 88, 'health');
            $failures = $this->checkHealth($root);
            if ($failures !== []) {
                throw new CoreUpgradeException('CORE_HEALTH_FAILED', 'The upgraded site did not pass the health check ('.implode('; ', $failures).').', $backupUuid);
            }

            if ($deploy) {
                // Only now that the site answers: the admin source of this version and the admin rebuilt from it.
                $this->warnings = array_merge($this->warnings, $this->rebuildDeployAdmin($root, $this->treeOf($staging)));
                // The health check compiled views as the code owner; the web user cannot touch() those files (Blade
                // sets their mtime), so pages answered 500 until they were cleared (seen on a CI-deployed site).
                $this->runner()->run([(new PhpExecutableFinder())->find() ?: 'php', 'artisan', 'view:clear'], $this->base, [], true);
                $this->placeDeployManifest($installed, $new, ['write' => array_map('strval', (array) ($state['written'] ?? $state['added'] ?? []))], $composerSync || $run->data('taken_over') === true, (string) $state['from']);
            } elseif (! $release) {
                $this->placeManifest($staging, $this->base);
            }
            $run->phase(UpdateRun::LIVE);
        }

        // The old folders go now, so from here on nothing can put the version before back.
        $this->writeState($state = ['done' => true] + $state);
        (new CoreFileSwapper($root))->dropAside((array) ($state['aside_planned'] ?? []));
        $this->clearState($state);
        $this->cleanStaging($staging);
        $seconds = (int) round(microtime(true) - $started);
        [$from, $to] = [(string) $state['from'], $new->version];
        $this->audit('core.upgraded', ['from' => $from, 'to' => $to, 'backup_uuid' => $backupUuid, 'seconds' => $seconds, 'warnings' => count($this->warnings)], $userId, $task);
        $this->succeed($task, ['from' => $from, 'to' => $to, 'backup_uuid' => $backupUuid, 'seconds' => $seconds, 'warnings' => $this->warnings]);
        $run->finish();
    }

    /**
     * The update failed. The files go back when the version before is known to work with what the migrations did;
     * otherwise the site stays closed for a person ({@see UpdateRun::hold()}).
     *
     * @param array<string, mixed>|null $state null while nothing was changed
     */
    private function giveUp(?array $state, CoreUpgradeException $error, string $from, string $to, ?BackgroundTask $task, ?int $userId): CoreUpgradeException
    {
        $run = $this->update;
        if ($state !== null && $run->isPhase(UpdateRun::LIVE)) {
            // Only the cleanup or the paperwork did not end: the site stays open, and {@see self::resume()} ends it.
            $run->leave();

            return $error;
        }
        if ($state !== null && $run->isPhase(UpdateRun::MIGRATING) && $error->errorCode === UpdateBusyException::STILL_WORKING) {
            // The migrations of an attempt before this one are still at work; nothing may be put back under them.
            $run->postpone();

            return $error;
        }
        if ($state !== null && ModuleInstaller::triesAgain($run)) {
            $run->leave();

            return new CoreUpgradeException($error->errorCode, 'The process that ran the migrations stopped without an answer. The site stays closed, and the update is carried on within a minute.', $state['backup_uuid'] ?? null);
        }
        if ($state === null || $this->mayGoBack()) {
            return $this->goBack($state, $error, $from, $to, $task, $userId);
        }
        $this->hold($error, $from, $to, $task, $userId);

        return $error;
    }

    /** Nothing of the new version touched the database yet. One that was taken over had its migrations run before. */
    private function beforeMigrations(): bool
    {
        return $this->update->data('taken_over') !== true && $this->update->isPhase(UpdateRun::STARTED, UpdateRun::PLACING, UpdateRun::PLACED);
    }

    private function mayGoBack(): bool
    {
        if ($this->beforeMigrations() || config('core.module_packages.after_failed_migration', 'hold') === 'reopen') {
            return true;
        }

        // Which migrations ran before it was taken over is not known.
        return $this->update->data('taken_over') !== true && MigrationPlan::oldVersionFits(UpdateMigrateCommand::readResult($this->update->resultFile())['touched'], (array) $this->update->data('pending', []));
    }

    private function hold(CoreUpgradeException $error, string $from, string $to, ?BackgroundTask $task, ?int $userId): void
    {
        $result = UpdateMigrateCommand::readResult($this->update->resultFile());
        $this->update->remember(['failed_migration' => $result['running'], 'failure' => $result['error'] ?? $error->getMessage()]);
        $this->update->hold($error->errorCode);
        logger()->critical('Core update stopped halfway; the site stays closed until a person decides.', ['from' => $from, 'to' => $to, 'code' => $error->errorCode]);
        $this->audit('core.upgrade_held', ['from' => $from, 'to' => $to, 'code' => $error->errorCode], $userId, $task);
        $this->fail($task, $error, true);
    }

    /**
     * Put the old files back, open the site and record the failure.
     *
     * @param array<string, mixed>|null $state null while nothing was changed
     */
    private function goBack(?array $state, CoreUpgradeException $error, string $from, string $to, ?BackgroundTask $task, ?int $userId): CoreUpgradeException
    {
        if ($state !== null) {
            $this->update->goBack($error->errorCode);
            try {
                // Open again since the database was ready: the code changes under it once more.
                $this->update->close(30, 20, true);
                $this->revertState($state);
                $this->update->switched();
            } catch (Throwable) {
                $error = new CoreUpgradeException('CORE_RESTORE_FAILED', 'The upgrade failed and the files could not be put back automatically. Run `./ispa upgrade --restore`.', $error->backupUuid);
                $this->hold($error, $from, $to, $task, $userId);

                return $error;
            }
        }
        CoreRescue::drop($this->base);
        $this->cleanStaging($this->stagingPath($to));
        $this->audit('core.upgrade_failed', ['from' => $from, 'to' => $to, 'code' => $error->errorCode, 'backup_uuid' => $error->backupUuid], $userId, $task);
        $this->fail($task, $error);
        $this->update?->finish();

        return $error;
    }

    /**
     * Put the files of an interrupted or failed upgrade back and clear the state file. An update that died in its last
     * cleanup is not undone: its old folders are half deleted, so the cleanup is finished and nothing is put back.
     *
     * @throws CoreUpgradeException When there is nothing to restore.
     */
    public function restore(): void
    {
        $this->assertCodeDir();
        $state = $this->readState();
        $complete = false;
        if ((UpdateRecord::read($this->base)['kind'] ?? null) === self::RUN_KIND) {
            UpdateRun::decide(UpdateRun::REOPEN, $this->base);
            $run = UpdateRun::resume($this->base)
                ?? throw new CoreUpgradeException(UpdateBusyException::ANOTHER_UPDATE, 'An update of this site is at work; there is nothing to put back.');
            $run->shut();
            $complete = $run->isPhase(UpdateRun::LIVE);
            $this->carryOn($run, $state, true);
            if (UpdateRecord::read($this->base) !== null) {
                throw new CoreUpgradeException('CORE_RESTORE_FAILED', 'The files could not be put back; the site stays closed. See `php artisan cms:update-recover`.');
            }
            if (! $complete) {
                return;
            }
            $state = $this->readState(); // still there when the cleanup did not end
        }
        if ($state !== null && $this->wasComplete($state)) {
            [, $aside] = $this->validFlatState($state);
            (new CoreFileSwapper($this->base))->dropAside($aside);
            $this->clearState($state);
            $this->cleanStaging((string) ($state['staging'] ?? ''));
            $complete = true;
        }
        if ($complete) {
            throw new CoreUpgradeException('CORE_NOTHING_TO_RESTORE', 'The update to '.$this->installed()->version.' was complete and only its last cleanup was missing, which is done now. The site runs that version; nothing was put back.');
        }
        if ($state === null) {
            // A marker without a private state (a kill between the two unlinks, or an old-format file) would keep the
            // admin's restore button on for ever: remove it. unlink() never follows a link.
            @unlink($this->base.'/'.CoreUpgradePreflight::STATE_FILE);

            throw new CoreUpgradeException('CORE_NOTHING_TO_RESTORE', 'There is no interrupted core upgrade to restore.');
        }
        $this->revertState($state);
        $this->cleanStaging((string) ($state['staging'] ?? ''));
    }

    /**
     * Whether an update without a record (an updater up to 2026.12.23) had written its new manifest, the last step
     * before the old folders are deleted. Its repair of the installed version cannot be told apart and counts as not
     * complete. The release layout keeps its previous release whole, so there it can always go back.
     *
     * @param array<string, mixed> $state
     */
    private function wasComplete(array $state): bool
    {
        return ($state['layout'] ?? 'flat') !== 'release' && (($state['done'] ?? false) === true
            || (($state['from'] ?? null) !== ($state['to'] ?? null) && $this->installed()->version === ($state['to'] ?? null)));
    }

    /**
     * Backup uuid and the restore hint of the state file, for the CLI.
     *
     * @return array{from: string, to: string, backup_uuid: ?string}|null
     */
    public function pendingState(): ?array
    {
        $s = $this->readState();

        return $s === null ? null : ['from' => (string) $s['from'], 'to' => (string) $s['to'], 'backup_uuid' => $s['backup_uuid'] ?? null];
    }

    // ---------------------------------------------------------------- internals

    /**
     * Download, verify and unzip into `<staging>/tree`.
     *
     * @return array{0: ReleaseManifest, 1: CoreManifest}
     */
    private function fetch(string $targetVersion, string $staging): array
    {
        $this->cleanStaging($staging);
        $zip = null;
        try {
            $this->privateDir($this->runnerDir(), 'CORE_STAGING');
            $this->privateDir($this->stagingRoot(), 'CORE_STAGING');
            $this->privateDir($staging, 'CORE_STAGING');
            $ticket = $this->source()->ticket($targetVersion);
            $signed = $this->verifier()->verify($ticket['signature_json']);
            // A hub countersign key signs partner module packages only; the core comes from a listed iSPA release key.
            if (in_array($signed->keyId, (array) config('core.module_packages.countersign_key_ids', []), true)
                || ! in_array($signed->keyId, (array) config('core.module_packages.core_package_key_ids', []), true)) {
                throw new CoreUpgradeException('CORE_PACKAGE_KEY', 'A core package must be signed with an iSPA release key.');
            }
            if ($signed->kind !== ReleaseManifest::KIND_CORE || $signed->name !== ReleaseManifest::CORE_NAME || $signed->version !== $targetVersion) {
                throw new CoreUpgradeException('CORE_PACKAGE_MISMATCH', 'The signed manifest is not the core package of version '.$targetVersion.'.');
            }
            $zip = $staging.'/package.zip';
            ($ticket['download'])($signed, $zip);
            ModuleInstaller::checkZip($zip, $signed);
            $this->assertPrivateDir($staging, 'CORE_STAGING');
            $new = (new CorePackageStaging())->extract($zip, $signed, $staging.'/tree');
            if ($new->version !== $targetVersion) {
                throw new CoreUpgradeException('CORE_PACKAGE_MISMATCH', 'core-manifest.json is for version '.$new->version.', not '.$targetVersion.'.');
            }
            @unlink($zip);
            return [$signed, $new];
        } catch (PackageVerificationException $e) {
            throw new CoreUpgradeException($e->errorCode, $e->getMessage());
        }
    }

    /**
     * Refuse (CORE_MODULE_NEEDS_UPDATE) when a module of this site would not run with the staged Core
     * ({@see self::modulesRefusing()}), or when the package ships a `runtime_modules.json` that no longer lists a module
     * that runs from its own update: boot would then fall back to the older package copy on a database the newer copy
     * already migrated. The list does not count on a CI-deployed release: the update never writes the deploy's list
     * ({@see CoreFileSwapper::DEPLOY_OWNED_FILES}; 2026-11-28: a deploy site was refused for a hub module the package's
     * list did not name). Called after the download and before the backup tar and the state file, so nothing is changed.
     *
     * @throws CoreUpgradeException
     */
    private function assertModulesKeepTheirPlace(string $staging, bool $deploy = false): void
    {
        $tree = $this->treeOf($staging);
        $manifest = $this->readJson($tree.'/cms/Core/module.json');
        $core = $manifest['version'] ?? null;
        $shipped = [];
        foreach (glob($tree.'/cms/*', GLOB_ONLYDIR) ?: [] as $dir) {
            // A package copy takes over only where the upgrade writes it; Content and Widget it never writes.
            if (! CoreFileSwapper::isProtected('cms/'.basename($dir))) {
                $shipped[basename($dir)] = $this->readJson($dir.'/module.json')['version'] ?? null;
            }
        }
        $rejected = $this->modulesRefusing(is_string($core) ? $core : null, RuntimePrecedence::apiOf($manifest), $shipped);
        // The package's own runtime_modules.json replaces the site's list: a module it no longer lists falls back too.
        // Not on a deploy release, which keeps its own list.
        $shippedList = ! $deploy && is_file($tree.'/'.RuntimePrecedence::LIST_FILE) ? RuntimePrecedence::readList($tree) : null;
        foreach ($shippedList === null ? [] : RuntimePrecedence::listed($this->base) as $name) {
            if (! in_array($name, $shippedList, true) && $this->keepsRuntimeCopy($name, $shipped)) {
                $rejected[] = $name;
            }
        }
        if ($rejected !== []) {
            $rejected = array_values(array_unique($rejected));
            sort($rejected, SORT_STRING);

            throw new CoreUpgradeException('CORE_MODULE_NEEDS_UPDATE', 'Update these modules first; after this upgrade they would no longer run from their own update: '.implode(', ', $rejected).'.', null, ['modules' => $rejected]);
        }
    }

    /**
     * Modules of this site that would not work with a Core module of $core and API major $api, sorted by name:
     *
     * - one that runs from its own update ({@see RuntimePrecedence}) and does not accept that Core: it would lose its
     *   place to the older release copy, on a database the newer copy already migrated;
     * - one that exists only as an online install, while it is on: it has no copy to fall back to;
     * - one of the release that is on, that the package does not replace, and that works with the Core of today.
     *
     * A package copy at least as new as the runtime one takes over (an upgrade), so such a module is not asked.
     *
     * @param array<string, mixed> $shipped versions of the modules the package would write; before the download, when
     *                                      nobody knows them, {@see self::packagedModules()}
     *
     * @return list<string>
     */
    public function modulesRefusing(?string $core, int $api, array $shipped = []): array
    {
        $accepts = static fn (?string $range): bool => $core !== null && $range !== null && RuntimePrecedence::satisfies($core, $range, $api);
        $rejected = [];
        foreach (RuntimePrecedence::listed($this->base) as $name) {
            if ($this->keepsRuntimeCopy($name, $shipped) && ! $accepts(RuntimePrecedence::runtimeCoreRange($this->base, $name))) {
                $rejected[] = $name;
            }
        }
        foreach ($this->onlineOnlyModules() as $name => $range) {
            if (! $accepts($range)) {
                $rejected[] = $name;
            }
        }
        $installed = $this->readJson($this->base.'/cms/Core/module.json');
        foreach ($core === null ? [] : (glob($this->base.'/cms/*/module.json') ?: []) as $file) {
            $name = basename(dirname($file));
            if ($name === 'Core' || array_key_exists($name, $shipped) || ModuleFacade::find($name)?->isEnabled() === false
                || RuntimePrecedence::decide($this->base, $name)['runtime']) {
                continue;
            }
            $range = ModuleVersionConstraint::constraintFor((array) ($this->readJson($file)['requires'] ?? []), 'Core') ?? '*';
            // What does not fit the Core of today either is not made worse by the update.
            if (! $accepts($range) && RuntimePrecedence::satisfies((string) ($installed['version'] ?? ''), $range, RuntimePrecedence::apiOf($installed))) {
                $rejected[] = $name;
            }
        }
        sort($rejected, SORT_STRING);

        return $rejected;
    }

    /**
     * Release modules that came with the installed Core package, so the next package brings its own copy of them, of a
     * version that is not known yet (null).
     *
     * @return array<string, null>
     */
    public function packagedModules(): array
    {
        $names = [];
        foreach (array_keys(CoreManifest::installed($this->base)?->checked ?? []) as $path) {
            if (preg_match('#^cms/([^/]+)/module\.json$#', (string) $path, $m) === 1 && ! CoreFileSwapper::isProtected('cms/'.$m[1])) {
                $names[$m[1]] = null;
            }
        }

        return $names;
    }

    /**
     * Whether $name runs from its own update now and no package copy that is at least as new takes over.
     *
     * @param array<string, mixed> $shipped
     */
    private function keepsRuntimeCopy(string $name, array $shipped): bool
    {
        $decision = RuntimePrecedence::decide($this->base, $name);

        return $decision['runtime']
            && ! (is_string($shipped[$name] ?? null) && ModuleVersionConstraint::compare($shipped[$name], (string) $decision['runtime_version']) >= 0);
    }

    /**
     * Modules that are on and run from the online folder without a release copy, with the Core range they declare
     * (`*` when they declare none).
     *
     * @return array<string, string>
     */
    private function onlineOnlyModules(): array
    {
        $ranges = [];
        foreach (RuntimeModules::names(RuntimeModules::location($this->base)) as $name) {
            if (is_dir($this->base.'/cms/'.$name) || ModuleFacade::find($name)?->isEnabled() === false) {
                continue;
            }
            $ranges[$name] = RuntimePrecedence::runtimeCoreRange($this->base, $name) ?? '*';
        }

        return $ranges;
    }

    /**
     * A CI-deployed release keeps its own modules and, unless the package needs other PHP packages, its own vendor/.
     * Refuses (before the backup and the state file, nothing changed yet) a package whose Core is older than the
     * release's own copy (CORE_PACKAGE_OLDER: never downgrade a newer deploy). Answers true when the package's
     * composer.lock has packages the release lacks or newer versions of them and Composer can bring them here (owner
     * 2026-12-09: the admin update installs the PHP packages it needs itself, without a CI deploy). When the release
     * runs a newer version of a package (the package's set would downgrade it), the missing packages are added to the
     * site's own lock instead ({@see self::$siteLockAdds}; cms.ispa.io 2026-12-15). Without Composer a missing package
     * refuses with CORE_NEEDS_DEPLOY, and a version difference alone keeps the release's vendor/ as before. Content and
     * Widget are not compared: a Core update never writes them ({@see CoreFileSwapper::HUB_MODULE_PREFIXES}).
     *
     * @throws CoreUpgradeException
     */
    private function deployComposerSync(string $staging, string $targetVersion): bool
    {
        $this->siteLockAdds = [];
        $tree = $this->treeOf($staging);
        $older = [];
        foreach (['Core'] as $name) {
            $site = $this->readJson($this->base.'/cms/'.$name.'/module.json')['version'] ?? null;
            $shipped = $this->readJson($tree.'/cms/'.$name.'/module.json')['version'] ?? null;
            if (is_string($site) && is_string($shipped) && RuntimePrecedence::compareVersions($shipped, $site) < 0) {
                $older[] = $name.' '.$shipped.' < '.$site;
            }
        }
        if ($older !== []) {
            throw new CoreUpgradeException('CORE_PACKAGE_OLDER', 'This site already runs newer code than the core package ('.implode(', ', $older).'); it is updated by its deploy.', null, ['modules' => $older]);
        }

        $needed = self::lockVersions($this->readJson($tree.'/composer.lock'));
        $site = self::lockVersions($this->readJson($this->base.'/composer.lock'));
        $missing = array_keys(array_diff_key($needed, $site));
        $outdated = [];
        $newer = [];
        foreach (array_intersect_key($needed, $site) as $name => $version) {
            $order = self::compareLockVersions($version, $site[$name]);
            if ($order > 0) {
                $outdated[] = $name;
            } elseif ($order < 0) {
                $newer[] = $name;
            }
        }
        if ($missing === [] && $outdated === []) {
            return false;
        }
        sort($missing, SORT_STRING);
        if ($this->composerBinary() === null) {
            if ($missing === []) {
                return false;
            }

            throw $this->needsDeploy($missing, $targetVersion, 'This core version needs PHP packages this site does not have yet ('.implode(', ', array_slice($missing, 0, 10)).') and cannot install them here: Composer is not available to the user running the update; sync the deploy repository and deploy instead.');
        }
        if ($newer === []) {
            return true;
        }
        if ($missing === []) {
            return false;
        }
        $this->siteLockAdds = $missing;

        return true;
    }

    /**
     * Build the package's vendor/ for a CI-deployed release in staging: the site's own packages are resolved into the
     * shipped composer.lock ({@see self::resolveCustomDependencies()}), then `composer install` completes the shipped
     * vendor/ (no scripts, no autoloader: those run in the site after the swap). A lock that would drop a package the
     * site has refuses instead (CORE_NEEDS_DEPLOY): the deploy knows where that package comes from.
     *
     * @throws CoreUpgradeException CORE_NEEDS_DEPLOY, CORE_CUSTOM_DEPS_CONFLICT or CORE_COMPOSER_FAILED; nothing changed.
     */
    private function prepareDeployVendor(CoreManifest $new, string $tree, string $targetVersion): void
    {
        // Some deploys install the dev packages too (seen on a development site, 2026-12-10): its cached provider list then
        // names dev providers, so the sync installs the same way and never drops a dev package either.
        $this->composerDev = ($this->readJson($this->base.'/vendor/composer/installed.json')['dev'] ?? false) === true;
        if ($this->siteLockAdds !== []) {
            $this->addToSiteLock($new, $tree, $targetVersion);
        } else {
            $this->resolveCustomDependencies($new, $tree);
        }
        $lost = array_keys(array_diff_key(
            self::lockVersions($this->readJson($this->base.'/composer.lock'), $this->composerDev),
            self::lockVersions($this->readJson($tree.'/composer.lock'), $this->composerDev),
        ));
        if ($lost !== []) {
            sort($lost, SORT_STRING);

            throw $this->needsDeploy($lost, $targetVersion, 'Installing this core version with Composer would remove PHP packages this site uses ('.implode(', ', array_slice($lost, 0, 10)).'); sync the deploy repository and deploy instead.');
        }
        $install = array_merge([(string) $this->composerBinary(), 'install'], $this->composerDev ? [] : ['--no-dev'], ['--no-interaction', '--no-progress', '--no-scripts', '--no-autoloader']);
        if (($exit = $this->runner()->run($install, $tree, [], true)) !== 0) {
            throw new CoreUpgradeException('CORE_COMPOSER_FAILED', 'Composer could not install the PHP packages of this core version (is the network reachable?); nothing was changed.', null, $this->composerOutput($exit));
        }
    }

    /**
     * The site runs newer PHP packages than the package's lock: start from the site's composer.lock in staging and let
     * Composer add only {@see self::$siteLockAdds} (a partial update: every package the site has stays at its version,
     * new dependencies may be added). When that cannot resolve without changing the site's packages, a deploy is asked.
     *
     * @throws CoreUpgradeException CORE_NEEDS_DEPLOY; nothing changed.
     */
    private function addToSiteLock(CoreManifest $new, string $tree, string $targetVersion): void
    {
        $packages = $this->siteLockAdds;
        $exit = $this->withSiteComposerFiles($new, $tree, function () use ($tree, $packages): int {
            copy($this->base.'/composer.lock', $tree.'/composer.lock');

            return $this->runner()->run(array_merge([$this->composerCommand(), 'update'], $packages, ['--no-install', '--no-interaction', '--no-progress', '--no-scripts']), $tree, [], false);
        });
        if ($exit !== 0) {
            throw $this->needsDeploy($packages, $targetVersion, 'This core version needs PHP packages this site does not have yet ('.implode(', ', array_slice($packages, 0, 10)).'), and Composer cannot add them to the site\'s newer packages without changing those (see the Composer output above); sync the deploy repository and deploy instead.', $this->composerOutput($exit));
        }
    }

    /**
     * Run `$composer` in staging with the site's own module composer.json files copied in and the site's own root
     * requirements merged into the shipped composer.json; the shipped composer.json is put back afterwards (it stays
     * byte-identical to the manifest hash; only the lock keeps the result).
     *
     * @param callable(): int $composer
     */
    private function withSiteComposerFiles(CoreManifest $new, string $tree, callable $composer): int
    {
        foreach (glob($this->base.'/cms/*/composer.json') ?: [] as $file) {
            $relative = 'cms/'.basename(dirname($file)).'/composer.json';
            if (! isset($new->checked[$relative])) {
                @mkdir(dirname($tree.'/'.$relative), 0755, true);
                copy($file, $tree.'/'.$relative);
            }
        }
        $rootFile = $tree.'/composer.json';
        $original = (string) file_get_contents($rootFile);
        $merged = json_decode($original, true) ?: [];
        foreach (array_diff_key($this->requires($this->base.'/composer.json'), $this->requires($rootFile)) as $name => $constraint) {
            $merged['require'][$name] = $constraint;
        }
        file_put_contents($rootFile, json_encode($merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        try {
            return $composer();
        } finally {
            file_put_contents($rootFile, $original);
        }
    }

    /**
     * Exit code and last lines of the Composer run that just failed, as exception details: the log of the cron runner
     * and the CLI show them, the background task never does ({@see self::fail()} copies named keys only).
     *
     * @return array{composer_output: string}
     */
    private function composerOutput(int $exit): array
    {
        return ['composer_output' => trim("exit {$exit}\n".$this->runner()->lastOutput())];
    }

    /**
     * @param list<string> $packages
     * @param array<string, string> $details
     */
    private function needsDeploy(array $packages, string $targetVersion, string $message, array $details = []): CoreUpgradeException
    {
        return new CoreUpgradeException('CORE_NEEDS_DEPLOY', $message, null, [
            'modules' => array_slice($packages, 0, 10), 'to' => $targetVersion, 'lock_sha' => CoreUpgradeRequests::lockHash($this->base),
        ] + $details);
    }

    /**
     * Runtime packages of a composer.lock (with the dev packages when asked): lower-case name => version (null when
     * the lock gives none).
     *
     * @return array<string, ?string>
     */
    private static function lockVersions(array $lock, bool $withDev = false): array
    {
        $out = [];
        foreach (array_merge((array) ($lock['packages'] ?? []), $withDev ? (array) ($lock['packages-dev'] ?? []) : []) as $package) {
            if (is_array($package) && is_string($package['name'] ?? null)) {
                $out[strtolower($package['name'])] = is_string($package['version'] ?? null) ? $package['version'] : null;
            }
        }

        return $out;
    }

    /**
     * Order of two composer.lock versions of one package: >0 when `$shipped` is newer, <0 when the site's is newer
     * (also for versions that do not compare, such as branches: the site's is never replaced on a guess), 0 when equal
     * or unknown.
     */
    private static function compareLockVersions(?string $shipped, ?string $site): int
    {
        if ($shipped === null || $site === null || $shipped === $site) {
            return 0;
        }
        $a = ltrim($shipped, 'vV');
        $b = ltrim($site, 'vV');
        $pattern = '/^\d+(\.\d+)*(-[0-9A-Za-z.]+)?$/';
        if (preg_match($pattern, $a) !== 1 || preg_match($pattern, $b) !== 1) {
            return -1;
        }

        return version_compare($a, $b);
    }

    /** The Composer found by {@see self::composerBinary()} when this run looked for one, else plain `composer`. */
    private function composerCommand(): string
    {
        return is_string($this->composerBinary) ? $this->composerBinary : 'composer';
    }

    /**
     * The Composer command the runner can start (`composer` on the PATH, else the usual global install), or null.
     * A cron line without PATH (the default runner line) does not see /usr/local/bin.
     */
    private function composerBinary(): ?string
    {
        if ($this->composerBinary === false) {
            $this->composerBinary = null;
            foreach (['composer', '/usr/local/bin/composer'] as $candidate) {
                if ($this->runner()->run([$candidate, '--version'], $this->base, [], true) === 0) {
                    $this->composerBinary = $candidate;
                    break;
                }
            }
        }

        return $this->composerBinary;
    }

    /**
     * Names of the site's own packages the shipped lock lacks, sorted and unique: requirements of every
     * `cms/<Module>/composer.json` the new manifest does not list, plus root `require` entries the site added to
     * the shipped composer.json, minus what the shipped composer.lock already holds.
     *
     * @return list<string>
     */
    public function customPackages(CoreManifest $new, string $tree): array
    {
        $names = [];
        foreach (glob($this->base.'/cms/*/composer.json') ?: [] as $file) {
            if (! isset($new->checked['cms/'.basename(dirname($file)).'/composer.json'])) {
                $names = array_merge($names, array_keys($this->requires($file)));
            }
        }
        $names = array_merge($names, array_keys(array_diff_key($this->requires($this->base.'/composer.json'), $this->requires($tree.'/composer.json'))));

        $locked = [];
        foreach ((array) ($this->readJson($tree.'/composer.lock')['packages'] ?? []) as $package) {
            $locked[strtolower((string) ($package['name'] ?? ''))] = true;
        }
        $names = array_values(array_unique(array_filter(array_map('strtolower', $names), static fn (string $n): bool => ! isset($locked[$n]))));
        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * Resolve the site's own packages against the new core in staging, before anything is swapped: copies the
     * site's own module composer.json files and root additions in, then runs a partial `composer update` that only
     * writes the merged composer.lock (no vendor changes). Never falls back to a full update.
     *
     * @throws CoreUpgradeException CORE_CUSTOM_DEPS_CONFLICT when composer cannot resolve them.
     */
    private function resolveCustomDependencies(CoreManifest $new, string $tree): void
    {
        $packages = $this->customPackages($new, $tree);
        if ($packages === []) {
            return; // Only the lock hash differs: nothing to resolve; install runs against the shipped lock.
        }
        $exit = $this->withSiteComposerFiles($new, $tree, fn (): int => $this->runner()->run(array_merge([$this->composerCommand(), 'update'], $packages, ['--with-all-dependencies', '--no-dev', '--no-install', '--no-interaction']), $tree, [], false));
        if ($exit !== 0) {
            throw new CoreUpgradeException('CORE_CUSTOM_DEPS_CONFLICT', 'Composer could not resolve this site\'s own packages against the new core (see the Composer output above). Packages: '.implode(', ', $packages).'.', null, $this->composerOutput($exit));
        }
    }

    /**
     * @return array<string, string> package => constraint (php and extensions left out)
     */
    private function requires(string $composerJson): array
    {
        $require = $this->readJson($composerJson)['require'] ?? [];

        return is_array($require)
            ? array_filter($require, static fn ($c, $n): bool => is_string($n) && is_string($c) && preg_match('#^(php|ext-|lib-|composer)#', $n) !== 1, ARRAY_FILTER_USE_BOTH)
            : [];
    }

    private function stagingPath(string $version): string
    {
        return $this->stagingRoot().'/'.preg_replace('/[^0-9A-Za-z.+-]/', '_', $version);
    }

    private function runnerDir(): string
    {
        return $this->base.'/'.self::RUNNER_DIR;
    }

    private function stagingRoot(): string
    {
        return $this->runnerDir().'/upgrade-staging';
    }

    private function backupsRoot(): string
    {
        return $this->runnerDir().'/upgrade-backups';
    }

    /**
     * Refuse any engine work when the base or the runner folder could be changed by another user
     * ({@see CoreRunnerTick::codeDirShared()}).
     *
     * @throws CoreUpgradeException CORE_CODE_DIR_SHARED
     */
    private function assertCodeDir(): void
    {
        if (CoreRunnerTick::codeDirShared($this->base, CoreRunnerTick::currentUid($this->base) ?? -1)) {
            throw new CoreUpgradeException('CORE_CODE_DIR_SHARED', 'The code folder or '.self::RUNNER_DIR.' is a link, belongs to another user or can be written by group or others; fix the folder permissions first.');
        }
    }

    private function treeOf(string $staging): string
    {
        return $staging.'/tree';
    }

    /**
     * Remove a run's staging folder: only a direct child of `.ispa-runner/upgrade-staging/` (one plain segment, never
     * `.` or `..`) whose parent resolves to the real staging root; nothing when the runner folder or the staging root
     * is a link. A staged link itself is unlinked, never followed.
     */
    private function cleanStaging(string $staging): void
    {
        $root = $this->stagingRoot();
        if ($staging === '' || ! str_starts_with($staging, $root.'/') || (! file_exists($staging) && ! is_link($staging))) {
            return;
        }
        if (is_link($this->runnerDir()) || is_link($root)) {
            return;
        }
        $name = substr($staging, strlen($root) + 1);
        if ($name === '' || $name === '.' || $name === '..' || str_contains($name, '/') || str_contains($name, "\0")) {
            return;
        }
        $realRoot = realpath($root);
        if ($realRoot === false || realpath(dirname($staging)) !== $realRoot) {
            return;
        }
        SafeExtractor::removeTree($staging, $root);
    }

    /**
     * Create a folder only this process can enter (the leaf only; its parent must exist), or check the existing one.
     *
     * A parent may carry default ACLs that grant the web user access to new folders; chmod 0700 right after mkdir
     * also sets the ACL mask, so those inherited entries grant nothing and the web user cannot traverse in.
     *
     * @throws CoreUpgradeException $code when the folder cannot be created or is not private.
     */
    private function privateDir(string $dir, string $code): void
    {
        if (! file_exists($dir) && ! is_link($dir)) {
            if (! @mkdir($dir, 0700)) {
                throw new CoreUpgradeException($code, 'Cannot create a private folder for the upgrade.');
            }
            @chmod($dir, 0700);
        }
        $this->assertPrivateDir($dir, $code);
    }

    /**
     * The folder must be a real folder (not a link, nor under a linked parent), owned by this process and closed to
     * group and others (`mode & 0077 === 0`), so the web user cannot change what the runner reads from it.
     *
     * @throws CoreUpgradeException $code
     */
    private function assertPrivateDir(string $dir, string $code): void
    {
        clearstatcache(true, $dir);
        $stat = @lstat($dir);
        if (is_link(dirname($dir)) || ! CoreRunnerTick::ownedDirectory($dir, CoreRunnerTick::currentUid($this->base))
            || ! is_array($stat) || ($stat['mode'] & 0077) !== 0) {
            throw new CoreUpgradeException($code, 'An upgrade folder is a link, belongs to another user or is open to other users.');
        }
    }

    private function assertPreflight(\Cms\Core\Services\Modules\Install\PreflightResult $result): void
    {
        if (! $result->canInstall()) {
            $first = $result->blocking[0];
            throw new CoreUpgradeException($first['code'], $first['message']);
        }
    }

    private function customDependencies(CoreManifest $installed): bool
    {
        return (new CoreIntegrity())->customDependencies($installed, $this->base);
    }

    /**
     * The `current` symlink that points at this base, or null for a flat install.
     *
     * @return array{link: string, previous: string}|null
     */
    private function releaseLink(): ?array
    {
        return CoreRunnerTick::releaseLink($this->base);
    }

    /**
     * @return list<string>
     */
    private function sharedNames(): array
    {
        $shared = [];
        foreach (['storage', 'runtime', '.env'] as $name) {
            if (file_exists($this->base.'/'.$name) && ! is_link($this->base.'/'.$name)) {
                $shared[] = $name;
            }
        }

        return $shared;
    }

    /**
     * Copy the new installed manifest into place (the last file written, so a failed run keeps the old one).
     */
    private function placeManifest(string $staging, string $root): void
    {
        $source = $this->treeOf($staging).'/'.CoreManifest::FILE;
        $temp = $root.'/'.CoreManifest::FILE.'.core-new';
        copy($source, $temp);
        rename($temp, $root.'/'.CoreManifest::FILE);
    }

    /**
     * The manifest after a deploy-origin upgrade (the last file written): the new version, still origin `deploy`,
     * `checked` = the new package's hashes of the paths the plan may touch here (proven before, or added now), the
     * release's own composer.lock hash, no replaced folders, and `upgraded_from` so the next deploy can refuse an
     * older Core.
     *
     * @param array{write: list<string>} $plan
     */
    private function placeDeployManifest(CoreManifest $installed, CoreManifest $new, array $plan, bool $composerSync, string $from): void
    {
        $written = array_flip($plan['write']);
        $checked = [];
        foreach ($new->checked as $path => $hash) {
            $path = (string) $path;
            if (! CoreFileSwapper::isProtected($path) && ! in_array($path, CoreFileSwapper::DEPLOY_OWNED_FILES, true)
                && (isset($installed->checked[$path]) || isset($written[$path]))) {
                $checked[$path] = $hash;
            }
        }
        // After a Composer sync the release runs the package's composer.lock (plus its own packages).
        $lockSha = $composerSync ? (string) hash_file('sha256', $this->base.'/composer.lock') : $installed->composerLockSha256;
        $manifest = new CoreManifest($new->version, $new->phpMin, $checked, [], $lockSha, CoreManifest::ORIGIN_DEPLOY, $from);
        $json = json_encode($manifest->toArray(date('c')), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        $this->writeAtomic($this->base.'/'.CoreManifest::FILE, $json, 0644);
    }

    private function switchLink(string $link, string $target): void
    {
        $temp = $link.'.core-'.getmypid();
        @unlink($temp);
        symlink($target, $temp);
        rename($temp, $link);
    }

    /**
     * Run migrate, permissions sync, cache clear, the admin config and, when this site built locally, the build.
     *
     * @return list<string> Warnings (non-fatal).
     */
    /**
     * CI-deployed site, after the health check passed: lay the package's admin source over
     * runtime/admin-workspace/admin (the only source a rebuild reads, refreshed until now by deploys alone) and rebuild
     * the admin from it through the deploy script. Best effort: a failure is a warning and the served admin stays.
     *
     * @return list<string> warnings
     */
    private function rebuildDeployAdmin(string $root, string $tree): array
    {
        $warnings = [];
        try {
            (new CoreAdminSourceOverlay())->apply($tree, $root);
        } catch (Throwable $e) {
            $warnings[] = 'The new admin source was not copied ('.$e->getMessage().'); the admin keeps its last deployed source until the next deploy.';
        }
        if (is_file($root.'/.github/deployment/admin-rebuild.sh')) {
            try {
                $built = (new \Cms\Core\Services\Modules\Install\AdminRebuilder(null, $root))->rebuild();
            } catch (Throwable $e) {
                $built = ['ok' => false, 'message' => $e->getMessage()];
            }
            if (($built['ok'] ?? false) !== true) {
                $warnings[] = 'The admin was not rebuilt; rebuild it from Quản lý Module or with the next deploy.';
            }
        }

        return $warnings;
    }

    /**
     * The steps after the swap. The version being installed runs them: the updater is the old code, loaded before the
     * swap, and would skip a step the new version added (demo.ispa.tech 2026-11-28: 2026.11.07 updated to 2026.11.09
     * without its language packs). A package without `cms:core-upgrade-finish` gets this version's steps.
     *
     * `$vendorBuilt`: a CI-deployed release whose whole vendor/ was installed in staging ({@see self::prepareDeployVendor()})
     * only needs its autoloader and the Composer scripts. `composer install` would check the package's composer.lock
     * against the deploy's composer.json, which the update keeps, and refuse as soon as the new core asks for newer
     * packages than the deploy pinned (a deploy site, 2026-12-19: 2026.12.12 ships nesbot/carbon 3.16.0 and
     * predis/predis 3.8 while the deploy's composer.json still said 3.11.4 and ^2.2, so every update rolled back with
     * CORE_COMPOSER_FAILED).
     *
     * @return list<string>
     *
     * @throws CoreUpgradeException
     */
    private function finish(string $root, bool $customDeps, bool $deploy = false, bool $vendorBuilt = false): array
    {
        // Before anything boots the new code: its vendor/ must have the site's own packages.
        if ($customDeps) {
            $step = $vendorBuilt ? 'dump-autoload' : 'install';
            $command = array_merge([$this->composerCommand(), $step], $this->composerDev ? [] : ['--no-dev'], ['--no-interaction']);
            if (($exit = $this->runner()->run($command, $root, [], true)) !== 0) {
                throw new CoreUpgradeException('CORE_COMPOSER_FAILED', "`composer {$step}` failed. Is Composer installed and the network reachable?", null, $this->composerOutput($exit));
            }
            // vendor/ changed: the cached provider and service lists may name classes it no longer has, and the app
            // could not boot to rebuild them (Laravel's own post-autoload-dump clears the same two files).
            foreach (['packages.php', 'services.php'] as $cached) {
                @unlink($root.'/bootstrap/cache/'.$cached);
            }
        }
        // The new code can load from here on, so its own gate answers visitors now ({@see UpdateGate}); it stays closed
        // until the new version's database is ready.
        (new CoreUpdatingPage($root))->hide();
        if (is_file($root.'/'.CoreUpgradeFinisher::COMMAND_FILE)) {
            return $this->finishWithNewVersion($root, $deploy);
        }

        return (new CoreUpgradeFinisher($this->runner()))->run($root, $this->base, $deploy);
    }

    /**
     * Run `cms:core-upgrade-finish` of the new code and read its outcome from a private result file.
     *
     * @return list<string>
     *
     * @throws CoreUpgradeException The new version's failure code (migrations, permissions), or CORE_UPGRADE_FAILED when
     *                              the command left no readable outcome.
     */
    private function finishWithNewVersion(string $root, bool $deploy): array
    {
        $this->privateDir($this->runnerDir(), 'CORE_STATE_INVALID');
        $result = $this->runnerDir().'/finish-result-'.bin2hex(random_bytes(8)).'.json';
        $php = (new PhpExecutableFinder())->find() ?: 'php';
        $exit = $this->runner()->run(
            array_merge([$php, 'artisan', CoreUpgradeFinisher::COMMAND, '--result='.$result], $deploy ? ['--deploy'] : []),
            $root,
            [],
            true,
        );
        $data = is_file($result) && ! is_link($result) ? json_decode((string) file_get_contents($result), true) : null;
        @unlink($result);
        if (! is_array($data) || ! is_bool($data['ok'] ?? null)) {
            throw new CoreUpgradeException('CORE_UPGRADE_FAILED', "The new version's steps after the update did not finish (exit {$exit}).");
        }
        if ($data['ok'] !== true) {
            $code = in_array($data['code'] ?? null, self::FINISH_FAILURE_CODES, true) ? (string) $data['code'] : 'CORE_UPGRADE_FAILED';

            throw new CoreUpgradeException($code, is_string($data['message'] ?? null) ? $data['message'] : 'The steps after the update failed.');
        }

        return array_values(array_filter(
            array_map(static fn (mixed $w): string => is_scalar($w) ? (string) $w : '', (array) ($data['warnings'] ?? [])),
            static fn (string $w): bool => $w !== '',
        ));
    }

    /**
     * Write the trusted state into the runner-only folder (0600), then the web side's marker (0664, no paths).
     *
     * @param array<string, mixed> $state
     */
    private function writeState(array $state): void
    {
        $json = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        foreach ($this->stateBases($state, true) as $base) {
            $this->privateDir($base.'/'.self::RUNNER_DIR, 'CORE_STAGING');
            $this->writeAtomic($base.'/'.CoreUpgradePreflight::PRIVATE_STATE_FILE, $json, 0600);
        }

        $marker = ['format' => 1, 'from' => (string) $state['from'], 'to' => (string) $state['to'], 'started_at' => (string) $state['started_at']];
        $path = $this->base.'/'.CoreUpgradePreflight::STATE_FILE;
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        $this->writeAtomic($path, json_encode($marker, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n", 0664);
    }

    /**
     * Write a file through a random temp name opened with `x` (never follows a link someone planted), then rename.
     *
     * @throws CoreUpgradeException CORE_STAGING
     */
    private function writeAtomic(string $path, string $contents, int $mode): void
    {
        $temp = $path.'.tmp-'.bin2hex(random_bytes(8));
        $handle = @fopen($temp, 'x');
        if ($handle === false) {
            throw new CoreUpgradeException('CORE_STAGING', 'Cannot write the upgrade state file.');
        }
        $written = fwrite($handle, $contents);
        fclose($handle);
        @chmod($temp, $mode);
        if ($written !== strlen($contents) || ! rename($temp, $path)) {
            @unlink($temp);
            throw new CoreUpgradeException('CORE_STAGING', 'Cannot write the upgrade state file.');
        }
    }

    /**
     * The private state (never the web side's marker), trusted only as a regular file owned by this process
     * ({@see CoreRunnerTick::ownedRegularFile()}) in the private runner folder.
     *
     * @throws CoreUpgradeException CORE_STATE_INVALID for a link or a file of another user.
     *
     * @return array<string, mixed>|null
     */
    private function readState(): ?array
    {
        $path = $this->base.'/'.CoreUpgradePreflight::PRIVATE_STATE_FILE;
        if (! file_exists($path) && ! is_link($path)) {
            return null;
        }
        if (! CoreRunnerTick::ownedRegularFile($path, CoreRunnerTick::currentUid($this->base))) {
            throw new CoreUpgradeException('CORE_STATE_INVALID', 'The upgrade state file ('.CoreUpgradePreflight::PRIVATE_STATE_FILE.') is a link or belongs to another user, so it is not trusted. Check it, remove it, then try again.');
        }
        $this->assertPrivateDir($this->runnerDir(), 'CORE_STATE_INVALID');

        return $this->readJson($path) ?: ['from' => '?', 'to' => '?'];
    }

    /**
     * Right before the swap the staging folder must still be private to this process ({@see self::assertPrivateDir()})
     * and its tree a real folder owned by it (each written file is also hashed again while it is copied).
     */
    private function assertOwnStaging(string $staging): void
    {
        $this->assertPrivateDir($staging, 'CORE_STAGING');
        if (! CoreRunnerTick::ownedDirectory($this->treeOf($staging), CoreRunnerTick::currentUid($this->base))) {
            throw new CoreUpgradeException('CORE_STAGING', 'The staging folder is a link or belongs to another user.');
        }
    }

    /**
     * Remove the marker first, then every copy of the private state: a kill in between leaves a private state, which
     * is still restorable, never a lone marker.
     *
     * @param array<string, mixed>|null $state The validated state (release layout: both releases hold a copy).
     */
    private function clearState(?array $state = null): void
    {
        $bases = $this->stateBases($state, false);
        foreach ($bases as $base) {
            @unlink($base.'/'.CoreUpgradePreflight::STATE_FILE);
        }
        foreach ($bases as $base) {
            @unlink($base.'/'.CoreUpgradePreflight::PRIVATE_STATE_FILE);
        }
    }

    /**
     * The release folders that hold a copy of the private state: the running base, and in release layout both
     * releases (the new one only once it exists, when writing). The paths of a read state were validated by
     * {@see self::validReleaseState()} first.
     *
     * @param array<string, mixed>|null $state
     *
     * @return list<string>
     */
    private function stateBases(?array $state, bool $existingOnly): array
    {
        $bases = [$this->base];
        if ($state !== null && ($state['layout'] ?? 'flat') === 'release') {
            foreach ([$state['previous_release'] ?? null, $state['new_release'] ?? null] as $release) {
                if (is_string($release) && $release !== '' && (! $existingOnly || is_dir($release))) {
                    $bases[] = rtrim($release, '/');
                }
            }
        }

        return array_values(array_unique($bases));
    }

    /**
     * @param array<string, mixed> $state
     */
    private function revertState(array $state): void
    {
        if (($state['layout'] ?? 'flat') === 'release') {
            [$previous, $new, $link] = $this->validReleaseState($state);
            if ($link !== '' && is_dir($previous)) {
                $this->switchLink($link, $previous);
            }
            if ($new !== '' && file_exists($new) && realpath($new) !== realpath($previous)) {
                SafeExtractor::removeTree($new, dirname($new));
            }
        } else {
            [$tar, $aside, $added] = $this->validFlatState($state);
            // Hidden only once the old files run again: a revert that fails leaves the page, which ends by itself.
            $page = new CoreUpdatingPage($this->base);
            $page->show();
            try {
                $tar === null || CoreRescue::write($this->base, $tar, $aside, $added);
            } catch (CoreUpgradeException) {
                // Only for the case that this process dies too; a full disk must not keep the old files away.
            }
            (new CoreFileSwapper($this->base))->revert($tar, $aside, $added);
            $this->recacheRestored(($state['deploy'] ?? false) === true);
            CoreRescue::drop($this->base);
            $page->hide();
        }
        $this->clearState($state);
    }

    /**
     * After the files of a failed in-place update went back: bootstrap/cache is never part of the swap, so it still
     * holds what the new code built (cms.ispa.io 2026-12-15: the provider list named a package of the new vendor/ the
     * restored one lacks, and every page answered 500). The two provider lists go first, because a stale one keeps
     * artisan from booting; then the restored code clears the rest and, on a CI-deployed release, caches config and
     * routes again as its deploy did. Best effort: a failing step leaves that cache cleared, never the old files.
     */
    private function recacheRestored(bool $deploy): void
    {
        foreach (['packages.php', 'services.php'] as $cached) {
            @unlink($this->base.'/bootstrap/cache/'.$cached);
        }
        $php = (new PhpExecutableFinder())->find() ?: 'php';
        $artisan = fn (string $command): int => $this->runner()->run([$php, 'artisan', $command], $this->base, [], true);
        foreach (['config:clear', 'route:clear', 'event:clear', 'view:clear'] as $command) {
            $artisan($command);
        }
        if ($deploy) {
            $artisan('config:cache');
            if ($artisan('route:cache') !== 0) {
                $artisan('route:clear');
            }
        }
    }

    /**
     * Release-layout keys of the private state: both releases must be siblings of the base (same parent, one plain
     * name) and the link the `current` link where {@see CoreRunnerTick::releaseLink()} looks, pointing at one of them.
     *
     * @param array<string, mixed> $state
     *
     * @throws CoreUpgradeException CORE_STATE_INVALID
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function validReleaseState(array $state): array
    {
        $invalid = new CoreUpgradeException('CORE_STATE_INVALID', 'The upgrade state file is not valid (release folders), so nothing was put back.');
        $parent = dirname($this->base);
        $sibling = static function (mixed $path) use ($parent): bool {
            if (! is_string($path) || $path === '' || str_contains($path, "\0") || dirname($path) !== $parent) {
                return false;
            }
            $name = basename($path);

            return $name !== '' && $name !== '.' && $name !== '..';
        };
        $previous = $state['previous_release'] ?? null;
        $new = $state['new_release'] ?? null;
        $link = $state['link'] ?? null;
        if (! $sibling($previous) || ! $sibling($new)) {
            throw $invalid;
        }
        // The `current` link beside or above the base (where releaseLink() looks), pointing at one of the two releases:
        // after the switch it points at the new release, so releaseLink() of the old base no longer finds it.
        $targets = array_filter([realpath((string) $previous), realpath((string) $new)]);
        $places = [dirname($this->base).'/current', dirname($this->base, 2).'/current'];
        if (! is_string($link) || ! in_array($link, $places, true) || ! is_link($link) || ! in_array(realpath($link), $targets, true)) {
            throw $invalid;
        }

        return [(string) $previous, (string) $new, (string) $link];
    }

    /**
     * Check every path a flat revert would touch before anything is touched: `added[]` and `aside_planned[]` must be
     * safe relative paths ({@see CoreFileSwapper::isSafeRelative()}), and the tar a regular file owned by this
     * process at `.ispa-runner/upgrade-backups/<run>/files.tar` (`<run>` one checked segment; the path is built here,
     * never read) whose entries are all safe. Every folder from the base to the tar is private to this process (the
     * base is checked by {@see self::assertCodeDir()}), and the same literal path is extracted.
     *
     * @param array<string, mixed> $state
     *
     * @throws CoreUpgradeException CORE_STATE_INVALID
     *
     * @return array{0: ?string, 1: list<array{path: string, old: string}>, 2: list<string>}
     */
    private function validFlatState(array $state): array
    {
        $invalid = static fn (string $why): CoreUpgradeException => new CoreUpgradeException('CORE_STATE_INVALID', 'The upgrade state file is not valid ('.$why.'), so nothing was put back.');
        $added = $state['added'] ?? [];
        $aside = $state['aside_planned'] ?? [];
        if (! is_array($added) || ! is_array($aside)) {
            throw $invalid('lists');
        }
        foreach ($added as $path) {
            if (! CoreFileSwapper::isSafeRelative($path)) {
                throw $invalid('added path');
            }
        }
        foreach ($aside as $item) {
            if (! is_array($item) || ! CoreFileSwapper::isSafeRelative($item['path'] ?? null) || ! CoreFileSwapper::isSafeRelative($item['old'] ?? null)) {
                throw $invalid('replaced folder');
            }
        }

        // The tar path is never taken from a file: always the literal backups path of the run named in the state.
        $run = $state['run'] ?? null;
        $tar = null;
        if ($run !== null) {
            if (! is_string($run) || preg_match('/^[0-9A-Za-z.+-]+$/', $run) !== 1 || $run === '.' || $run === '..') {
                throw $invalid('backup run');
            }
            $candidate = $this->backupsRoot().'/'.$run.'/files.tar';
            if (file_exists($candidate) || is_link($candidate)) {
                $this->assertPrivateDir($this->runnerDir(), 'CORE_STATE_INVALID');
                $this->assertPrivateDir($this->backupsRoot(), 'CORE_STATE_INVALID');
                $this->assertPrivateDir($this->backupsRoot().'/'.$run, 'CORE_STATE_INVALID');
                if (! CoreRunnerTick::ownedRegularFile($candidate, CoreRunnerTick::currentUid($this->base)) || ! CoreFileSwapper::tarIsSafe($candidate)) {
                    throw $invalid('backup');
                }
                $tar = $candidate;
            }
        }

        return [$tar, array_values(array_map(static fn (array $i): array => ['path' => (string) $i['path'], 'old' => (string) $i['old']], $aside)), array_values(array_map('strval', $added))];
    }

    /**
     * @return array<string, mixed>
     */
    private function readJson(string $path): array
    {
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($data) ? $data : [];
    }

    private function wrap(Throwable $e, ?string $backupUuid): CoreUpgradeException
    {
        return new CoreUpgradeException('CORE_UPGRADE_FAILED', 'The upgrade failed: '.class_basename($e).': '.mb_substr($e->getMessage(), 0, 400), $backupUuid);
    }

    // ---------------------------------------------------------------- recording

    /** Prefix of the admin translation key of each progress step (the task bar translates it). */
    public const STEP_KEY_PREFIX = 'text.background_tasks.step.core_upgrade.';

    /**
     * Record a progress step as the translation key `text.background_tasks.step.core_upgrade.<step>`, so the task bar
     * shows it in the admin's language.
     */
    private function progress(?BackgroundTask $task, int $percent, string $step): void
    {
        if ($task !== null) {
            $this->recorder()->progress($task, $percent, self::STEP_KEY_PREFIX . $step);
        }
    }

    /**
     * @param array<string, mixed> $result
     */
    private function succeed(?BackgroundTask $task, array $result): void
    {
        if ($task !== null) {
            $this->recorder()->succeed($task, $result);
        }
    }

    private function fail(?BackgroundTask $task, CoreUpgradeException $e, bool $held = false): void
    {
        if ($task !== null) {
            // The task bar shows the message, so it is a translation key; the CLI prints the exception itself.
            $params = ['code' => $e->errorCode];
            $modules = $e->details['modules'] ?? null;
            if (is_array($modules) && $modules !== []) {
                // Message params hold scalars only, so the list is stored as one line.
                $params['modules'] = implode(', ', array_map('strval', $modules));
            }
            // A CORE_NEEDS_DEPLOY refusal keeps the version and the site's composer.lock hash, so the admin preflight
            // refuses the same version again before any backup until a deploy changes the lock (CoreUpgradeRequests::deployRefusal).
            foreach (['to', 'lock_sha'] as $key) {
                if (is_string($e->details[$key] ?? null)) {
                    $params[$key] = $e->details[$key];
                }
            }
            $this->recorder()->fail($task, $held ? CoreUpgradeRequests::HELD_KEY : CoreUpgradeRequests::failureMessage($e->errorCode), $params);
        }
    }

    /**
     * The audit row names the background task of the update as its target (a record); an update run without a task
     * (the CLI) names no row of it. The target type is always a model class: the admin activity list loads it.
     *
     * @param array<string, mixed> $changed
     */
    private function audit(string $action, array $changed, ?int $userId, ?BackgroundTask $task = null): void
    {
        try {
            event(new AuditLogEvent($action, $changed, BackgroundTask::class, (int) ($task?->id ?? 0), null, null, (int) ($userId ?? 0)));
        } catch (Throwable) {
            // Best effort: an audit failure never changes the upgrade result.
        }
    }

    private function preflightService(): CoreUpgradePreflight
    {
        return $this->preflightService ?? new CoreUpgradePreflight($this->base);
    }

    private function source(): CorePackageSource
    {
        return $this->source ?? app(CorePackageSource::class);
    }

    private function verifier(): PackageVerifier
    {
        return $this->verifier ?? new PackageVerifier();
    }

    private function backupGate(): BackupGate
    {
        return $this->backupGate ?? app(BackupGate::class);
    }

    /**
     * Refuse before the backup when this process cannot write the backup folders (the staging folder and the
     * built-in local destination): with the code owner as runner and the web user owning storage/, that happens when
     * the ACLs from INSTALL.md are missing. The message names the fix; nothing has changed yet.
     *
     * @throws CoreUpgradeException CORE_BACKUP_NOT_WRITABLE
     */
    private function assertBackupWritable(): void
    {
        $blocked = CoreUpgradePreflight::unwritableBackupDirs();
        if ($blocked !== []) {
            $user = function_exists('posix_getpwuid') && function_exists('posix_geteuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? 'the code owner') : 'the code owner';
            throw new CoreUpgradeException('CORE_BACKUP_NOT_WRITABLE', 'The upgrade cannot write the backup folders ('.implode(', ', $blocked).') as '.$user.', so nothing was changed. '
                .'Give the web server user and the code owner access to storage/ (INSTALL.md, upgrade runner: setfacl -R -m u:'.$user.':rwX storage; setfacl -R -d -m u:'.$user.':rwX storage), '
                .'or start the upgrade from the admin, where the site takes the backup itself.');
        }
    }

    private function runner(): ProcessRunner
    {
        return $this->runner ?? app(ProcessRunner::class);
    }

    private function health(): CoreHealthCheck
    {
        return $this->health ?? app(CoreHealthCheck::class);
    }

    /**
     * Check the updated site from a new PHP process of the version just installed (`cms:core-health`).
     *
     * The updater's own process keeps the providers, bindings and classes of the old version, so a check run there can
     * fail a healthy update (cms.ispa.io 2026-12-15: the new layout composer asked for `site.tokens`, which only the new
     * ViewServiceProvider binds) or pass a broken one. A version without the command gets the check in this process.
     *
     * @return list<string> One line per failing probe; empty when healthy.
     */
    private function checkHealth(string $root): array
    {
        if (! is_file($root.'/'.CoreHealthCheck::COMMAND_FILE)) {
            return $this->checkHealthIsolated();
        }
        $this->privateDir($this->runnerDir(), 'CORE_STATE_INVALID');
        $result = $this->runnerDir().'/health-result-'.bin2hex(random_bytes(8)).'.json';
        $php = (new PhpExecutableFinder())->find() ?: 'php';
        $exit = $this->runner()->run([$php, 'artisan', CoreHealthCheck::COMMAND, '--result='.$result], $root, [], true);
        $data = is_file($result) && ! is_link($result) ? json_decode((string) file_get_contents($result), true) : null;
        @unlink($result);
        if (! is_array($data) || ! is_bool($data['ok'] ?? null)) {
            return ["the new version did not start (exit {$exit})"];
        }
        if ($data['ok'] === true) {
            return [];
        }
        $failures = array_values(array_filter(
            array_map(static fn (mixed $f): string => is_scalar($f) ? (string) $f : '', (array) ($data['failures'] ?? [])),
            static fn (string $f): bool => $f !== '',
        ));

        return $failures !== [] ? $failures : ["the health check failed (exit {$exit})"];
    }

    /**
     * The check inside this process, for an installed version without `cms:core-health`.
     *
     * @return list<string>
     */
    private function checkHealthIsolated(): array
    {
        return self::healthWithPrivateViews($this->health());
    }

    /**
     * Run the health check with Blade compiling into a private temporary folder.
     *
     * The check runs in this (runner) process, which is the code owner, while the web server compiles views as
     * another user into the shared folder. Blade touch()es a compiled view whose source is as new as it, and only the
     * file owner may set its time, so either side failed on the other's files: the check answered 500 and the update
     * rolled back on a CI-deployed site. Kept here (not in CoreHealthCheck) because this class is already loaded when
     * the swap replaces the check's file. Only the compiler's output folder is switched, on the live compiler: the view
     * factory and the compiler are kept, so the view namespaces and Blade directives the providers registered stay
     * (forgetting those singletons left the `default` theme namespace undefined and the check answered 500). The
     * resolved blade engine is dropped so it does not reuse the compiled-path cache of the shared folder.
     *
     * Static so `cms:core-health` runs the same isolation in the new version's own process.
     *
     * @return list<string>
     */
    public static function healthWithPrivateViews(CoreHealthCheck $check): array
    {
        $shared = config('view.compiled');
        $dir = sys_get_temp_dir().'/ispa-core-health-views-'.bin2hex(random_bytes(6));
        @mkdir($dir, 0700, true);
        $target = is_dir($dir) ? $dir : $shared;
        $compiler = app()->bound('blade.compiler') ? app('blade.compiler') : null;
        $setPath = \Closure::bind(static function (object $compiler, string $path): ?string {
            $old = $compiler->cachePath ?? null;
            $compiler->cachePath = $path;

            return $old;
        }, null, \Illuminate\View\Compilers\Compiler::class);
        $dropEngine = static function (): void {
            if (app()->resolved('view')) {
                app('view')->getEngineResolver()->forget('blade');
            }
        };
        config(['view.compiled' => $target]);
        $previous = $compiler instanceof \Illuminate\View\Compilers\Compiler ? $setPath($compiler, (string) $target) : null;
        $dropEngine();
        try {
            return $check->check();
        } finally {
            config(['view.compiled' => $shared]);
            if ($compiler instanceof \Illuminate\View\Compilers\Compiler && $previous !== null) {
                $setPath($compiler, $previous);
            }
            $dropEngine();
            if (is_dir($dir)) {
                (new \Illuminate\Filesystem\Filesystem())->deleteDirectory($dir);
            }
        }
    }

    private function recorder(): BackgroundTaskRecorder
    {
        return $this->recorder ?? app(BackgroundTaskRecorder::class);
    }
}
