<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

namespace Cms\Core\Services\Modules\Install;

use App\Jobs\Modules\RefreshRuntimeCachesJob;
use App\Models\User;
use App\Support\Modules\ArtisanSubprocess;
use App\Support\Modules\DatabaseActivator;
use App\Support\Modules\ModuleStatusService;
use App\Support\Modules\RuntimeModules;
use App\Support\Modules\RuntimePrecedence;
use App\Support\Updates\UpdateBusyException;
use App\Support\Updates\UpdateGate;
use App\Support\Updates\UpdateRecord;
use App\Support\Updates\UpdateRun;
use Closure;
use Cms\Core\Console\Commands\ModuleInstallCommandRunCommand;
use Cms\Core\Console\Commands\UpdateMigrateCommand;
use Cms\Core\Events\AuditLogEvent;
use Cms\Core\Models\BackgroundTask;
use Cms\Core\Models\Backup\Backup;
use Cms\Core\Models\ModuleInstall;
use Cms\Core\Services\BackgroundTasks\BackgroundTaskRecorder;
use Cms\Core\Services\Backup\BackupGate;
use Cms\Core\Services\Backup\BackupRequiredException;
use Cms\Core\Services\Modules\Packages\PackageVerificationException;
use Cms\Core\Services\Modules\Packages\PackageVerifier;
use Cms\Core\Services\Modules\Packages\ReleaseManifest;
use Cms\Core\Services\Modules\Packages\RuntimeAssets;
use Cms\Core\Services\Modules\Packages\RuntimePlacement;
use Cms\Core\Services\Modules\Packages\SafeExtractor;
use Cms\Core\Services\Platform\HubCredentials;
use Cms\Core\Services\Platform\PlatformHubClient;
use Cms\Core\Services\Platform\PlatformHubException;
use Cms\Core\Services\Platform\PlatformSignature;
use Cms\Core\Services\Scheduler\SchedulerHeartbeat;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Nwidart\Modules\Facades\Module as ModuleFacade;
use RuntimeException;
use Throwable;

/**
 * Installs, upgrades or removes one runtime module of the site.
 *
 * Steps, each recorded on the install row (`status`, `step_message`) and on its background task:
 *  1. backing_up  — BackupGate::ensure('pre_install'); a failure stops before anything is downloaded. Skipped when the
 * person who started the install chose so (`backup_skipped`,): no dump runs, `backup_uuid`
 *                   stays null and audit `module.install_backup_skipped` names the module, version and requester; failure
 *                   messages then point at the site's own (scheduled) backups instead of a pre-install one.
 * 2. downloading — offline upload (`source = upload`,): read the zip and signature JSON the upload endpoint
 *                   staged in `<runtime-modules>/.staging/<install uuid>/` ({@see self::stageUpload()}), verify the
 *                   signature and check name and version; no hub request. Hub install: ask the hub for a download ticket, verify the ticket's signature JSON with PackageVerifier (so the
 *                   byte cap comes from a signed manifest), check name and version equal the request, then stream the
 *                   zip to `<runtime-modules>/.staging/<install uuid>/package.zip`, cut off at the manifest `zip_size`.
 * A premium download may be a per-grant copy: the ticket then names its `licensee`
 *                   zip hash and size, and those replace the manifest's zip facts in the cap and the checks below.
 * Partner gate, right after the manifest is verified and before any download: a package
 *                  signed with a hub countersign key, or a row the preflight marked as a partner module
 *                  (`third_party_publisher`), needs `third_party_confirmed_at` on the row or an earlier succeeded,
 *                  confirmed install from the same publisher; else MODULE_THIRD_PARTY_CONFIRMATION_REQUIRED.
 * 3. verifying — the signed manifest's package facts first ({@see InstallPreflight::packageBlocking},:
 *                   MODULE_ADMIN_PACKAGE_MISSING, MODULE_THEME_COUPLED; a hub install has no manifest at preflight
 *                   time); zip size and sha256 equal the manifest; SafeExtractor unpacks into the staging folder;
 * RuntimeModules::validate checks the unpacked module (Core and Game* names refused, F1),
 *                   its `frontend-build/` folder included
 *                   (allowlisted files only, the Vite manifest the signed `frontend` names, every file it names); the
 *                   signed module.json `install.artisan` list must hold only `cms:<module-kebab>:<name>` commands
 *                   without arguments ({@see self::installCommands()}), else MODULE_RUNTIME_INVALID.
 *  4. placing     — the files go beside the live ones, where nothing loads them. First install: RuntimePlacement::place,
 * the module is switched off. Upgrade: the new version folder under `.versions`, the link
 *                   still on the old one, and a candidate view ({@see ModuleCandidate}) through which only this
 *                   update's own child processes see the new version. A signed manifest with `frontend` has its assets
 * published to RuntimeAssets `<Name>/<version>/`, next to those of the old version.
 *  5. migrating   — M7.7: before any request, worker, scheduler or agent can run the new code. {@see MigrationPlan} says
 *                   what the pending migrations do to the live version. Only when one of an upgrade is not known to be
 *                   harmless is the site closed ({@see UpdateRun::close()}); a first install never closes it, because no
 *                   live code changes. `cms:update-migrate <Name>` runs and verifies them in a child process.
 *  6. syncing     — `cms:modules-sync <Name> --skip-translations` and the module's `install.artisan` commands in their
 * declared order (; each re-checked against the namespace rule just before it runs, and run
 * through `cms:module-install-command`, which refuses a name not registered exactly, F2), only
 *                   while the module is switched on: a switched-off module is synced when it is switched on.
 *  7. switching   — the link moves to the new version, the stored version follows, a first install is switched on through
 *                   ModuleStatusService; requests wait for these milliseconds, workers restart, caches are rebuilt.
 *  8. finishing   — with the site open: `cms:translation-sync <Name>`, `cms:translation-generate --public-only` (only the
 *                   admin language packs; the code tree stays read-only), and for a signed manifest with `custom_code` the
 *                   admin rebuild ({@see AdminRebuilder}; a failure only adds a warning, the Webmaster can retry).
 *                   Audit `module.installed` / `module.upgraded`, status `succeeded`, older versions removed.
 *
 * Failure: before step 5 touched the database everything goes back and the old version was live all the time. After it,
 * the old version stays or comes back when every migration that ran is known to fit it; otherwise the site is held closed
 * for a person ({@see UpdateRun::hold()}, audit `module.install_held`). A dead process is carried on from its record by
 * {@see self::resume()}: back before the migrations, forward from then on.
 *
 * Handover: an upgrade of a release module listed in the project's `runtime_modules.json`. With no runtime
 * copy yet, the old version is the release copy's, which stays untouched as the fallback. RuntimeModules::validate skips
 * its release-name rule for it, and RuntimePrecedence must prefer the new copy (else MODULE_HANDOVER_NOT_PREFERRED).
 * Uninstall (`kind = uninstall`,): handed to {@see ModuleUninstaller}.
 * Any failure before the enable step sets status `failed` with its error code, fails the background task and removes
 * the staging folder.
 *
 * Hub contract (site side; the hub side is):
 *  - Ticket: `POST /api/v2/public/platform/download-tickets` through PlatformHubClient (HMAC-signed request, signed
 *    response verified by the client), body `{"name": "Foo", "version": "2026.1.0"}`. Answer (top level JSON object):
 *    `{"download_url": "https://<hub host>/api/v2/public/platform/downloads/<token>", "expires_at": "<ISO-8601>",
 *      "signature_json": "<the package sig.json document: {key_id, signature, manifest}>"}`.
 *    The catalog (ModuleCatalog) does not carry zip size, hash or signature; they come from the signed manifest inside
 *    `signature_json` (fields `zip_size`, `zip_sha256`, `key_id`).
 * Buyer mark: the request also sends `"licensee": true` (older hubs ignore it). For a premium package
 *    the hub may then answer `"licensee": {"zip_sha256": "<64 hex>", "zip_size": <int>}`: the download is a per-grant
 *    copy with `<Name>/LICENSEE.json` and `<Name>/LICENSEE.sig` added. Its size may exceed the manifest `zip_size` by
 *    at most LICENSEE_EXTRA_BYTES; the zip is checked against these signed ticket values, and SafeExtractor still
 *    checks every signed file and accepts the two extra files only for a `premium` module.json.
 *  - Download: `GET <download_url>` signed the same way as every PlatformHubClient request (headers X-Ispa-Domain,
 *    X-Ispa-Timestamp, X-Ispa-Nonce, X-Ispa-Signature; the domain secret is never sent), redirects not followed.
 *    The scheme, host and port of `download_url` must equal the configured hub URL. The body is the zip
 *    (`Content-Length` optional); it carries no response signature because the Ed25519 manifest binds the zip hash.
 */
class ModuleInstaller
{
    /** Hub path of the download ticket request. */
    public const TICKET_PATH = '/api/v2/public/platform/download-tickets';

    /** Staging folder under the runtime modules folder. */
    public const STAGING_FOLDER = '.staging';

    /** File names of an uploaded package inside its install staging folder (also the hub download target). */
    public const UPLOAD_ZIP = 'package.zip';
    public const UPLOAD_SIGNATURE = 'signature.json';

