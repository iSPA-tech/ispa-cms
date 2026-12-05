<?php

namespace Cms\Content\Sitemap;

use App\Enums\StatusEnum;
use Cms\Core\Contracts\Sitemap\SitemapSource;
use Cms\Core\Models\Category;
use Cms\Core\Services\Sitemap\SitemapEntry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;

/**
 * Published article categories (`/bai-viet/{slug}`, `/blog/{slug}` in English) of the crawler's language.
 */
class CategorySitemapSource implements SitemapSource
{
    public function key(): string
    {
        return 'content.categories';
    }

    public function label(): string
    {
        return __('content::sitemap.categories');
    }

    public function filters(): array
    {
        return [];
    }

    public function defaults(): array
    {
        return ['changefreq' => 'daily', 'priority' => 0.7, 'refresh' => 'daily'];
    }

    public function entries(array $filters): iterable
    {
        $language = ContentSitemapUrls::crawlerLanguage();
        $route = $language ? 'category.' . $language['path'] : null;
        if ($language === null || ! Route::has($route)) {
            return;
        }

        $category = new Category();
        $table = $category->getTable();
        $query = Category::query()
            ->where($table . '.type', 0)
            ->where($table . '.status', StatusEnum::PUBLISHED->value)
            ->where($table . '.language_id', $language['id'])
            ->select([$table . '.id', $table . '.updated_at'])
            ->addSelect(['category_slug' => ContentSitemapUrls::latestSlug($category->getMorphClass(), $table)])
            ->toBase();

        foreach ($query->lazyById(1000, $table . '.id', 'id') as $row) {
            if ($row->category_slug) {
                yield new SitemapEntry(route($route, ['slug' => $row->category_slug]), $row->updated_at ? Carbon::parse($row->updated_at) : null);
            }
        }
    }

    public function watches(): array
    {
        return [Category::class, \App\Models\Slug::class];
    }
}
