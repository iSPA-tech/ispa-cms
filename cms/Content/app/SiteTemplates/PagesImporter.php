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
use Cms\Content\Support\ReservedPageSlugs;
use Cms\Core\Models\Language;
use Cms\Core\Models\Upload;
use Cms\Core\Services\SiteTemplates\TemplateMedia;
use Cms\Content\Services\PostPersistence;
use Cms\Core\Services\Widget\LegacyWidgetReferenceResolver;
use Illuminate\Http\Request;
use Cms\Content\Services\DeletedPostPurgeService;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Imports and exports Content pages of a website template (`content/<locale>/pages.json`).
 *
 * Pages are saved the way the admin page editor saves them: a `page` post with its slug and SEO rows, widget blocks
 * holding `widget_id` and `template_id` (the page view reads ids), pictures in the media centre attached to the
 * page, and the page style in `posts.config`. A file is imported whole or not at all.
 */
final class PagesImporter implements TemplateContentImporter, RemovesImportedRecords, PublishesImportedRecords
{
    private const IMAGE_FILE = '/\.(png|jpe?g|webp|gif)(\?.*)?$/i';

    public function __construct(
        private readonly LegacyWidgetReferenceResolver $widgets,
        private readonly TemplateMedia $media,
        private readonly PostPersistence $posts,
    ) {
    }

    public function id(): string
    {
        return 'content.pages';
    }

    /**
     * Delete the pages a failed template run created, with their slug, SEO, category and media links (the editor's
     * permanent delete). Pictures are left to Core, which removes only the uploads the run created.
     */
    public function removeImported(array $records): void
    {
        $ids = array_column(array_filter($records, static fn (array $r): bool => $r['type'] === 'page'), 'id');
        if ($ids !== []) {
            app(DeletedPostPurgeService::class)->purgeSelected($ids, true, deferImages: true);
        }
    }

    /** Publish the pages a template imported, or return them to draft (the website template switcher). */
    public function setImportedPublished(array $records, bool $published): void
    {
        app(ImportedRecordStatus::class)->set($records, $published, ['page'], false);
    }