    public const ERROR_NO_RUNTIME_FOLDER = 'MODULE_INSTALL_NO_RUNTIME_FOLDER';
    public const ERROR_HUB = 'MODULE_INSTALL_HUB_UNAVAILABLE';
    public const ERROR_TICKET = 'MODULE_INSTALL_TICKET_INVALID';
    public const ERROR_DOWNLOAD_HOST = 'MODULE_DOWNLOAD_HOST_REFUSED';
    public const ERROR_DOWNLOAD_FAILED = 'MODULE_DOWNLOAD_FAILED';
    public const ERROR_DOWNLOAD_TOO_LARGE = 'MODULE_DOWNLOAD_TOO_LARGE';
    public const ERROR_PACKAGE_MISMATCH = 'MODULE_PACKAGE_MISMATCH';
    public const ERROR_RUNTIME_INVALID = 'MODULE_RUNTIME_INVALID';
    public const ERROR_STAGING = 'MODULE_INSTALL_STAGING';
    public const ERROR_UNEXPECTED = 'MODULE_INSTALL_FAILED';
    public const ERROR_ENABLE = 'MODULE_INSTALL_ENABLE_FAILED';
    public const ERROR_MIGRATE = 'MODULE_INSTALL_MIGRATE_FAILED';
    public const ERROR_ACTIVATION = 'MODULE_INSTALL_ACTIVATION_FAILED';
    public const ERROR_UPGRADE_NOT_INSTALLED = 'MODULE_UPGRADE_NOT_INSTALLED';
    public const ERROR_UPGRADE_PLACE = 'MODULE_UPGRADE_PLACE_FAILED';
    public const ERROR_HANDOVER_NOT_PREFERRED = 'MODULE_HANDOVER_NOT_PREFERRED';
    public const ERROR_ASSETS_PUBLISH = RuntimeAssets::PUBLISH_FAILED;
    public const ERROR_INSTALL_COMMAND = 'MODULE_INSTALL_COMMAND_FAILED';
    public const ERROR_THIRD_PARTY_UNCONFIRMED = InstallPreflight::THIRD_PARTY_CONFIRMATION_REQUIRED;

    /** The process that ran this stopped before anything of the site was changed for good. */
    public const ERROR_INTERRUPTED = 'MODULE_INSTALL_INTERRUPTED';

    /** The site has to be closed for this update, and nothing would open it again if the update died. */
    public const ERROR_NO_SCHEDULER = 'SITE_UPDATE_NO_SCHEDULER';

    /** Warning: the new version is live, but its permissions, settings or texts were not all brought up to date. */
    public const WARN_SYNC_INCOMPLETE = 'MODULE_SYNC_INCOMPLETE';

    /** Kind of the update record ({@see UpdateRun}) of an install or upgrade. */
    public const RUN_KIND = 'module';

    /** Most bytes a per-grant premium copy may add to the signed zip (two small licensee files and their headers). */
    public const LICENSEE_EXTRA_BYTES = 65536;

    /** Most `install.artisan` commands one module may declare. */
    public const MAX_INSTALL_COMMANDS = 20;

    /** Folder of the previous module version kept by an upgrade, inside the runtime modules folder. */
    public const PREVIOUS_FOLDER = '.previous';

    /** @deprecated No longer added: the install now runs the admin rebuild and warns with its own codes. */
    public const WARN_ADMIN_BUILD_PENDING = 'MODULE_ADMIN_BUILD_PENDING';

    /** Seconds allowed for each sync or translation command. */
    private const STEP_TIMEOUT = 300;

    private const CHUNK = 65536;

    private readonly PackageVerifier $verifier;

    private readonly SafeExtractor $extractor;

    private readonly RuntimePlacement $placement;

    private readonly ?DatabaseActivator $activator;

    /** @var (Closure(): PlatformHubClient)|null */
    private readonly ?Closure $clientFactory;

    /** @var (Closure(ModuleInstall, ReleaseManifest, BackgroundTask, string): void)|null */
    private readonly ?Closure $enableStep;

    private readonly ModuleStatusService $statuses;

    private readonly ArtisanSubprocess $artisan;

    private readonly AdminRebuilder $adminRebuilder;

    /** Files published by the current run's front-end assets; null when the package has none. */
    private ?int $assetFiles = null;

    /** @var list<string> `install.artisan` commands of the package being installed, validated at the verifying step. */
    private array $installCommands = [];

    /**
     * Every optional collaborator exists so tests can fake the environment.
     *
     * @param BackupGate                     $backupGate         safety backup before any download
     * @param BackgroundTaskRecorder         $recorder           background task progress
     * @param PackageVerifier|null           $verifier           signature check (default: trusted keys from config)
     * @param SafeExtractor|null             $extractor          safe unzip (default limits from config)
     * @param RuntimePlacement|null          $placement          atomic placement
     * @param DatabaseActivator|null         $activator          module status store (default: built from the container)
     * @param (callable(): PlatformHubClient)|null $clientFactory hub client builder (default: from config)
     * @param (callable(ModuleInstall, ReleaseManifest, BackgroundTask, string): void)|null $enableStep step after
     * placement (default: {@see self::enable}); implements enabling
     * @param string|null                    $releaseModulesPath release modules folder (default: config modules.paths.modules)
     * @param ModuleStatusService|null       $statuses           module status write path (enable, disable on failure)
     * @param ArtisanSubprocess|null         $artisan            fresh-process artisan runner for migrate, sync and caches
     * @param AdminRebuilder|null            $adminRebuilder     admin build runner for modules with custom admin code
     */
    public function __construct(
        private readonly BackupGate $backupGate,
        private readonly BackgroundTaskRecorder $recorder,
        ?PackageVerifier $verifier = null,
        ?SafeExtractor $extractor = null,
        ?RuntimePlacement $placement = null,
        ?DatabaseActivator $activator = null,
        ?callable $clientFactory = null,
        ?callable $enableStep = null,
        private readonly ?string $releaseModulesPath = null,
        ?ModuleStatusService $statuses = null,
        ?ArtisanSubprocess $artisan = null,
        ?AdminRebuilder $adminRebuilder = null,
    ) {
        $this->verifier = $verifier ?? new PackageVerifier();
        $this->extractor = $extractor ?? new SafeExtractor();
        $this->placement = $placement ?? new RuntimePlacement();
        $this->activator = $activator;
        $this->clientFactory = $clientFactory !== null ? Closure::fromCallable($clientFactory) : null;
        $this->enableStep = $enableStep !== null ? Closure::fromCallable($enableStep) : null;
        $this->statuses = $statuses ?? new ModuleStatusService();
        $this->artisan = $artisan ?? new ArtisanSubprocess();
        $this->adminRebuilder = $adminRebuilder ?? new AdminRebuilder($this->artisan);
    }

    /**
     * Run the install up to placement and the enable step. Never throws: failures are recorded on the row and task.
     */
    public function run(ModuleInstall $install): void
    {
        if ($install->isUninstall()) {
            // the same queued job runs an uninstall row; it shares this installer's collaborators.
            $this->uninstaller()->run($install);

            return;
        }

        $task = $this->task($install);
        $install->forceFill(['started_at' => $install->started_at ?? Carbon::now(), 'error_code' => null])->save();
        $this->assetFiles = null;
        $this->installCommands = [];
        // A long-lived worker memoises precedence decisions; this run reads the folders again.
        RuntimePrecedence::forget();

        $runtimeRoot = RuntimeModules::path();
        $stagingRoot = $runtimeRoot !== null ? $runtimeRoot . DIRECTORY_SEPARATOR . self::STAGING_FOLDER : null;
        $staging = $stagingRoot !== null ? $stagingRoot . DIRECTORY_SEPARATOR . $install->uuid : null;
        $run = null;
        $manifest = null;

        try {
            if ($runtimeRoot === null || $staging === null || $stagingRoot === null) {
                throw new PackageVerificationException(self::ERROR_NO_RUNTIME_FOLDER, 'runtime modules folder is missing');
            }
            // One update of a site at a time, whoever started it. From here on another process can finish or undo this one.
            $run = UpdateRun::begin(self::RUN_KIND, $install->name, null, $install->version, ['install' => $install->uuid]);

            // 1. Safety backup, unless the person skipped it. The task is not passed on: the backup runner would close
            //    it as its own.
            if ($install->backup_skipped) {
                $this->skipBackup($install);
            } else {
                $this->step($install, $task, ModuleInstall::STATUS_BACKING_UP, 5, 'Taking a safety backup of the database.');
                $backup = $this->backupGate->ensure(Backup::REASON_PRE_INSTALL, $install->requested_by);
                $install->forceFill(['backup_uuid' => $backup->uuid])->save();
            }

            // 2. Signed manifest and package: the staged upload, or ticket + capped download from the hub.
            $uploaded = $install->source === ModuleInstall::SOURCE_UPLOAD;
            $this->step($install, $task, ModuleInstall::STATUS_DOWNLOADING, 20, $uploaded ? 'Reading the uploaded module package.' : 'Downloading the module package.');
            $ticket = $uploaded ? null : $this->ticket($install);
            $sigJson = $ticket !== null ? $ticket['signature_json'] : $this->stagedSignature($staging);
            $manifest = $this->verifier->verify($sigJson);
            if ($manifest->name !== $install->name || $manifest->version !== $install->version) {
                throw new PackageVerificationException(self::ERROR_PACKAGE_MISMATCH, 'signed manifest names another module or version');
            }
            $install->forceFill(['zip_sha256' => $manifest->zipSha256, 'key_id' => $manifest->keyId])->save();
            // a partner package never runs without the explicit confirmation, whichever path queued it.
            $this->assertThirdPartyConfirmed($install, $manifest);
            $zipPath = $staging . DIRECTORY_SEPARATOR . self::UPLOAD_ZIP;
            $copy = $ticket['licensee'] ?? null;
            if ($copy !== null && $copy['zip_size'] > $manifest->zipSize + self::LICENSEE_EXTRA_BYTES) {
                throw new PackageVerificationException(self::ERROR_TICKET, 'licensed package copy is far larger than the signed package');
            }
            if ($ticket !== null) {
                self::prepareStaging($stagingRoot, $staging);
                $this->download($ticket['download_url'], $zipPath, $copy['zip_size'] ?? $manifest->zipSize);
                // Whoever carries this install on after a crash verifies the signed manifest again.
                if (@file_put_contents($staging . DIRECTORY_SEPARATOR . self::UPLOAD_SIGNATURE, $sigJson) === false) {
                    throw new PackageVerificationException(self::ERROR_STAGING, 'cannot store the package signature');
                }
            }

            // 3. Hash and size, safe unzip, module rules.
            $this->step($install, $task, ModuleInstall::STATUS_VERIFYING, 45, 'Verifying the module package.');
            // A signed core or website template package is never placed as a module.
            if ($manifest->kind !== ReleaseManifest::KIND_MODULE) {
                throw new PackageVerificationException(self::ERROR_PACKAGE_MISMATCH, 'signed package is a ' . $manifest->kind . ' package, not a module');
            }
            $refused = InstallPreflight::packageBlocking($manifest);
            if ($refused !== []) {
                Log::warning('Module install refused a package this site can not run.', ['install' => $install->uuid, 'codes' => array_column($refused, 'code')]);
                throw new PackageVerificationException((string) $refused[0]['code'], 'the package needs what this site does not provide');
            }
            self::checkZip($zipPath, $manifest, $copy);
            $moduleDir = $this->extractor->extract($zipPath, $manifest, $staging . DIRECTORY_SEPARATOR . 'unpacked', $copy);
            $errors = RuntimeModules::validate($moduleDir, $manifest->name, $this->releasePath(), $manifest->frontend['entries'] ?? [], $install->isUpgrade() && $this->isHandover($manifest->name));
            if ($errors !== []) {
                Log::warning('Module install refused an invalid runtime module.', ['install' => $install->uuid, 'errors' => $errors]);
                throw new PackageVerificationException(self::ERROR_RUNTIME_INVALID, 'module does not follow the runtime module rules');
            }
            $this->installCommands = self::installCommands($moduleDir, $manifest->name);
            $this->assertStillFits($manifest, $moduleDir, $install->isUpgrade());

            // 4. Placement and the installed version (the new status row starts disabled).
            $this->step($install, $task, ModuleInstall::STATUS_PLACING, 60, $manifest->frontend !== null
                ? 'Placing the module files and publishing its front-end assets.'
                : 'Placing the module files.');
            $folder = $install->isUpgrade()
                ? $this->placeUpgrade($run, $install, $manifest, $moduleDir, $runtimeRoot)
                : $this->placeInstall($run, $manifest, $moduleDir, $runtimeRoot, $sigJson);
            $install->forceFill(['step_message' => 'Module files placed.'])->save();
            $this->recorder->progress($task, 65, 'text.background_tasks.step.module_install.placed');

            if ($this->enableStep !== null && ! $install->isUpgrade()) {
                ($this->enableStep)($install, $manifest, $task, $folder);
                $this->closeAfterPlacement($install->refresh(), $task->refresh(), $manifest);
                $run->finish();

                return;
            }

            // 5. Migrate and sync beside the live version, then switch.
            $plan = MigrationPlan::of($folder, ! $this->isPartner($install, $manifest));
            $run->remember(['pending' => $plan->pending]);
            // A first install replaces no code: what runs now runs on afterwards, and the module stays off until its
            // tables are there. Only a new version can need the old one to stop.
            if ($install->isUpgrade() && $plan->needsClosedSite()) {
                $this->closeSite($run, $install, $task);
            }
            $this->carryOn($run, $install, $manifest, $task);
        } catch (Throwable $e) {
            $this->giveUp($run, $install, $manifest, $task, $e);
        } finally {
            $this->letGo($run, $staging, $stagingRoot);
        }
    }

