<?php

declare(strict_types=1);

namespace Cms\Core\Services\Widget\Hub;

use App\Contracts\Widget\WidgetDataProviderRegistrar;
use App\Services\WidgetQueryService;

/**
 * The data resolvers this site can serve: Core's `{query:type.name}` types (always, so the check works with the Widget
 * module off) plus every provider registered through the root {@see WidgetDataProviderRegistrar} (empty while the
 * Widget module is off), and {@see self::SITE_TOKENS} once the site's served `resources/css/app.css` build contains the
 * `site-primary-*` and `site-ink-*` palettes of `resources/css/site-tokens.css`. That last check reads the built file,
 * not the source: a Core upgrade on a CI-deployed site swaps PHP but not the built assets, so until the next deploy the
 * served CSS has no palette classes and a design using them would render without colors.
 */
final class WidgetResolverInventory
{
    /** Requirement of a design that uses the site palettes; a site whose CSS lacks them must refuse the bundle. */
    public const SITE_TOKENS = 'style:site-tokens';

    /** A rule of resources/css/site-tokens.css that every build importing it keeps. */
    private const SITE_TOKENS_MARKER = '--site-color-primary-50:';

    /** @param string|null $publicPath the site's public/ directory; defaults to public_path() */
    public function __construct(private readonly ?string $publicPath = null)
    {
    }

    /**
     * @return array<string, int> resolver key => highest version served, sorted by key
     */
    public function available(): array
    {
        $available = [];
        foreach (array_keys(WidgetQueryService::QUERY_TYPES) as $type) {
            $available['query:' . $type] = 1;
        }
        foreach (app(WidgetDataProviderRegistrar::class)->providers() as $provider) {
            $key = 'provider:' . $provider->key();
            $available[$key] = max($available[$key] ?? 0, $provider->version());
        }
        if ($this->siteTokensCompiled()) {
            $available[self::SITE_TOKENS] = 1;
        }
        ksort($available);

        return $available;
    }

    /**
     * What a bundle's `requires` asks for that this site cannot serve: each resolver missing or older than required,
     * and `renderer` when the bundle needs a newer renderer than {@see WidgetBundle::WIDGET_RENDERER_VERSION}.
     *
     * @param array{renderer?: int, resolvers?: array<string, int>} $requires
     * @return array<string, int> requirement => required version; empty when the site can serve the bundle
     */
    public function missing(array $requires): array
    {
        $missing = [];
        $renderer = (int) ($requires['renderer'] ?? 1);
        if ($renderer > WidgetBundle::WIDGET_RENDERER_VERSION) {
            $missing['renderer'] = $renderer;
        }

        $available = $this->available();
        foreach ($requires['resolvers'] ?? [] as $key => $version) {
            if (($available[$key] ?? 0) < (int) $version) {
                $missing[$key] = (int) $version;
            }
        }

        return $missing;
    }

    /** The Vite dev server serves the current source; otherwise the built app.css must contain the palettes. */
    private function siteTokensCompiled(): bool
    {
        $public = rtrim($this->publicPath ?? public_path(), '/');
        if (is_file($public . '/hot')) {
            return true;
        }
        $manifestPath = $public . '/build/manifest.json';
        $manifest = is_file($manifestPath) ? json_decode((string) file_get_contents($manifestPath), true) : null;
        $file = is_array($manifest) ? ($manifest['resources/css/app.css']['file'] ?? null) : null;
        $css = is_string($file) && !str_contains($file, '..') ? $public . '/build/' . $file : null;

        return $css !== null && is_file($css) && str_contains((string) file_get_contents($css), self::SITE_TOKENS_MARKER);
    }
}
