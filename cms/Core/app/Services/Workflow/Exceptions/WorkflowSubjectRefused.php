<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

namespace Cms\Core\Services\Workflow\Exceptions;

use RuntimeException;

/**
 * Raised by RecordWorkflows::subject(): a run was asked for a record the workflow or the caller may not use.
 *
 * `reason` is machine-readable and `status` the HTTP status the admin API answers with:
 * - `subject_invalid` (422): the subject is not `{module, resource, id}`.
 * - `subject_resource_unknown` (404): no such resource, its module is off, or it has no record lookup.
 * - `subject_forbidden` (403): the caller may not view the resource.
 * - `subject_not_found` (404): no such record, or it is outside the caller's data scope (never told apart).
 * - `workflow_not_bound` (422): the published workflow is not offered on that resource.
 *
 * @package Cms\Core\Services\Workflow\Exceptions
 * @author  iSPA Team
 * @since   2026.12 (2026-12-06)
 */
class WorkflowSubjectRefused extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $status)
    {
        parent::__construct('The workflow can not run on this record: ' . $reason);
    }
}
