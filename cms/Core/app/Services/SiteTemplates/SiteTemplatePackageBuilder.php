<?php

declare(strict_types=1);

namespace Cms\Core\Services\SiteTemplates;

use App\Support\SiteTemplates\SiteTemplateAudit;
use App\Support\SiteTemplates\SiteTemplateException;
use App\Support\SiteTemplates\SiteTemplateManifest;
use App\Support\SiteTemplates\TemplateCssBuilder;
use App\Support\Themes\SiteTheme;
use Cms\Core\Services\Modules\Packages\FrontendBuilder;
use Cms\Core\Services\Modules\Packages\PackageBuilder;
use Cms\Core\Services\Modules\Packages\PackageVerificationException;
use Cms\Core\Services\Modules\Packages\ReleaseManifest;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Builds the package of a website template from `site-templates/<Name>/`: a deterministic `<Name>-<version>.zip`
 * (every entry under `<Name>/`, the CSS build under `<Name>/frontend-build/`) and its unsigned
 * `<Name>-<version>.manifest.json` of kind `site-template`, the same pair `cms:module-package-sign` signs.
 *
 * Nothing is written unless the source passes SiteTemplateAudit, CHANGELOG.md holds an entry for the version and the
 * CSS build succeeds.
 */
final class SiteTemplatePackageBuilder
{
    public const MAX_FILES = 2000;
    public const MAX_UNPACKED_BYTES = 104857600;

    public function __construct(private readonly TemplateCssBuilder $css)
    {
    }

    /** The folder holding the template sources: `site-templates/` of the checkout (config ispa-cms.site_templates_path). */
    public static function sourceRoot(): string
    {
        return rtrim((string) (config('ispa-cms.site_templates_path') ?: base_path('site-templates')), '/');
    }

    /**
     * The source folder of a template, or a TEMPLATE_NOT_FOUND refusal.
     *
     * @throws SiteTemplateException
     */
    public static function sourceDir(string $name): string
    {
        if (preg_match(SiteTheme::NAME_PATTERN, $name) !== 1 || ! is_file(self::sourceRoot() . '/' . $name . '/template.json')) {
            throw new SiteTemplateException('TEMPLATE_NOT_FOUND', "site-templates/{$name}/template.json does not exist.");
        }

        return self::sourceRoot() . '/' . $name;
    }

