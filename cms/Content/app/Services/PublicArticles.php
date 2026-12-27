<?php

declare(strict_types=1);

namespace Cms\Content\Services;

use App\Constants\Constant;
use App\Enums\StatusEnum;
use Carbon\CarbonInterface;
use Cms\Content\Models\Post;
use Cms\Content\Sitemap\ContentSitemapUrls;
use Cms\Content\Support\PostUrl;
use Cms\Core\Models\Category;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The articles a stranger can open, for modules that announce them elsewhere (SocialHub: on a Facebook page). As in the
 * sitemap, only those in the website's own language: an address in another language answers 404 to a first visit.
 *
 * Bound as `content.public-articles`. A module that can do without Content asks `app()->bound('content.public-articles')`
 * and names no Content class: the binding is missing while Content is off, and in a Content older than this class.
 */
class PublicArticles
{
    /**
     * Articles that became public after `$since`, the newest first. An article without a publication time counts from the
     * moment it was made.
     *
     * @param  list<string>  $categories  category uuids, each with the categories below it; empty = all
     * @param  list<string>  $except  keys to leave out
     * @return list<array{key: string, title: string, summary: string, url: string, picture: int|null}> `key` stays the same for the
     *                                                                                                  life of the article; `picture` is the id of its main picture in the media center
     */
    public function since(CarbonInterface $since, array $categories = [], array $except = [], int $limit = 100): array
    {
        $after = $since->copy()->setTimezone((string) config('app.timezone', 'UTC'))->format('Y-m-d H:i:s');
        $query = $this->open()
            ->where(static fn (Builder $q) => $q->where('posts.published_at', '>', $after)
                ->orWhere(static fn (Builder $undated) => $undated->whereNull('posts.published_at')->where('posts.created_at', '>', $after)));
        if ($categories !== []) {
            $ids = $this->withChildren($categories);
            $query->where(static fn (Builder $q) => $q->whereIn('posts.category_id', $ids)
                ->orWhereHas('categories', static fn (Builder $filed) => $filed->whereIn('categories.id', $ids)));
        }

        return $query->with(['latestSlug', 'category.latestSlug', 'language', 'image'])
            ->orderByRaw('coalesce(posts.published_at, posts.created_at) desc')->orderByDesc('posts.id')
            // The keys are left out here and not in the query: a uuid column takes no other text on PostgreSQL.
            ->limit($limit + count($except))->get(['posts.id', 'posts.uuid', 'posts.name', 'posts.description', 'posts.type', 'posts.category_id', 'posts.language_id'])
            ->reject(static fn (Post $post): bool => in_array($post->uuid, $except, true))
            ->map(static fn (Post $post): array => [
                'key' => (string) $post->uuid,
                'title' => self::plain((string) $post->name),
                'summary' => self::plain((string) $post->description),
                'url' => PostUrl::for($post),
                'picture' => $post->image !== null ? (int) $post->image->id : null,
            ])
            ->filter(static fn (array $article): bool => $article['url'] !== null)
            ->take($limit)->values()->all();
    }

    /**
     * @param  list<string>  $keys  from since()
     * @return list<string> the keys of the articles that can still be opened
     */
    public function stillPublic(array $keys): array
    {
        return $keys === [] ? [] : $this->open()->whereIn('posts.uuid', $keys)->pluck('posts.uuid')->all();
    }

    /** @return list<array{uuid: string, name: string}> the categories of articles, each after the one it stands under */
    public function categories(): array
    {
        $language = ContentSitemapUrls::crawlerLanguage();
        $all = Category::query()->where('type', Constant::CATEGORY_TYPE_ARTICLE)->where('status', StatusEnum::PUBLISHED->value)
            ->where('language_id', $language['id'] ?? null)->whereNotNull('uuid')
            ->orderBy('priority')->orderBy('name')->get(['id', 'uuid', 'name', 'parent_id']);
        $below = $all->groupBy(static fn (Category $c): int => $all->contains('id', $c->parent_id) ? (int) $c->parent_id : 0);

        return $this->named($below, 0, '');
    }

    /** @return Builder<Post> */
    private function open(): Builder
    {
        return Post::query()->publicAt(now())->where('posts.type', 'post')
            ->where('posts.language_id', ContentSitemapUrls::crawlerLanguage()['id'] ?? null)
            ->whereNotNull('posts.category_id')->whereNotNull('posts.uuid');
    }

    /**
     * @param  Collection<int, Collection<int, Category>>  $below  by parent
     * @return list<array{uuid: string, name: string}>
     */
    private function named(Collection $below, int $parent, string $path): array
    {
        $named = [];
        foreach ($below->get($parent, []) as $category) {
            $name = $path.$category->name;
            array_push($named, ['uuid' => (string) $category->uuid, 'name' => $name], ...$this->named($below, (int) $category->id, $name.' › '));
        }

        return $named;
    }

    /**
     * @param  list<string>  $uuids
     * @return list<int>
     */
    private function withChildren(array $uuids): array
    {
        $all = Category::query()->where('type', Constant::CATEGORY_TYPE_ARTICLE)->get(['id', 'uuid', 'parent_id']);
        $ids = $all->whereIn('uuid', $uuids)->pluck('id')->all();
        do {
            $known = count($ids);
            $ids = array_values(array_unique([...$ids, ...$all->whereIn('parent_id', $ids)->pluck('id')->all()]));
        } while (count($ids) > $known);

        return $ids;
    }

    private static function plain(string $text): string
    {
        return (string) str(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5))->squish();
    }
}
