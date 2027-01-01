<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

namespace Cms\Content\Services\Agentic;

use App\Models\Seo;
use InvalidArgumentException;
use Cms\Core\Models\Agents\AgentApproval;
use Cms\Core\Models\Agents\AgentArtifact;
use Cms\Content\Models\Post;
use Cms\Core\Agents\Contracts\ArtifactApplierInterface;
use Cms\Core\Services\Agentic\ApprovedChange;
use Cms\Core\Services\Agentic\Exceptions\ApprovalStaleException;

/**
 * Applies an approved SEO-refresh artifact to a Content post.
 *
 * Performs staleness checks (updated_at and per-field SEO snapshot) before
 * delegating the actual SEO update to {@see PostSeoMutationService}.
 *
 * @see AgentArtifact
 * @see PostSeoMutationService
 * @package Cms\Content\Services\Agentic
 * @author  iSPA Team
 * @since   8.0.0 (2026-03-17)
 */
class PostSeoArtifactApplier implements ArtifactApplierInterface
{
    private const FIELDS = ['title', 'description', 'hashtag'];

    /**
     * Inject the SEO mutation service for applying approved post SEO changes.
     *
     * @param  PostSeoMutationService  $mutations  Service handling post SEO record updates.
     *
     * @author iSPA Team
     * @since  8.0.0 (2026-03-17)
     */
    public function __construct(protected PostSeoMutationService $mutations)
    {
    }

    /**
     * Apply the approved SEO artifact to the target post.
     *
     * @param  AgentArtifact  $artifact  The artifact containing the proposed SEO changes.
     * @param  AgentApproval  $approval  The approval record authorizing the change.
     *
     * @return array<string, mixed> Post ID, language ID, updated SEO fields, and approval ID.
     *
     * @throws \InvalidArgumentException   If subject_id or language_id is invalid, or post not found.
     * @throws ApprovalStaleException      If the post or its SEO record changed after proposal.
     */
    public function apply(AgentArtifact $artifact, AgentApproval $approval): array
    {
        $postId = (int) ($artifact->subject_id ?? 0);
        if ($postId <= 0) {
            throw new InvalidArgumentException('Artifact subject_id must be a valid post id.');
        }

        $languageId = (int) data_get($artifact->payload, 'proposed_change.language_id', data_get($artifact->original_data_snapshot, 'seo.language_id', 0));
        if ($languageId <= 0) {
            throw new InvalidArgumentException('Artifact proposed_change.language_id is required.');
        }

        $snapshot = (array) $artifact->original_data_snapshot;
        $base = array_filter(['updated_at' => $snapshot['updated_at'] ?? null], static fn (mixed $value): bool => $value !== null);
        $seo = (array) ($snapshot['seo'] ?? []);
        if ((int) ($seo['language_id'] ?? 0) === $languageId) {
            $base += self::seoFields(array_intersect_key($seo, array_flip(self::FIELDS)));
        }

        $proposed = array_replace(array_fill_keys(self::FIELDS, ''), array_intersect_key((array) data_get($artifact->payload, 'proposed_change', []), array_flip(self::FIELDS)));

        return ApprovedChange::write(
            $approval,
            Post::query()->withoutGlobalScope(Post::APPENDED_RELATIONS_SCOPE)->whereKey($postId),
            static fn (Post $post): array => ['updated_at' => optional($post->updated_at)->toJSON()]
                // A post without an SEO record has empty values, as the proposal says.
                + self::seoFields(Seo::lockedFor($post, $languageId)->only(self::FIELDS)),
            $base,
            self::seoFields($proposed),
            fn (): array => $this->mutations->updateSeo($postId, ['language_id' => $languageId, ...$proposed]) + ['approval_id' => $approval->id],
            ['updated_at'],
        );
    }

    /**
     * @param array<string, mixed> $seo
     * @return array<string, string>
     */
    private static function seoFields(array $seo): array
    {
        $fields = [];
        foreach ($seo as $field => $value) {
            $fields['seo.' . $field] = (string) $value;
        }

        return $fields;
    }
}
