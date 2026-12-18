<?php

declare(strict_types=1);

namespace Cms\Content\SiteTemplates;

use App\Contracts\SiteTemplates\PublishesImportedRecords;
use App\Contracts\SiteTemplates\RemovesImportedRecords;
use App\Contracts\SiteTemplates\TemplateContentImporter;
use App\Enums\StatusEnum;
use App\Models\Seo;
use App\Models\Slug;
use App\Support\SiteTemplates\SiteTemplateException;
use App\Support\SiteTemplates\TemplateExportContext;
use App\Support\SiteTemplates\TemplateImportContext;
use Cms\Content\Models\Post;
use Cms\Content\Services\PostPersistence;
use Cms\Core\Models\Category;
use Cms\Core\Models\Language;
use Cms\Core\Models\Upload;
use Cms\Core\Services\SiteTemplates\TemplateMedia;
use Illuminate\Http\Request;
use Cms\Content\Services\DeletedPostPurgeService;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Imports and exports the sample articles of a website template (`content/<locale>/posts.json`).
 *
 * A record is `{slug, name, description?, category?: {slug, name}, seo?, image?, blocks}`. Posts are saved the way the
 * admin article editor saves them (through {@see PostPersistence}) as drafts. The category is matched by slug within the
 * language: an existing category is reused untouched, a missing one is created with the same status as the posts
 * (a draft unless the context says published, so it is not public before the template is used) and recorded. A file is imported whole or not at all.
 */
final class PostsImporter implements TemplateContentImporter, RemovesImportedRecords, PublishesImportedRecords
{
    public function __construct(
        private readonly TemplateMedia $media,
        private readonly PostPersistence $posts,
    ) {
    }

    public function id(): string
    {
        return 'content.posts';
    }

    /**
     * Delete the posts and the categories a failed template run created, with their slug, SEO, category and media links (the editor's
     * permanent delete). Pictures are left to Core, which removes only the uploads the run created.
     */
    public function removeImported(array $records): void
    {
        $ids = array_column(array_filter($records, static fn (array $r): bool => $r['type'] === 'post'), 'id');
        if ($ids !== []) {
            app(DeletedPostPurgeService::class)->purgeSelected($ids, true, deferImages: true);
        }
        foreach (array_filter($records, static fn (array $r): bool => $r['type'] === 'category') as $record) {
            DB::transaction(static function () use ($record): void {
                Slug::query()->where('target_type', Category::class)->where('target_id', $record['id'])->delete();
                Category::withTrashed()->whereKey($record['id'])->forceDelete();
            });
        }
    }

    /** Publish the posts and categories a template imported, or return them to draft (the website template switcher). */
    public function setImportedPublished(array $records, bool $published): void
    {
        app(ImportedRecordStatus::class)->set($records, $published, ['post'], true);
    }

    public function import(array $records, TemplateImportContext $context): void
    {
        $languageId = Language::query()->where('path', $context->locale)->value('id');
        if ($languageId === null) {
            throw new SiteTemplateException('language_missing', "Language {$context->locale} is not set up on this site.");
        }

        // Everything that can be refused is checked before the first row is written.
        $posts = [];
        foreach ($records as $index => $record) {
            $posts[] = $this->checkPost($record, $index, $context);
        }

        DB::beginTransaction();
        try {
            $categories = [];
            $recorded = [];
            foreach ($posts as $post) {
                $this->createPost($post, (int) $languageId, $context, $categories, $recorded);
            }
            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            $this->media->discard($context->createdMedia());
            throw $e;
        }

        // The R2 copy waits for the commit, so a failed import never pushes anything to the cloud.
        $this->media->syncToCloud($context->createdMedia());
    }

    public function export(TemplateExportContext $context): array
    {
        $languageId = Language::query()->where('path', $context->locale)->value('id');
        $exported = [];

        foreach ($context->slugs as $slug) {
            $row = Slug::query()->where('slug', $slug)->where('category', 'post')
                ->where('target_type', Post::class)->when($languageId, fn ($q) => $q->where('language_id', $languageId))
                ->latest('id')->first();
            $post = $row === null ? null : Post::query()->where('type', 'post')->find($row->target_id);
            if ($post === null) {
                continue;
            }

            $record = ['slug' => $slug, 'name' => (string) $post->name];
            if (trim((string) $post->description) !== '') {
                $record['description'] = (string) $post->description;
            }
            $category = $post->category_id ? Category::query()->find($post->category_id) : null;
            if ($category !== null && $category->slug !== '') {
                $record['category'] = ['slug' => (string) $category->slug, 'name' => (string) $category->name];
            }
            $seo = Seo::query()->where('target_type', Post::class)->where('target_id', $post->id)
                ->when($languageId, fn ($q) => $q->where('language_id', $languageId))->first();
            if ($seo !== null) {
                $record['seo'] = ['title' => (string) $seo->title, 'description' => (string) $seo->description];
            }
            $cover = $post->image;
            if ($cover instanceof Upload && $cover->url) {
                $record['image'] = $context->exportMedia((string) $cover->url);
            }
            $record['blocks'] = array_map(fn ($block) => $this->exportBlock((array) $block, $context), (array) $post->content);
            $exported[] = $record;
        }

        return $exported;
    }