    /**
     * Carry on an install or upgrade whose process died, from the step its record names. Before the database was
     * touched there is nothing worth saving, so the site goes back to how it was; from then on the way is forward.
     *
     * @param bool $reopen a person chose to go back to the version before, although migrations of the new one ran
     */
    public function resume(UpdateRun $run, bool $reopen = false): void
    {
        $runtimeRoot = RuntimeModules::path();
        $stagingRoot = $runtimeRoot !== null ? $runtimeRoot . DIRECTORY_SEPARATOR . self::STAGING_FOLDER : null;
        $install = ModuleInstall::query()->where('uuid', (string) $run->data('install'))->first();
        $staging = $stagingRoot !== null && $install !== null ? $stagingRoot . DIRECTORY_SEPARATOR . $install->uuid : null;
        if ($install === null || $staging === null) {
            // The row went with a restored database, for instance. The files are all that is left to put right.
            $this->undoFiles($run);
            $run->finish();

            return;
        }

        if (! $install->isUnfinished()) {
            // Closed already: the process died between that and removing the record, or somebody closed the row by hand.
            $run->isPhase(UpdateRun::LIVE) ? $this->cleanFiles($run) : $this->undoFiles($run);
            $run->finish();
            $this->letGo($run, $staging, $stagingRoot);

            return;
        }

        $task = $this->task($install);
        $this->assetFiles = is_int($run->data('asset_files')) ? $run->data('asset_files') : null;
        RuntimePrecedence::forget();
        $manifest = null;
        try {
            $back = $run->goingBack();
            if ($back !== null || $run->isPhase(UpdateRun::STARTED, UpdateRun::PLACING, UpdateRun::PLACED) || ($reopen && ! $run->isPhase(UpdateRun::LIVE))) {
                $this->undo($run, $install, $task, $back ?? ($reopen ? (string) ($run->record()['held_code'] ?? self::ERROR_INTERRUPTED) : self::ERROR_INTERRUPTED));

                return;
            }
            $manifest = $this->verifier->verify($this->stagedSignature($staging));
            if ($manifest->name !== $install->name || $manifest->version !== $install->version) {
                throw new PackageVerificationException(self::ERROR_PACKAGE_MISMATCH, 'signed manifest names another module or version');
            }
            $this->installCommands = self::installCommands($this->placedFolder($run), $manifest->name);
            $this->carryOn($run, $install, $manifest, $task);
        } catch (Throwable $e) {
            $this->giveUp($run, $install, $manifest, $task, $e);
        } finally {
            $this->letGo($run, $staging, $stagingRoot);
        }
    }

    /**
     * Whether the record of an unfinished update names this install, so {@see self::resume()} will end it.
     */
    public static function isCarriedOn(ModuleInstall $install): bool
    {
        $record = UpdateRecord::read();

        return in_array($record['kind'] ?? '', [self::RUN_KIND, ModuleUninstaller::RUN_KIND], true) && ($record['data']['install'] ?? null) === $install->uuid;
    }

    /**
     * The uninstall runner (kind `uninstall`), built from this installer's collaborators.
     */
    public function uninstaller(): ModuleUninstaller
    {
        return new ModuleUninstaller(
            $this->backupGate,
            $this->recorder,
            new ModuleCatalog(null, $this->releaseModulesPath),
            $this->statuses,
            $this->artisan,
            $this->adminRebuilder,
            $this->activator,
            $this->releaseModulesPath,
        );
    }

    /**
     * The site as it is now, not as it was when the install was asked for: what the module needs is there, and the
     * modules that use it work with the API major its unpacked module.json offers (the signed manifest does not name
     * it). Nothing is placed yet, so a refusal here changes nothing.
     */
    private function assertStillFits(ReleaseManifest $manifest, string $moduleDir, bool $upgrade): void
    {
        $preflight = new InstallPreflight(new ModuleCatalog(null, $this->releasePath()));
        $unmet = $preflight->unmetRequirements($manifest->requires);
        if ($unmet !== []) {
            Log::warning('Module install refused: its requirements are not met.', ['module' => $manifest->name, 'version' => $manifest->version, 'unmet' => $unmet]);
            throw new PackageVerificationException(InstallPreflight::REQUIRES_UNMET, 'required modules are missing, off or of another version');
        }
        $pins = $upgrade
            ? $preflight->dependentsPinning($manifest->name, $manifest->version, RuntimePrecedence::apiOf(json_decode((string) @file_get_contents($moduleDir . '/module.json'), true)))
            : [];
        if ($pins !== []) {
            Log::warning('Module install refused: installed modules do not work with this version.', ['module' => $manifest->name, 'version' => $manifest->version, 'dependents' => $pins]);
            throw new PackageVerificationException(InstallPreflight::DEPENDENT_PINS_VERSION, 'installed modules need another version of this module');
        }
    }

    /**
     * Refuse a partner package that this install row does not carry the explicit confirmation for.
     *
     * A package signed with a hub countersign key is a partner package even when the row was recorded as iSPA's
     * (a hub without publisher data, or a module whose listing was not live). Such a row has no publisher key, so it
     * needs its own confirmation.
     *
     * @throws PackageVerificationException MODULE_THIRD_PARTY_CONFIRMATION_REQUIRED
     */
    private function assertThirdPartyConfirmed(ModuleInstall $install, ReleaseManifest $manifest): void
    {
        $countersigned = in_array($manifest->keyId, InstallPreflight::countersignKeyIds(), true);
        if (! $countersigned && $install->third_party_publisher === null) {
            return;
        }
        if ($install->third_party_confirmed_at !== null || InstallPreflight::confirmedBefore($install->third_party_publisher)) {
            return;
        }

        Log::warning('Module install refused a partner package that was not confirmed.', ['install' => $install->uuid, 'module' => $install->name]);
        throw new PackageVerificationException(self::ERROR_THIRD_PARTY_UNCONFIRMED, 'the module is published by a partner and its install was not confirmed');
    }

    /**
     * Audit fields of a partner install; empty for an iSPA module, so its audit entries keep their shape.
     *
     * @return array<string, mixed>
     */
    private function thirdPartyAudit(ModuleInstall $install): array
    {
        if ($install->third_party_publisher === null) {
            return [];
        }

        return [
            'third_party_publisher' => $install->third_party_publisher,
            'third_party_confirmed' => $install->third_party_confirmed_at !== null,
        ];
    }

