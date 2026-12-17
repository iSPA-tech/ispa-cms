<?php

declare(strict_types=1);

namespace Cms\Content\Services;

use App\Services\AdminUpdateContentService;
use App\Services\Pipelines\AttachImagesInsideContent;
use App\Services\Pipelines\DetachImagesInsideContent;
use App\Services\Upload\AttachAndDetachImages;
use Cms\Content\Models\Post;
use Cms\Content\Services\Cache\ContentPostCacheInvalidationService;
use Cms\Core\Models\Upload;
use Cms\Core\Services\ImageVariantService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Pipeline;
use Throwable;

/**
 * The save sequence of the admin post editor, shared by `PostController` and the website template page importer: the
 * post row, its category and tag links, pictures inside the content, slug and SEO rows, preview variants, and the cache
 * invalidation that runs once the surrounding transaction commits. It never opens a transaction itself.
 */
final class PostPersistence
{
    /**
     * Save a new post the way the editor's store route does. The request carries what the editor sends next to the
     * post fields: `images`, `attachments`, `slugs` (`slug`), `seos` and optionally `category_id` and `tag_id`.
     */
    public function persistNew(Post $post, Request $request): void
    {
        $post->save();

        //  Update Content
        $this->syncContentLinks($request, $post);
        //  Sync images
        $post->syncImages($request->input('images', []));
        //  Sync Attachments
        $post->syncAttachments($request->input('attachments', []));
        //  Sync slug
        $post->syncSlug([
            ...$request->input('slugs', []), 'language_id' => $post->language_id,
            'type' => $post->type,
        ]);
        //  Sync SEO
        $post->syncSeo($request->input('seos', []));
        $this->warmCoverVariants($post);
        $this->warmContentImageVariants($post);

        $cacheAfter = $this->cacheSnapshot($post);
        DB::afterCommit(static function () use ($cacheAfter): void {
            app(ContentPostCacheInvalidationService::class)->invalidateSnapshots([], $cacheAfter);
        });
    }

    /** Category and tag links, then the pictures inside the content (detach before attach). */
    public function syncContentLinks(Request $request, Post $post): void
    {
        $service = new AdminUpdateContentService();
        $service->syncCategory($request, $post);
        $service->syncTag($request, $post);

        Pipeline::send($post)->through([
            DetachImagesInsideContent::class,
            AttachImagesInsideContent::class,
        ])->thenReturn();
    }

    public function warmCoverVariants(Post $post): void
    {
        if ($post->exists && method_exists($post, 'unsetRelation')) {
            $post->unsetRelation('image');
        }

        $image = $post->relationLoaded('image') ? $post->getRelation('image') : ($post->image ?? null);

        if (! $image instanceof Upload) {
            return;
        }

        try {
            app(ImageVariantService::class)->ensureContext($image, 'post.cover');
        } catch (Throwable $e) {
            Log::warning('Post cover variant warmup failed', [
                'post_id' => $post->id,
                'upload_id' => $image->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function warmContentImageVariants(Post $post): void
    {
        $imageIds = AttachAndDetachImages::imageIdsFromContent($post->content ?? []);

        if (empty($imageIds)) {
            return;
        }

        Upload::query()
            ->whereIn('id', $imageIds)
            ->get()
            ->each(function (Upload $upload) use ($post): void {
                try {
                    app(ImageVariantService::class)->ensureContext($upload, 'post.content');
                } catch (Throwable $e) {
                    Log::warning('Post content image variant warmup failed', [
                        'post_id' => $post->id,
                        'upload_id' => $upload->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            });
    }

    /** The cache keys of a post (slugs, categories, images) as the invalidation service reads them. */
    public function cacheSnapshot(mixed $model, bool $withTrashed = false): array
    {
        $post = $this->freshPost($model, $withTrashed);

        return app(ContentPostCacheInvalidationService::class)->snapshot($post);
    }

    public function freshPost(mixed $model, bool $withTrashed = false): ?Post
    {
        $id = $model instanceof Post ? $model->getKey() : $model;

        if (empty($id)) {
            return null;
        }

        $query = Post::query();

        if ($withTrashed) {
            $query->withTrashed();
        }

        return $query
            ->with([
                'slugs:id,slug,target_id,target_type,language_id',
                'categories:id,parent_id,language_id,type,status',
                'images:id',
            ])
            ->find((int) $id);
    }
}
