<?php

namespace Cms\Core\Contracts\Sitemap;

use Cms\Core\Services\Sitemap\SitemapEntry;

/**
 * One family of public URLs a module puts in the site's sitemap (plan 2026-12-05-core-sitemap).
 *
 * Register an implementation in the module's service provider with
 * `$this->app->tag([MySource::class], \Cms\Core\Services\Sitemap\SitemapSources::TAG)`.
 * Core never reads the module's tables itself; a disabled module registers nothing, so its URLs disappear.
 */
interface SitemapSource
{
    /**
     * Stable machine key, e.g. `content.posts`. Never shown to operators.
     */
    public function key(): string;

    /**
     * Operator label (already translated).
     */
    public function label(): string;

    /**
     * Filters an operator may set on a group of this source, as a list of
     * `['key' => string, 'label' => string, 'multiple' => bool, 'options' => list<array{value: string, label: string}>]`.
     *
     * @return list<array<string, mixed>>
     */
    public function filters(): array;

    /**
     * Defaults for the group Core creates automatically:
     * `['changefreq' => ?string, 'priority' => ?float, 'refresh' => 'hourly'|'daily'|'weekly']`.
     *
     * @return array<string, mixed>
     */
    public function defaults(): array;

    /**
     * Every public, indexable URL of this source, in a stable order. Must stream (chunked queries) for large tables.
     * lastmod comes from the data (updated_at / published_at), never from the current time.
     *
     * @param array<string, mixed> $filters
     * @return iterable<SitemapEntry>
     */
    public function entries(array $filters): iterable;

    /**
     * Model classes whose saves or deletes can change this source's URLs; Core marks the source's groups for rebuild.
     *
     * @return list<class-string>
     */
    public function watches(): array;
}
