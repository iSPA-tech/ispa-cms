<?php

declare(strict_types=1);

namespace App\View\Components;

use App\Support\SiteTemplates\DesignUsageCache;
use App\Support\SiteTemplates\RuntimeTemplates;
use App\Support\SiteTemplates\SiteTemplatePreview;
use App\Support\Themes\SiteTheme;
use Cms\Core\Services\Modules\Packages\RuntimeAssets;
use Cms\Core\Services\Widget\Catalog\WidgetUsageService;
use Illuminate\Foundation\Vite;
use Illuminate\Support\HtmlString;
use Illuminate\View\Component;
use Throwable;

/**
 * The site stylesheets, in order: Default's site CSS (`ispa-cms.template_tailwind_css` through Vite), the
 * `designs.css` of each downloaded template that is not the active one and has a design in use on a published page or
 * in a layout (its full `theme.css` instead while no template is active) (checked through WidgetUsageService, once per request), then the active website template's `theme.css`
 * last. That file is a full site stylesheet built with the template's views and designs (see TemplateCssBuilder), so
 * its base utilities and responsive variants keep their order for every view on the page; the active template's own
 * `designs.css` is not loaded. Core's site CSS stays first: it covers classes a newer Core added after the template
 * was built. Template CSS URLs come from the Vite manifest published with that template version under
 * `public/runtime-assets/templates/<Name>/<version>/`; a stylesheet that is not published is left out.
 *
 * Usage in a layout: `<x-theme-styles />`, in place of `@vite([config('ispa-cms.template_tailwind_css')])`.
 */
class ThemeStyles extends Component
{
    /** @return list<string> stylesheet URLs in load order, after Default's site CSS */
    public static function templateStylesheets(): array
    {
        $theme = SiteTheme::current();
        $active = $theme?->source === SiteTheme::SOURCE_RUNTIME ? [$theme->name => (string) $theme->version] : [];

        // The active template counts as downloaded (also on the local `dev` link, which RuntimeTemplates::installed()
        // leaves out, being a link and not a version folder), so the usage answer stays the same key for both.
        $installed = RuntimeTemplates::installed();
        foreach ($active as $name => $version) {
            if (! in_array($version, $installed[$name] ?? [], true)) {
                $installed[$name] = [...($installed[$name] ?? []), $version];
            }
        }
        // A website template preview (SiteTheme::current() already answers the candidate) works the answer out
        // without any cache, so a preview never fills the cross-request answer or this request's copy of it.
        $inUse = SiteTemplatePreview::current() === null
            ? self::designsInUse($installed, $active)
            : self::computeDesignsInUse(...self::wantedDesigns($installed, $active));

        // With no active template, a template whose designs are still in use (kept pages after going back to the
        // original look) loads its full theme.css instead of designs.css: a designs-only build loaded after Core's site
        // CSS would let its base utilities override Core's responsive variants on every page.
        $file = $active === [] ? 'theme.css' : 'designs.css';
        $urls = [];
        foreach ($installed as $name => $versions) {
            if (isset($inUse[$name]) && ! isset($active[$name])) {
                $urls[] = self::stylesheet($name, $inUse[$name], $file);
            }
        }
        foreach ($active as $name => $version) {
            $urls[] = self::stylesheet($name, $version, 'theme.css');
        }

        return array_values(array_filter($urls));
    }

    public function render(): HtmlString
    {
        $html = '';
        $siteCss = config('ispa-cms.template_tailwind_css');
        if (is_string($siteCss) && $siteCss !== '') {
            $html .= app(Vite::class)([$siteCss])->toHtml();
        }
        foreach (self::templateStylesheets() as $url) {
            $html .= '<link rel="stylesheet" href="' . e($url) . '">';
        }

        return new HtmlString($html);
    }

    /**
     * Downloaded templates with a design in use, name => version whose designs.css loads (the active version, else the
     * newest). The answer is kept in the container, so it lasts one request and one query pass.
     *
     * @param array<string, list<string>> $installed
     * @param array<string, string>       $active
     * @return array<string, string>
     */
    private static function designsInUse(array $installed, array $active): array
    {
        $cacheKey = 'site-templates.designs-in-use';
        if (app()->bound($cacheKey) && app($cacheKey)['for'] === [$installed, $active]) {
            return app($cacheKey)['result'];
        }

        [$wanted, $versions] = self::wantedDesigns($installed, $active);
        $result = DesignUsageCache::remember(json_encode([$installed, $active, $wanted]) ?: '', static fn (): array => self::computeDesignsInUse($wanted, $versions));
        app()->instance($cacheKey, ['for' => [$installed, $active], 'result' => $result]);

        return $result;
    }

    /**
     * The designs each downloaded template declares (name => widget key => theme keys), and the version whose
     * designs.css would load (the active version, else the newest).
     *
     * @param array<string, list<string>> $installed
     * @param array<string, string>       $active
     * @return array{0: array<string, array<string, list<string>>>, 1: array<string, string>}
     */
    private static function wantedDesigns(array $installed, array $active): array
    {
        $versions = [];
        $wanted = [];
        foreach ($installed as $name => $list) {
            $version = $active[$name] ?? $list[array_key_last($list)];
            $manifest = json_decode((string) @file_get_contents(RuntimeTemplates::versionDir($name, $version) . '/template.json'), true);
            foreach (is_array($manifest) && is_array($manifest['widgets'] ?? null) ? $manifest['widgets'] : [] as $widgetKey => $themeKeys) {
                if (is_string($widgetKey) && is_array($themeKeys)) {
                    $versions[$name] = $version;
                    $wanted[$name][$widgetKey] = array_values(array_filter($themeKeys, 'is_string'));
                }
            }
        }

        return [$wanted, $versions];
    }

    /**
     * @param array<string, array<string, list<string>>> $wanted
     * @param array<string, string>                      $versions
     * @return array<string, string>
     */
    private static function computeDesignsInUse(array $wanted, array $versions): array
    {
        $out = [];
        if ($wanted === []) {
            return $out;
        }
        $merged = [];
        foreach ($wanted as $designs) {
            foreach ($designs as $widgetKey => $themeKeys) {
                $merged[$widgetKey] = array_values(array_unique([...($merged[$widgetKey] ?? []), ...$themeKeys]));
            }
        }
        try {
            $used = app(WidgetUsageService::class)->designsInUse($merged);
        } catch (Throwable) {
            // Without the database (or its tables) no design is known to be in use.
            $used = [];
        }
        foreach ($wanted as $name => $designs) {
            foreach ($designs as $widgetKey => $themeKeys) {
                if (array_intersect($themeKeys, $used[$widgetKey] ?? []) !== []) {
                    $out[$name] = $versions[$name];
                    break;
                }
            }
        }

        return $out;
    }

    private static function stylesheet(string $name, string $version, string $file): ?string
    {
        $root = RuntimeAssets::path();
        if ($root === null) {
            return null;
        }
        $assetName = RuntimeAssets::TEMPLATES_FOLDER . '/' . $name;
        $manifest = json_decode((string) @file_get_contents("{$root}/{$assetName}/{$version}/" . RuntimeAssets::MANIFEST), true);
        $built = is_array($manifest) ? ($manifest["site-templates/{$name}/theme/dev/{$file}"]['file'] ?? null) : null;
        if (! is_string($built) || str_contains($built, '..')) {
            return null;
        }

        return RuntimeAssets::url($assetName, $version) . '/' . $built;
    }
}