    /**
     * @return array{zip: string, manifest: string, manifest_data: array<string, mixed>}
     *
     * @throws SiteTemplateException TEMPLATE_NOT_FOUND, TEMPLATE_KEY_ID, TEMPLATE_AUDIT (the message lists every finding),
     *                               TEMPLATE_CHANGELOG_MISSING, TEMPLATE_CSS_BUILD, TEMPLATE_PACKAGE_LIMITS, TEMPLATE_PACKAGE_IO
     */
    public function build(string $name, string $outDir, string $keyId): array
    {
        if (preg_match('/^[0-9a-f]{16}$/', $keyId) !== 1) {
            throw new SiteTemplateException('TEMPLATE_KEY_ID', 'The key id must be 16 lowercase hex characters.');
        }
        $dir = self::sourceDir($name);

        $findings = SiteTemplateAudit::check($dir, true);
        if ($findings !== []) {
            $lines = array_map(static fn (array $f): string => $f['code'] . ' ' . $f['path'], $findings);
            throw new SiteTemplateException('TEMPLATE_AUDIT', implode("\n", $lines));
        }
        $manifest = SiteTemplateManifest::fromFile($dir . '/template.json');
        if ($manifest->name !== $name) {
            throw new SiteTemplateException('TEMPLATE_MANIFEST_INVALID', "template.json names {$manifest->name}, not {$name}.");
        }
        $changelog = is_file($dir . '/CHANGELOG.md') ? (string) file_get_contents($dir . '/CHANGELOG.md') : '';
        if (PackageBuilder::changelogSection($changelog, $manifest->version) === null) {
            throw new SiteTemplateException('TEMPLATE_CHANGELOG_MISSING', "CHANGELOG.md has no entry for {$manifest->version}.");
        }

        $contents = [];
        foreach ($this->sourceFiles($dir) as $relative) {
            $contents[$name . '/' . $relative] = (string) file_get_contents($dir . '/' . $relative);
        }
        foreach ($this->css->build($dir) as $relative => $bytes) {
            $contents[$name . '/' . FrontendBuilder::BUILD_DIR . '/' . $relative] = $bytes;
        }
        ksort($contents, SORT_STRING);

        $unpacked = array_sum(array_map('strlen', $contents));
        if (count($contents) > self::MAX_FILES || $unpacked > self::MAX_UNPACKED_BYTES) {
            throw new SiteTemplateException('TEMPLATE_PACKAGE_LIMITS', 'The package holds ' . count($contents) . " files, {$unpacked} bytes.");
        }
        if (! is_dir($outDir) && ! @mkdir($outDir, 0775, true) && ! is_dir($outDir)) {
            throw new SiteTemplateException('TEMPLATE_PACKAGE_IO', 'Cannot create the output folder: ' . $outDir);
        }
        $base = rtrim($outDir, '/') . '/' . $name . '-' . $manifest->version;
        $zipPath = $base . '.zip';
        PackageBuilder::writeZip($zipPath, $contents);

        $requires = $manifest->requires['modules'];
        ksort($requires, SORT_STRING);
        $data = [
            'format' => 1,
            'name' => $name,
            'version' => $manifest->version,
            'zip_sha256' => (string) hash_file('sha256', $zipPath),
            'zip_size' => (int) filesize($zipPath),
            'unpacked_size' => $unpacked,
            'files' => array_map(static fn (string $bytes): string => hash('sha256', $bytes), $contents),
            'requires' => ['core' => $manifest->requires['core']] + $requires,
            'built_at' => date('c'),
            'key_id' => $keyId,
            'kind' => ReleaseManifest::KIND_SITE_TEMPLATE,
            'widgets' => $manifest->widgets === [] ? new \stdClass() : $manifest->widgets,
        ];
        $bytes = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";

        // The signer and every site read the manifest with the same reader: refuse to write one they would refuse.
        try {
            ReleaseManifest::fromVerifiedBytes($bytes);
        } catch (PackageVerificationException $e) {
            @unlink($zipPath);
            throw new SiteTemplateException('TEMPLATE_MANIFEST_INVALID', 'The release manifest would be refused: ' . $e->getMessage());
        }
        if (file_put_contents($base . '.manifest.json', $bytes) === false) {
            @unlink($zipPath);
            throw new SiteTemplateException('TEMPLATE_PACKAGE_IO', 'Cannot write ' . $base . '.manifest.json');
        }
        $data['widgets'] = $manifest->widgets;

        return ['zip' => $zipPath, 'manifest' => $base . '.manifest.json', 'manifest_data' => $data];
    }

    /**
     * Source files of the package, relative and sorted. The audit already refused anything outside the allowlist, and
     * this list checks it again with the audit's own predicate; a previous CSS build (`frontend-build/`), the build's own
     * scratch folder (`theme/dev/`) and the authoring widget catalog (`widgets/catalog/`) are never packed.
     *
     * @return list<string>
     */
    private function sourceFiles(string $dir): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $relative = substr($file->getPathname(), strlen($dir) + 1);
            if (str_starts_with($relative, FrontendBuilder::BUILD_DIR . '/') || str_starts_with($relative, 'theme/dev/')
                || str_starts_with($relative, SiteTemplateAudit::SOURCE_ONLY)) {
                continue;
            }
            // Defence in depth after the audit: never pack a link or a path outside the package allowlist.
            if ($file->isLink() || ! SiteTemplateAudit::allowed($relative)) {
                throw new SiteTemplateException('TEMPLATE_FILE_NOT_ALLOWED', 'Not allowed in a template package: ' . $relative);
            }
            $files[] = $relative;
        }
        sort($files, SORT_STRING);

        return $files;
    }
}
