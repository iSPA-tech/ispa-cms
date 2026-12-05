<?php

namespace Cms\Content\Sitemap;

use App\Enums\StatusEnum;
use Cms\Content\Models\Post;
use Cms\Core\Contracts\Sitemap\SitemapSource;
use Cms\Core\Models\Category;
use Cms\Core\Services\Sitemap\SitemapEntry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;

/**
 * Published articles (`/bai-viet/{category}/{slug}`, `/blog/...` in English) of the crawler's language.
 */
class PostSitemapSource implements SitemapSource
{
    public function key(): string
    {
        return 'content.posts';
    }

    public function label(): string
    {
        return __('content::sitemap.posts');
    }

    public function filters(): array
    {
        $language = ContentSitemapUrls::crawlerLanguage();
        $options = Category::query()
            ->where('type', 0)
            ->where('status', StatusEnum::PUBLISHED->value)
            ->when($language, static fn ($query) => $query->where('language_id', $language['id']))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(static fn (Category $category): array => ['value' => (string) $category->id, 'label' => (string) $category->name])
            ->all();

        return [['key' => 'categories', 'label' => __('content::sitemap.filter_categories'), 'multiple' => true, 'options' => $options]];
    }

    public function defaults(): array
    {
        return ['changefreq' => 'weekly', 'priority' => 0.6, 'refresh' => 'daily'];
    }

    public function entries(array $filters): iterable
    {
        $language = ContentSitemapUrls::crawlerLanguage();
        $route = $language ? 'article.' . $language['path'] : null;
        if ($language === null || ! Route::has($route)) {
            return;
        }

        $post = new Post();
        $table = $post->getTable();
        $categories = array_values(array_filter(array_map('intval', (array) ($filters['categories'] ?? []))));

        $query = Post::query()
            ->publicAt(Carbon::now())
            ->where($table . '.language_id', $language['id'])
            ->whereNotNull($table . '.category_id')
            ->where(static fn ($query) => $query->where($table . '.type', 'post')->orWhereNull($table . '.type')->orWhere($table . '.type', ''))
            ->when($categories !== [], static fn ($query) => $query->whereIn($table . '.category_id', $categories))
            ->select([$table . '.id', $table . '.updated_at'])
            ->addSelect([
                'post_slug' => ContentSitemapUrls::latestSlug($post->getMorphClass(), $table),
                'category_slug' => ContentSitemapUrls::latestSlug((new Category())->getMorphClass(), $table, 'category_id'),
            ])
            ->toBase();

        foreach ($query->lazyById(1000, $table . '.id', 'id') as $row) {
            if (! $row->post_slug || ! $row->category_slug) {
                continue;
            }
            yield new SitemapEntry(
                route($route, ['cate' => $row->category_slug, 'slug' => $row->post_slug]),
                $row->updated_at ? Carbon::parse($row->updated_at) : null,
            );
        }
    }

    public function watches(): array
    {
        return [Post::class, Category::class, \App\Models\Slug::class];
    }
}