    /**
     * Record a failure on the row and its task (used by run() and by the job after a worker kill or timeout).
     */
    public function markFailed(ModuleInstall $install, string $code, ?BackgroundTask $task = null): void
    {
        $status = $install->status;
        $install->forceFill([
            'status' => ModuleInstall::STATUS_FAILED,
            'error_code' => mb_substr($code, 0, 100),
            'step_message' => mb_substr('Install failed while ' . str_replace('_', ' ', $status) . ' (' . $code . ').', 0, 500),
            'finished_at' => Carbon::now(),
        ])->save();

        $task ??= $this->findTask($install);
        if ($task !== null && in_array($task->status, [BackgroundTask::STATUS_QUEUED, BackgroundTask::STATUS_RUNNING], true)) {
            $this->recorder->fail($task, 'text.background_tasks.step.module_install.failed', ['code' => $code]);
        }

        Log::warning('Module install failed.', ['install' => $install->uuid, 'module' => $install->name, 'code' => $code]);
    }

    /**
     * Stage an uploaded package for an install: create `<runtime>/.staging/<install uuid>/` (0700) and copy the zip
     * and the signature JSON into it (0600). The folder is removed again on failure.
     *
     * @throws PackageVerificationException MODULE_INSTALL_NO_RUNTIME_FOLDER or MODULE_INSTALL_STAGING
     */
    public static function stageUpload(string $installUuid, string $zipSource, string $signatureSource): void
    {
        $runtimeRoot = RuntimeModules::path();
        if ($runtimeRoot === null) {
            throw new PackageVerificationException(self::ERROR_NO_RUNTIME_FOLDER, 'runtime modules folder is missing');
        }
        $stagingRoot = $runtimeRoot . DIRECTORY_SEPARATOR . self::STAGING_FOLDER;
        $staging = $stagingRoot . DIRECTORY_SEPARATOR . $installUuid;

        self::prepareStaging($stagingRoot, $staging);
        foreach ([self::UPLOAD_ZIP => $zipSource, self::UPLOAD_SIGNATURE => $signatureSource] as $file => $source) {
            $target = $staging . DIRECTORY_SEPARATOR . $file;
            if (! @copy($source, $target)) {
                SafeExtractor::removeTree($staging, $stagingRoot);
                throw new PackageVerificationException(self::ERROR_STAGING, 'cannot store the uploaded package');
            }
            @chmod($target, 0600);
        }
    }

    /**
     * Zip size and sha256 must equal the signed manifest, or the per-grant copy the signed ticket names.
     *
     * @param array{zip_sha256: string, zip_size: int}|null $copy
     *
     * @throws PackageVerificationException MODULE_PACKAGE_MISMATCH
     */
    public static function checkZip(string $zipPath, ReleaseManifest $manifest, ?array $copy = null): void
    {
        clearstatcache(true, $zipPath);
        $size = @filesize($zipPath);
        $hash = @hash_file('sha256', $zipPath);
        $expectedSize = $copy['zip_size'] ?? $manifest->zipSize;
        $expectedHash = $copy['zip_sha256'] ?? $manifest->zipSha256;
        if ($size !== $expectedSize || $hash === false || ! hash_equals($expectedHash, $hash)) {
            throw new PackageVerificationException(self::ERROR_PACKAGE_MISMATCH, 'package zip size or hash differs from the signed manifest');
        }
    }

    /**
     * Remove the staging folder of an install, when the runtime folder exists.
     */
    public function cleanStaging(ModuleInstall $install): void
    {
        $runtimeRoot = RuntimeModules::path();
        if ($runtimeRoot !== null) {
            $stagingRoot = $runtimeRoot . DIRECTORY_SEPARATOR . self::STAGING_FOLDER;
            SafeExtractor::removeTree($stagingRoot . DIRECTORY_SEPARATOR . $install->uuid, $stagingRoot);
        }
    }

    /**
     * First install: place the files, switched off. Nothing of the site loads them before {@see self::carryOn()}.
     *
     * @return string the version folder
     */
    private function placeInstall(UpdateRun $run, ReleaseManifest $manifest, string $moduleDir, string $runtimeRoot, string $sigJson): string
    {
        $runtime = rtrim($runtimeRoot, '/');
        $folder = $runtime . '/' . RuntimePlacement::VERSIONS_FOLDER . '/' . $manifest->name . '-' . $manifest->version;
        $run->phase(UpdateRun::PLACING, [
            'folder' => $folder,
            // Only what this install made may be removed when it dies halfway.
            'fresh' => @lstat($folder) === false && @lstat($runtime . '/' . $manifest->name) === false,
        ]);
        $placed = $this->placement->place($moduleDir, $manifest, $runtimeRoot);
        $this->publishInstallAssets($manifest, $placed, $runtimeRoot);
        $this->activator()->setVersion($manifest->name, $manifest->version);
        // Keep the signed hashes for the integrity report (best effort, information only).
        ModuleIntegrity::record($runtimeRoot, $manifest->name, $sigJson);
        $run->phase(UpdateRun::PLACED, ['asset_files' => $this->assetFiles]);

        return $placed;
    }

    /**
     * Upgrade: put the new version beside the live one ({@see ModuleCandidate}). The site goes on with the old one.
     *
     * @return string the new version folder
     *
     * @throws PackageVerificationException MODULE_UPGRADE_NOT_INSTALLED, MODULE_DOWNGRADE, MODULE_SAME_VERSION,
     *                                      MODULE_HANDOVER_NOT_PREFERRED, MODULE_ASSETS_PUBLISH_FAILED or
     *                                      MODULE_UPGRADE_PLACE_FAILED
     */
    private function placeUpgrade(UpdateRun $run, ModuleInstall $install, ReleaseManifest $manifest, string $moduleDir, string $runtimeRoot): string
    {
        $name = $manifest->name;
        $live = rtrim($runtimeRoot, '/') . '/' . $name;
        $handover = $this->isHandover($name);
        $releaseVersion = $handover ? $this->folderVersion($this->releasePath() . '/' . $name) : null;
        if ($handover && ($releaseVersion === null || ModuleVersionConstraint::compare($manifest->version, $releaseVersion) <= 0)) {
            throw new PackageVerificationException(InstallPreflight::DOWNGRADE, 'package is not newer than the release copy');
        }
        $installed = @lstat($live) !== false;
        $oldVersion = $installed && is_dir($live) ? $this->folderVersion($live) : ($handover && ! $installed ? $releaseVersion : null);
        if ($oldVersion === null) {
            throw new PackageVerificationException(self::ERROR_UPGRADE_NOT_INSTALLED, 'module is not installed in the runtime folder, or its version can not be read');
        }
        $order = ModuleVersionConstraint::compare($manifest->version, $oldVersion);
        if ($order <= 0) {
            throw new PackageVerificationException($order === 0 ? InstallPreflight::SAME_VERSION : InstallPreflight::DOWNGRADE, 'package is not newer than the installed module');
        }

        $candidate = ModuleCandidate::describe($manifest, $runtimeRoot, $oldVersion, $installed ? null : $releaseVersion, (string) $run->record()['id']);
        $run->phase(UpdateRun::PLACING, ['candidate' => $candidate]);
        $this->assetFiles = ModuleCandidate::place($candidate, $moduleDir);
        if ($handover) {
            ModuleCandidate::assertPreferred($candidate, dirname($this->releasePath()));
        }
        $install->forceFill(['previous_version' => $candidate['old_version']])->save();
        $run->phase(UpdateRun::PLACED, ['asset_files' => $this->assetFiles]);

        return ModuleCandidate::newFolder($candidate);
    }

    /**
     * Close the site for migrations the live version cannot run beside. Refused when nothing would open it again: a
     * dead updater is picked up by the scheduler.
     *
     * @throws PackageVerificationException SITE_UPDATE_NO_SCHEDULER
     * @throws UpdateBusyException
     */
    private function closeSite(UpdateRun $run, ModuleInstall $install, BackgroundTask $task): void
    {
        if (! app(SchedulerHeartbeat::class)->isFresh()) {
            throw new PackageVerificationException(self::ERROR_NO_SCHEDULER, 'the site can only be closed for an update while its scheduler runs');
        }
        $install->forceFill(['step_message' => 'Waiting for running work to end, then closing the site for the migrations.'])->save();
        $this->recorder->progress($task, 70, 'text.background_tasks.step.module_install.closing');
        $run->close();
    }

