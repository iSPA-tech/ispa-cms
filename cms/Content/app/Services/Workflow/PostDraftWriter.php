<?php

declare(strict_types=1);

namespace Cms\Content\Services\Workflow;

use App\Enums\StatusEnum;
use App\Services\AdminUpdateContentService;
use Carbon\CarbonImmutable;
use Cms\Content\Models\Post;
use Cms\Content\Services\Workflow\Exceptions\DraftChangedSinceApproval;
use Cms\Content\Services\Workflow\Exceptions\OriginPostAlreadyPublished;
use Cms\Content\Services\Cache\ContentPostCacheInvalidationService;
use Cms\Core\Models\Category;
use Cms\Core\Models\Language;
use Cms\Core\Models\Tag;
use Cms\Core\Models\Upload;
use Cms\Core\Services\Agentic\ApprovedChange;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Writes Content posts for workflow nodes and approved draft proposals.
 *
 * Every write here keeps a post a draft, except publish(), which turns a draft into a published post and nothing else.
 * Categories and tags go through AdminUpdateContentService (the admin editor's own sync), slugs through the model's
 * syncSlug, the thumbnail through syncImages, and the public caches through ContentPostCacheInvalidationService.
 *
 * @package Cms\Content\Services\Workflow
 * @since   2026-11-23
 */
class PostDraftWriter
{
    public const TITLE_MAX = 255;
    public const DESCRIPTION_MAX = 500;
    public const ORIGIN_KEY_PATTERN = '/^[A-Za-z0-9:._\-]{1,191}$/';

    /** Fields a draft proposal may carry (payload `proposed_change`). */
    public const DRAFT_FIELDS = ['title', 'slug', 'description', 'content', 'post_type', 'language', 'category', 'tags', 'thumbnail_upload_id'];

    public function __construct(protected ContentPostCacheInvalidationService $cache)
    {
    }

    /**
     * Create a draft, or update a post that is still a draft or was handed in for review, which makes it a draft again.
     * Never publishes.
     *
     * @param array<string, mixed> $fields title (required on create), slug, description, content (HTML string or block
     *                                     list), post_type, language (code/path), category (name or uuid), tags (names),
     *                                     thumbnail_upload_id, create_missing_tags
     * @param string|null $originKey when creating (no `$postUuid`): the key that makes the create idempotent. A draft
     *                               with the key is updated instead of duplicated; a post with the key that is no
     *                               longer a draft is refused.
     */
    public function saveDraft(array $fields, ?string $postUuid = null, ?int $userId = null, ?string $originKey = null, bool $byPerson = false): Post
    {
        if ($originKey !== null && !preg_match(self::ORIGIN_KEY_PATTERN, $originKey)) {
            throw new InvalidArgumentException('origin_key must be 1-191 characters of letters, digits and : . _ -');
        }

        try {
            return $this->persistDraft($fields, $postUuid, $userId, $originKey, $byPerson);
        } catch (UniqueConstraintViolationException $e) {
            if ($originKey === null || ($postUuid !== null && $postUuid !== '')) {
                throw $e;
            }

            // A concurrent create won the key; the retry finds its row and updates it.
            return $this->persistDraft($fields, $postUuid, $userId, $originKey, $byPerson);
        }
    }

    /**
     * @param array<string, mixed> $fields
     */
    protected function persistDraft(array $fields, ?string $postUuid, ?int $userId, ?string $originKey, bool $byPerson): Post
    {
        $before = null;

        $post = DB::transaction(function () use ($fields, $postUuid, $userId, $originKey, $byPerson, &$before): Post {
            $origin = ($postUuid === null || $postUuid === '') && $originKey !== null
                ? Post::query()->withoutGlobalScope(Post::APPENDED_RELATIONS_SCOPE)->withTrashed()
                    ->where('workflow_origin_key', $originKey)->lockForUpdate()->first()
                : null;

            if ($origin !== null) {
                if ($origin->trashed() || $origin->status !== StatusEnum::DRAFT->value) {
                    throw new OriginPostAlreadyPublished("A post for {$originKey} is already published.");
                }
                $post = $origin;
                $before = $this->cache->snapshot($post);
            } elseif ($postUuid !== null && $postUuid !== '') {
                $post = $this->lockedPost($postUuid);
                $this->assertDraft($post);
                $before = $this->cache->snapshot($post);
            } else {
                $post = new Post();
                $post->uuid = (string) Str::uuid();
                $post->type = 'post';
                $post->user_id = $userId;
                if ($originKey !== null) {
                    $post->forceFill(['workflow_origin_key' => $originKey]);
                }
            }

            $title = array_key_exists('title', $fields) ? $this->text($fields['title'], 'title', self::TITLE_MAX) : null;
            if (!$post->exists && ($title === null || $title === '')) {
                throw new InvalidArgumentException('title is required to create a draft.');
            }
            if ($title !== null && $title !== '') {
                $post->name = $title;
            }
            if (array_key_exists('description', $fields) && $fields['description'] !== null) {
                $post->description = $this->text($fields['description'], 'description', self::DESCRIPTION_MAX);
            }
            if (array_key_exists('content', $fields) && $fields['content'] !== null) {
                $post->content = $this->contentBlocks($fields['content']);
            }
            if (is_string($fields['post_type'] ?? null) && trim($fields['post_type']) !== '') {
                $type = trim($fields['post_type']);
                if (!preg_match('/^[a-z0-9_\-]{1,20}$/', $type)) {
                    throw new InvalidArgumentException('post_type must be a short lowercase type name.');
                }
                $post->type = $type;
            }
            if (is_string($fields['language'] ?? null) && trim($fields['language']) !== '') {
                $post->language_id = $this->languageId(trim($fields['language']));
            } elseif (!$post->exists) {
                $post->language_id = $this->defaultLanguageId();
            }

            $categoryIds = null;
            if (($fields['category'] ?? null) !== null && $fields['category'] !== '' && $fields['category'] !== []) {
                $categoryIds = $this->categoryIds($fields['category'], $post->language_id);
                $post->category_id = $categoryIds[0];
            }

            $post->status = StatusEnum::DRAFT->value;
            $post->published_at = null;
            if ($byPerson) {
                self::savedByPerson($post, [data_get($post->config, 'workflow.edit'), $fields]);
            }
            $post->save();

            $slug = is_string($fields['slug'] ?? null) && trim($fields['slug']) !== '' ? trim($fields['slug']) : null;
            if ($slug !== null || $post->slugs()->doesntExist()) {
                $post->syncSlug(['slug' => $slug ?? (string) $post->name, 'language_id' => $post->language_id]);
            }

            if ($categoryIds !== null) {
                $this->syncCategories($post, $categoryIds);
            }
            if (($fields['tags'] ?? null) !== null) {
                $this->syncTags($post, $this->tagIds($fields['tags'], (bool) ($fields['create_missing_tags'] ?? false)));
            }
            if (($fields['thumbnail_upload_id'] ?? null) !== null && $fields['thumbnail_upload_id'] !== '') {
                $this->setThumbnail($post, $fields['thumbnail_upload_id']);
            }

            return $post;
        }, 1);

        $this->invalidate($before ?? [], $post);

        $fresh = $post->fresh();
        if ($fresh === null) {
            return $post;
        }
        // Callers report whether this save created the post (an origin key may have reused an existing draft).
        $fresh->wasRecentlyCreated = $post->wasRecentlyCreated;

        return $fresh;
    }

    /**
     * The draft a create with this origin key would update, or null when it would create a post.
     */
    public function findDraftByOriginKey(string $originKey): ?Post
    {
        return Post::query()->withoutGlobalScope(Post::APPENDED_RELATIONS_SCOPE)
            ->where('workflow_origin_key', $originKey)
            ->where('status', StatusEnum::DRAFT->value)
            ->first();
    }

    /**
     * Publish a draft or a post handed in for review (now, or at `publishAt`). Refuses anything else.
     *
     * @param array{edit: ?string, approvals: list<int>}|null $asked what an approval step of the run asked about, when it
     *        need not hold the draft itself: the last save by a person when the run started, and the approvals of the run
     */
    public function publish(string $postUuid, ?string $publishAt = null, ?array $asked = null): Post
    {
        $when = $this->publishTime($publishAt);
        $before = [];

        $post = DB::transaction(function () use ($postUuid, $when, $asked, &$before): Post {
            $post = $this->lockedPost($postUuid);
            $this->assertDraft($post);
            if (trim((string) $post->name) === '') {
                throw new InvalidArgumentException('A draft without a title cannot be published.');
            }

            // A draft that went through an approval is published only while it still matches what was approved. A mark of
            // an older approval says nothing about this run, when a person was asked about the post here again.
            $matches = $this->matchesApproval($post);
            $isOlder = $asked !== null && !in_array((int) data_get($post->config, 'workflow.approved_draft.approval_id'), $asked['approvals'], true);
            if ($matches === false && !$isOlder) {
                throw new DraftChangedSinceApproval("Post {$postUuid} changed after its approval; approve it again before publishing.");
            }
            // Steps of the run may rewrite the post. A person who saves it changes what the reviewer was asked about.
            if ($matches !== true && $asked !== null && data_get($post->config, 'workflow.edit') !== $asked['edit']) {
                throw new DraftChangedSinceApproval("Post {$postUuid} was changed after it was handed in for review; review it again before publishing.");
            }

            $before = $this->cache->snapshot($post);
            // The approval is used up: a later version of the post needs its own.
            $config = $post->config;
            if (is_array($config)) {
                data_forget($config, 'workflow.approved_draft');
            }
            $post->forceFill(['status' => StatusEnum::PUBLISHED->value, 'published_at' => $when, 'config' => $config])->save();

            return $post;
        }, 1);

        $this->invalidate($before, $post);

        return $post->fresh() ?? $post;
    }

    /**
     * Whether a draft is still the one an approval accepted; null when none was. The caller has locked the post.
     */
    public function matchesApproval(Post $post): ?bool
    {
        $approved = (array) data_get($post->config, 'workflow.approved_draft', []);
        if (!is_string($approved['hash'] ?? null)) {
            return null;
        }
        $view = $this->draftView($post, true);
        if (!hash_equals($approved['hash'], self::draftHash($view))
            || (is_string($approved['details_hash'] ?? null) && !hash_equals($approved['details_hash'], self::contentHash($view['details'])))) {
            return false;
        }
        if (is_string($approved['content_hash'] ?? null)) {
            return hash_equals($approved['content_hash'], self::contentHash($post->content));
        }

        // Approved before the blocks were part of it: the hash shows an image only as `[image]`, so a draft with such a
        // block counts as unchanged only when it was not saved since.
        return self::blocksText($post->content) === ''
            || (is_string($approved['at'] ?? null) && $post->updated_at !== null && $post->updated_at->lte(CarbonImmutable::parse($approved['at'])));
    }

    /**
     * Record the fingerprint of the draft an approval accepted. Touches only `config`, never `updated_at`, so a pending
     * proposal's `draft_updated_at` stays valid.
     *
     * @return string the approved draft hash
     */
    public function markApproved(Post $post, int $approvalId): string
    {
        $post = Post::query()->withoutGlobalScope(Post::APPENDED_RELATIONS_SCOPE)->whereKey($post->getKey())->lockForUpdate()->first() ?? $post;
        $view = $this->draftView($post, true);
        $hash = self::draftHash($view);

        $config = is_array($post->config) ? $post->config : [];
        data_set($config, 'workflow.approved_draft', [
            'hash' => $hash, 'content_hash' => self::contentHash($post->content), 'details_hash' => self::contentHash($view['details']),
            'approval_id' => $approvalId, 'at' => now()->toJSON(),
        ]);

        $post->timestamps = false;
        try {
            $post->forceFill(['config' => $config])->save();
        } finally {
            $post->timestamps = true;
        }

        return $hash;
    }

    /**
     * Set categories and tags of a draft by name or uuid (`mode` replace or add). New tags only with `createMissing`.
     *
     * @param list<string>|string|null $categories
     * @param list<string>|string|null $tags
     * @return array{category_ids: list<int>, tag_ids: list<int>, created_tags: list<string>}
     */
    public function assignTaxonomy(string $postUuid, mixed $categories, mixed $tags, bool $createMissing, string $mode = 'replace'): array
    {
        if (!in_array($mode, ['replace', 'add'], true)) {
            throw new InvalidArgumentException('mode must be replace or add.');
        }

        $result = ['category_ids' => [], 'tag_ids' => [], 'created_tags' => []];
        $before = [];

        $post = DB::transaction(function () use ($postUuid, $categories, $tags, $createMissing, $mode, &$result, &$before): Post {
            $post = $this->lockedPost($postUuid);
            $this->assertDraft($post);
            $before = $this->cache->snapshot($post);

            if ($categories !== null && $categories !== [] && $categories !== '') {
                $ids = $this->categoryIds($categories, $post->language_id);
                if ($mode === 'add') {
                    $ids = array_values(array_unique([...$this->currentCategoryIds($post), ...$ids]));
                }
                if ($post->category_id === null || $mode === 'replace') {
                    $post->category_id = $ids[0];
                    $post->save();
                }
                $this->syncCategories($post, $ids);
                $result['category_ids'] = $ids;
            }

            if ($tags !== null && $tags !== [] && $tags !== '') {
                $ids = $this->tagIds($tags, $createMissing, $result['created_tags']);
                if ($mode === 'add') {
                    $ids = array_values(array_unique([...$post->tags()->pluck((new Tag())->qualifyColumn('id'))->map('intval')->all(), ...$ids]));
                }
                $this->syncTags($post, $ids);
                $result['tag_ids'] = $ids;
            }

            return $post;
        }, 1);

        $this->invalidate($before, $post);

        return $result;
    }

    /**
     * The readable draft fields of a post (for proposals and approval diffs), or null for a post that does not exist.
     *
     * @param bool $lock Read the related rows under a shared lock: inside a transaction that has read before, a plain
     *                   read shows old values on MySQL. The caller has locked the post.
     * @return array<string, mixed>|null
     */
    public function draftView(?Post $post, bool $lock = false): ?array
    {
        if ($post === null) {
            return null;
        }

        $read = static fn (object $relation): object => $lock ? $relation->sharedLock() : $relation;
        if ($lock) {
            $post->setRelation('category', $read($post->category())->first());
            $post->setRelation('language', $read($post->language())->first());
        }
        $post->loadMissing(['category', 'language']);

        return [
            'uuid' => $post->uuid,
            'status' => $post->status,
            'title' => $post->name,
            'slug' => $read($post->slugs())->value('slug'),
            'description' => $post->description,
            'content' => self::contentText($post->content),
            'content_blocks' => self::blocksText($post->content),
            'post_type' => $post->type,
            'language' => $post->language?->code ?? $post->language?->path,
            'category' => $post->category?->name,
            'category_uuid' => $post->category?->uuid,
            'tags' => $read($post->tags())->pluck((new Tag())->qualifyColumn('name'))->values()->all(),
            'thumbnail_upload_id' => $read($post->images()->wherePivot('main', true))->value((new Upload())->qualifyColumn('id')),
            'details' => $this->details($post, $read),
            'updated_at' => optional($post->updated_at)->toJSON(),
        ];
    }

    /**
     * What visitors see of a post beside its text, for a reviewer to read. `checksum` stands for the parts without words
     * (which file it is, the page layout), so that a change of them is noticed too.
     *
     * @param Closure(object): object $read
     * @return array<string, mixed>
     */
    private function details(Post $post, Closure $read): array
    {
        $upload = new Upload();
        $files = static fn (object $relation): Collection => $read($relation)->get([$upload->qualifyColumn('id'), $upload->qualifyColumn('name')]);
        $images = $files($post->images());
        $cover = $images->first(static fn (Upload $image): bool => (bool) $image->pivot->main);
        $attachments = $files($post->attachments());
        $categories = $read($post->editableCategories())->get([(new Category())->qualifyColumn('id'), (new Category())->qualifyColumn('name')]);
        $contributors = $read($post->contributors())->get();
        $seos = $read($post->seos())->orderBy('id')->get();
        $config = is_array($post->config) ? $post->config : [];
        unset($config['workflow']);

        return array_filter([
            'seo_title' => $seos->pluck('title')->filter()->implode(' / '),
            'seo_description' => $seos->pluck('description')->filter()->implode(' / '),
            'seo_hashtag' => $seos->pluck('hashtag')->flatten()->filter()->implode(', '),
            'cover' => (string) $cover?->name,
            'gallery' => $images->reject(static fn (Upload $image): bool => $image->is($cover))->pluck('name')->all(),
            'attachments' => $attachments->pluck('name')->all(),
            'authors' => $contributors->map(static fn (object $person): string => "{$person->name} ({$person->pivot->role})")->all(),
            'categories' => $categories->pluck('name')->all(),
            'video_url' => (string) $post->video_url,
            'hashtag' => $post->hashtag,
        ]) + ['checksum' => substr(self::contentHash([
            $images->map(static fn (Upload $image): array => [$image->id, (bool) $image->pivot->main])->all(), $attachments->modelKeys(), $categories->modelKeys(),
            $contributors->map(static fn (object $person): array => [$person->id, $person->pivot->role])->all(),
            $seos->map->only(['language_id', 'title', 'description', 'hashtag'])->all(), $post->parent_id, array_filter($config),
        ]), 0, 12)];
    }

    /**
     * Note on the post which version a person saved. A run that asks about the post compares it before it publishes.
     */
    public static function savedByPerson(Post $post, mixed $version): void
    {
        $config = is_array($post->config) ? $post->config : [];
        data_set($config, 'workflow.edit', substr(self::contentHash($version), 0, 32));
        $post->config = $config;
    }

    /**
     * Fingerprint of a draft view without its timestamp: a proposal is stale when the post's fingerprint moved.
     * `content_blocks` and `details` are compared on their own, so the fingerprints of older proposals and approvals stay valid.
     *
     * @param array<string, mixed>|null $view
     */
    public static function draftHash(?array $view): string
    {
        unset($view['updated_at'], $view['content_blocks'], $view['details']);

        return hash('sha256', (string) json_encode($view, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** Fingerprint of the stored content with everything in its blocks. */
    private static function contentHash(mixed $content): string
    {
        return hash('sha256', (string) json_encode(ApprovedChange::normalized($content)));
    }

    /**
     * What `contentText()` leaves out, one line for a person to read per block: `image: church.jpg (caption) · 1f3a9c2e`.
     * The code at the end changes with everything in the block, so a change that has no words is still visible.
     */
    public static function blocksText(mixed $content): string
    {
        $blocks = array_filter(
            is_array($content) ? $content : [],
            static fn (mixed $block): bool => is_array($block)
                && !(($block['type'] ?? null) === 'text' && is_string($block['value'] ?? null) && array_filter(array_diff_key($block, ['type' => 1, 'value' => 1])) === []),
        );
        $media = static fn (array $block): array => array_values((array) (is_array($block['value'] ?? null) && !array_is_list($block['value']) ? [$block['value']] : ($block['value'] ?? [])));
        $ids = array_filter(array_map(static fn (mixed $item): mixed => is_array($item) && !isset($item['url']) ? ($item['id'] ?? null) : null, array_merge([], ...array_map($media, array_values($blocks)))), 'is_numeric');
        $names = $ids === [] ? [] : Upload::query()->withTrashed()->whereIn('id', $ids)->pluck('name', 'id')->all();

        return implode("\n", array_map(static function (array $block) use ($media, $names): string {
            $files = ($block['type'] ?? null) === 'text' ? [] : array_map(static function (mixed $item) use ($names): string {
                $address = is_array($item) ? ($item['url'] ?? $names[$item['id'] ?? 0] ?? (isset($item['id']) ? '#' . $item['id'] : '')) : $item;
                $address = is_scalar($address) ? Str::limit(trim(strip_tags((string) $address)), 120) : '';
                $path = (string) parse_url($address, PHP_URL_PATH);

                // The file name says enough; an address without one (a video page) is shown whole.
                return pathinfo($path, PATHINFO_EXTENSION) !== '' ? basename($path) : $address;
            }, $media($block));
            $captions = array_filter([data_get($block, 'options.caption'), ...array_map(static fn (mixed $item): mixed => is_array($item) ? ($item['caption'] ?? null) : null, $media($block))], 'is_string');

            return ($block['type'] ?? 'block')
                . (($files = array_filter($files)) === [] ? '' : ': ' . implode(', ', $files))
                . (($captions = array_filter(array_map(static fn (string $caption): string => trim(strip_tags($caption)), $captions))) === [] ? '' : ' (' . implode(', ', $captions) . ')')
                . ' · ' . substr(self::contentHash($block), 0, 8);
        }, array_values($blocks)));
    }

    /**
     * Content blocks as the HTML of their text blocks joined by blank lines (for diffs).
     */
    public static function contentText(mixed $content): ?string
    {
        if (!is_array($content)) {
            return is_string($content) ? $content : null;
        }

        $parts = [];
        foreach ($content as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['value'] ?? null)) {
                $parts[] = $block['value'];
            } elseif (is_array($block) && is_string($block['type'] ?? null)) {
                $parts[] = '[' . $block['type'] . ']';
            }
        }

        return implode("\n\n", $parts);
    }

    public function findByUuid(string $uuid): ?Post
    {
        return Post::query()->withoutGlobalScope(Post::APPENDED_RELATIONS_SCOPE)->where('uuid', $uuid)->first();
    }

    protected function lockedPost(string $uuid): Post
    {
        $post = Post::query()->withoutGlobalScope(Post::APPENDED_RELATIONS_SCOPE)
            ->where('uuid', $uuid)->lockForUpdate()->first();
        if ($post === null) {
            throw new InvalidArgumentException("Post {$uuid} was not found.");
        }

        return $post;
    }

    /** Not public: a draft, or a post handed in for review. */
    protected function assertDraft(Post $post): void
    {
        if (!in_array($post->status, [StatusEnum::DRAFT->value, StatusEnum::PENDING->value], true)) {
            throw new InvalidArgumentException("Post {$post->uuid} is not a draft (status " . ($post->status ?? 'none') . ').');
        }
    }

    protected function text(mixed $value, string $field, int $max): string
    {
        if (!is_string($value) && !is_numeric($value)) {
            throw new InvalidArgumentException("{$field} must be text.");
        }

        $value = trim((string) $value);
        if (mb_strlen($value) > $max) {
            throw new InvalidArgumentException("{$field} is longer than {$max} characters.");
        }

        return $value;
    }

    /**
     * An HTML string becomes one text block; a block list is kept when every block has a string `type`.
     *
     * @return list<array<string, mixed>>
     */
    protected function contentBlocks(mixed $content): array
    {
        if (is_string($content)) {
            return trim($content) === '' ? [] : [['type' => 'text', 'value' => $content]];
        }

        if (is_array($content) && array_is_list($content)) {
            foreach ($content as $block) {
                if (!is_array($block) || !is_string($block['type'] ?? null) || $block['type'] === '') {
                    throw new InvalidArgumentException('content blocks must each have a type.');
                }
            }

            return $content;
        }

        throw new InvalidArgumentException('content must be HTML text or a list of blocks.');
    }

    protected function languageId(string $code): int
    {
        $id = Language::query()
            ->where(static fn ($q) => $q->where('code', $code)->orWhere('path', $code)->orWhere('path_alias', $code))
            ->value('id');
        if ($id === null) {
            throw new InvalidArgumentException("Language {$code} was not found.");
        }

        return (int) $id;
    }

    protected function defaultLanguageId(): ?int
    {
        $id = Language::query()->where('default_web', true)->value('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * Resolve categories (uuid or exact name, case-insensitive) to ids; the first is the primary category.
     *
     * @return non-empty-list<int>
     */
    protected function categoryIds(mixed $categories, ?int $languageId): array
    {
        $ids = [];
        foreach ($this->names($categories, 'category') as $ref) {
            if (Str::isUuid($ref)) {
                $id = Category::query()->where('uuid', $ref)->value('id');
            } else {
                $matches = Category::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($ref)])->pluck('language_id', 'id');
                if ($matches->count() > 1 && $languageId !== null) {
                    $matches = $matches->filter(static fn ($lang): bool => (int) $lang === $languageId);
                }
                if ($matches->count() > 1) {
                    throw new InvalidArgumentException("Category name {$ref} matches more than one category; use its uuid.");
                }
                $id = $matches->keys()->first();
            }

            if ($id === null) {
                throw new InvalidArgumentException("Category {$ref} was not found.");
            }
            $ids[] = (int) $id;
        }

        if ($ids === []) {
            throw new InvalidArgumentException('No category given.');
        }

        return array_values(array_unique($ids));
    }

    /**
     * @return list<int>
     */
    protected function currentCategoryIds(Post $post): array
    {
        return $post->editableCategories()->pluck((new Category())->qualifyColumn('id'))->map('intval')->all();
    }

    /**
     * Resolve post tags by name or slug; create missing ones only when allowed.
     *
     * @param list<string> $created names of the tags this call created
     * @return list<int>
     */
    protected function tagIds(mixed $tags, bool $createMissing, array &$created = []): array
    {
        $ids = [];
        foreach ($this->names($tags, 'tag') as $name) {
            if (mb_strlen($name) > 191) {
                throw new InvalidArgumentException("Tag {$name} is too long.");
            }
            $slug = (string) Str::slug($name);
            $tag = Tag::query()->ofType(Tag::TYPE_POST)
                ->where(static fn ($q) => $q->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->when($slug !== '', static fn ($q) => $q->orWhere('slug', $slug)))
                ->first();

            if ($tag === null) {
                if (!$createMissing || $slug === '') {
                    throw new InvalidArgumentException("Tag {$name} does not exist and creating tags is not allowed here.");
                }
                $trashed = Tag::query()->onlyTrashed()->ofType(Tag::TYPE_POST)->where('slug', $slug)->first();
                if ($trashed !== null) {
                    $trashed->restore();
                    $tag = $trashed;
                } else {
                    $tag = Tag::query()->create(['name' => $name, 'slug' => $slug, 'type' => Tag::TYPE_POST]);
                }
                $created[] = $name;
            }

            $ids[] = (int) $tag->getKey();
        }

        return array_values(array_unique($ids));
    }

    /**
     * @return list<string>
     */
    protected function names(mixed $value, string $field): array
    {
        $list = is_string($value) ? explode(',', $value) : $value;
        if (!is_array($list)) {
            throw new InvalidArgumentException("{$field} must be a name, a uuid or a list of them.");
        }

        $names = [];
        foreach ($list as $item) {
            if (!is_string($item) && !is_numeric($item)) {
                throw new InvalidArgumentException("{$field} entries must be text.");
            }
            $item = trim((string) $item);
            if ($item !== '') {
                $names[] = $item;
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @param list<int> $ids
     */
    protected function syncCategories(Post $post, array $ids): void
    {
        app(AdminUpdateContentService::class)->syncCategory(new Request(['category_id' => $ids]), $post);
    }

    /**
     * @param list<int> $ids
     */
    protected function syncTags(Post $post, array $ids): void
    {
        app(AdminUpdateContentService::class)->syncTag(new Request(['tag_id' => $ids]), $post);
    }

    protected function setThumbnail(Post $post, mixed $uploadId): void
    {
        if (!is_numeric($uploadId) || (int) $uploadId < 1 || Upload::query()->whereKey((int) $uploadId)->doesntExist()) {
            throw new InvalidArgumentException('thumbnail_upload_id must be an existing upload.');
        }

        $uploadId = (int) $uploadId;
        $others = $post->images()->pluck((new Upload())->qualifyColumn('id'))->map('intval')
            ->reject(static fn (int $id): bool => $id === $uploadId)->values();

        $images = [['id' => $uploadId, 'main' => true]];
        foreach ($others as $id) {
            $images[] = ['id' => $id, 'main' => false];
        }

        $post->syncImages($images);
    }

    protected function publishTime(?string $publishAt): CarbonImmutable
    {
        if ($publishAt === null || trim($publishAt) === '') {
            return CarbonImmutable::now();
        }

        try {
            return CarbonImmutable::parse($publishAt);
        } catch (Throwable) {
            throw new InvalidArgumentException('publish_at must be a date and time.');
        }
    }

    /**
     * @param array<string, mixed> $before
     */
    protected function invalidate(array $before, Post $post): void
    {
        DB::afterCommit(function () use ($before, $post): void {
            try {
                $this->cache->invalidateSnapshots($before, $this->cache->snapshot($post->fresh()));
            } catch (Throwable) {
                // Cache invalidation never undoes a committed write; caches expire on their own.
            }
        });
    }
}
