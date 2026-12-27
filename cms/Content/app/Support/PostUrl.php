<?php

declare(strict_types=1);

namespace Cms\Content\Support;

use App\Support\LocaleManager;
use Cms\Content\Models\Post;
use Illuminate\Support\Facades\Route;

/**
 * The public address of an article, in the article's own language and not in the visitor's: `/bai-viet/{cate}/{slug}` for a
 * Vietnamese one, `/blog/{cate}/{slug}` for an English one. A document has the project's document page where there is one.
 */
final class PostUrl
{
    /** Null when the article cannot be opened: it has no category or no address of its own, or the site has no page for its language. */
    public static function for(Post $post): ?string
    {
        $slug = $post->slug ?? $post->slugs->first()?->slug;
        $cate = $post->category?->slug;
        if (! $slug || ! $cate) {
            return null;
        }
        $lang = $post->language?->path ?: LocaleManager::siteDefault();
        $name = ($post->type === 'document' && Route::has('document.show.'.$lang)) ? 'document.show.'.$lang : 'article.'.$lang;

        return Route::has($name) ? route($name, ['cate' => $cate, 'slug' => $slug]) : null;
    }
}
