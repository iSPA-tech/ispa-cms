<?php

declare(strict_types=1);

namespace Cms\Content\Services\Authors;

use Cms\Content\Models\Author;
use Cms\Content\Models\Post;
use Illuminate\Support\Facades\Route;

/**
 * The visible byline of a post (plan 4.2 consent rule). Hidden or deleted authors are left out. An author linked to a
 * site account without public consent prints the translated word "Student" with no link; every other author prints
 * the name linked to the author page in the current URL language.
 */
final class PostAuthorPresenter
{
    /**
     * @return array{authors: list<array{name: string, url: string|null}>, translators: list<array{name: string, url: string|null}>}
     */
    public function byline(Post $post): array
    {
        $byline = ['authors' => [], 'translators' => []];
        if (!$post->exists) {
            return $byline;
        }

        $post->loadMissing('contributors');
        foreach ($post->contributors as $author) {
            if ($author->status !== Author::STATUS_ACTIVE) {
                continue;
            }
            $key = $author->pivot->role === Author::ROLE_TRANSLATOR ? 'translators' : 'authors';
            $byline[$key][] = $author->isPublic()
                ? ['name' => (string) $author->name, 'url' => self::authorUrl($author)]
                : ['name' => (string) __('content::text.authors.public.student'), 'url' => null];
        }

        return $byline;
    }

    /** The author page URL in the current language (`/tac-gia/{slug}` or `/author/{slug}`), or null without the route. */
    public static function authorUrl(Author $author): ?string
    {
        $name = 'content.author.' . (app()->getLocale() === 'vi' ? 'vi' : 'en');

        return Route::has($name) ? route($name, ['slug' => $author->slug]) : null;
    }
}