    /**
     * From placed files to a finished install or upgrade. Every step can be repeated, and the record says where to
     * start, so this is also what {@see self::resume()} runs.
     *
     * The live site keeps running the version it had (or, for a first install, no such module) until the database is
     * verified; only then {@see self::switchLive()} changes the code, behind a gate that lets requests wait.
     */
    private function carryOn(UpdateRun $run, ModuleInstall $install, ReleaseManifest $manifest, BackgroundTask $task): void
    {
        $candidate = $run->data('candidate');
        $enabled = $candidate === null || $this->activator()->hasStatus($manifest->name, true);

        if ($run->isPhase(UpdateRun::PLACED, UpdateRun::MIGRATING)) {
            $this->step($install, $task, ModuleInstall::STATUS_MIGRATING, 75, $candidate === null ? 'Running the module migrations.' : 'Running the new module migrations.');
            $run->phase(UpdateRun::MIGRATING);
            $this->failingAs(self::ERROR_MIGRATE, fn () => $this->migrate($run, $manifest));
            $run->phase(UpdateRun::MIGRATED);
        }

        if ($run->isPhase(UpdateRun::MIGRATED)) {
            $this->recorder->progress($task, 85, 'text.background_tasks.step.module_install.syncing');
            try {
                $this->beside($run, fn () => $this->sync($manifest->name, $enabled));
            } catch (PackageVerificationException $e) {
                if ($this->oldVersionFits($run)) {
                    throw $e;
                }
                // The database fits the new version and not the old one, so staying here would be the worse choice.
                $run->remember(['sync_failed' => $e->errorCode]);
            }
            $run->phase(UpdateRun::SYNCED);
        }

        if ($run->isPhase(UpdateRun::SYNCED)) {
            if ($candidate === null) {
                $this->step($install, $task, ModuleInstall::STATUS_ENABLING, 90, 'Enabling the module.');
            }
            $this->switchLive($run, $install, $manifest);
        }

        $this->recorder->progress($task, 92, 'text.background_tasks.step.module_install.refreshing');
        try {
            (new RefreshRuntimeCachesJob())->handle($this->artisan, app(Kernel::class));
        } catch (Throwable $e) {
            Log::warning('Module install: cache refresh did not finish.', ['install' => $install->uuid, 'exception' => $e::class]);
        }
        $run->open();

        $this->complete($run, $install, $manifest, $task, $enabled);
        $run->finish();

        // Best effort: tell the platform hub what runs here now. Never fails the install.
        try {
            Artisan::call('cms:platform-report');
        } catch (Throwable $e) {
            Log::warning('Module install: platform status report failed.', ['install' => $install->uuid, 'exception' => $e::class]);
        }
    }

    /**
     * Run the migrations in a process that sees the new version, and believe only the database about the outcome.
     *
     * @throws UpdateBusyException when migrations of an earlier attempt are still at work
     */
    private function migrate(UpdateRun $run, ReleaseManifest $manifest): void
    {
        // A migration that is cut off leaves a change nobody knows the state of, so this process gets no deadline from
        // here on; when it is killed anyway, its child and the database finish and the next attempt waits for them.
        if (function_exists('pcntl_alarm')) {
            pcntl_alarm(0);
        }
        $this->beside($run, function () use ($run, $manifest): void {
            $result = $this->artisanStep([
                UpdateMigrateCommand::NAME, $manifest->name, '--expect=' . $manifest->version, '--result=' . $run->resultFile(),
            ], 0, [UpdateGate::EXIT_REFUSED]);
            if ($result === UpdateGate::EXIT_REFUSED) {
                throw new UpdateBusyException(UpdateBusyException::STILL_WORKING, 'The migrations of an earlier attempt are still running.');
            }
        });
    }

    /**
     * Permissions, settings, the module's own commands and texts. A module that is switched off is not booted, so
     * `cms:modules-sync` refuses it and its commands are not registered; switching it on runs them.
     */
    private function sync(string $name, bool $enabled): void
    {
        if ($enabled) {
            $this->failingAs(self::ERROR_ACTIVATION, fn () => $this->artisanStep(['cms:modules-sync', $name, '--skip-translations'], self::STEP_TIMEOUT));
            $this->failingAs(self::ERROR_INSTALL_COMMAND, fn () => $this->runInstallCommands($name));
        }
        $this->failingAs(self::ERROR_ACTIVATION, function () use ($name): void {
            $this->artisanStep(['cms:translation-sync', $name], self::STEP_TIMEOUT);
            $this->artisanStep(['cms:translation-generate', '--public-only'], self::STEP_TIMEOUT);
        });
    }

    /**
     * Run $work with child processes that see the new version while the site does not.
     */
    private function beside(UpdateRun $run, Closure $work): void
    {
        $candidate = $run->data('candidate');
        if ($candidate !== null) {
            $environment = ModuleCandidate::environment($candidate);
        } else {
            $cache = (string) RuntimeModules::path() . '/' . self::STAGING_FOLDER . '/' . $run->data('install') . '/cache';
            if (! is_dir($cache) && ! @mkdir($cache, 0700, true)) {
                throw new PackageVerificationException(self::ERROR_STAGING, 'cannot create a cache folder for the install');
            }
            $environment = ModuleCandidate::enabledEnvironment((string) $run->record()['name'], $cache);
        }
        $this->artisan->setExtraEnvironment($environment);
        try {
            $work();
        } finally {
            $this->artisan->setExtraEnvironment([]);
        }
    }

    /**
     * Make the new code live: the one moment in which the site changes versions.
     */
    private function switchLive(UpdateRun $run, ModuleInstall $install, ReleaseManifest $manifest): void
    {
        $candidate = $run->data('candidate');
        $run->activating();
        $this->failingAs(self::ERROR_ENABLE, function () use ($candidate, $install, $manifest): void {
            // The worker's nwidart list predates the placement: rescan it.
            ModuleFacade::resetModules();
            if ($candidate === null) {
                $this->statuses->change($manifest->name, true, $this->requester($install), 'install', false);

                return;
            }
            ModuleCandidate::activate($candidate);
            $this->activator()->setVersion($manifest->name, $manifest->version);
            RuntimePrecedence::forget();
            ModuleFacade::resetModules();
        });
        $run->switched();
        $run->phase(UpdateRun::LIVE);
    }

    /**
     * After the switch: rebuild the admin, clean up, and say so in the row, its task and the audit log. Nothing here
     * can bring the old version back, so nothing here fails the install.
     */
    private function complete(UpdateRun $run, ModuleInstall $install, ReleaseManifest $manifest, BackgroundTask $task, bool $enabled): void
    {
        $candidate = $run->data('candidate');
        $warnings = array_values(array_filter(is_array($install->warnings) ? $install->warnings : [],
            static fn (mixed $w): bool => ! is_array($w) || ! in_array($w['code'] ?? null, [self::WARN_SYNC_INCOMPLETE, AdminRebuilder::ERROR_FAILED, AdminRebuilder::ERROR_NOT_DEPLOYED], true)));
        if ($run->data('sync_failed') !== null) {
            $warnings[] = [
                'code' => self::WARN_SYNC_INCOMPLETE,
                'message' => 'The new version is running, but its permissions, settings or texts could not all be brought up to date. Switch the module off and on again to repeat that step.',
                'details' => [(string) $run->data('sync_failed')],
            ];
        }
        if ($manifest->customCode) {
            $this->step($install, $task, ModuleInstall::STATUS_BUILDING_ADMIN, 95, 'Rebuilding the admin.');
            try {
                $built = $this->adminRebuilder->rebuild();
            } catch (Throwable $e) {
                Log::warning('Module install: admin rebuild threw.', ['install' => $install->uuid, 'exception' => $e::class]);
                $built = ['ok' => false, 'errorCode' => AdminRebuilder::ERROR_FAILED];
            }
            if (! $built['ok']) {
                $warnings[] = [
                    'code' => ($built['errorCode'] ?? null) === AdminRebuilder::ERROR_NOT_DEPLOYED ? AdminRebuilder::ERROR_NOT_DEPLOYED : AdminRebuilder::ERROR_FAILED,
                    'message' => 'The module is ' . ($candidate === null ? 'installed' : 'upgraded') . ', but the admin could not be rebuilt. A Webmaster can retry the admin rebuild before its screens appear.',
                    'details' => [],
                ];
            }
        }
        if ($candidate !== null) {
            $runtimeRoot = $candidate['runtime'];
            // Keep the signed hashes for the integrity report (best effort, information only).
            try {
                ModuleIntegrity::record($runtimeRoot, $manifest->name, $this->stagedSignature($runtimeRoot . '/' . self::STAGING_FOLDER . '/' . $install->uuid));
            } catch (Throwable $e) {
                Log::warning('Module upgrade: the integrity record was not written.', ['install' => $install->uuid, 'exception' => $e::class]);
            }
        }
        $this->cleanFiles($run);

        // Together, so an attempt that repeats this step does not report it twice.
        DB::transaction(function () use ($candidate, $install, $manifest, $warnings, $enabled): void {
            event(new AuditLogEvent($candidate === null ? 'module.installed' : 'module.upgraded', [
                'name' => $manifest->name,
                'version' => $manifest->version,
            ] + ($candidate === null ? [] : ['previous_version' => $candidate['old_version']]) + $this->auditFacts($install) + $this->assetAudit() + $this->thirdPartyAudit($install),
                ModuleInstall::class, (int) $install->id, null, null, (int) ($install->requested_by ?? 0)));

            $install->forceFill([
                'status' => ModuleInstall::STATUS_SUCCEEDED,
                'step_message' => $candidate === null
                    ? 'Module installed and enabled.'
                    : ($enabled ? 'Module upgraded.' : 'Module upgraded. It is still switched off; its data is synced when it is switched on.'),
                'warnings' => $warnings,
                'error_code' => null,
                'finished_at' => Carbon::now(),
            ])->save();
        });

        if (in_array($task->status, [BackgroundTask::STATUS_QUEUED, BackgroundTask::STATUS_RUNNING], true)) {
            $this->recorder->succeed($task, [
                'install_uuid' => $install->uuid,
                'name' => $manifest->name,
                'version' => $manifest->version,
            ] + ($candidate === null ? ['enabled' => true] : ['previous_version' => $candidate['old_version']]) + [
                'placed' => true,
                'backup_uuid' => $install->backup_uuid,
                'warnings' => array_values(array_filter(array_map(
                    static fn (mixed $w): ?string => is_array($w) && is_string($w['code'] ?? null) ? $w['code'] : null,
                    $warnings,
                ))),
            ]);
        }
    }