    public function import(array $records, TemplateImportContext $context): void
    {
        $languageId = Language::query()->where('path', $context->locale)->value('id');
        if ($languageId === null) {
            throw new SiteTemplateException('language_missing', "Language {$context->locale} is not set up on this site.");
        }

        // Everything that can be refused is checked before the first row is written.
        $identities = [];
        $pages = [];
        foreach ($records as $index => $record) {
            $pages[] = $this->checkPage($record, $index, $context, $identities);
        }

        DB::beginTransaction();
        try {
            $recorded = [];
            foreach ($pages as $page) {
                $this->createPage($page, (int) $languageId, $context, $identities, $recorded);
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
        $pages = [];
        foreach ($context->slugs as $slug) {
            $row = Slug::query()->where('slug', $slug)->where('category', 'page')
                ->where('target_type', Post::class)->when($languageId, fn ($q) => $q->where('language_id', $languageId))
                ->latest('id')->first();
            $post = $row === null ? null : Post::query()->where('type', 'page')->find($row->target_id);
            if ($post === null) {
                continue;
            }
            $seo = Seo::query()->where('target_type', Post::class)->where('target_id', $post->id)
                ->when($languageId, fn ($q) => $q->where('language_id', $languageId))->first();

            $page = [
                'slug' => $slug,
                'name' => (string) $post->name,
                'seo' => ['title' => (string) ($seo?->title ?? ''), 'description' => (string) ($seo?->description ?? '')],
            ];
            if (! empty($post->config['page_layout'])) {
                $page['page_layout'] = (string) $post->config['page_layout'];
            }
            $page['blocks'] = array_map(fn ($block) => $this->exportBlock((array) $block, $context), (array) $post->content);
            $pages[] = $page;
        }

        return $pages;
    }

    /**
     * Validate one record and return it with its normalised slug.
     *
     * @param array<string, array{widget_id: int, template_id: int}> $identities filled with the resolved widget keys
     * @return array<string, mixed>
     */
    private function checkPage(mixed $record, int|string $index, TemplateImportContext $context, array &$identities): array
    {
        if (! is_array($record) || ! is_string($record['slug'] ?? null) || ! is_string($record['name'] ?? null) || trim($record['name']) === '') {
            throw new SiteTemplateException('page_invalid', "Page #{$index} needs a slug and a name.");
        }
        // The editor's slug rule: the slug is slugified, and nothing left means no address.
        $slug = (string) str(trim($record['slug'], " /"))->slug();
        if ($slug === '') {
            throw new SiteTemplateException('page_invalid', "Page #{$index} has no usable slug.");
        }
        $record['slug'] = $slug;

        $seo = $record['seo'] ?? [];
        if (! is_array($seo) || ! is_string($seo['title'] ?? '') || ! is_string($seo['description'] ?? '')) {
            throw new SiteTemplateException('seo_invalid', "Page {$slug} has a SEO title or description that is not text.");
        }
        if (isset($record['page_layout']) && ! is_string($record['page_layout'])) {
            throw new SiteTemplateException('page_invalid', "Page {$slug} has a page style that is not text.");
        }
        if (! is_array($record['blocks'] ?? [])) {
            throw new SiteTemplateException('block_invalid', "Page {$slug} has blocks that are not a list.");
        }
        foreach (($record['blocks'] ?? []) as $position => $block) {
            $this->checkBlock($block, $slug, $position, $context, $identities);
        }

        return $record;
    }

    /** @param array<string, array{widget_id: int, template_id: int}> $identities filled with the resolved widget keys */
    private function checkBlock(mixed $block, string $slug, int|string $position, TemplateImportContext $context, array &$identities): void
    {
        if (! is_array($block) || ! is_string($block['type'] ?? null)) {
            throw new SiteTemplateException('block_invalid', "Block #{$position} of page {$slug} has no type.");
        }
        if ($block['type'] === 'widget') {
            $key = (string) ($block['widget_key'] ?? '') . '|' . (string) ($block['theme_key'] ?? '');
            $identity = $this->widgets->resolve(0, 0, (string) ($block['widget_key'] ?? ''), (string) ($block['theme_key'] ?? ''));
            if ($identity === null || ($block['widget_key'] ?? '') === '' || ($block['theme_key'] ?? '') === '') {
                throw new SiteTemplateException('unknown_theme_key', "Block #{$position} of page {$slug} uses an unknown widget design ({$key}).");
            }
            $identities[$key] = ['widget_id' => $identity['widget_id'], 'template_id' => $identity['template_id']];
            $paths = $this->mediaPaths($block['value'] ?? null);
        } elseif ($block['type'] === 'image') {
            $paths = [];
            foreach ((array) ($block['value'] ?? []) as $image) {
                if (is_string($image) && $this->isExternalUrl($image)) {
                    continue;
                }
                if (! is_string($image) || ! str_starts_with($image, 'media/')) {
                    throw new SiteTemplateException('media_path_invalid', "Block #{$position} of page {$slug} names a picture that is neither media/<file> nor an https address.");
                }
                $paths[] = $image;
            }
        } else {
            return;
        }
        foreach ($paths as $relative) {
            if (! $this->media->exists($context->packDir, $relative)) {
                throw new SiteTemplateException('media_missing', "Page {$slug} names a picture the template does not hold: {$relative}");
            }
        }
    }

    private function isExternalUrl(string $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_URL) !== false && str_starts_with(strtolower($value), 'https://');
    }

    /** @return list<string> every `media/<file>` string inside a block value */
    private function mediaPaths(mixed $value): array
    {
        if (is_string($value)) {
            return str_starts_with($value, 'media/') ? [$value] : [];
        }

        return is_array($value) ? array_merge([], ...array_map(fn ($v) => $this->mediaPaths($v), array_values($value))) : [];
    }

    /**
     * @param array<string, mixed> $record a checked record
     * @param list<int> $recorded upload ids already reported to the sink
     */
    private function createPage(array $record, int $languageId, TemplateImportContext $context, array $identities, array &$recorded): void
    {
        $slug = $this->freeSlug((string) $record['slug'], $languageId);
        $layout = $record['page_layout'] ?? null;

        $post = Post::query()->create([
            'uuid' => (string) str()->uuid(),
            'name' => $record['name'],
            'type' => 'page',
            'language_id' => $languageId,
            'user_id' => auth()->id(),
            'status' => $context->status === 'published' ? StatusEnum::STATUS_PUBLISHED->value : StatusEnum::STATUS_DRAFT->value,
            'config' => is_string($layout) && $layout !== '' ? ['page_layout' => $layout] : null,
            'content' => [],
        ]);

        $post->content = array_map(
            fn ($block) => $this->importBlock((array) $block, $post, $context, $identities),
            array_values((array) ($record['blocks'] ?? [])),
        );

        // The editor's own save: links, pictures in content, slug and SEO rows, variants, cache invalidation.
        $seo = (array) ($record['seo'] ?? []);
        $this->posts->persistNew($post, Request::create('/', 'POST', [
            'slugs' => ['slug' => $slug],
            'seos' => [[
                'title' => (string) ($seo['title'] ?? $record['name']),
                'description' => (string) ($seo['description'] ?? ''),
                'language_id' => $languageId,
            ]],
        ]));

        $context->record('page', (int) $post->id, (string) $post->uuid);
        $context->pageImported((string) $record['slug'], (int) $post->id);
        foreach ($context->createdMedia() as $created) {
            if (! in_array($created['upload_id'], $recorded, true)) {
                $recorded[] = $created['upload_id'];
                $context->record('upload', $created['upload_id'], Upload::query()->whereKey($created['upload_id'])->value('uuid'));
            }
        }
    }

    /** `<slug>`, or `<slug>-2`, `-3`... when the address is reserved or a post of that language already holds it. */
    private function freeSlug(string $base, int $languageId): string
    {
        $candidate = $base;
        for ($n = 2; ReservedPageSlugs::isReserved($candidate) || Slug::query()
            ->where('slug', $candidate)->where('language_id', $languageId)->where('target_type', Post::class)->exists(); $n++) {
            $candidate = $base . '-' . $n;
        }

        return $candidate;
    }

    private function importBlock(array $block, Post $post, TemplateImportContext $context, array $identities): array
    {
        $own = fn (string $relative): string => $context->media($relative, Post::class, (int) $post->id);

        if ($block['type'] === 'widget') {
            $identity = $identities[($block['widget_key'] ?? '') . '|' . ($block['theme_key'] ?? '')];
            unset($block['widget_key'], $block['theme_key']);
            $block['widget_id'] = $identity['widget_id'];
            $block['template_id'] = $identity['template_id'];
            $block['value'] = $this->mapStrings($block['value'] ?? [], fn (string $v): string => str_starts_with($v, 'media/') ? $own($v) : $v);

            return ['type' => 'widget', 'widget_id' => $block['widget_id'], 'template_id' => $block['template_id']]
                + array_diff_key($block, ['type' => 1, 'widget_id' => 1, 'template_id' => 1]);
        }
        if ($block['type'] === 'image') {
            // The upload id travels in the snapshot; the editor's content pipeline attaches it to the page.
            $block['value'] = array_map(function (string $image) use ($context): array {
                if ($this->isExternalUrl($image)) {
                    return ['url' => $image, 'name' => basename((string) parse_url($image, PHP_URL_PATH)), 'alt_text' => ''];
                }
                $media = $context->mediaWithId($image);

                return ['id' => $media['id'], 'url' => $media['url'], 'name' => basename($image), 'alt_text' => ''];
            }, array_values(array_filter((array) ($block['value'] ?? []), 'is_string')));
        }

        return $block;
    }

    private function exportBlock(array $block, TemplateExportContext $context): array
    {
        if ($block['type'] === 'widget') {
            $identity = $this->widgets->resolve((int) ($block['widget_id'] ?? 0), (int) ($block['template_id'] ?? 0), (string) ($block['widget_key'] ?? ''), (string) ($block['theme_key'] ?? ''));
            $rest = array_diff_key($block, array_flip(['type', 'widget_id', 'template_id', 'widget_key', 'theme_key', 'value', 'inputs']));

            return ['type' => 'widget', 'widget_key' => $identity['widget_key'] ?? (string) ($block['widget_key'] ?? ''), 'theme_key' => $identity['theme_key'] ?? (string) ($block['theme_key'] ?? '')]
                + ['value' => $this->mapStrings($block['value'] ?? [], fn (string $v): string => preg_match(self::IMAGE_FILE, $v) === 1 ? $context->exportMedia($v) : $v)]
                + $rest;
        }
        if ($block['type'] === 'image') {
            $paths = array_values(array_filter(array_map(
                static fn ($image) => is_array($image) && ! empty($image['url']) ? $context->exportMedia((string) $image['url']) : null,
                (array) ($block['value'] ?? []),
            )));
            $block['value'] = count($paths) === 1 ? $paths[0] : $paths;
        }

        return $block;
    }

    /** Apply a function to every string inside a nested value. */
    private function mapStrings(mixed $value, callable $fn): mixed
    {
        if (is_string($value)) {
            return $fn($value);
        }

        return is_array($value) ? array_map(fn ($v) => $this->mapStrings($v, $fn), $value) : $value;
    }
}
