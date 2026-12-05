<?php

namespace Cms\Core\Services\Sitemap;

use Cms\Core\Contracts\Sitemap\SitemapSource;
use Illuminate\Contracts\Container\Container;

/**
 * Every sitemap source the enabled modules registered under {@see self::TAG}, keyed by source key.
 */
class SitemapSources
{
    public const TAG = 'cms.sitemap.sources';

    /** @var array<string, SitemapSource>|null */
    private ?array $sources = null;

    public function __construct(private readonly Container $container)
    {
    }

    /**
     * @return array<string, SitemapSource>
     */
    public function all(): array
    {
        if ($this->sources !== null) {
            return $this->sources;
        }

        // A project can switch off sources whose pages it does not serve (e.g. it answers 404 for the blog).
        $disabled = array_flip((array) config('core.sitemap.disabled_sources', []));
        $sources = [];
        foreach ($this->container->tagged(self::TAG) as $source) {
            if ($source instanceof SitemapSource && ! isset($disabled[$source->key()])) {
                $sources[$source->key()] = $source;
            }
        }

        return $this->sources = $sources;
    }

    public function get(string $key): ?SitemapSource
    {
        return $this->all()[$key] ?? null;
    }

    /**
     * Source keys that watch the given model class.
     *
     * @return list<string>
     */
    public function watching(string $modelClass): array
    {
        $keys = [];
        foreach ($this->all() as $key => $source) {
            foreach ($source->watches() as $watched) {
                if ($modelClass === $watched || is_subclass_of($modelClass, $watched)) {
                    $keys[] = $key;
                    break;
                }
            }
        }

        return $keys;
    }
}