    /**
     * A step failed. Whatever the database allows decides what happens: go back, or keep the site closed and ask.
     */
    private function giveUp(?UpdateRun $run, ModuleInstall $install, ?ReleaseManifest $manifest, BackgroundTask $task, Throwable $e): void
    {
        $code = $this->codeOf($e);
        if ($run === null) {
            $this->markFailed($install, $code, $task);

            return;
        }
        if ($e instanceof UpdateBusyException && $run->isPhase(UpdateRun::MIGRATING)) {
            // An attempt before this one is not over yet: not a failure, and nothing may be undone under it.
            $run->postpone();

            return;
        }
        if (self::triesAgain($run)) {
            Log::warning('Module install: the migrating process stopped without an answer; the scheduler tries again.', ['install' => $install->uuid, 'attempt' => $run->record()['attempts']]);
            $run->leave();

            return;
        }
        if ($run->isPhase(UpdateRun::LIVE)) {
            // The new version runs; only the paperwork is missing. The record stays, and the next attempt finishes it.
            Log::error('Module install: the new version is live, but its record could not be closed yet.', ['install' => $install->uuid, 'code' => $code]);
            $run->open();
            $run->leave();

            return;
        }
        if (! $this->oldVersionFits($run) && config('core.module_packages.after_failed_migration', 'hold') !== 'reopen') {
            $this->hold($run, $install, $task, $code);

            return;
        }
        $this->undo($run, $install, $task, $code);
    }

    /**
     * The migrating process was killed, and the site is closed with a scheduler that carries on: the same as when the
     * updater itself had been killed, so it gets the same {@see UpdateRun::MAX_ATTEMPTS} before a person is asked.
     */
    public static function triesAgain(UpdateRun $run): bool
    {
        return $run->isPhase(UpdateRun::MIGRATING) && $run->gate() === UpdateRecord::GATE_CLOSED
            && UpdateMigrateCommand::died($run->resultFile()) && app(SchedulerHeartbeat::class)->isFresh();
    }

    /**
     * Neither version is known to fit the database: keep the site closed for a person ({@see UpdateGate::HELD_PATHS}).
     */
    private function hold(UpdateRun $run, ModuleInstall $install, BackgroundTask $task, string $code): void
    {
        $result = UpdateMigrateCommand::readResult($run->resultFile());
        $run->remember(['failed_migration' => $result['running'], 'failure' => $result['error']]);
        $run->hold($code);
        Log::critical('Module install stopped halfway through its migrations; the site stays closed until a person decides.', ['install' => $install->uuid, 'module' => $install->name, 'code' => $code]);

        $install->forceFill([
            'error_code' => mb_substr($code, 0, 100),
            'step_message' => mb_substr('Stopped while migrating (' . $code . ')' . ($result['running'] !== null ? ' at ' . $result['running'] : '')
                . '. The site stays closed: neither version is known to fit the database as it is now. Try again, or go back to the version before.', 0, 500),
        ])->save();
        $this->recorder->progress($task, 80, 'text.background_tasks.step.module_install.held');
        event(new AuditLogEvent('module.install_held', ['name' => $install->name, 'version' => $install->version, 'error_code' => $code]
            + $this->auditFacts($install), ModuleInstall::class, (int) $install->id, null, null, (int) ($install->requested_by ?? 0)));
    }

    /**
     * Put the site back to how it was before the install or upgrade, open it, and fail the row, its task and the audit.
     */
    private function undo(UpdateRun $run, ModuleInstall $install, BackgroundTask $task, string $code): void
    {
        $candidate = $run->data('candidate');
        $placed = ! $run->isPhase(UpdateRun::STARTED, UpdateRun::PLACING);
        $run->goBack($code);
        $this->undoFiles($run);
        try {
            $status = str_replace('_', ' ', $install->status);
            if (! $placed) {
                $this->markFailed($install, $code, $task);

                return;
            }

            $install->forceFill([
                'status' => ModuleInstall::STATUS_FAILED,
                'error_code' => mb_substr($code, 0, 100),
                'step_message' => mb_substr($candidate !== null
                    ? 'Upgrade failed while ' . $status . ' (' . $code . '). The previous version ' . $candidate['old_version'] . ' stayed in use and the module state is unchanged. ' . $this->restoreHint($install, 'upgrade')
                    : 'Install failed while ' . $status . ' (' . $code . '). The module stays switched off; its files stay in place. ' . $this->restoreHint($install, 'install'), 0, 500),
                'finished_at' => Carbon::now(),
            ])->save();

            if (in_array($task->status, [BackgroundTask::STATUS_QUEUED, BackgroundTask::STATUS_RUNNING], true)) {
                $this->recorder->fail($task, 'text.background_tasks.step.module_install.' . match (true) {
                    $candidate !== null => 'failed',
                    (bool) $install->backup_skipped => 'failed_disabled_no_backup',
                    default => 'failed_disabled',
                }, ['code' => $code] + ($candidate !== null ? [] : ['backup' => (string) $install->backup_uuid]));
            }

            event(new AuditLogEvent($candidate !== null ? 'module.upgrade_failed' : 'module.install_failed', [
                'name' => $install->name,
                'version' => $install->version,
            ] + ($candidate === null ? [] : ['previous_version' => $candidate['old_version']]) + ['error_code' => $code] + $this->auditFacts($install),
                ModuleInstall::class, (int) $install->id, null, null, (int) ($install->requested_by ?? 0)));
            Log::warning('Module install failed.', ['install' => $install->uuid, 'module' => $install->name, 'code' => $code]);
        } finally {
            // Whatever could not be written down, the site runs its old code on a database that fits it.
            $run->finish();
        }
    }

    /** Older versions go only once the new one is live. */
    private function cleanFiles(UpdateRun $run): void
    {
        $candidate = $run->data('candidate');
        if ($candidate !== null) {
            ModuleCandidate::clean($candidate);
        }
    }

    /**
     * Drop the files of an update that did not become live. A first install that was fully placed keeps them, switched
     * off, as it always did; one that died while placing leaves nothing.
     */
    private function undoFiles(UpdateRun $run): void
    {
        $candidate = $run->data('candidate');
        if ($candidate !== null) {
            ModuleCandidate::discard($candidate);
            try {
                $this->activator()->setVersion($candidate['name'], $candidate['old_version']);
                RuntimePrecedence::forget();
                ModuleFacade::resetModules();
            } catch (Throwable $e) {
                Log::error('Module upgrade could not restore the stored version.', ['module' => $candidate['name'], 'exception' => $e::class]);
            }

            return;
        }
        $name = (string) $run->record()['name'];
        if ($run->isPhase(UpdateRun::SYNCED) && $this->activator()->hasStatus($name, true)) {
            try {
                $this->statuses->change($name, false, null, 'install_failed', false);
            } catch (Throwable $e) {
                Log::error('Module install could not switch the module off after a failure.', ['module' => $name, 'exception' => $e::class]);
            }
        }
        if ($run->isPhase(UpdateRun::PLACING) && $run->data('fresh') === true) {
            $folder = (string) $run->data('folder');
            $link = dirname($folder, 2) . '/' . $name;
            if (is_link($link)) {
                @unlink($link);
            }
            SafeExtractor::removeTree($folder, dirname($folder));
            RuntimeAssets::remove($name, (string) $run->record()['to']);
            clearstatcache(true);
        }
    }

    /**
     * Whether the version before this one can go on with what the migrations have done so far. Before a first install
     * there was none: the module just stays off.
     */
    private function oldVersionFits(UpdateRun $run): bool
    {
        return $run->data('candidate') === null || MigrationPlan::oldVersionFits(UpdateMigrateCommand::readResult($run->resultFile())['touched'], (array) $run->data('pending', []));
    }

    /** The folder of the version this run placed. */
    private function placedFolder(UpdateRun $run): string
    {
        $candidate = $run->data('candidate');

        return $candidate !== null ? ModuleCandidate::newFolder($candidate) : (string) $run->data('folder');
    }

    /**
     * The staged package goes with the end of its update; one that is held or carried on later still needs it.
     */
    private function letGo(?UpdateRun $run, ?string $staging, ?string $stagingRoot): void
    {
        $over = $run === null || (UpdateRecord::read()['id'] ?? null) !== $run->record()['id'];
        if ($over && $staging !== null && $stagingRoot !== null) {
            SafeExtractor::removeTree($staging, $stagingRoot);
        }
    }

    /**
     * Run $work; whatever it throws becomes a failure with this code (a busy database keeps its own).
     */
    private function failingAs(string $code, Closure $work): void
    {
        try {
            $work();
        } catch (UpdateBusyException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::warning('Module install step failed.', ['code' => $code, 'exception' => $e::class, 'message' => mb_substr($e->getMessage(), 0, 300)]);
            throw new PackageVerificationException($code, $e->getMessage());
        }
    }

    /** Whether the package is a partner's, not iSPA's own. */
    private function isPartner(ModuleInstall $install, ReleaseManifest $manifest): bool
    {
        return $install->third_party_publisher !== null || in_array($manifest->keyId, InstallPreflight::countersignKeyIds(), true);
    }

    /**
     * Audit fields every entry about this install carries.
     *
     * @return array<string, mixed>
     */
    private function auditFacts(ModuleInstall $install): array
    {
        return [
            'zip_sha256' => $install->zip_sha256,
            'key_id' => $install->key_id,
            'backup_uuid' => $install->backup_uuid,
            'backup_skipped' => (bool) $install->backup_skipped,
            'source' => $install->source,
        ];
    }

    /**
     * True for a release module listed in the project's runtime_modules.json.
     */
    private function isHandover(string $name): bool
    {
        return is_dir($this->releasePath() . '/' . $name)
            && in_array($name, RuntimePrecedence::listed(dirname($this->releasePath())), true);
    }

    /**
     * Version in module.json (then composer.json) of a module folder.
     */
    private function folderVersion(string $dir): ?string
    {
        foreach (['module.json', 'composer.json'] as $file) {
            $raw = @file_get_contents($dir . DIRECTORY_SEPARATOR . $file);
            $decoded = $raw === false ? null : json_decode($raw, true);
            if (is_array($decoded) && is_string($decoded['version'] ?? null) && $decoded['version'] !== '') {
                return $decoded['version'];
            }
        }

        return null;
    }

