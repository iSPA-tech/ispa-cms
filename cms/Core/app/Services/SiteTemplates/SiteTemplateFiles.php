<?php

declare(strict_types=1);

namespace Cms\Core\Services\SiteTemplates;

use App\Support\Modules\RuntimePrecedence;
use App\Support\SiteTemplates\RuntimeTemplates;
use App\Support\SiteTemplates\SiteTemplateAudit;
use App\Support\SiteTemplates\SiteKey;
use App\Support\SiteTemplates\SiteTemplateException;
use App\Support\SiteTemplates\SiteTemplateManifest;
use Cms\Core\Models\SiteTemplateRun;
use Cms\Core\Services\Modules\Install\ModuleCatalog;
use Cms\Core\Services\Modules\Install\ModuleInstaller;
use Cms\Core\Services\Modules\Install\ModuleVersionConstraint;
use Cms\Core\Services\Modules\Packages\FrontendBuilder;
use Cms\Core\Services\Modules\Packages\PackageVerificationException;
use Cms\Core\Services\Modules\Packages\PackageVerifier;
use Cms\Core\Services\Modules\Packages\ReleaseManifest;
use Cms\Core\Services\Modules\Packages\RuntimeAssets;
use Cms\Core\Services\Modules\Packages\SafeExtractor;
use Cms\Core\Services\Platform\PlatformHubException;
use FilesystemIterator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

/**
 * Verifies a downloaded website template package and places it.
 *
 * Order: signature (the site's trusted keys) and kind, the name and version the run asked for, the Core version the
 * template requires, zip hash and size, safe extraction into `runtime-templates/.staging/<run uuid>-<random>/`, the template
 * contract, the name against the release's `projects/` folders, the template audit. Only then are the files moved to
 * `runtime-templates/<Name>/<version>/` (without `frontend-build/`) and the CSS build, `public/` and `screenshots/`
 * published under `public/runtime-assets/templates/<Name>/<version>/`.
 *
 * The move comes before the publish: a publish failure removes the moved folder again (renaming any older folder of
 * that version back), and RuntimeAssets leaves its own folder unchanged on failure, so a refused or failed package
 * changes neither folder. The staging folder is always
 * removed. A version whose files, assets and package record (`<Name>/.<version>.package.json`: zip sha256 and key id)
 * are all in place is left as it is when the zip is the same, and refused with TEMPLATE_VERSION_CONFLICT when it is
 * not. An incomplete placement (a run stopped half way) is replaced once the new package passed every check; the old
 * folder is set aside and only deleted after success. The active version is never replaced by another zip.
 *
 * One placement per template runs at a time (a cache lock, as module installs use); a second one is refused with
 * TEMPLATE_BUSY.
 *
 * Every refusal stores `error_code` and `error_detail` on the run and throws a SiteTemplateException with the code.
 */
class SiteTemplateFiles
{
    public const SIGNATURE_INVALID = 'TEMPLATE_SIGNATURE_INVALID';
    public const AUDIT_FAILED = 'TEMPLATE_AUDIT_FAILED';
    public const REQUIRES_CORE = 'TEMPLATE_REQUIRES_CORE';
    public const CONTRACT_UNSUPPORTED = 'TEMPLATE_CONTRACT_UNSUPPORTED';
    public const NAME_TAKEN = 'TEMPLATE_NAME_TAKEN';
    /** The files could not be moved into place or their assets published (disk or permission trouble). */
    public const PLACE_FAILED = 'TEMPLATE_PLACE_FAILED';
    /** Another run is placing the same template right now; the caller may try again later. */
    public const BUSY = 'TEMPLATE_BUSY';
    /** This name and version is already placed from another signed zip, or is active and would be replaced. */
    public const VERSION_CONFLICT = 'TEMPLATE_VERSION_CONFLICT';
    /** The package could not be downloaded from the hub (hub unreachable, ticket refused, transfer failed). */
    public const DOWNLOAD_FAILED = 'TEMPLATE_DOWNLOAD_FAILED';

    /** Package kind sent in the hub download ticket request. */
    public const TICKET_KIND = 'site-template';

    /** Seconds the per-template placement lock is held at most (a stuck worker frees it). */
    public const LOCK_SECONDS = 900;

    public const STAGING_FOLDER = '.staging';
    /** Where a run's downloaded package waits: `<runtime-templates>/.packages/<run uuid>/`. */
    public const PACKAGES_FOLDER = '.packages';
    public const PACKAGE_ZIP = 'package.zip';
    public const PACKAGE_SIGNATURE = 'package.sig.json';

