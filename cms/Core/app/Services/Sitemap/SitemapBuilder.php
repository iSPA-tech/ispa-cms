<?php

namespace Cms\Core\Services\Sitemap;

use Cms\Core\Contracts\Sitemap\SitemapSource;
use Cms\Core\Models\Sitemap\SitemapGroup;
use Cms\Core\Models\Sitemap\SitemapOverride;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Writes each sitemap group to static XML files under `storage/app/sitemaps` (plan 2026-12-05-core-sitemap §4).
 *
 * Every file is written to a temporary name and renamed into place, so a crawler never reads a half-written file;
 * a failed build keeps the previous files and records the error on the group.
 */
class SitemapBuilder
{
    /** Google allows 50 000 URLs per file; smaller files keep each rebuild cheap. */
    public const URLS_PER_FILE = 10000;

    public function __construct(private readonly SitemapSources $sources)
    {
    }

    public static function directory(): string
    {
        return storage_path('app/sitemaps');
    }

    public static function file(string $slug, int $number): string
    {
        return self::directory() . '/' . $slug . '-' . $number . '.xml';
    }

    /**
     * Absolute URL on the site's configured address (`app.url`), never on the request's Host header.
     */
    public static function siteUrl(string $path = ''): string
    {
        return rtrim((string) config('app.url'), '/') . '/' . ltrim($path, '/');
    }

    /**
     * Public URL of one sitemap file.
     */
    public static function fileUrl(string $slug, int $number): string
    {
        return self::siteUrl('sitemaps/' . $slug . '-' . $number . '.xml');
    }

    /**
     * Make sure every registered source has its automatic group.
     */
    public function syncGroups(): void
    {
        foreach ($this->sources->all() as $key => $source) {
            if (SitemapGroup::query()->where('source_key', $key)->where('is_auto', true)->exists()) {
                continue;
            }
            $defaults = $source->defaults();
            SitemapGroup::query()->create([
                'slug' => $this->uniqueSlug($key),
                'source_key' => $key,
                'label' => null,
                'filters' => [],
                'changefreq' => $defaults['changefreq'] ?? null,
                'priority' => $defaults['priority'] ?? null,
                'refresh' => in_array($defaults['refresh'] ?? null, SitemapGroup::REFRESH, true) ? $defaults['refresh'] : 'daily',
                'enabled' => true,
                'is_auto' => true,
                'dirty' => true,
            ]);
        }
    }

    /**
     * Rebuild the groups that are due (or all of them with `$force`). Returns the groups it built.
     *
     * @param list<string> $slugs limit to these group slugs
     * @return list<SitemapGroup>
     */
    public function buildDue(bool $force = false, array $slugs = []): array
    {
        $this->syncGroups();
        $now = Carbon::now();
        $built = [];

        $query = SitemapGroup::query()->where('enabled', true)->orderBy('id');
        if ($slugs !== []) {
            $query->whereIn('slug', $slugs);
        }
        foreach ($query->get() as $group) {
            if (! $force && ! $group->isDue($now)) {
                continue;
            }
            $this->build($group);
            $built[] = $group;
        }

        return $built;
    }

    /**
     * Rebuild one group now.
     */
    public function build(SitemapGroup $group): SitemapGroup
    {
        $source = $this->sources->get($group->source_key);
        if (! $source instanceof SitemapSource) {
            // A source switched off or uninstalled: its old files must leave the index, or crawlers keep reading them.
            for ($number = 1; is_file(self::file($group->slug, $number)); $number++) {
                @unlink(self::file($group->slug, $number));
            }
            $group->forceFill(['dirty' => false, 'last_error' => 'source_missing', 'url_count' => 0, 'file_count' => 0])->save();

            return $group;
        }

        // Clear the flag first: a change saved while this build runs marks the group again.
        $group->forceFill(['dirty' => false])->save();

        // Sources build URLs with url()/route(); pin them to app.url so a build started by a request never takes
        // the request's Host header.
        URL::forceRootUrl(rtrim((string) config('app.url'), '/'));
        try {
            [$urls, $files, $lastmod] = $this->write($group, $source);
        } catch (Throwable $exception) {
            report($exception);
            $group->forceFill(['last_error' => Str::limit($exception->getMessage(), 490)])->save();

            return $group;
        } finally {
            URL::forceRootUrl(null);
        }

        $group->forceFill([
            'url_count' => $urls,
            'file_count' => $files,
            'last_lastmod' => $lastmod,
            'last_built_at' => Carbon::now(),
            'last_error' => null,
        ])->save();

        return $group;
    }

    /**
     * @return array{0: int, 1: int, 2: ?DateTimeInterface}
     */
    private function write(SitemapGroup $group, SitemapSource $source): array
    {
        File::ensureDirectoryExists(self::directory());
        $excluded = array_flip(SitemapOverride::query()->where('action', SitemapOverride::EXCLUDE)->pluck('url_hash')->all());
        $seen = [];
        $urls = 0;
        $files = 0;
        $handle = null;
        $temp = [];
        $maxLastmod = null;

        try {
            foreach ($source->entries((array) ($group->filters ?? [])) as $entry) {
                if (! $entry instanceof SitemapEntry || ! preg_match('#^https?://#i', $entry->loc)) {
                    continue;
                }
                $hash = SitemapOverride::hash($entry->loc);
                if (isset($excluded[$hash]) || isset($seen[$hash])) {
                    continue;
                }
                $seen[$hash] = true;

                if ($handle === null || $urls % self::URLS_PER_FILE === 0) {
                    if ($handle !== null) {
                        $this->close($handle);
                    }
                    $files++;
                    $temp[$files] = self::file($group->slug, $files) . '.' . Str::random(8) . '.tmp';
                    $handle = fopen($temp[$files], 'wb') ?: throw new RuntimeException('Cannot write sitemap file');
                    fwrite($handle, SitemapXml::URLSET_OPEN);
                }

                fwrite($handle, SitemapXml::url($entry, $group->changefreq, $group->priority));
                $urls++;
                if ($entry->lastmod !== null && ($maxLastmod === null || $entry->lastmod > $maxLastmod)) {
                    $maxLastmod = $entry->lastmod;
                }
            }
            if ($handle !== null) {
                $this->close($handle);
                $handle = null;
            }
        } catch (Throwable $exception) {
            if (is_resource($handle)) {
                fclose($handle);
            }
            foreach ($temp as $path) {
                @unlink($path);
            }
            throw $exception;
        }

        foreach ($temp as $number => $path) {
            rename($path, self::file($group->slug, $number));
        }
        // Files beyond the new count belong to an older, larger build.
        for ($number = $files + 1; is_file(self::file($group->slug, $number)); $number++) {
            @unlink(self::file($group->slug, $number));
        }

        return [$urls, $files, $maxLastmod];
    }

    /**
     * @param resource $handle
     */
    private function close($handle): void
    {
        fwrite($handle, SitemapXml::URLSET_CLOSE);
        fclose($handle);
    }

    private function uniqueSlug(string $key): string
    {
        $base = Str::slug(str_replace('.', '-', $key)) ?: 'group';
        $slug = $base;
        for ($i = 2; SitemapGroup::query()->where('slug', $slug)->exists(); $i++) {
            $slug = $base . '-' . $i;
        }

        return $slug;
    }
}
