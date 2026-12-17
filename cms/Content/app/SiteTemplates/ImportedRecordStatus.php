<?php

declare(strict_types=1);

namespace Cms\Content\SiteTemplates;

use App\Enums\StatusEnum;
use Cms\Content\Models\Post;
use Cms\Content\Services\Cache\ContentPostCacheInvalidationService;
use Cms\Content\Services\PostPersistence;
use Cms\Core\Models\Category;
use Illuminate\Support\Facades\DB;

/**
 * Publishes the pages, posts and categories a website template imported, or returns them to draft, the way the post
 * list's quick status change does: the status is saved through the model (so its observers run) and the post caches
 * are invalidated once the surrounding transaction commits.
 */
final class ImportedRecordStatus
{
    public function __construct(private readonly PostPersistence $posts)
    {
    }

    /**
     * @param list<array{type: string, id: int}> $records
     * @param list<string> $postTypes record types that are rows of the posts table (`page`, `post`)
     */
    public function set(array $records, bool $published, array $postTypes, bool $categories): void
    {
        $status = $published ? StatusEnum::STATUS_PUBLISHED->value : StatusEnum::STATUS_DRAFT->value;
        $of = static fn (array $types): array => array_values(array_unique(array_map(
            'intval',
            array_column(array_filter($records, static fn (array $r): bool => in_array($r['type'], $types, true)), 'id'),
        )));

        foreach (Post::query()->whereIn('id', $of($postTypes))->get() as $post) {
            if ($post->status === $status) {
                continue;
            }
            $before = $this->posts->cacheSnapshot($post);
            $post->status = $status;
            $post->save();
            $after = $this->posts->cacheSnapshot($post);
            DB::afterCommit(static function () use ($before, $after): void {
                app(ContentPostCacheInvalidationService::class)->invalidateSnapshots($before, $after);
            });
        }

        if ($categories) {
            foreach (Category::query()->whereIn('id', $of(['category']))->get() as $category) {
                if ($category->status !== $status) {
                    $category->status = $status;
                    $category->save();
                }
            }
        }
    }
}
