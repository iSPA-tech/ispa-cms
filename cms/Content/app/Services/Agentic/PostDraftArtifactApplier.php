<?php

declare(strict_types=1);

namespace Cms\Content\Services\Agentic;

use App\Enums\StatusEnum;
use Cms\Content\Models\Post;
use Cms\Content\Services\Workflow\PostDraftWriter;
use Cms\Core\Agents\Contracts\ArtifactApplierInterface;
use Cms\Core\Models\Agents\AgentApproval;
use Cms\Core\Models\Agents\AgentArtifact;
use Cms\Core\Services\Agentic\ApprovedChange;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Applies an approved draft proposal (`content_post_draft_patch`) to a Content post.
 *
 * With `payload.post_uuid` it rewrites that post's draft fields with the approved (possibly edited) values; the post
 * must still be a draft and unchanged since the proposal (`payload.draft_updated_at`, `payload.draft_hash` and
 * `payload.content_blocks`); a proposal without the hash has no known base. Without it, it creates a new draft. It never publishes and never creates tags.
 *
 * @package Cms\Content\Services\Agentic
 * @since   2026-11-23
 */
class PostDraftArtifactApplier implements ArtifactApplierInterface
{
    public const ARTIFACT_TYPE = 'content_post_draft_patch';

    public function __construct(protected PostDraftWriter $writer)
    {
    }

    public function apply(AgentArtifact $artifact, AgentApproval $approval): array
    {
        $payload = (array) $artifact->payload;
        $fields = data_get($payload, 'proposed_change');
        if (!is_array($fields) || $fields === []) {
            throw new InvalidArgumentException('Artifact proposed_change is required.');
        }
        $fields = array_intersect_key($fields, array_flip(PostDraftWriter::DRAFT_FIELDS));
        unset($fields['create_missing_tags']);

        $uuid = is_string($payload['post_uuid'] ?? null) && $payload['post_uuid'] !== '' ? $payload['post_uuid'] : null;
        $originKey = $uuid === null && is_string($payload['origin_key'] ?? null) && $payload['origin_key'] !== '' ? $payload['origin_key'] : null;
        $posts = Post::query()->withoutGlobalScope(Post::APPENDED_RELATIONS_SCOPE);
        if ($uuid !== null) {
            return $this->rewrite($posts->where('uuid', $uuid), $fields, $payload, $approval);
        }

        return DB::transaction(function () use ($posts, $originKey, $fields, $approval): array {
            // The lock also keeps a second create with this key out until this one is committed.
            $twin = $originKey !== null ? $posts->where('workflow_origin_key', $originKey)->lockForUpdate()->first() : null;
            if ($twin?->status === StatusEnum::DRAFT->value) {
                // The proposal was made for a new post, so it knows nothing about the values of this draft. When all of
                // them are there already nothing is written, and the draft does not count as approved either.
                return $this->rewrite($posts->clone(), $fields, [], $approval, true) + ['post_uuid' => $twin->uuid, 'created' => false];
            }

            return $this->save($fields, null, $originKey, $approval);
        });
    }

    /**
     * @param \Illuminate\Database\Eloquent\Builder<Post> $post
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function rewrite(object $post, array $fields, array $payload, AgentApproval $approval, bool $skipWhenSame = false): array
    {
        $current = function (Post $locked) use ($fields): array {
            $view = (array) $this->writer->draftView($locked, true);
            $values = array_intersect_key($view, array_flip(PostDraftWriter::DRAFT_FIELDS));
            if (is_string($fields['category'] ?? null) && Str::isUuid($fields['category'])) {
                $values['category'] = $view['category_uuid'];
            }
            if (is_array($fields['content'] ?? null)) {
                $values['content'] = $locked->content;
            }

            return $values + [
                'draft_hash' => PostDraftWriter::draftHash($view),
                'draft_updated_at' => $view['updated_at'],
                'content_blocks' => $view['content_blocks'],
                'details' => $view['details'],
            ];
        };

        return ApprovedChange::write(
            $approval,
            $post,
            $current,
            static fn (array $values): array => self::base($values, $fields, $payload, $approval),
            $fields,
            function (Post $locked) use ($current, $fields, $approval): array {
                // A field that already has its value stays as it is; writing the readable text of the content again
                // would drop blocks that are not text.
                $values = $current($locked);
                $changes = array_filter(
                    $fields,
                    static fn (mixed $value, string $field): bool => ApprovedChange::normalized($value) !== ApprovedChange::normalized($values[$field] ?? null),
                    ARRAY_FILTER_USE_BOTH,
                );

                return $this->save($changes, (string) $locked->uuid, null, $approval);
            },
            ['draft_hash', 'draft_updated_at', 'content_blocks', 'details'],
            // The approval is recorded on the draft even when every value is there already.
            $skipWhenSame,
        );
    }

    /**
     * The draft as it was proposed. The proposal carries its fingerprint, not every old value: while that matches, the
     * current values are the old ones. Otherwise the old value is the proposed one, or what a reviewer typed over.
     *
     * @param array<string, mixed> $values
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private static function base(array $values, array $fields, array $payload, AgentApproval $approval): array
    {
        $known = array_filter(
            ['draft_hash' => $payload['draft_hash'] ?? null, 'draft_updated_at' => $payload['draft_updated_at'] ?? null],
            static fn (mixed $value): bool => is_string($value) && $value !== '',
        );
        // The readable text shows an image only as `[image]`; this names it. A proposal from before it was kept falls back
        // to the time of the last save, and without that the draft is not known to be the same.
        if (is_string($payload['content_blocks'] ?? null)) {
            $known['content_blocks'] = $payload['content_blocks'];
        } elseif ($payload !== [] && !isset($known['draft_updated_at']) && $values['content_blocks'] !== '') {
            $known['content_blocks'] = null;
        }
        if (is_array($payload['details'] ?? null)) {
            $known['details'] = $payload['details'];
        }
        if (!isset($known['draft_hash'])) {
            return $known;
        }
        if ($known['draft_hash'] === $values['draft_hash']) {
            return $known + $values;
        }

        $edits = (array) data_get($approval->diff_data, 'workflow_node.edits', []);
        foreach ($fields as $field => $value) {
            $edit = $edits['proposed_change.' . $field] ?? null;
            $known[$field] = is_array($edit) ? ($edit['before'] ?? null) : $value;
        }

        return $known;
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function save(array $fields, ?string $uuid, ?string $originKey, AgentApproval $approval): array
    {
        $post = $this->writer->saveDraft($fields, $uuid, $approval->reviewed_by_user_id !== null ? (int) $approval->reviewed_by_user_id : null, $originKey);
        $hash = $this->writer->markApproved($post, (int) $approval->id);

        return [
            'draft_hash' => $hash,
            'post_uuid' => $post->uuid,
            'created' => $post->wasRecentlyCreated,
            'status' => $post->status,
            'approval_id' => $approval->id,
        ];
    }
}
