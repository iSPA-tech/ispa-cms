<?php

declare(strict_types=1);

namespace Cms\Core\Services\SiteTemplates;

use App\Support\SiteTemplates\SiteTemplateException;
use App\Support\SiteTemplates\TemplateExportContext;
use Cms\Core\Models\WidgetTheme;
use Cms\Core\Services\Modules\Packages\ReleaseManifest;
use Illuminate\Filesystem\Filesystem;

/**
 * Writes the content of a website template from the site it was built on: `content/<locale>/pages.json` and
 * `menus.json` (through the template importers' export), the pictures they use under `media/`, the markup of each
 * design used under `widgets/designs/<theme_key>.html`, and `widgets` (plus `content.home`) in template.json.
 *
 * Everything is exported into a scratch folder first. When a file it would write already exists with other bytes, the
 * export stops and writes nothing unless `$force` is set.
 */
final class SiteTemplateExporter
{
    public const PAGES_IMPORTER = 'content.pages';
    public const MENUS_IMPORTER = 'core.menus';

    /** A design key that is also a safe file name under widgets/designs/ (the audit's allowlist has no dot there). */
    public const DESIGN_FILE_PATTERN = '/^[a-z0-9][a-z0-9_\-]{0,80}$/';

    public function __construct(
        private readonly TemplateImporterRegistry $importers,
        private readonly TemplateMedia $media,
    ) {
    }

    /**
     * @param list<string> $pages page slugs to export besides the home page
     * @param list<string> $locales languages to export (default: the template's languages)
     * @return array{written: list<string>, warnings: list<string>}
     *
     * @throws SiteTemplateException TEMPLATE_NOT_FOUND, TEMPLATE_EXPORT_EMPTY, TEMPLATE_EXPORT_IMPORTER, TEMPLATE_EXPORT_EXISTS,
     *                               TEMPLATE_LANGUAGE_INVALID, TEMPLATE_DESIGN_KEY_INVALID
     */
    public function export(string $name, ?string $home, array $pages, array $locales, bool $force): array
    {
        $dir = SiteTemplatePackageBuilder::sourceDir($name);
        $template = json_decode((string) file_get_contents($dir . '/template.json'), true);
        if (! is_array($template) || array_is_list($template)) {
            throw new SiteTemplateException('TEMPLATE_MANIFEST_INVALID', 'template.json is not a JSON object.');
        }
        $slugs = array_values(array_unique(array_filter([$home, ...$pages], static fn ($s): bool => is_string($s) && $s !== '')));
        if ($slugs === []) {
            throw new SiteTemplateException('TEMPLATE_EXPORT_EMPTY', 'Name the pages to export with --home and --pages.');
        }
        $locales = $locales !== [] ? $locales : (array) ($template['languages']['available'] ?? []);
        foreach ($locales as $locale) {
            if (! is_string($locale) || preg_match('/^[a-z]{2,3}(?:[_-][A-Za-z]{2,4})?$/', $locale) !== 1) {
                throw new SiteTemplateException('TEMPLATE_LANGUAGE_INVALID', 'A language code is not valid: ' . json_encode($locale) . '.');
            }
        }
        $pagesImporter = $this->importers->get(self::PAGES_IMPORTER);
        $menusImporter = $this->importers->get(self::MENUS_IMPORTER);
        if ($pagesImporter === null || $menusImporter === null) {
            throw new SiteTemplateException('TEMPLATE_EXPORT_IMPORTER', 'The page and menu importers are not registered (Content off?).');
        }

        $files = new Filesystem();
        $scratch = sys_get_temp_dir() . '/site-template-export-' . bin2hex(random_bytes(6));
        $files->ensureDirectoryExists($scratch);
        try {
            $warnings = [];
            $widgets = [];
            foreach ($locales as $locale) {
                $context = new TemplateExportContext($slugs, (string) $locale, fn (string $url): string => $this->media->export($url, $scratch));
                $exported = $pagesImporter->export($context);
                if ($exported === []) {
                    $warnings[] = "No page of {$locale} matches the slugs given; content/{$locale}/ is left as it is.";
                    continue;
                }
                $missing = array_diff($slugs, array_column($exported, 'slug'));
                if ($missing !== []) {
                    $warnings[] = "Not found in {$locale}: " . implode(', ', $missing) . '.';
                }
                foreach ($exported as $page) {
                    foreach ((array) ($page['blocks'] ?? []) as $block) {
                        if (is_array($block) && ($block['type'] ?? null) === 'widget' && ($block['widget_key'] ?? '') !== '' && ($block['theme_key'] ?? '') !== '') {
                            $widgets[(string) $block['widget_key']][(string) $block['theme_key']] = true;
                        }
                    }
                }
                $this->writeJson($scratch . "/content/{$locale}/pages.json", $exported);
                $this->writeJson($scratch . "/content/{$locale}/menus.json", (object) $menusImporter->export($context));
            }

            foreach ($this->presetWidgets($dir) as [$widgetKey, $designKey]) {
                $widgets[$widgetKey][$designKey] = true;
            }
            ksort($widgets, SORT_STRING);
            // Keys come from the database and become file names: check them all before any markup is read.
            foreach ($widgets as $widgetKey => $designs) {
                if (preg_match(ReleaseManifest::WIDGET_KEY_PATTERN, (string) $widgetKey) !== 1) {
                    throw new SiteTemplateException('TEMPLATE_DESIGN_KEY_INVALID', 'The widget key ' . json_encode((string) $widgetKey) . ' cannot be used in a template.');
                }
                foreach (array_keys($designs) as $designKey) {
                    if (preg_match(self::DESIGN_FILE_PATTERN, (string) $designKey) !== 1) {
                        throw new SiteTemplateException('TEMPLATE_DESIGN_KEY_INVALID', 'The design key ' . json_encode((string) $designKey) . ' of widget ' . $widgetKey . ' cannot be used as widgets/designs/<key>.html; give the design a key of lowercase letters, digits, - and _.');
                    }
                }
            }
            $declared = [];
            foreach ($widgets as $widgetKey => $designs) {
                $declared[$widgetKey] = array_keys($designs);
                sort($declared[$widgetKey], SORT_STRING);
                foreach ($declared[$widgetKey] as $designKey) {
                    $markup = WidgetTheme::query()->where('theme_key', $designKey)->value('content');
                    if (! is_string($markup) || $markup === '') {
                        $warnings[] = "Design {$designKey} has no stored markup on this site; widgets/designs/{$designKey}.html is not written.";
                        continue;
                    }
                    $files->ensureDirectoryExists($scratch . '/widgets/designs');
                    file_put_contents($scratch . "/widgets/designs/{$designKey}.html", $markup);
                }
            }

            $conflicts = [];
            $written = [];
            foreach ($files->allFiles($scratch, true) as $file) {
                $relative = $file->getRelativePathname();
                $target = $dir . '/' . $relative;
                if (is_file($target) && hash_file('sha256', $target) === hash_file('sha256', $file->getPathname())) {
                    continue;
                }
                if (file_exists($target)) {
                    $conflicts[] = $relative;
                }
                $written[] = $relative;
            }
            if ($conflicts !== [] && ! $force) {
                sort($conflicts);
                throw new SiteTemplateException('TEMPLATE_EXPORT_EXISTS', 'These files exist and would change (run again with --force to overwrite): ' . implode(', ', $conflicts));
            }
            foreach ($written as $relative) {
                $files->ensureDirectoryExists(dirname($dir . '/' . $relative));
                $files->copy($scratch . '/' . $relative, $dir . '/' . $relative);
            }

            $template['widgets'] = $declared === [] ? new \stdClass() : $declared;
            if ($home !== null && $home !== '') {
                $template['content'] = ['home' => $home] + (is_array($template['content'] ?? null) ? $template['content'] : []);
            }
            $this->writeJson($dir . '/template.json', $template);
            $written[] = 'template.json';
            sort($written);

            return ['written' => $written, 'warnings' => [...$warnings, ...self::distributionWarnings()]];
        } finally {
            $files->deleteDirectory($scratch);
        }
    }