    /**
     * @return array<string, mixed> the record with its normalised slug
     */
    private function checkPost(mixed $record, int|string $index, TemplateImportContext $context): array
    {
        if (! is_array($record) || ! is_string($record['slug'] ?? null) || ! is_string($record['name'] ?? null) || trim($record['name']) === '') {
            throw new SiteTemplateException('post_invalid', "Post #{$index} needs a slug and a name.");
        }
        $slug = (string) str(trim($record['slug'], ' /'))->slug();
        if ($slug === '') {
            throw new SiteTemplateException('post_invalid', "Post #{$index} has no usable slug.");
        }
        $record['slug'] = $slug;

        if (isset($record['description']) && ! is_string($record['description'])) {
            throw new SiteTemplateException('post_invalid', "Post {$slug} has a description that is not text.");
        }
        $seo = $record['seo'] ?? [];
        if (! is_array($seo) || ! is_string($seo['title'] ?? '') || ! is_string($seo['description'] ?? '')) {
            throw new SiteTemplateException('seo_invalid', "Post {$slug} has a SEO title or description that is not text.");
        }
        if (isset($record['category'])) {
            $category = $record['category'];
            $categorySlug = is_array($category) && is_string($category['slug'] ?? null) ? (string) str(trim($category['slug'], ' /'))->slug() : '';
            if ($categorySlug === '' || ! is_string($category['name'] ?? null) || trim($category['name']) === '') {
                throw new SiteTemplateException('post_invalid', "Post {$slug} has a category without a slug and a name.");
            }
            $record['category'] = ['slug' => $categorySlug, 'name' => trim($category['name'])];
        }
        if (! is_array($record['blocks'] ?? [])) {
            throw new SiteTemplateException('block_invalid', "Post {$slug} has blocks that are not a list.");
        }

        $paths = [];
        if (isset($record['image'])) {
            $paths[] = $this->mediaPath($record['image'], "The cover of post {$slug}");
        }
        foreach (($record['blocks'] ?? []) as $position => $block) {
            if (! is_array($block) || ! in_array($block['type'] ?? null, ['text', 'image', 'video'], true)) {
                throw new SiteTemplateException('block_invalid', "Block #{$position} of post {$slug} must be a text, image or video block.");
            }
            if ($block['type'] !== 'image' && ! is_string($block['value'] ?? '')) {
                throw new SiteTemplateException('block_invalid', "Block #{$position} of post {$slug} needs a text value.");
            }
            if ($block['type'] === 'video' && trim((string) ($block['value'] ?? '')) !== ''
                && preg_match('/^(https?:\/\/|\/(?!\/))/i', trim((string) $block['value'])) !== 1) {
                throw new SiteTemplateException('block_invalid', "Block #{$position} of post {$slug} has a video address that is not http(s).");
            }
            if ($block['type'] === 'image') {
                foreach ((array) ($block['value'] ?? []) as $image) {
                    if (is_string($image) && $this->isExternalUrl($image)) {
                        continue;
                    }
                    $paths[] = $this->mediaPath($image, "Block #{$position} of post {$slug}");
                }
            }
        }
        foreach ($paths as $relative) {
            if (! $this->media->exists($context->packDir, $relative)) {
                throw new SiteTemplateException('media_missing', "Post {$slug} names a picture the template does not hold: {$relative}");
            }
        }

        return $record;
    }

    private function mediaPath(mixed $value, string $where): string
    {
        if (! is_string($value) || ! str_starts_with($value, 'media/')) {
            throw new SiteTemplateException('media_path_invalid', "{$where} names a picture that is not media/<file>.");
        }

        return $value;
    }

