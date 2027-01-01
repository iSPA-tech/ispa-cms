<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

namespace Cms\Core\Services\Agentic;

use App\Models\User;
use Cms\Core\Models\Agents\AgentRun;
use Cms\Core\Services\Agentic\Exceptions\NoLongerPossible;
use Cms\Core\Services\Execution\WorkClaim;
use Cms\Core\Workflows\Runtime\RunOwnership;
use Cms\Core\Workflows\Runtime\WorkflowGraphExecutor;
use Cms\Core\Models\Agents\AgentApproval;
use Cms\Core\Models\Agents\AgentRunStep;
use Cms\Core\Models\Workflows\WorkflowInstance;
use Illuminate\Support\Facades\DB;

/**
 * Controls the stop/cancel lifecycle of agent runs.
 *
 * Provides request-stop, should-stop polling, and stop-acknowledge
 * operations. Propagates status transitions to associated workflow
 * instances, workflow steps, run steps, and approvals. Synchronizes
 * schedule runtime state after acknowledgment.
 *
 * @see AgentRunOperationsService
 * @see AgentScheduleRuntimeSyncService
 * @package Cms\Core\Services\Agentic
 * @author  iSPA Team
 * @since   8.0.0 (2026-03-17)
 */
class AgentRunControlService
{
    /** Workflow run statuses that no stop, cancel or acknowledgement may overwrite. */
    public const ENDED_STATUSES = ['completed', 'cancelled', 'failed'];

    /**
     * Initialize the control service with the runtime sync dependency.
     *
     * @param AgentScheduleRuntimeSyncService $runtimeSyncService Synchronizes schedule state after stop/cancel.
     *
     * @author  iSPA Team
     * @since   8.0.0 (2026-03-17)
     */
    public function __construct(protected AgentScheduleRuntimeSyncService $runtimeSyncService)
    {
    }

    /**
     * The current rows a stop or cancel changes, locked in the order a decision locks them (approval, agent run, workflow
     * run). To be called inside the transaction that changes them.
     *
     * @return array{0: AgentRun, 1: AgentApproval|null} the workflow run is set as relation of the agent run
     */
    public function lockForStop(AgentRun $run): array
    {
        $approvalId = AgentApproval::query()->where('run_id', $run->getKey())->max('id');
        $approval = $approvalId ? AgentApproval::query()->lockForUpdate()->find($approvalId) : null;
        $locked = AgentRun::query()->lockForUpdate()->findOrFail($run->getKey());
        $instance = $locked->workflow_instance_id ? WorkflowInstance::query()->lockForUpdate()->find($locked->workflow_instance_id) : null;
        $locked->setRelation('workflowInstance', $instance);

        return [$locked, $approval];
    }

    /**
     * Request a graceful stop for a running agent run.
     *
     * @param AgentRun    $run   The agent run to stop.
     * @param User|null   $actor The user requesting the stop.
     * @param string|null $note  Optional reason for stopping.
     * @return array{run: AgentRun, approval: AgentApproval|null} The refreshed run and latest approval.
     *
     * @throws \InvalidArgumentException When the run cannot be stopped from its current status.
     */
    public function requestStop(AgentRun $run, ?User $actor = null, ?string $note = null): array
    {
        $run->loadMissing(['workflowInstance', 'parentWorkflowStep', 'steps', 'approvals']);

        if (! in_array($run->status, ['init', 'running'], true)) {
            throw NoLongerPossible::run((int) $run->id, 'stopped', (string) $run->status);
        }

        return DB::transaction(function () use ($run, $actor, $note) {
            [$run] = $this->lockForStop($run);
            if (! in_array($run->status, ['init', 'running'], true)) {
                throw NoLongerPossible::run((int) $run->id, 'stopped', (string) $run->status);
            }
            if (in_array($run->workflowInstance?->status, self::ENDED_STATUSES, true)) {
                throw NoLongerPossible::run((int) $run->id, 'stopped', (string) $run->workflowInstance->status);
            }

            $run->fill([
                'operator_request_state' => 'stop_requested',
                'stop_requested_by_user_id' => $actor?->getKey(),
                'stop_requested_at' => now(),
                'last_checkpoint_at' => now(),
            ])->save();

            if ($run->workflowInstance) {
                $run->workflowInstance->fill([
                    'status' => 'cancelling',
                    'finished_at' => null,
                ])->save();
            }

            if ($run->parentWorkflowStep && ! in_array($run->parentWorkflowStep->status, ['cancelled', 'success', 'failed'], true)) {
                $run->parentWorkflowStep->fill([
                    'status' => 'cancelling',
                    'error_message' => $note ?: 'Stop requested by operator.',
                ])->save();
            }

            $step = $run->steps()->orderByDesc('step_index')->first();
            if ($step instanceof AgentRunStep) {
                $step->fill([
                    'observation_summary' => $note ?: ($step->observation_summary ?: 'Stop requested by operator.'),
                ])->save();
            }

            return [
                'run' => $run->fresh(['profile', 'workflowInstance', 'parentWorkflowStep', 'sourceRun', 'stoppedBy', 'steps', 'approvals', 'artifacts', 'toolCalls']),
                'approval' => $run->approvals()->latest('id')->first(),
            ];
        }, 3);
    }