    /** Extraction codes that mean the bytes differ from the signed manifest. */
    private const TAMPER_CODES = [SafeExtractor::ZIP_SIZE, SafeExtractor::ZIP_HASH, SafeExtractor::FILE_SET, SafeExtractor::FILE_HASH];

    private readonly PackageVerifier $verifier;

    private readonly SafeExtractor $extractor;

    private readonly string $projectsPath;

    private readonly \Closure $catalogCoreVersion;

    /**
     * @param  string|null  $projectsPath  the release's `projects/` folder (default base_path('projects'))
     * @param  string|null  $coreVersion  the running Core version (default: what the module catalog reports for Core)
     * @param  (callable(): ?string)|null  $catalogCoreVersion  the module catalog's Core version (tests replace it)
     */
    public function __construct(
        ?PackageVerifier $verifier = null,
        ?SafeExtractor $extractor = null,
        ?string $projectsPath = null,
        private readonly ?string $coreVersion = null,
        ?callable $catalogCoreVersion = null,
        private readonly ?ModuleInstaller $installer = null,
    ) {
        $this->catalogCoreVersion = $catalogCoreVersion !== null
            ? \Closure::fromCallable($catalogCoreVersion)
            : static fn (): ?string => (new ModuleCatalog())->installedState('Core')['installed_version'];
        $this->verifier = $verifier ?? new PackageVerifier();
        $this->extractor = $extractor ?? new SafeExtractor();
        $this->projectsPath = rtrim($projectsPath ?? base_path('projects'), '/');
    }