    private function isExternalUrl(string $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_URL) !== false && str_starts_with(strtolower($value), 'https://');
    }

    /**
     * @param array<string, mixed> $record a checked record
     * @param array<string, int> $categories category ids by slug, resolved earlier in this file
     * @param list<int> $recorded upload ids already reported to the sink
     */
    private function createPost(array $record, int $languageId, TemplateImportContext $context, array &$categories, array &$recorded): void
    {
        $categoryId = isset($record['category']) ? $this->category($record['category'], $languageId, $context, $categories) : null;

        $post = Post::query()->create([
            'uuid' => (string) str()->uuid(),
            'name' => $record['name'],
            'description' => $record['description'] ?? null,
            'type' => 'post',
            'language_id' => $languageId,
            'user_id' => auth()->id(),
            'category_id' => $categoryId,
            'status' => $context->status === 'published' ? StatusEnum::STATUS_PUBLISHED->value : StatusEnum::STATUS_DRAFT->value,
            'content' => [],
        ]);

        $post->content = array_map(function (array $block) use ($context): array {
            if ($block['type'] === 'image') {
                // The upload id travels in the snapshot; the editor's content pipeline attaches it to the post.
                $block['value'] = array_map(function (string $image) use ($context): array {
                    if ($this->isExternalUrl($image)) {
                        return ['url' => $image, 'name' => basename((string) parse_url($image, PHP_URL_PATH)), 'alt_text' => ''];
                    }
                    $media = $context->mediaWithId($image);

                    return ['id' => $media['id'], 'url' => $media['url'], 'name' => basename($image), 'alt_text' => ''];
                }, array_values(array_filter((array) ($block['value'] ?? []), 'is_string')));
            }

            return $block;
        }, array_values((array) ($record['blocks'] ?? [])));

        $seo = (array) ($record['seo'] ?? []);
        $input = [
            'slugs' => ['slug' => $this->freeSlug((string) $record['slug'], $languageId)],
            'seos' => [[
                'title' => (string) ($seo['title'] ?? $record['name']),
                'description' => (string) ($seo['description'] ?? ''),
                'language_id' => $languageId,
            ]],
        ];
        if ($categoryId !== null) {
            $input['category_id'] = [$categoryId];
        }
        if (isset($record['image'])) {
            $input['images'] = [['id' => $context->mediaWithId($record['image'])['id']]];
        }

        // The editor's own save: category link, pictures in content, cover, slug and SEO rows, variants, cache.
        $this->posts->persistNew($post, Request::create('/', 'POST', $input));

        $context->record('post', (int) $post->id, (string) $post->uuid);
        foreach ($context->createdMedia() as $created) {
            if (! in_array($created['upload_id'], $recorded, true)) {
                $recorded[] = $created['upload_id'];
                // Uploads have no uuid column; the record keeps only the id.
                $context->record('upload', $created['upload_id']);
            }
        }
    }

    /**
     * The category of this slug and language: an existing one is reused as it is, a missing one is created and recorded.
     *
     * @param array{slug: string, name: string} $wanted
     * @param array<string, int> $known
     */
    private function category(array $wanted, int $languageId, TemplateImportContext $context, array &$known): int
    {
        if (isset($known[$wanted['slug']])) {
            return $known[$wanted['slug']];
        }

        $existing = Slug::query()->where('slug', $wanted['slug'])->where('language_id', $languageId)
            ->where('target_type', Category::class)->latest('id')->value('target_id');
        if ($existing !== null && Category::query()->whereKey($existing)->exists()) {
            return $known[$wanted['slug']] = (int) $existing;
        }

        $category = Category::query()->create([
            'name' => $wanted['name'],
            'type' => 0,
            'language_id' => $languageId,
            'status' => $context->status === 'published' ? StatusEnum::STATUS_PUBLISHED->value : StatusEnum::STATUS_DRAFT->value,
        ]);
        $category->syncSlug(['slug' => $wanted['slug'], 'language_id' => $languageId]);
        $context->record('category', (int) $category->id, null);

        return $known[$wanted['slug']] = (int) $category->id;
    }

    /** `<slug>`, or `<slug>-2`, `-3`... when a post of that language already holds the address. */
    private function freeSlug(string $base, int $languageId): string
    {
        $candidate = $base;
        for ($n = 2; Slug::query()->where('slug', $candidate)->where('language_id', $languageId)
            ->where('target_type', Post::class)->exists(); $n++) {
            $candidate = $base . '-' . $n;
        }

        return $candidate;
    }

    private function exportBlock(array $block, TemplateExportContext $context): array
    {
        if (($block['type'] ?? null) === 'image') {
            $paths = array_values(array_filter(array_map(
                static fn ($image) => is_array($image) && ! empty($image['url']) ? $context->exportMedia((string) $image['url']) : null,
                (array) ($block['value'] ?? []),
            )));
            $block['value'] = count($paths) === 1 ? $paths[0] : $paths;
        }

        return $block;
    }
}
