<?php

declare(strict_types=1);

namespace Cms\Content\Http\Controllers\Website;

use App\Http\Controllers\Controller;
use App\Support\LocaleManager;
use Cms\Content\Models\Author;
use Cms\Content\Models\Post;
use Cms\Content\Repositories\AuthorRepository;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Route;

/**
 * Public author page (`/tac-gia/{slug}` in Vietnamese, `/author/{slug}` in English): photo, bio and the published
 * posts the person wrote and translated, paginated separately. Only public authors of the running project resolve
 * (active, and with consent when linked to a site account); everything else is a 404. A URL language answers only while
 * that language is enabled for the web. The view extends the active project layout.
 */
class AuthorArchiveController extends Controller
{
    private const PER_PAGE = 12;

    public function __construct(private readonly AuthorRepository $authors)
    {
        parent::__construct();
    }

    public function vi(string $slug): View
    {
        return $this->show($slug, 'vi');
    }

    public function en(string $slug): View
    {
        return $this->show($slug, 'en');
    }

    private function show(string $slug, string $locale): View
    {
        abort_unless(self::localeEnabled($locale), 404);

        $author = $this->authors->findBySlug($slug);
        abort_unless($author instanceof Author && $author->isPublic(), 404);
        abort_unless(view()->exists(config('ispa-cms.folder') . 'layout.index'), 404);

        app()->setLocale($locale);

        $with = ['category', 'slugs:target_id,slug', 'images'];
        $written = $author->publishedPostsAs(Author::ROLE_AUTHOR)->with($with)
            ->paginate(self::PER_PAGE, [(new Post())->qualifyColumn('*')], 'page')->withQueryString();
        $translated = $author->publishedPostsAs(Author::ROLE_TRANSLATOR)->with($with)
            ->paginate(self::PER_PAGE, [(new Post())->qualifyColumn('*')], 'translations_page')->withQueryString();

        return view('content::pages.author', [
            'author' => $author,
            'avatarUrl' => $author->avatarUrl(),
            'written' => $written,
            'translated' => $translated,
            'isEmpty' => $written->total() === 0 && $translated->total() === 0,
            'canonical' => route('content.author.' . $locale, ['slug' => $author->slug]),
        ]);
    }

    /** The public URL of a listed post in the current language (document posts use the project's document route). */
    public static function postUrl(Post $post): ?string
    {
        $lang = app()->getLocale() === 'vi' ? 'vi' : 'en';
        $slug = $post->slug ?? $post->slugs->first()?->slug;
        $cate = $post->category?->slug;
        if (!$slug || !$cate) {
            return null;
        }
        $name = ($post->type === 'document' && Route::has('document.show.' . $lang)) ? 'document.show.' . $lang : 'article.' . $lang;

        return Route::has($name) ? route($name, ['cate' => $cate, 'slug' => $slug]) : null;
    }

    /** The URL language is on for the web, or no URL language is on and it is the site default (as ClassOnline). */
    private static function localeEnabled(string $locale): bool
    {
        if (LocaleManager::isWebLocaleEnabled($locale)) {
            return true;
        }
        foreach (['vi', 'en'] as $candidate) {
            if (LocaleManager::isWebLocaleEnabled($candidate)) {
                return false;
            }
        }

        return $locale === (LocaleManager::sanitize((string) config('app.locale')) ?? 'vi');
    }
}
