<?php

/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

namespace Cms\Core\Jobs;

use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Models\Workflows\WorkflowInstanceStep;
use Cms\Core\Services\Agentic\AgentRunControlService;
use Cms\Core\Services\Agentic\AgentScheduleRuntimeSyncService;
use Cms\Core\Workflows\Runtime\WorkflowGraphExecutor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Queued job that resumes or starts execution of a WorkflowInstance.
 *
 * Dispatched whenever a workflow instance needs to be executed asynchronously (e.g., after
 * an async step completes or the workflow is initially triggered). Before executing,
 * it verifies the instance is in an actionable state and honours any pending cancellation
 * requests via AgentRunControlService. On failure the job marks the instance and creates a
 * failed WorkflowInstanceStep record, then propagates the exception so Laravel's queue
 * failure handling can record it.
 *
 * @see \Cms\Core\Models\Workflows\WorkflowInstance
 * @see \Cms\Core\Workflows\Runtime\WorkflowGraphExecutor
 * @package Cms\Core\Jobs
 * @author  iSPA Team
 * @since   8.0.0 (2026-03-17)
 */
class RunWorkflowInstanceJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    /**
     * Seconds the uniqueness lock lives at most if the job is never processed.
     *
     * The lock is released when processing starts (not when it ends), so the executor can
     * re-dispatch the same instance for delays, retries and continuations. The executor's
     * atomic status claim is what keeps two executions from running at once.
     *
     * @var int
     */
    public int $uniqueFor = 3600;

    /**
     * Never retried by the queue: a retry could replay steps with side effects. The executor's own step retries and
     * re-dispatches (delays, continuations) start a new job; a run whose worker died is failed as `stale_running` by
     * cms:workflow-run-scheduled.
     *
     * @var int
     */
    public int $tries = 1;

    /**
     * Seconds one execution may run before the worker kills it (below WORKFLOW_STALE_RUNNING_MINUTES).
     *
     * @var int
     */
    public int $timeout = 900;

    /** How long before its due time a waiting run may still be resumed. */
    private const EARLY_SECONDS = 30;

    /** @var bool */
    public bool $isDiscovery = false;


    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Create a new job instance.
     *
     * @param int $instanceId Primary key of the WorkflowInstance to execute
     */
    public function __construct(protected int $instanceId)
    {
    }

    /**
     * One queued job per workflow instance.
     *
     * @return string
     */
    public function uniqueId(): string
    {
        return (string) $this->instanceId;
    }

    /**
     * Return the ID of the workflow instance this job will execute.
     *
     * @return int Workflow instance primary key
     */
    public function workflowInstanceId(): int
    {
        return $this->instanceId;
    }

    /**
     * Execute the job.
     *
     * Loads the workflow instance, checks its status and any pending stop requests,
     * then delegates to WorkflowGraphExecutor to run the instance graph.
     *
     * @param WorkflowGraphExecutor   $executor          Workflow execution engine
     * @param AgentRunControlService  $runControlService Service for stop-request checks
     * @return void
     */
    public function handle(
        WorkflowGraphExecutor $executor,
        AgentRunControlService $runControlService,
    ): void
    {
        try {
            $instance = WorkflowInstance::query()->find($this->instanceId);
            if (!$instance) {
                return;
            }

            if (in_array($instance->status, ['completed', 'cancelled', 'failed'], true)) {
                return;
            }

            if ($instance->status === 'cancelling' || $runControlService->shouldStopWorkflowInstance($instance)) {
                $runControlService->acknowledgeRequestedStopForInstance(
                    $instance,
                    'Stop acknowledged before queued workflow execution resumed.'
                );
                return;
            }

            // A second copy of an earlier job must not cut a delay short: the delayed job of the run comes when it is
            // due. The margin allows for clocks that differ; a sync queue has no delays, so there the run goes on.
            if ($instance->status === 'waiting' && ! $this->job instanceof SyncJob
                && $instance->resume_at?->gt(now()->addSeconds(self::EARLY_SECONDS)) === true) {
                return;
            }

            $executor->execute($this->instanceId, true);
        } catch (\Throwable $e) {
            Log::error('RunWorkflowInstanceJob failed', [
                'instance_id' => $this->instanceId,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Handle a job failure.
     *
     * Marks the workflow instance as failed, creates a failed WorkflowInstanceStep record,
     * and syncs the agent schedule runtime state. A second delivery of the job (the queue hands a job out again after
     * `retry_after`, long before a long run ends) is refused by `$tries` and reported here too: it leaves the run to
     * the execution that still owns it.
     *
     * @param \Throwable $e The exception that caused the failure
     * @return void
     */
    public function failed(\Throwable $e): void
    {
        $instance = DB::transaction(function () use ($e): ?WorkflowInstance {
            $instance = WorkflowInstance::query()->lockForUpdate()->find($this->instanceId);
            if (! $instance || in_array($instance->status, ['completed', 'cancelled', 'failed'], true)
                || $this->anotherExecutionOwns($instance, $e)) {
                return null;
            }

            $instance->fill([
                'status' => 'failed',
                'resume_step_id' => null,
                'finished_at' => now(),
            ])->save();

            return $instance;
        });
        if (! $instance) {
            return;
        }

        WorkflowInstanceStep::query()->create([
            'instance_id' => $instance->id,
            'step_id' => null,
            'status' => 'failed',
            'started_at' => now(),
            'finished_at' => now(),
            'error_message' => $e->getMessage(),
        ]);

        app(AgentScheduleRuntimeSyncService::class)->syncFromWorkflowInstance($instance->fresh());
    }

    /**
     * Whether this failure is only a second delivery of the job while the run is alive: executing within the job's
     * timeout, or not `running` at all (it waits for a job, a person or a child of its own). A timeout is reported by
     * the worker that executes the run, so it is never a second delivery.
     */
    private function anotherExecutionOwns(WorkflowInstance $instance, \Throwable $e): bool
    {
        if (! $e instanceof MaxAttemptsExceededException || $e instanceof TimeoutExceededException) {
            return false;
        }

        // The claim touches updated_at, so an execution older than the timeout was killed.
        return $instance->status !== 'running' || $instance->updated_at?->gt(now()->subSeconds($this->timeout)) === true;
    }
}