    /**
     * Warnings when `site-templates/` would leave the private checkout: the client deploy sync copies only the paths it
     * lists, and the open-source export copies every top-level folder it does not leave out. Both scripts live in the
     * workspace next to ispa-cms; a missing script is reported as not checked.
     *
     * @return list<string>
     */
    public static function distributionWarnings(?string $workspace = null): array
    {
        $workspace ??= dirname(base_path());
        $warnings = [];

        $export = $workspace . '/tools/open-source-export/export.py';
        if (! is_file($export)) {
            $warnings[] = 'Could not check the open-source export (tools/open-source-export/export.py is missing).';
        } elseif (preg_match('/^CMS_TOP_DIRS\s*=\s*\{(.*?)\}/ms', (string) file_get_contents($export), $m) !== 1) {
            $warnings[] = 'Could not check the open-source export (CMS_TOP_DIRS not found in tools/open-source-export/export.py).';
        } elseif (! str_contains($m[1], '"site-templates"')) {
            $warnings[] = 'The open-source export copies site-templates/: it is not in CMS_TOP_DIRS of tools/open-source-export/export.py.';
        }

        $sync = $workspace . '/tools/deploy/sync_project.py';
        if (! is_file($sync)) {
            $warnings[] = 'Could not check the client deploy sync (tools/deploy/sync_project.py is missing).';
        } else {
            $source = (string) file_get_contents($sync);
            foreach (['CMS_CORE_PATHS', 'CMS_MERGE_PATHS'] as $list) {
                if (preg_match('/^' . $list . '\s*=\s*\[(.*?)\]/ms', $source, $m) === 1 && str_contains($m[1], '"site-templates"')) {
                    $warnings[] = "The client deploy sync copies site-templates/: it is in {$list} of tools/deploy/sync_project.py.";
                }
            }
        }

        return $warnings;
    }

    /**
     * Widget and design keys of the preset placements (`theme/widgets/preset.json`, `{"contract": 1, "placements": [...]}`).
     *
     * @return list<array{0: string, 1: string}>
     */
    private function presetWidgets(string $dir): array
    {
        $preset = is_file($dir . '/theme/widgets/preset.json') ? json_decode((string) file_get_contents($dir . '/theme/widgets/preset.json'), true) : null;
        $pairs = [];
        foreach (is_array($preset['placements'] ?? null) ? $preset['placements'] : [] as $placement) {
            $widget = is_array($placement) ? ($placement['widget_key'] ?? null) : null;
            $design = is_array($placement) ? ($placement['design_key'] ?? null) : null;
            if (is_string($widget) && $widget !== '' && is_string($design) && $design !== '') {
                $pairs[] = [$widget, $design];
            }
        }

        return $pairs;
    }

    private function writeJson(string $path, mixed $data): void
    {
        (new Filesystem())->ensureDirectoryExists(dirname($path));
        file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
    }
}
