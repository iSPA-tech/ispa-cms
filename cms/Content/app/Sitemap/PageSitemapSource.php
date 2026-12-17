<?php

namespace Cms\Content\Sitemap;

use Cms\Content\Models\Post;
use Cms\Core\Contracts\Sitemap\SitemapSource;
use Cms\Core\Services\Sitemap\SitemapEntry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;

/**
 * Published pages: at their root address (`/{slug}`) on a Default site, where the root page route serves them (the
 * rule MenuItemUrlResolver uses for page links), and at `/about/{slug}` everywhere else.
 */
class PageSitemapSource implements SitemapSource
{
    public function key(): string
    {
        return 'content.pages';
    }

    public function label(): string
    {
        return __('content::sitemap.pages');
    }

    public function filters(): array
    {
        return [];
    }

    public function defaults(): array
    {
        return ['changefreq' => 'monthly', 'priority' => 0.5, 'refresh' => 'daily'];
    }

    public function entries(array $filters): iterable
    {
        $rootAddresses = config('ispa-cms.folder_name', 'Default') === 'Default';
        if (! $rootAddresses && ! Route::has('reader')) {
            return;
        }

        $post = new Post();
        $table = $post->getTable();
        $query = Post::query()
            ->publicAt(Carbon::now())
            ->where($table . '.type', 'page')
            ->select([$table . '.id', $table . '.updated_at'])
            ->addSelect(['page_slug' => ContentSitemapUrls::latestSlug($post->getMorphClass(), $table)])
            ->toBase();

        foreach ($query->lazyById(1000, $table . '.id', 'id') as $row) {
            if ($row->page_slug) {
                yield new SitemapEntry($rootAddresses ? url($row->page_slug) : route('reader', ['slug' => $row->page_slug]), $row->updated_at ? Carbon::parse($row->updated_at) : null);
            }
        }
    }

    public function watches(): array
    {
        return [Post::class, \App\Models\Slug::class];
    }
}