    /**
     * Step 1 skipped by choice: record it on the row and in the audit log with the requester.
     */
    private function skipBackup(ModuleInstall $install): void
    {
        $install->forceFill(['backup_uuid' => null, 'step_message' => 'Safety backup skipped by the person who started this.'])->save();

        event(new AuditLogEvent('module.install_backup_skipped', [
            'name' => $install->name,
            'version' => $install->version,
            'kind' => $install->kind ?? ModuleInstall::KIND_INSTALL,
            'source' => $install->source,
            'requested_by' => (int) ($install->requested_by ?? 0),
        ], ModuleInstall::class, (int) $install->id, null, null, (int) ($install->requested_by ?? 0)));
    }

    /**
     * Last sentence of a failure message: restore the pre-install backup, or, when it was skipped, the site's own.
     *
     * @param string $kind `install` or `upgrade`
     */
    private function restoreHint(ModuleInstall $install, string $kind): string
    {
        if ($install->backup_skipped) {
            return 'No backup was taken before the ' . $kind . ' (skipped by choice): if data changed, restore it from the site\'s own scheduled backups.';
        }

        return 'The database was backed up before the ' . $kind . ' (backup ' . (string) $install->backup_uuid . '): restore it if data changed.';
    }

    /**
     * First install, after placement: publish the package's front-end assets. On failure the placed version folder and
     * the module link are removed again, so the runtime folder is as before, and the failure is rethrown.
     *
     * @throws PackageVerificationException MODULE_ASSETS_PUBLISH_FAILED
     */
    private function publishInstallAssets(ReleaseManifest $manifest, string $placed, string $runtimeRoot): void
    {
        if ($manifest->frontend === null) {
            return;
        }

        try {
            $this->assetFiles = RuntimeAssets::publish($manifest->name, $manifest->version, $placed . '/' . ReleaseManifest::FRONTEND_BUILD_DIR);
        } catch (Throwable $e) {
            $runtimeRoot = rtrim($runtimeRoot, '/');
            $link = $runtimeRoot . '/' . $manifest->name;
            if (is_link($link)) {
                @unlink($link);
            }
            SafeExtractor::removeTree($placed, $runtimeRoot . '/' . RuntimePlacement::VERSIONS_FOLDER);
            clearstatcache(true);

            throw $e instanceof PackageVerificationException
                ? $e
                : new PackageVerificationException(self::ERROR_ASSETS_PUBLISH, 'publishing the front-end assets failed unexpectedly');
        }
    }

    /**
     * Audit fields of the published front-end assets: the file count only (never names); empty when none.
     *
     * @return array<string, int>
     */
    private function assetAudit(): array
    {
        return $this->assetFiles !== null ? ['asset_files' => $this->assetFiles] : [];
    }

    /**
     * The `install.artisan` commands of the module.json in $moduleDir (signed, already hash-checked by the extractor).
     *
     * `install` may be absent; when present it is an object whose only key is `artisan`, a list of at most
     * MAX_INSTALL_COMMANDS strings, each {@see self::isInstallCommand()}. Anything else refuses the package.
     *
     * @return list<string>
     *
     * @throws PackageVerificationException MODULE_RUNTIME_INVALID
     */
    public static function installCommands(string $moduleDir, string $name): array
    {
        $raw = @file_get_contents(rtrim($moduleDir, '/') . '/module.json');
        $module = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($module) || ! array_key_exists('install', $module)) {
            return [];
        }

        $install = $module['install'];
        $commands = is_array($install) && ($install === [] || ! array_is_list($install)) && array_diff(array_keys($install), ['artisan']) === []
            ? ($install['artisan'] ?? [])
            : null;
        $valid = is_array($commands) && array_is_list($commands) && count($commands) <= self::MAX_INSTALL_COMMANDS;
        foreach ($valid ? $commands : [] as $command) {
            $valid = $valid && is_string($command) && self::isInstallCommand($name, $command);
        }
        if (! $valid) {
            Log::warning('Module install refused declared install commands.', ['module' => $name]);
            throw new PackageVerificationException(self::ERROR_RUNTIME_INVALID, 'install.artisan must list commands in the module namespace without arguments');
        }

