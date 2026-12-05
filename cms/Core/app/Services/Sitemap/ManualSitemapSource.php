<?php

namespace Cms\Core\Services\Sitemap;

use Cms\Core\Contracts\Sitemap\SitemapSource;
use Cms\Core\Models\Sitemap\SitemapOverride;

/**
 * The links an operator added by hand (overrides with action `include`), plus the site's home page.
 */
class ManualSitemapSource implements SitemapSource
{
    public function key(): string
    {
        return 'core.pages';
    }

    public function label(): string
    {
        return __('core::sitemap.sources.core_pages');
    }

    public function filters(): array
    {
        return [];
    }

    public function defaults(): array
    {
        return ['changefreq' => 'weekly', 'priority' => 1.0, 'refresh' => 'daily'];
    }

    public function entries(array $filters): iterable
    {
        // A project whose `/` only redirects (e.g. to a language home) turns this off: a sitemap lists final URLs.
        if (config('core.sitemap.include_home', true)) {
            yield new SitemapEntry(url('/'));
        }

        foreach (SitemapOverride::query()->where('action', SitemapOverride::INCLUDE)->orderBy('id')->cursor() as $override) {
            $url = (string) $override->url;
            yield new SitemapEntry(str_starts_with($url, '/') ? url($url) : $url, $override->updated_at);
        }
    }

    public function watches(): array
    {
        return [SitemapOverride::class];
    }
}
