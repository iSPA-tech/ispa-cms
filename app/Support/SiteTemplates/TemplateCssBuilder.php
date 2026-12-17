<?php

declare(strict_types=1);

namespace App\Support\SiteTemplates;

use Cms\Core\Services\Modules\Packages\FrontendBuilder;
use Cms\Core\Services\Modules\Packages\PackageBuildException;
use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Filesystem as SymfonyFilesystem;

/**
 * Builds the two stylesheets of a website template at package time.
 *
 * - `theme.css` is a full site stylesheet: Default's site CSS entry (`projects/Default/dev/theme.css`, with its own
 *   sources, plugins and automatic source detection from the folder that holds `site-templates`, as Core builds it),
 *   plus the template's views and its widget designs. It loads last while the template is active, so one Tailwind
 *   build orders every base utility before its responsive variants for Core, module and template markup alike.
 *   Separate builds cannot do that: a base class in a later file beats a variant that only an earlier file holds.
 * - `designs.css` holds the widget designs only (no preflight). It loads for a template that is downloaded and has a
 *   design in use but is not the active one.
 *
 * The entry files are generated under `<templateDir>/theme/dev/` (not part of a package) and removed after the build.
 * The process is run by FrontendBuilder with `vite.theme.config.mjs`.
 */
final class TemplateCssBuilder
{
    public const CONFIG = 'vite.theme.config.mjs';

    /** Extensions a built file may have, besides `manifest.json`. */
    public const ALLOWED_EXTENSIONS = ['css', 'woff2', 'woff', 'png', 'webp', 'jpg', 'gif'];

    private const THEME = 'theme/dev/theme.css';

    private const DESIGNS = 'theme/dev/designs.css';

    /** Core's site palettes (`@theme inline` with fallbacks), shared with the site CSS. */
    private const SITE_TOKENS = 'resources/css/site-tokens.css';

    /** The site CSS entry of the Default project, the only host of website templates. */
    private const SITE_CSS = 'projects/Default/dev/theme.css';

    public function __construct(private readonly ?FrontendBuilder $frontend = null)
    {
    }

    /**
     * @return array<string, string> path under `frontend-build/` => bytes, sorted by path
     *
     * @throws SiteTemplateException TEMPLATE_CSS_BUILD when the build cannot run or its output is refused
     */
    public function build(string $templateDir): array
    {
        $dir = realpath($templateDir);
        if ($dir === false || ! is_dir($dir)) {
            throw new SiteTemplateException('TEMPLATE_CSS_BUILD', 'The template folder does not exist: ' . basename($templateDir) . '.');
        }
        $name = basename($dir);
        $prefix = basename(dirname($dir)) . '/' . $name . '/';
        $files = new Filesystem();
        $dev = $dir . '/theme/dev';
        $existed = is_dir($dev);

        try {
            $files->ensureDirectoryExists($dev);
            $tokens = $this->importPath($dev, self::SITE_TOKENS);
            $siteCss = $this->importPath($dev, self::SITE_CSS);
            if ($siteCss === null) {
                throw new SiteTemplateException('TEMPLATE_CSS_BUILD', 'The Default site stylesheet ' . self::SITE_CSS . ' is missing.');
            }
            $files->put($dir . '/' . self::THEME, $this->themeEntry($siteCss, $tokens));
            $files->put($dir . '/' . self::DESIGNS, $this->designsEntry($tokens));

            // VITE_TEMPLATE_FOLDER as Core's Default build sets it, for the content list of the Default Tailwind config.
            $out = ($this->frontend ?? new FrontendBuilder())->run($name, self::CONFIG, ['ISPA_TEMPLATE_DIR' => $dir, 'VITE_TEMPLATE_FOLDER' => 'Default'], self::ALLOWED_EXTENSIONS, [$dir]);
        } catch (PackageBuildException $e) {
            throw new SiteTemplateException('TEMPLATE_CSS_BUILD', $e->getMessage());
        } finally {
            $files->delete([$dir . '/' . self::THEME, $dir . '/' . self::DESIGNS]);
            if (! $existed) {
                @rmdir($dev);
            }
        }

        $this->checkManifest($name, $out, $prefix);

        return $out;
    }

    /**
     * The full site stylesheet: Default's site CSS entry (preflight, plugins, its sources and automatic detection),
     * the site palettes, then the template's views and designs as extra sources.
     */
    private function themeEntry(string $siteCss, ?string $siteTokens): string
    {
        return "@import \"" . $siteCss . "\";\n"
            . ($siteTokens !== null ? "@import \"" . $siteTokens . "\";\n" : '')
            . "@source \"../views/**/*.blade.php\";\n"
            . "@source \"../../widgets/designs/*.html\";\n";
    }

    /**
     * Theme variables and utilities only, no preflight; `important` as in the site CSS; one explicit source. The site
     * palettes (`site-primary-*`, `site-ink-*`) are imported too, so the designs style the palette classes they use
     * even on a site whose Core CSS was built before them.
     */
    private function designsEntry(?string $siteTokens): string
    {
        return "@import \"tailwindcss/theme.css\" layer(theme);\n"
            . ($siteTokens !== null ? "@import \"" . $siteTokens . "\";\n" : '')
            . "@import \"tailwindcss/utilities.css\" layer(utilities) important source(none);\n"
            . "@source \"../../widgets/designs/*.html\";\n";
    }

    /** Path of a Core file relative to the entry folder, or null when the file is missing. */
    private function importPath(string $entryDir, string $file): ?string
    {
        $target = realpath(base_path($file));
        $from = realpath($entryDir);
        if ($target === false || $from === false) {
            return null;
        }

        return (new SymfonyFilesystem())->makePathRelative(dirname($target), $from) . basename($target);
    }

    /** @param array<string, string> $out */
    private function checkManifest(string $name, array $out, string $prefix): void
    {
        $manifest = json_decode($out[FrontendBuilder::MANIFEST] ?? '', true);
        foreach ([self::THEME, self::DESIGNS] as $entry) {
            $file = is_array($manifest) ? ($manifest[$prefix . $entry]['file'] ?? null) : null;
            if (! is_string($file) || ! isset($out[$file])) {
                throw new SiteTemplateException('TEMPLATE_CSS_BUILD', 'The CSS build of ' . $name . ' wrote no ' . basename($entry) . '.');
            }
        }
    }
}
