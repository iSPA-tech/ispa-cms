<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */
namespace Cms\Core\Services\Agentic\Exceptions;

/**
 * An approved change was not written because the record is no longer what the proposal was made for.
 *
 * Nothing was written and the proposal is unchanged. The conflict is stored on the approval (`diff_data.conflict`) and a
 * person decides: write the proposal anyway or close it. Both decisions name `version`, the state the person has seen.
 *
 * @see \Cms\Core\Services\Agentic\ApprovedChange
 */
class ApprovalConflict extends ApprovalStaleException
{
    /** Stable code of the conflict in the API and in `workflow_node.held_reason`. */
    public const CODE = 'approval_conflict';

    /**
     * @param list<array{field: string, base: mixed, base_known: bool, current: mixed, proposed: mixed}> $fields Values are
     *        already shortened and hold no secrets.
     * @param string $version  Names the current values together with the proposal.
     * @param bool   $canApply Whether a person may write the proposal anyway; false when the proposal only confirms a
     *                         state that is gone.
     */
    public function __construct(
        string $message,
        public readonly array $fields,
        public readonly string $version,
        public readonly bool $canApply = true,
    ) {
        parent::__construct($message);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'code' => self::CODE,
            'version' => $this->version,
            'can_apply' => $this->canApply,
            'fields' => $this->fields,
            'detected_at' => now()->toIso8601String(),
        ];
    }
}
