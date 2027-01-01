<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

namespace Cms\Core\Http\Controllers\Workflow;

use App\Http\Controllers\Controller;
use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Models\Workflows\WorkflowInstanceStep;
use Cms\Core\Models\Workflows\WorkflowProject;
use Cms\Core\Models\Workflows\WorkflowPublishReceipt;
use Cms\Core\Models\Workflows\WorkflowStep;
use Cms\Core\Services\Workflow\Guard\WorkflowAudit;
use Cms\Core\Workflows\Presenters\WorkflowInstancePresenter;

/**
 * Endpoints for workflow instance inspection, and the release of a post whose outcome is unknown.
 *
 * Provides endpoints to view a workflow instance summary and its
 * individual execution steps with result data, logs, and error details.
 * Access follows WorkflowProjectPolicy: `viewAny` (permission `workflow_project.viewAny`), or `view` on the
 * instance's own project. Anything else, including an
 * unknown instance id, is answered 403 so run history never leaks.
 *
 * @see WorkflowInstance
 * @see WorkflowInstancePresenter
 * @package Cms\Core\Http\Controllers\Workflow
 * @author  iSPA Team
 * @since   8.0.0 (2026-03-17)
 */
class WorkflowInstanceController extends Controller
{
    /**
     * Show a workflow instance with its project and admin summary.
     *
     * @param  int                          $id         Instance ID
     * @param  WorkflowInstancePresenter    $presenter  Presentation formatter
     * @return mixed  Instance data with project and summary
     */
    public function show(int $id, WorkflowInstancePresenter $presenter)
    {
        $instance = WorkflowInstance::query()
            ->with(['project'])
            ->find($id);

        if (!$this->canViewRuns($instance)) {
            return ires()->forbidden(__('mgs.no.permission'));
        }

        if (!$instance) {
            return ires()->data(['message' => 'Instance not found'], 404);
        }

        $summary = $presenter->toAdminArray($instance);

        // Review fix 36: the run's full data (`context_snapshot`: trigger payloads, variables, step outputs) only for
        // people who may edit the workflow (the designer reads it for sample values); viewers get the same shape with
        // `context_snapshot: null` and the summary.
        $payload = $instance->toArray();
        if (!$this->canEditProject($instance)) {
            $payload['context_snapshot'] = null;
        }

        return ires()->data([
            'instance' => $payload,
            'project' => $instance->project,
            'summary' => $summary,
        ]);
    }

    /**
     * List all execution steps for a workflow instance.
     *
     * @param  int  $id  Instance ID
     * @return mixed  Collection of step data with results and logs
     */
    public function steps(int $id)
    {
        $instance = WorkflowInstance::query()->with(['project'])->find($id);

        if (!$this->canViewRuns($instance)) {
            return ires()->forbidden(__('mgs.no.permission'));
        }

        $rows = WorkflowInstanceStep::query()
            ->where('instance_id', $id)
            ->orderBy('started_at')
            ->get();
        // The step's name and kind as the designer shows them (a step deleted since still has its name), so the run
        // history reads without the graph. A row with no step is the run's own end (its stop message).
        $definitions = WorkflowStep::query()->withTrashed()
            ->whereIn('id', $rows->pluck('step_id')->filter()->unique()->values())
            ->get(['id', 'name', 'step_type'])
            ->keyBy('id');
        // Step outputs follow the rule of show(): only people who may edit the workflow read them (the key stays, null).
        $canEdit = $instance && $this->canEditProject($instance);
        // Posts of unknown outcome this person may let through again (see releaseReceipt()).
        $receiptIds = $canEdit ? $rows->map(fn ($step) => $this->receiptId($step))->filter()->unique()->values() : collect();
        $heldReceipts = $receiptIds->isEmpty() ? [] : WorkflowPublishReceipt::query()->releasable()->whereKey($receiptIds->all())->pluck('id')->all();

        $steps = $rows
            ->map(function ($step) use ($definitions, $heldReceipts, $canEdit) {
                $result = $step->result_data ?? [];
                $logs = $result['logs'] ?? [];
                $duration = $result['duration_ms'] ?? null;

                $definition = $step->step_id !== null ? $definitions->get($step->step_id) : null;
                $stepArray = [
                    'step_id' => $step->step_id,
                    'step_name' => $definition?->name,
                    'step_type' => $definition?->step_type,
                    'status' => $step->status,
                    'started_at' => $step->started_at,
                    'finished_at' => $step->finished_at,
                    'duration_ms' => $duration,
                    'result_data' => $canEdit ? ($result['result'] ?? null) : null,
                    'log_data' => $this->truncateLogs($logs),
                    'error_message' => $step->error_message,
                    'held_receipt_id' => in_array($this->receiptId($step), $heldReceipts, true) ? $this->receiptId($step) : null,
                ];

                if (in_array($step->status, ['failed', 'apply_failed', 'approval_stale'], true)) {
                    $stepArray['is_failed_step'] = true;
                } else {
                    $stepArray['is_failed_step'] = false;
                }

                return $stepArray;
            });

        if ($steps->isEmpty()) {
            return ires()->data([], 200);
        }

        return ires()->data($steps);
    }