    /**
     * Check whether a stop has been requested for the given agent run. An error while reading is thrown on purpose: it
     * ends the run, because "not known" is not "nobody asked to stop".
     *
     * @param AgentRun|int|null $run The agent run or its ID.
     * @return bool True if a stop has been requested.
     */
    public function shouldStopRun(AgentRun|int|null $run): bool
    {
        $runId = $run instanceof AgentRun ? $run->getKey() : $run;
        if (! $runId) {
            return false;
        }

        return AgentRun::query()
            ->whereKey($runId)
            ->where('operator_request_state', 'stop_requested')
            ->exists();
    }

    /**
     * Check whether a stop has been requested for any run in the given workflow instance. An error while reading is
     * thrown, as in {@see shouldStopRun()}.
     *
     * @param WorkflowInstance|int|null $instance The workflow instance or its ID.
     * @return bool True if a stop has been requested or the instance is cancelling.
     */
    public function shouldStopWorkflowInstance(WorkflowInstance|int|null $instance): bool
    {
        $instanceId = $instance instanceof WorkflowInstance ? $instance->getKey() : $instance;
        $instanceStatus = $instance instanceof WorkflowInstance ? $instance->status : null;

        if ($instanceStatus === 'cancelling') {
            return true;
        }

        if (! $instanceId) {
            return false;
        }

        return AgentRun::query()
            ->where('workflow_instance_id', $instanceId)
            ->where('operator_request_state', 'stop_requested')
            ->exists();
    }

    /**
     * Acknowledge and finalize a stop request for a workflow instance.
     *
     * @param WorkflowInstance|int $instance The workflow instance or its ID.
     * @param string|null          $note     Optional note for the cancellation.
     * @return AgentRun|null The cancelled agent run, or null if none found.
     */
    public function acknowledgeRequestedStopForInstance(WorkflowInstance|int $instance, ?string $note = null): ?AgentRun
    {
        $instanceModel = $instance instanceof WorkflowInstance
            ? $instance->fresh()
            : WorkflowInstance::query()->find($instance);

        // Its worker is lost: what it left open is closed first, by an execution that owns the run and then comes back here.
        if ($instanceModel?->status === 'cancelling' && $instanceModel->lease_until !== null
            && RunOwnership::of((int) $instanceModel->id)?->number !== (int) $instanceModel->claim_no
            && WorkClaim::expired(WorkflowInstance::query()->whereKey($instanceModel->id), 'cancelling')->exists()) {
            return app(WorkflowGraphExecutor::class)->settleCancelled($instanceModel, $note);
        }

        $run = null;

        try {
            $run = AgentRun::query()
                ->where('workflow_instance_id', $instanceModel?->getKey())
                ->where('operator_request_state', 'stop_requested')
                ->latest('id')
                ->first();
        } catch (\Throwable) {
            $run = null;
        }

        if ($run) {
            return $this->acknowledgeStop($run, $note);
        }

        if ($instanceModel && $instanceModel->status === 'cancelling') {
            DB::transaction(static function () use ($instanceModel): void {
                $locked = WorkflowInstance::query()->lockForUpdate()->find($instanceModel->getKey());
                if ($locked?->status === 'cancelling' && ! RunOwnership::heldElsewhere($locked)) {
                    $locked->forceFill(['status' => 'cancelled', 'resume_step_id' => null, 'finished_at' => now(), 'lease_until' => null])->save();
                }
            });
        }

        return null;
    }