        return $commands;
    }

    /**
     * Whether $command is `cms:<module-kebab>:<name>` of module $name with no arguments (the manifest lint rule).
     */
    public static function isInstallCommand(string $name, string $command): bool
    {
        $prefix = 'cms:' . Str::kebab($name) . ':';

        return str_starts_with($command, $prefix)
            && preg_match('/^[a-z0-9][a-z0-9:_-]*$/', substr($command, strlen($prefix))) === 1;
    }

    /**
     * Run the validated `install.artisan` commands in order, each re-checked just before it runs.
     *
     * A declared name never reaches artisan directly, because artisan resolves abbreviations (F2): each one
     * runs through {@see ModuleInstallCommandRunCommand}, which runs it only when a command is registered under exactly
     * that name, and fails otherwise.
     *
     * @throws RuntimeException when a command is refused or exits non-zero
     */
    private function runInstallCommands(string $name): void
    {
        foreach ($this->installCommands as $command) {
            if (! self::isInstallCommand($name, $command)) {
                throw new RuntimeException('install command refused');
            }
            $this->artisanStep([ModuleInstallCommandRunCommand::NAME, $name, $command], self::STEP_TIMEOUT);
        }
    }

    /**
     * Run one artisan command in a fresh process; a non-zero exit is a failure (its truncated error output is logged).
     *
     * @param list<string> $args
     * @param int          $timeout seconds; 0 waits as long as it takes
     * @param list<int>    $expected exit codes besides 0 the caller deals with
     */
    private function artisanStep(array $args, int $timeout, array $expected = []): int
    {
        $result = $this->artisan->run($args, $timeout);
        $code = (int) $result->exitCode();
        if ($result->successful() || in_array($code, $expected, true)) {
            return $code;
        }

        Log::warning('Module install: artisan step failed.', [
            'command' => implode(' ', array_slice($args, 0, ($args[0] ?? '') === ModuleInstallCommandRunCommand::NAME ? 3 : 1)),
            'exit_code' => $code,
            'error_output' => ArtisanSubprocess::truncate((string) $result->errorOutput()),
        ]);

        throw new RuntimeException('artisan ' . ($args[0] ?? '') . ' exited with code ' . $code);
    }

    /**
     * The user who requested the install, when it still exists.
     */
    private function requester(ModuleInstall $install): ?User
    {
        return $install->requested_by !== null ? User::query()->find($install->requested_by) : null;
    }

    /**
     * After the enable step: when it left the install open, finish it with status `placing` done and close the task.
     */
    private function closeAfterPlacement(ModuleInstall $install, BackgroundTask $task, ReleaseManifest $manifest): void
    {
        if (! $install->isUnfinished()) {
            return;
        }

        $install->forceFill([
            'step_message' => 'Module files placed. Enabling is not available yet.',
            'finished_at' => Carbon::now(),
        ])->save();

        if (in_array($task->status, [BackgroundTask::STATUS_QUEUED, BackgroundTask::STATUS_RUNNING], true)) {
            $this->recorder->succeed($task, [
                'install_uuid' => $install->uuid,
                'name' => $manifest->name,
                'version' => $manifest->version,
                'placed' => true,
                'enabled' => false,
                'backup_uuid' => $install->backup_uuid,
            ]);
        }
    }

    /**
     * Update status, step message and task progress.
     *
     * The install row keeps the English `$message` (API and logs); the task gets an admin i18n key derived from the
     * status (`text.background_tasks.step.module_install.<status>`, `uploading_read` for an uploaded package).
     */
    private function step(ModuleInstall $install, BackgroundTask $task, string $status, int $percent, string $message): void
    {
        $install->forceFill(['status' => $status, 'step_message' => $message])->save();
        $key = $status === ModuleInstall::STATUS_DOWNLOADING && $install->source === ModuleInstall::SOURCE_UPLOAD ? 'uploading_read' : $status;
        $this->recorder->progress($task, $percent, 'text.background_tasks.step.module_install.' . $key);
    }

    /**
     * Ask the hub for a download ticket and check its shape.
     *
     * `licensee` is the per-grant copy the hub prepared, or null for the signed package itself.
     *
     * @return array{download_url: string, signature_json: string, expires_at: ?string, licensee: array{zip_sha256: string, zip_size: int}|null}
     */
    private function ticket(ModuleInstall $install): array
    {
        return $this->ticketFor(['name' => $install->name, 'version' => $install->version, 'licensee' => true]);
    }

    /**
     * Download another kind of signed hub package (a website template) through the same ticket and capped download a
     * module install uses: ask for a ticket with `$request` (for example `{kind, name, version}`), verify the ticket's
     * signature JSON, stream the zip into `$zipTarget` (capped at the signed `zip_size`) and write the signature JSON
     * to `$sigTarget`. Both files are written under temporary names and renamed at the end, the signature last, so a
     * reader that sees the signature file sees a complete download. The caller verifies the package again before use.
     *
     * @param array<string, mixed> $request ticket request body
     *
     * @throws PackageVerificationException|PlatformHubException
     */
    public function fetchPackage(array $request, string $zipTarget, string $sigTarget): ReleaseManifest
    {
        $ticket = $this->ticketFor($request);
        $manifest = $this->verifier->verify($ticket['signature_json']);
        // The signed manifest must be the package asked for, before a byte of the zip is downloaded.
        foreach (['name' => $manifest->name, 'version' => $manifest->version, 'kind' => $manifest->kind] as $field => $signed) {
            if (array_key_exists($field, $request) && $request[$field] !== $signed) {
                throw new PackageVerificationException(self::ERROR_PACKAGE_MISMATCH, 'signed manifest names another package, version or kind');
            }
        }

        $zipPart = $zipTarget . '.part';
        $sigPart = $sigTarget . '.part';
        @unlink($zipPart);
        @unlink($sigPart);
        try {
            $this->download($ticket['download_url'], $zipPart, $manifest->zipSize);
            if (@file_put_contents($sigPart, $ticket['signature_json']) === false
                || ! @rename($zipPart, $zipTarget) || ! @rename($sigPart, $sigTarget)) {
                throw new PackageVerificationException(self::ERROR_STAGING, 'cannot write the package files');
            }
        } finally {
            @unlink($zipPart);
            @unlink($sigPart);
        }

        return $manifest;
    }

    /**
     * @param array<string, mixed> $request ticket request body
     *
     * @return array{download_url: string, signature_json: string, expires_at: ?string, licensee: array{zip_sha256: string, zip_size: int}|null}
     */
    private function ticketFor(array $request): array
    {
        $client = $this->clientFactory !== null ? ($this->clientFactory)() : new PlatformHubClient();
        $answer = $client->post(self::TICKET_PATH, $request);

        $url = $answer['download_url'] ?? null;
        $sig = $answer['signature_json'] ?? null;
        if (! is_string($url) || $url === '' || ! is_string($sig) || $sig === '') {
            throw new PackageVerificationException(self::ERROR_TICKET, 'download ticket has an unexpected shape');
        }

        $licensee = $answer['licensee'] ?? null;
        if ($licensee !== null && (! is_array($licensee)
            || ! is_string($licensee['zip_sha256'] ?? null) || preg_match('/^[0-9a-f]{64}$/', $licensee['zip_sha256']) !== 1
            || ! is_int($licensee['zip_size'] ?? null) || $licensee['zip_size'] < 1)) {
            throw new PackageVerificationException(self::ERROR_TICKET, 'download ticket has an unexpected shape');
        }

        return [
            'download_url' => $url,
            'signature_json' => $sig,
            'expires_at' => is_string($answer['expires_at'] ?? null) ? $answer['expires_at'] : null,
            'licensee' => $licensee === null ? null : ['zip_sha256' => $licensee['zip_sha256'], 'zip_size' => $licensee['zip_size']],
        ];
    }

    /**
     * Stream the zip from the hub into $target, refusing other hosts and cutting off past $maxBytes.
     */
    private function download(string $url, string $target, int $maxBytes): void
    {
        [$signedUrl, $path, $query] = $this->hubUrl($url);

        // Same credentials as PlatformHubClient: `.env` first, then the encrypted database row.
        $credentials = app(HubCredentials::class);
        $domain = $credentials->domain();
        $timestamp = Carbon::now()->getTimestamp();
        $nonce = bin2hex(random_bytes(16));
        $signature = PlatformSignature::request($credentials->secret(), 'GET', $path, $query, $timestamp, $nonce, '');

        try {
            $response = Http::withoutRedirecting()
                ->connectTimeout(5)
                ->timeout(300)
                ->withOptions(['stream' => true])
                ->withHeaders([
                    PlatformSignature::HEADER_DOMAIN => $domain,
                    PlatformSignature::HEADER_TIMESTAMP => (string) $timestamp,
                    PlatformSignature::HEADER_NONCE => $nonce,
                    PlatformSignature::HEADER_SIGNATURE => $signature,
                ])
                ->get($signedUrl);
        } catch (ConnectionException) {
            throw new PackageVerificationException(self::ERROR_DOWNLOAD_FAILED, 'package download could not connect');
        }

        if ($response->status() !== 200) {
            throw new PackageVerificationException(self::ERROR_DOWNLOAD_FAILED, 'package download answered HTTP ' . $response->status());
        }
        $declared = $response->header('Content-Length');
        if ($declared !== '' && ctype_digit($declared) && (int) $declared > $maxBytes) {
            throw new PackageVerificationException(self::ERROR_DOWNLOAD_TOO_LARGE, 'package is larger than the signed manifest says');
        }

        $out = @fopen($target, 'xb');
        if ($out === false) {
            throw new PackageVerificationException(self::ERROR_STAGING, 'cannot create the package file');
        }
        @chmod($target, 0600);

        $body = $response->toPsrResponse()->getBody();
        $written = 0;
        try {
            while (! $body->eof()) {
                $chunk = $body->read(self::CHUNK);
                if ($chunk === '') {
                    continue;
                }
                $written += strlen($chunk);
                if ($written > $maxBytes) {
                    throw new PackageVerificationException(self::ERROR_DOWNLOAD_TOO_LARGE, 'package is larger than the signed manifest says');
                }
                if (fwrite($out, $chunk) !== strlen($chunk)) {
                    throw new PackageVerificationException(self::ERROR_STAGING, 'cannot write the package file');
                }
            }
        } catch (Throwable $e) {
            fclose($out);
            @unlink($target);
            throw $e instanceof PackageVerificationException
                ? $e
                : new PackageVerificationException(self::ERROR_DOWNLOAD_FAILED, 'package download was interrupted');
        } finally {
            $body->close();
        }
        fclose($out);
    }

    /**
     * Check the download URL against the configured hub and return [canonical URL, path, canonical query].
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function hubUrl(string $url): array
    {
        $hub = parse_url(rtrim((string) config('ispa-cms.platform_hub_url', 'https://ispa.tech'), '/'));
        $got = parse_url($url);
        if (! is_array($hub) || ! is_array($got) || isset($got['user']) || isset($got['pass']) || isset($got['fragment'])) {
            throw new PackageVerificationException(self::ERROR_DOWNLOAD_HOST, 'download URL is not on the platform hub');
        }

        $same = strtolower((string) ($got['scheme'] ?? '')) === strtolower((string) ($hub['scheme'] ?? ''))
            && strtolower((string) ($got['host'] ?? '')) === strtolower((string) ($hub['host'] ?? ''))
            && ($got['port'] ?? null) === ($hub['port'] ?? null)
            && in_array(strtolower((string) ($got['scheme'] ?? '')), ['https', 'http'], true);
        if (! $same || ($got['host'] ?? '') === '') {
            throw new PackageVerificationException(self::ERROR_DOWNLOAD_HOST, 'download URL is not on the platform hub');
        }

        $path = PlatformSignature::normalizePath((string) ($got['path'] ?? '/'));
        parse_str((string) ($got['query'] ?? ''), $params);
        $query = PlatformSignature::canonicalQuery($params);
        $base = $got['scheme'] . '://' . $got['host'] . (isset($got['port']) ? ':' . $got['port'] : '');

        return [$base . $path . ($query !== '' ? '?' . $query : ''), $path, $query];
    }

    /**
     * Signature JSON of a staged upload (a regular file, at most InstallPreflight::SIGNATURE_MAX_BYTES).
     */
    private function stagedSignature(string $staging): string
    {
        $path = $staging . DIRECTORY_SEPARATOR . self::UPLOAD_SIGNATURE;
        clearstatcache(true, $path);
        $size = is_link($path) || ! is_file($path) ? false : @filesize($path);
        $json = $size !== false && $size <= InstallPreflight::SIGNATURE_MAX_BYTES ? @file_get_contents($path) : false;
        if (! is_string($json) || $json === '') {
            throw new PackageVerificationException(self::ERROR_STAGING, 'the uploaded package is missing from staging');
        }

        return $json;
    }

    /**
     * Create `<runtime>/.staging` (0700) and an empty per-install folder inside it.
     */
    private static function prepareStaging(string $stagingRoot, string $staging): void
    {
        if (! is_dir($stagingRoot) && ! @mkdir($stagingRoot, 0700) && ! is_dir($stagingRoot)) {
            throw new PackageVerificationException(self::ERROR_STAGING, 'cannot create the staging folder');
        }
        if (is_link($stagingRoot) || @lstat($staging) !== false || ! @mkdir($staging, 0700)) {
            throw new PackageVerificationException(self::ERROR_STAGING, 'cannot create the install staging folder');
        }
    }

    /**
     * Machine code of a failure; unexpected exceptions get a generic code (their text stays in the log only).
     */
    private function codeOf(Throwable $e): string
    {
        if ($e instanceof BackupRequiredException) {
            return BackupRequiredException::CODE;
        }
        if ($e instanceof PackageVerificationException) {
            return $e->errorCode;
        }
        if ($e instanceof PlatformHubException) {
            return self::ERROR_HUB;
        }
        if ($e instanceof UpdateBusyException) {
            return $e->errorCode;
        }

        Log::error('Module install hit an unexpected error.', ['exception' => $e::class, 'at' => basename($e->getFile()) . ':' . $e->getLine()]);

        return self::ERROR_UNEXPECTED;
    }

    /**
     * The install's background task; one is created when the row has none.
     */
    private function task(ModuleInstall $install): BackgroundTask
    {
        $task = $this->findTask($install);
        if ($task === null) {
            $task = $this->recorder->start(ModuleInstall::TASK_TYPE, 'Core', $install->requested_by);
            $install->forceFill(['background_task_uuid' => $task->uuid])->save();
        }

        return $task;
    }

    /**
     * Look up the install's background task by uuid.
     */
    private function findTask(ModuleInstall $install): ?BackgroundTask
    {
        return $install->background_task_uuid !== null
            ? BackgroundTask::query()->where('uuid', $install->background_task_uuid)->first()
            : null;
    }

    /**
     * Module status store.
     */
    private function activator(): DatabaseActivator
    {
        return $this->activator ?? new DatabaseActivator(app());
    }

    /**
     * Absolute path of the release modules folder.
     */
    private function releasePath(): string
    {
        return rtrim($this->releaseModulesPath ?? (string) config('modules.paths.modules', base_path('cms')), '/');
    }
}