    /**
     * The zip and signature paths of a run's downloaded package.
     *
     * @return array{0: string, 1: string}
     */
    public static function packagePaths(SiteTemplateRun $run): array
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', (string) $run->uuid) !== 1) {
            throw new SiteTemplateException(self::PLACE_FAILED, 'The run has no valid uuid.');
        }
        $dir = RuntimeTemplates::root() . '/' . self::PACKAGES_FOLDER . '/' . $run->uuid;

        return [$dir . '/' . self::PACKAGE_ZIP, $dir . '/' . self::PACKAGE_SIGNATURE];
    }

    /**
     * Delete a run's downloaded package (zip and signature) once the run has ended: a ready run has placed its files,
     * and a failed run is final (a new download is a new run).
     */
    public static function removePackage(SiteTemplateRun $run): void
    {
        try {
            [$zip, $sig] = self::packagePaths($run);
        } catch (SiteTemplateException) {
            return;
        }
        @unlink($zip);
        @unlink($sig);
        @rmdir(dirname($zip));
    }

    /**
     * Download the run's package from the hub into {@see self::packagePaths()}, through the module installer's
     * ticket and capped download (request `{kind: site-template, name, version}`). Skipped when both files are
     * already there (a package put in place locally, or a download that finished before a restart).
     *
     * @return bool true when the package was downloaded, false when it was already there
     *
     * @throws SiteTemplateException TEMPLATE_DOWNLOAD_FAILED
     */
    public function fetch(SiteTemplateRun $run): bool
    {
        [$zip, $sig] = self::packagePaths($run);
        if (is_file($zip) && is_file($sig)) {
            return false;
        }

        $dir = dirname($zip);
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            $this->refuse($run, self::DOWNLOAD_FAILED, 'The template could not be saved on this site.', ['reason' => 'storage', 'message' => 'The website template could not be saved on this site. Check the free disk space and try again.']);
        }

        try {
            ($this->installer ?? app(ModuleInstaller::class))->fetchPackage(
                ['kind' => self::TICKET_KIND, 'name' => (string) $run->template, 'version' => (string) $run->version],
                $zip,
                $sig,
            );
        } catch (PlatformHubException $e) {
            Log::warning('Website template download: the hub refused or could not be reached.', ['run' => $run->uuid, 'reason' => $e->reason()]);
            $this->refuse($run, self::DOWNLOAD_FAILED, 'The template could not be downloaded.', ['reason' => $e->reason(), 'message' => 'The website template could not be downloaded from the iSPA hub. Try again in a few minutes.']);
        } catch (PackageVerificationException $e) {
            Log::warning('Website template download failed.', ['run' => $run->uuid, 'code' => $e->errorCode]);
            $this->refuse($run, self::DOWNLOAD_FAILED, 'The template could not be downloaded.', ['reason' => $e->errorCode, 'message' => 'The website template could not be downloaded completely. Try again in a few minutes.']);
        }

        return true;
    }

    /**
     * Verify the downloaded signature (trusted key, kind, the run's name and version) and the Core version the signed
     * manifest requires, without unpacking anything. The dependency steps read `requires` and `widgets` from it.
     *
     * @throws SiteTemplateException
     */
    public function verifyPackage(SiteTemplateRun $run, string $sig): ReleaseManifest
    {
        $manifest = $this->verify($run, $sig);
        $this->checkCore($run, $manifest);

        return $manifest;
    }

    /**
     * @throws SiteTemplateException with one of the TEMPLATE_* codes of this class
     */
    public function place(SiteTemplateRun $run, string $zip, string $sig): void
    {
        $this->step($run, 'verifying');
        $manifest = $this->verify($run, $sig);

        // One placement per template at a time; a second one is refused at once rather than queued behind it.
        $lock = Cache::lock(SiteKey::of('site-template-place:' . $manifest->name), self::LOCK_SECONDS);
        if (! $lock->get()) {
            $this->refuse($run, self::BUSY, "Template {$manifest->name} is being placed by another run.", ['name' => $manifest->name]);
        }
        try {
            $this->placeLocked($run, $zip, $manifest);
        } finally {
            $lock->release();
        }
    }

    /**
     * The record of the signed zip a placed version came from, kept next to the version folder (outside it, so the
     * audit and the view lookup never see it). Null when there is none or it cannot be read.
     *
     * @return array{zip_sha256: string, key_id: string}|null
     */
    public static function placedPackage(string $name, string $version): ?array
    {
        $data = json_decode((string) @file_get_contents(self::packageRecordFile($name, $version)), true);

        return is_array($data) && is_string($data['zip_sha256'] ?? null) && is_string($data['key_id'] ?? null)
            ? ['zip_sha256' => $data['zip_sha256'], 'key_id' => $data['key_id']]
            : null;
    }

    private static function packageRecordFile(string $name, string $version): string
    {
        return dirname(RuntimeTemplates::versionDir($name, $version)) . '/.' . $version . '.package.json';
    }

    private function placeLocked(SiteTemplateRun $run, string $zip, ReleaseManifest $manifest): void
    {
        $target = RuntimeTemplates::versionDir($manifest->name, $manifest->version);
        $record = self::placedPackage($manifest->name, $manifest->version);
        $sameZip = $record !== null && hash_equals($record['zip_sha256'], $manifest->zipSha256);
        $assetsOnly = false;
        if (is_dir($target)) {
            if ($record !== null && ! $sameZip) {
                $this->refuse($run, self::VERSION_CONFLICT, "Template {$manifest->name} {$manifest->version} is already placed from another package.", ['placed_zip_sha256' => $record['zip_sha256'], 'zip_sha256' => $manifest->zipSha256]);
            }
            // Placed means files, assets and the package record: anything less is a leftover of an interrupted run.
            if ($sameZip && in_array($manifest->version, RuntimeAssets::versions(RuntimeAssets::TEMPLATES_FOLDER . '/' . $manifest->name), true)) {
                $this->step($run, 'files');

                return;
            }
            // The active version is replaced only by the very zip it came from.
            if ($this->isActive($manifest) && ! $sameZip) {
                $this->refuse($run, self::VERSION_CONFLICT, "Template {$manifest->name} {$manifest->version} is active and cannot be replaced.", ['active' => true]);
            }
            // The live folder of the active version is never set aside: the site would render without it meanwhile.
            // Its files came from this very zip, so only the missing assets are published again.
            $assetsOnly = $sameZip && $this->isActive($manifest);
        }

        $this->checkCore($run, $manifest);

        $root = RuntimeTemplates::root();
        $stagingRoot = $root . '/' . self::STAGING_FOLDER;
        $staging = $stagingRoot . '/' . $run->uuid . '-' . bin2hex(random_bytes(4));
        $createdRoot = ! is_dir($root);

        try {
            $this->prepareStaging($run, $stagingRoot, $staging);
            $dir = $this->extract($run, $zip, $manifest, $staging);

            $this->step($run, 'files');
            $this->checkTemplate($run, $dir, $manifest);
            $assets = $this->collectAssets($run, $dir, $staging . '/assets');
            if (! SafeExtractor::removeTree($dir . '/' . FrontendBuilder::BUILD_DIR, $dir)) {
                $this->refuse($run, self::PLACE_FAILED, 'Cannot remove the CSS build from the staged files.');
            }
            if ($assetsOnly) {
                $this->publishAssets($run, $manifest, $assets);
            } else {
                $this->move($run, $dir, $manifest, $assets);
            }
        } finally {
            if (is_dir($stagingRoot)) {
                SafeExtractor::removeTree($staging, $stagingRoot);
                @rmdir($stagingRoot);
            }
            if ($createdRoot) {
                @rmdir($root);
            }
        }
    }

    private function checkCore(SiteTemplateRun $run, ReleaseManifest $manifest): void
    {
        $required = (string) $manifest->requires['core'];
        $running = $this->runningCoreVersion();
        if ($running === null || ! ModuleVersionConstraint::satisfies($running, $required, $this->runningCoreApi())) {
            $this->refuse($run, self::REQUIRES_CORE, "The template needs Core {$required}; this site runs " . ($running ?? 'an unknown version') . '.', ['required' => $required, 'running' => $running]);
        }
    }

    /** Whether this name and version is the active template; an unreadable state counts as active (never replaced). */
    private function isActive(ReleaseManifest $manifest): bool
    {
        try {
            $active = RuntimeTemplates::active();
        } catch (SiteTemplateException) {
            return true;
        }

        return $active !== null && $active['template'] === $manifest->name && $active['version'] === $manifest->version;
    }

    /** Signature, kind, and the name and version the run asked for. */
    private function verify(SiteTemplateRun $run, string $sig): ReleaseManifest
    {
        $json = is_file($sig) ? @file_get_contents($sig) : false;
        if ($json === false) {
            $this->refuse($run, self::SIGNATURE_INVALID, 'The signature file cannot be read.', ['reason' => 'missing']);
        }
        try {
            $manifest = $this->verifier->verify($json);
        } catch (PackageVerificationException $e) {
            $this->refuse($run, self::SIGNATURE_INVALID, 'The package signature is not valid.', ['reason' => $e->errorCode]);
        }
        if ($manifest->kind !== ReleaseManifest::KIND_SITE_TEMPLATE) {
            $this->refuse($run, self::SIGNATURE_INVALID, 'The signed package is not a website template.', ['reason' => 'kind', 'kind' => $manifest->kind]);
        }
        if ($manifest->name !== $run->template || $manifest->version !== $run->version) {
            $this->refuse($run, self::SIGNATURE_INVALID, 'The signed package names another template or version.', ['reason' => 'mismatch', 'name' => $manifest->name, 'version' => $manifest->version]);
        }

        return $manifest;
    }

    private function extract(SiteTemplateRun $run, string $zip, ReleaseManifest $manifest, string $staging): string
    {
        try {
            ModuleInstaller::checkZip($zip, $manifest);

            return $this->extractor->extract($zip, $manifest, $staging . '/unpacked');
        } catch (PackageVerificationException $e) {
            in_array($e->errorCode, self::TAMPER_CODES, true) || $e->errorCode === ModuleInstaller::ERROR_PACKAGE_MISMATCH
                ? $this->refuse($run, self::SIGNATURE_INVALID, 'The package differs from its signed manifest.', ['reason' => $e->errorCode])
                : $this->refuse($run, self::AUDIT_FAILED, 'The package cannot be unpacked safely.', ['reason' => $e->errorCode, 'findings' => []]);
        }
    }

    /** Contract, name against the release's projects, then the full audit. */
    private function checkTemplate(SiteTemplateRun $run, string $dir, ReleaseManifest $manifest): void
    {
        try {
            $template = SiteTemplateManifest::fromFile($dir . '/template.json');
        } catch (SiteTemplateException $e) {
            $e->code() === self::CONTRACT_UNSUPPORTED
                ? $this->refuse($run, self::CONTRACT_UNSUPPORTED, $e->getMessage(), ['contract' => SiteTemplateManifest::CONTRACT])
                : $this->refuse($run, self::AUDIT_FAILED, $e->getMessage(), ['findings' => [['code' => $e->code(), 'path' => 'template.json']]]);
        }
        if ($template->name !== $manifest->name || $template->version !== $manifest->version) {
            $this->refuse($run, self::AUDIT_FAILED, 'template.json names another template or version.', ['findings' => [['code' => 'TEMPLATE_MANIFEST_INVALID', 'path' => 'template.json']]]);
        }

        foreach (is_dir($this->projectsPath) ? (@scandir($this->projectsPath) ?: []) : [] as $entry) {
            if (strcasecmp($entry, $manifest->name) === 0 && is_dir($this->projectsPath . '/' . $entry)) {
                $this->refuse($run, self::NAME_TAKEN, "The name {$manifest->name} is a project of this site.", ['name' => $manifest->name]);
            }
        }

        $findings = SiteTemplateAudit::check($dir);
        if ($findings !== []) {
            $this->refuse($run, self::AUDIT_FAILED, 'The template does not pass the template audit.', ['findings' => $findings]);
        }
    }

    /**
     * Gather what is published into one folder: the CSS build at the top, `public/` at the top, `screenshots/` as is.
     */
    private function collectAssets(SiteTemplateRun $run, string $dir, string $assets): string
    {
        if (! @mkdir($assets, 0700)) {
            $this->refuse($run, self::PLACE_FAILED, 'Cannot create the asset staging folder.');
        }
        foreach ([FrontendBuilder::BUILD_DIR => '', 'public' => '', 'screenshots' => 'screenshots/'] as $from => $to) {
            $source = $dir . '/' . $from;
            if (! is_dir($source)) {
                continue;
            }
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                $relative = $to . substr($file->getPathname(), strlen($source) + 1);
                $path = $assets . '/' . $relative;
                if ($file->isLink() || ! $file->isFile()) {
                    $this->refuse($run, self::AUDIT_FAILED, 'A package asset is not a plain file.', ['findings' => [['code' => 'TEMPLATE_FILE_NOT_ALLOWED', 'path' => $from . '/' . substr($file->getPathname(), strlen($source) + 1)]]]);
                }
                if (file_exists($path)) {
                    $this->refuse($run, self::AUDIT_FAILED, 'Two package files publish to the same address.', ['findings' => [['code' => 'TEMPLATE_FILE_NOT_ALLOWED', 'path' => $from . '/' . substr($file->getPathname(), strlen($source) + 1)]]]);
                }
                if ((! is_dir(dirname($path)) && ! @mkdir(dirname($path), 0700, true)) || ! @copy($file->getPathname(), $path)) {
                    $this->refuse($run, self::PLACE_FAILED, 'Cannot stage the template assets.');
                }
            }
        }

        return $assets;
    }

    /**
     * Move the staged files into place, publish the assets, then write the package record. An existing folder of the
     * same version (a leftover, or the same zip again) is renamed aside first and only deleted once everything else
     * succeeded; on any failure the new folder is removed and the aside copy renamed back.
     */
    /** Publish the CSS build of an already placed version again; its files and package record stay as they are. */
    private function publishAssets(SiteTemplateRun $run, ReleaseManifest $manifest, string $assets): void
    {
        try {
            RuntimeAssets::publish(RuntimeAssets::TEMPLATES_FOLDER . '/' . $manifest->name, $manifest->version, $assets);
        } catch (Throwable) {
            $this->refuse($run, self::PLACE_FAILED, 'Cannot publish the template stylesheets again.');
        }
    }

    private function move(SiteTemplateRun $run, string $dir, ReleaseManifest $manifest, string $assets): void
    {
        $root = RuntimeTemplates::root();
        $nameDir = $root . '/' . $manifest->name;
        $target = $nameDir . '/' . $manifest->version;
        $recordFile = self::packageRecordFile($manifest->name, $manifest->version);
        $assetName = RuntimeAssets::TEMPLATES_FOLDER . '/' . $manifest->name;
        $createdNameDir = false;
        if (@lstat($nameDir) === false) {
            if (! @mkdir($nameDir, 0755)) {
                $this->refuse($run, self::PLACE_FAILED, 'Cannot create the template folder.');
            }
            $createdNameDir = true;
        } elseif (is_link($nameDir) || ! is_dir($nameDir)) {
            $this->refuse($run, self::PLACE_FAILED, 'The template path is not a folder.');
        }

        $aside = null;
        if (@lstat($target) !== false) {
            $aside = $nameDir . '/.' . $manifest->version . '.aside-' . bin2hex(random_bytes(4));
            if (is_link($target) || ! @rename($target, $aside)) {
                $this->refuse($run, self::PLACE_FAILED, 'Cannot set the existing template files aside.');
            }
        }
        $oldRecord = @file_get_contents($recordFile);
        $hadAssets = in_array($manifest->version, RuntimeAssets::versions($assetName), true);
        $assetRoot = RuntimeAssets::path();
        $templatesFolder = $assetRoot !== null ? $assetRoot . '/' . RuntimeAssets::TEMPLATES_FOLDER : null;
        $hadTemplatesFolder = $templatesFolder !== null && @lstat($templatesFolder) !== false;
        $moved = false;
        $published = false;

        try {
            if (! @rename($dir, $target)) {
                throw new SiteTemplateException(self::PLACE_FAILED, 'Cannot move the template files into place.');
            }
            $moved = true;
            RuntimeAssets::publish($assetName, $manifest->version, $assets);
            $published = true;
            $json = json_encode(['zip_sha256' => $manifest->zipSha256, 'key_id' => $manifest->keyId], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
            $temp = $recordFile . '.' . bin2hex(random_bytes(4));
            if (@file_put_contents($temp, $json) === false || ! @rename($temp, $recordFile)) {
                @unlink($temp);
                throw new SiteTemplateException(self::PLACE_FAILED, 'Cannot record the placed package.');
            }
        } catch (Throwable $e) {
            if ($moved) {
                SafeExtractor::removeTree($target, $nameDir);
            }
            if ($aside !== null) {
                @rename($aside, $target);
            }
            if ($published && ! $hadAssets) {
                RuntimeAssets::remove($assetName, $manifest->version);
            }
            if ($oldRecord === false) {
                @unlink($recordFile);
            }
            if ($createdNameDir) {
                @rmdir($nameDir);
            }
            if ($templatesFolder !== null && ! $hadTemplatesFolder) {
                @rmdir($templatesFolder);
            }
            Log::warning('Website template files could not be placed.', ['run' => $run->uuid, 'exception' => $e::class]);
            $this->refuse($run, self::PLACE_FAILED, 'Cannot place the template files.', ['reason' => match (true) {
                $e instanceof PackageVerificationException => $e->errorCode,
                $e instanceof SiteTemplateException => $e->getMessage(),
                default => $e::class,
            }]);
        }

        if ($aside !== null) {
            SafeExtractor::removeTree($aside, $nameDir);
        }
    }

    private function prepareStaging(SiteTemplateRun $run, string $stagingRoot, string $staging): void
    {
        if (! is_dir($stagingRoot) && ! @mkdir($stagingRoot, 0700, true) && ! is_dir($stagingRoot)) {
            $this->refuse($run, self::PLACE_FAILED, 'Cannot create the staging folder.');
        }
        // A leftover of an interrupted run of the same uuid.
        SafeExtractor::removeTree($staging, $stagingRoot);
        if (! @mkdir($staging, 0700)) {
            $this->refuse($run, self::PLACE_FAILED, 'Cannot create the staging folder.');
        }
    }

    /** API major of the running Core ({@see RuntimePrecedence::apiOf()}). */
    private function runningCoreApi(): int
    {
        $module = json_decode((string) @file_get_contents(base_path('cms/Core/module.json')), true);

        return RuntimePrecedence::apiOf(is_array($module) ? $module : null);
    }

    /**
     * The Core version this site runs: the module catalog's (what module installs check `requires.core` against),
     * else the version in the release's `cms/Core/module.json`, the file that catalog reads.
     */
    private function runningCoreVersion(): ?string
    {
        if ($this->coreVersion !== null) {
            return $this->coreVersion;
        }
        try {
            $version = ($this->catalogCoreVersion)();
        } catch (Throwable) {
            $version = null;
        }
        if (is_string($version) && $version !== '') {
            return $version;
        }
        $module = json_decode((string) @file_get_contents(base_path('cms/Core/module.json')), true);
        $version = is_array($module) ? ($module['version'] ?? null) : null;

        return is_string($version) && $version !== '' ? $version : null;
    }

    private function step(SiteTemplateRun $run, string $step): void
    {
        $run->forceFill(['step' => $step])->save();
    }

    /**
     * @param  array<string, mixed>  $detail
     *
     * @throws SiteTemplateException always
     */
    private function refuse(SiteTemplateRun $run, string $code, string $message, array $detail = []): never
    {
        $run->forceFill(['error_code' => $code, 'error_detail' => $detail === [] ? null : $detail])->save();

        throw new SiteTemplateException($code, $message);
    }
}