    /**
     * Close the agent runs that the lost worker of a workflow run left `running`, with their steps and calls: nothing
     * else ends them, and neither a stop, a cancel nor a rerun accepts them. For the new owner of the workflow run. A run
     * that waits for a person is not lost.
     *
     * @param string $status `failed` or `cancelled`
     */
    public function closeRunsOfLostWorker(int $instanceId, string $status): void
    {
        $open = ['init', 'running'];
        foreach (AgentRun::query()->where('workflow_instance_id', $instanceId)->whereIn('status', $open)->orderBy('id')->pluck('id') as $id) {
            DB::transaction(static function () use ($id, $instanceId, $status, $open): void {
                $run = AgentRun::query()->lockForUpdate()->find($id);
                RunOwnership::check($instanceId);
                if (! in_array($run?->status, $open, true)) {
                    return;
                }
                $message = 'The worker was lost; nobody knows whether the call has finished.';
                $run->toolCalls()->where('status', 'running')->update(['status' => 'failed', 'error_message' => $message, 'finished_at' => now()]);
                $run->steps()->whereIn('status', ['pending', 'running'])->update(['status' => $status, 'terminal_reason' => 'worker_lost', 'observation_summary' => $message]);
                $run->fill(['status' => $status, 'terminal_reason' => 'worker_lost', 'last_checkpoint_at' => now(), 'finished_at' => now()])->save();
            }, 3);
        }
    }

    /**
     * Acknowledge a stop request and cancel the agent run with all associated entities.
     *
     * @param AgentRun    $run  The agent run to acknowledge the stop for.
     * @param string|null $note Optional note for the cancellation.
     * @return AgentRun The cancelled and refreshed agent run.
     */
    public function acknowledgeStop(AgentRun $run, ?string $note = null): AgentRun
    {
        if ($run->operator_request_state === 'stop_acknowledged' && $run->status === 'cancelled') {
            return $run->fresh(['profile', 'workflowInstance', 'parentWorkflowStep', 'sourceRun', 'stoppedBy', 'steps', 'approvals', 'artifacts', 'toolCalls']);
        }

        $result = DB::transaction(function () use ($run, $note) {
            [$run, $approval] = $this->lockForStop($run);
            $instance = $run->workflowInstance;
            if ($instance?->lease_until !== null && RunOwnership::heldElsewhere($instance)) {
                // Its worker still acts; it acknowledges the stop itself, or the sweeper does once its lease has ended.
                return $run->fresh();
            }

            if ($approval && in_array($approval->status, ['pending', 'approved'], true)) {
                $approval->fill([
                    'status' => 'cancelled',
                    'apply_outcome' => 'cancelled',
                    'apply_error' => $note,
                    'apply_finished_at' => now(),
                ])->save();
            }

            // An agent run that ended before the stop reached it keeps its result; only the workflow run around it stops.
            $ended = in_array($run->status, self::ENDED_STATUSES, true);
            $run->fill(($ended ? [] : [
                'status' => 'cancelled',
                'post_approval_outcome' => 'cancelled',
                'terminal_reason' => 'operator_stopped',
                'finished_at' => now(),
            ]) + [
                'operator_request_state' => 'stop_acknowledged',
                'stop_acknowledged_at' => now(),
                'stopped_by_user_id' => $run->stop_requested_by_user_id ?: $run->stopped_by_user_id,
                'stopped_at' => now(),
                'last_checkpoint_at' => now(),
            ])->save();

            $step = $ended ? null : $run->steps()->orderByDesc('step_index')->first();
            if ($step instanceof AgentRunStep) {
                $step->fill([
                    'status' => 'cancelled',
                    'terminal_reason' => 'operator_stopped',
                    'observation_summary' => $note ?: ($step->observation_summary ?: 'Stop acknowledged by runtime.'),
                ])->save();
            }

            if ($instance && ! in_array($instance->status, self::ENDED_STATUSES, true)) {
                $instance->forceFill(['status' => 'cancelled', 'resume_step_id' => null, 'finished_at' => now(), 'lease_until' => null])->save();
            }

            if ($run->parentWorkflowStep && ! in_array($run->parentWorkflowStep->status, ['success', ...self::ENDED_STATUSES], true)) {
                $run->parentWorkflowStep->fill([
                    'status' => 'cancelled',
                    'finished_at' => now(),
                    'error_message' => $note ?: 'Stopped by operator.',
                ])->save();
            }

            return $run->fresh(['profile', 'workflowInstance', 'parentWorkflowStep', 'sourceRun', 'stoppedBy', 'steps', 'approvals', 'artifacts', 'toolCalls']);
        }, 3);

        // The caller (a runner) goes on with this model.
        $run->refresh();
        $this->runtimeSyncService->syncFromRun($run->fresh(['workflowInstance']));

        return $result;
    }
}