    /**
     * Let a post whose outcome is unknown be sent again: delete its receipt, so the next run with the same receipt key
     * posts. The person has looked at the page first; nothing is posted here.
     *
     * @param  int  $id       Instance ID of a run that stopped at the receipt
     * @param  int  $receipt  Publish receipt ID
     * @return mixed  Empty data, or 409 when the receipt is not held (any more)
     */
    public function releaseReceipt(int $id, int $receipt)
    {
        $instance = WorkflowInstance::query()->with(['project'])->find($id);
        if (!$instance || !$this->canEditProject($instance)) {
            return ires()->forbidden(__('mgs.no.permission'));
        }

        $ofThisRun = WorkflowInstanceStep::query()->where('instance_id', $id)->get()
            ->contains(fn ($step) => $this->receiptId($step) === $receipt);
        $held = $ofThisRun ? WorkflowPublishReceipt::query()->find($receipt) : null;
        // One conditional delete: a receipt that was posted or released meanwhile stays as it is.
        if (!$held || WorkflowPublishReceipt::query()->releasable()->whereKey($receipt)->delete() !== 1) {
            return ires()->error()->code(409)->errorCode('receipt_not_held')->message('This post is not waiting for a decision.');
        }

        WorkflowAudit::project(WorkflowAudit::PUBLISH_RECEIPT_RELEASED, $instance->project, [
            'instance_id' => $id, 'receipt_key' => $held->receipt_key,
        ], 'warning', (int) user()?->getKey());

        return ires()->data([]);
    }

    /** The publish receipt a step stopped at (`facebook_page_post`), or null. */
    protected function receiptId(WorkflowInstanceStep $step): ?int
    {
        $id = data_get($step->result_data, 'result.payload.receipt_id');

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * Whether the current user may read the run history of this instance (null = unknown instance).
     *
     * An unknown instance is visible only to `viewAny`, so the 404 answer does not reveal which ids exist.
     */
    protected function canEditProject(WorkflowInstance $instance): bool
    {
        $project = $instance->project;

        return $project instanceof WorkflowProject && (bool) user()?->can('update', $project);
    }

    protected function canViewRuns(?WorkflowInstance $instance): bool
    {
        $user = user();
        if (!$user) {
            return false;
        }

        if ($user->can('viewAny', WorkflowProject::class)) {
            return true;
        }

        $project = $instance?->project;

        return $project instanceof WorkflowProject && $user->can('view', $project);
    }

    /**
     * @param array<int,array<string,mixed>> $logs
     */
    protected function truncateLogs(array $logs): array
    {
        $maxLength = 1000;

        return collect($logs)->map(function ($log) use ($maxLength) {
            if (!is_array($log)) {
                return $log;
            }
            $log['message'] = mb_strimwidth((string)($log['message'] ?? ''), 0, $maxLength, '...');
            return $log;
        })->all();
    }
}
