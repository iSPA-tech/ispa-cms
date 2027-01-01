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
use Cms\Core\Services\Execution\ClaimLost;
use Cms\Core\Services\Execution\DatabaseClock;
use Cms\Core\Services\Execution\WorkClaim;
use Cms\Core\Workflows\Runtime\RunOwnership;
use Cms\Core\Workflows\Runtime\WorkflowGraphExecutor;
use Illuminate\Bus\Queueable;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as Cache;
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
     * re-dispatches (delays, continuations) start a new job; a run whose worker died is taken over once its lease has
     * ended, by cms:workflow-run-scheduled (WorkflowGraphExecutor::recover()).
     *
     * @var int
     */
    public int $tries = 1;

    /**
     * Seconds one execution may run before the worker kills it (below `core.workflow.lease_seconds` and WORKFLOW_STALE_RUNNING_MINUTES).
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
        // Also on a sync queue: a run records its outside effects before they start, which an open transaction could undo.
        $this->afterCommit();
    }

    /**
     * Queue a run whose earlier job is lost. That job may have left its unique lock behind, which would swallow this
     * dispatch until {@see $uniqueFor} has passed. A job that is still queued after all is harmless: one of them claims.
     */
    public static function dispatchAgain(int $instanceId): void
    {
        (new UniqueLock(app(Cache::class)))->release(new self($instanceId));
        self::dispatch($instanceId);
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
     * When this process executed the run, its claim ends here: a killed execution (timeout) is settled as any run whose
     * worker is lost, any other exception fails the run. Without the claim the run is failed only when nobody works on it
     * and no other job will: never a successor, a paused run or a run that is being stopped. A second delivery of the job
     * (the queue hands a job out again after `retry_after`, long before a long run ends) is refused by `$tries` and
     * reported here too: it leaves the run alone.
     *
     * @param \Throwable $e The exception that caused the failure
     * @return void
     */
    public function failed(\Throwable $e): void
    {
        $claim = RunOwnership::of($this->instanceId);
        RunOwnership::release($this->instanceId);
        if ($claim !== null && $e instanceof TimeoutExceededException) {
            $this->settleKilled($claim);

            return;
        }

        $instance = DB::transaction(function () use ($e, $claim): ?WorkflowInstance {
            $instance = WorkflowInstance::query()->lockForUpdate()->find($this->instanceId);
            $mine = $claim !== null && $instance?->status === 'running' && (int) $instance->claim_no === $claim->number;
            if (! $instance || (! $mine && $this->anotherExecutionOwns($instance, $e))) {
                return null;
            }

            $instance->forceFill([
                'status' => 'failed',
                'resume_step_id' => null,
                'finished_at' => now(),
                'lease_until' => null,
            ])->save();
            WorkflowInstanceStep::query()->create([
                'instance_id' => $instance->id,
                'step_id' => null,
                'status' => 'failed',
                'started_at' => now(),
                'finished_at' => now(),
                'error_message' => $e->getMessage(),
            ]);

            return $instance;
        });
        if (! $instance) {
            return;
        }

        app(AgentScheduleRuntimeSyncService::class)->syncFromWorkflowInstance($instance->fresh());
    }

    /** The worker kills this execution: give the lease up, so the run is settled now and not when the lease ends. */
    private function settleKilled(WorkClaim $claim): void
    {
        $instance = WorkflowInstance::query()->find($this->instanceId);
        if ($instance === null) {
            return;
        }
        try {
            $claim->update(['lease_until' => DatabaseClock::in($instance->getConnection(), -1)]);
            app(WorkflowGraphExecutor::class)->recover($instance);
        } catch (ClaimLost) {
            // Taken over or ended meanwhile, or asked to stop: this execution is over, so the stop is complete.
            RunOwnership::hold($this->instanceId, $claim);
            app(AgentRunControlService::class)->acknowledgeRequestedStopForInstance($instance, 'Stop acknowledged; the execution was ended by its time limit.');
            RunOwnership::release($this->instanceId);
        }
    }

    /**
     * Whether the run is not this job's to fail: somebody else executes it, it waits for a person or a child of its own,
     * it is being stopped, or it has ended.
     */
    private function anotherExecutionOwns(WorkflowInstance $instance, \Throwable $e): bool
    {
        $secondDelivery = $e instanceof MaxAttemptsExceededException && ! $e instanceof TimeoutExceededException;
        if ($instance->status !== 'running') {
            return $secondDelivery || ! in_array($instance->status, WorkflowGraphExecutor::CLAIMABLE_STATUSES, true);
        }
        if ($instance->lease_until !== null) {
            return true;
        }

        // A run without a lease was started by an older release. Its claim touched updated_at, so an execution older than
        // the timeout was killed.
        return $secondDelivery && $instance->updated_at?->gt(now()->subSeconds($this->timeout)) === true;
    }
}
