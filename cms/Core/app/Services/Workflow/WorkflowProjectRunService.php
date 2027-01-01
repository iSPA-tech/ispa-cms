<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

namespace Cms\Core\Services\Workflow;

use App\Constants\UserType;
use App\Models\User;
use App\Support\TokenGate;
use Carbon\CarbonInterface;
use Cron\CronExpression;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Cms\Core\Jobs\RunWorkflowInstanceJob;
use Cms\Core\Models\Workflows\WorkflowProject;
use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Models\Workflows\WorkflowInstanceStep;
use Cms\Core\Models\Agents\AgentRun;
use Cms\Core\Services\Agentic\AgentRunControlService;
use Cms\Core\Services\Agentic\AgentScheduleRuntimeSyncService;
use Cms\Core\Services\Agentic\EmergencyStop;
use Cms\Core\Services\Agentic\HeldWorkflowRuns;
use Cms\Core\Services\Workflow\Exceptions\WorkflowAlreadyRunning;
use Cms\Core\Services\Workflow\Exceptions\WorkflowBreakerTripped;
use Cms\Core\Services\Workflow\Exceptions\WorkflowGloballyPaused;
use Cms\Core\Services\Workflow\Exceptions\WorkflowProjectInactive;
use Cms\Core\Services\Workflow\Exceptions\WorkflowRecordRunOpen;
use Cms\Core\Services\Workflow\Guard\WorkflowCircuitBreaker;
use Cms\Core\Services\Workflow\Guard\WorkflowGlobalPause;
use Cms\Core\Services\Workflow\Exceptions\WorkflowProjectNotRunnable;
use Cms\Core\Services\Workflow\Exceptions\WorkflowIntegrityException;
use Cms\Core\Services\Workflow\Exceptions\WorkflowProjectNotPublished;
use Cms\Core\Services\Workflow\Versioning\RunGraph;
use Cms\Core\Services\Workflow\Versioning\WorkflowIntegrity;
use Cms\Core\Services\Workflow\Triggers\RecordWorkflows;
use Cms\Core\Services\Workflow\Triggers\SubWorkflowService;
use Cms\Core\Services\Workflow\Triggers\TriggerChain;
use Cms\Core\Services\Workflow\Triggers\WorkflowFailedMessages;
use Cms\Core\Services\Workflow\Triggers\WorkflowTriggerRefused;
use Cms\Core\Services\Workflow\Triggers\WorkflowTriggers;
use Cms\Core\Services\Execution\WorkClaim;
use Cms\Core\Workflows\Runtime\WorkflowGraphExecutor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * Starts runs (instances) of authored workflow projects: by hand from the
 * admin, from artisan, or from the project's cron schedule.
 *
 * A project runs only while it is active, never for a system-managed agent
 * schedule wrapper, and never while another run of it is still in progress
 * (see IN_PROGRESS_STATUSES). A run paused for approval does not block the next
 * one. The check and the insert happen while the project row is
 * locked, so two starts at the same moment create one instance.
 * A run started on a record (`trigger.subject`) is also refused while that
 * record still has a run of the project that has not ended, waiting for a
 * person included (RecordWorkflows::hasOpenRun).
 *
 * @see \Cms\Core\Jobs\RunWorkflowInstanceJob
 * @package Cms\Core\Services\Workflow
 * @author  iSPA Team
 * @since   2026.11 (2026-11-24)
 */
class WorkflowProjectRunService
{
    /**
     * Instance statuses that mean a run is still in progress: started, delayed or retrying (`waiting`), queued,
     * resuming after an applied approval, waiting for a sub-workflow, or stopping (review finding 18).
     * `awaiting_approval` is left out on purpose: a run waiting for a person does not block the next one.
     */
    public const IN_PROGRESS_STATUSES = ['pending', 'queued', 'running', 'waiting', 'applied', 'awaiting_child', 'cancelling'];

    /**
     * Start a run of the project acting for $actor and queue it.
     *
     * @param WorkflowProject       $project The project to run.
     * @param User                  $actor   User the run acts for (delegated_by_user_id).
     * @param array<string, mixed>  $trigger Extra trigger metadata stored under context_snapshot.trigger.meta.
     * @param string                $source  manual | cli | schedule | model_event | event | webhook | sub_workflow | error.
     * @param CarbonInterface|null  $scheduledAt Scheduled minute this run claims (schedule source only): checked and
     *                                           written in last_scheduled_run_at under the project lock, so two
     *                                           scheduler processes start one run per minute.
     * @return WorkflowInstance The new pending instance.
     *
     * @throws WorkflowProjectInactive    When the project is turned off.
     * @throws WorkflowGloballyPaused     While all workflows are paused (WorkflowGlobalPause).
     * @throws WorkflowBreakerTripped     When a safety limit of the project is reached (the breaker pauses it).
     * @throws WorkflowProjectNotPublished When the project has no published version (fail closed).
     * @throws WorkflowIntegrityException When the published version fails its integrity check (the project is paused).
     * @throws WorkflowProjectNotRunnable When the project is a system-managed wrapper, or a check that runs before an
     *                                    action (`trigger_pre_action`).
     * @throws WorkflowAlreadyRunning     When a run of the project is still in progress, or this scheduled minute
     *                                    was already started.
     * @throws WorkflowRecordRunOpen      When the record the run is started on (`$trigger['subject']`) still has a run
     *                                    of the project that has not ended (a kind of WorkflowAlreadyRunning).
     */
    public function start(WorkflowProject $project, User $actor, array $trigger = [], string $source = 'manual', ?CarbonInterface $scheduledAt = null): WorkflowInstance
    {
        if ($this->isSystemManaged($project)) {
            throw new WorkflowProjectNotRunnable();
        }
        // A check that runs before an action is evaluated inside the request that makes the action; it has no runs.
        if (WorkflowTriggers::publishedStartsWith($project, WorkflowTriggers::PRE_ACTION)) {
            throw new WorkflowProjectNotRunnable('This workflow checks an action before it is saved; it cannot be started as a run.');
        }

        // The source also goes into meta: the executor rewrites the trigger snapshot as {event, at, meta}.
        $trigger['source'] = $source;
        // Loop/depth guard data: the projects whose runs led to this one, this project last.
        $trigger['chain'] = isset($trigger['chain']) && is_array($trigger['chain'])
            ? array_values(array_map('intval', $trigger['chain']))
            : [(int) $project->getKey()];

        // Guardrails B7. The breaker limits are evaluated under the project lock (createInstance) and the pause is
        // written after the rollback, so it is not undone with the refused start.
        if (app(WorkflowGlobalPause::class)->active()) {
            throw new WorkflowGloballyPaused();
        }

        $breakerHit = null;
        try {
            $instance = DB::transaction(function () use ($project, $actor, $trigger, $source, $scheduledAt, &$breakerHit) {
                return $this->createInstance($project, $actor, $trigger, $source, $scheduledAt, $breakerHit);
            });
        } catch (WorkflowBreakerTripped $e) {
            if ($breakerHit !== null) {
                app(WorkflowCircuitBreaker::class)->trip($project, $breakerHit);
            }
            throw $e;
        } catch (WorkflowIntegrityException $e) {
            // Handled after the rollback so the pause is not undone with the refused start.
            WorkflowIntegrity::violated($e, null, 'start');
            throw $e;
        }

        RunWorkflowInstanceJob::dispatch($instance->id);

        return $instance;
    }

    /**
     * Create the pending instance under the project lock, on the project's published version (verified).
     *
     * @param array<string, mixed> $trigger
     * @param array<string, mixed>|null $breakerHit Set to the breaker limit that refused the start.
     */
    protected function createInstance(WorkflowProject $project, User $actor, array $trigger, string $source, ?CarbonInterface $scheduledAt, ?array &$breakerHit = null): WorkflowInstance
    {
        $startKey = $trigger['start_key'] ?? null;
        unset($trigger['start_key']);

        $locked = WorkflowProject::query()->lockForUpdate()->findOrFail($project->getKey());

        if (! $locked->is_active) {
            throw new WorkflowProjectInactive();
        }

        $breakerHit = app(WorkflowCircuitBreaker::class)->evaluate($locked);
        if ($breakerHit !== null) {
            throw new WorkflowBreakerTripped($breakerHit['reason']);
        }

        // Runs execute the published version only, verified before the run exists (fail closed).
        $version = RunGraph::published($locked);
        $graph = $version->graphData();
        // A graph with a trigger node starts there; a legacy graph keeps the executor's own start pick.
        $startStepId = RunGraph::triggerStart(RunGraph::hydrate($graph, (int) $locked->getKey())['steps'])?->getKey();

        // One open run per record, asked first so the refusal names the record rather than the project.
        $subject = is_array($trigger['subject'] ?? null) ? $trigger['subject'] : null;
        if ($subject !== null && RecordWorkflows::hasOpenRun((int) $locked->getKey(), (string) ($subject['resource'] ?? ''), (string) ($subject['uuid'] ?? ''))) {
            throw new WorkflowRecordRunOpen();
        }

        // A join child (start_children) is one of several runs of this project a parent starts on purpose; it skips
        // one-open-run but keeps every other limit (breaker, chain depth, actor, cost caps).
        $joinChild = $source === 'sub_workflow' && ($trigger['mode'] ?? null) === 'join';
        if (! $joinChild && $this->hasRunInProgress($locked)) {
            throw new WorkflowAlreadyRunning();
        }

        if ($scheduledAt !== null) {
            // Compare the stored wall-clock minute, which is how the timestamp is written.
            $lastRun = (string) $locked->getRawOriginal('last_scheduled_run_at');
            if ($lastRun !== '' && substr($lastRun, 0, 16) === $scheduledAt->format('Y-m-d H:i')) {
                throw new WorkflowAlreadyRunning();
            }

            $locked->forceFill(['last_scheduled_run_at' => $scheduledAt->format('Y-m-d H:i:s')])->save();
        }

        // Run attribution: a sub-workflow run belongs to its parent's chain root and record unless it names its own.
        // A soft-deleted parent still hands down its root, subject and chain budget (final review F3).
        $parent = isset($trigger['parent_instance_id'])
            ? WorkflowInstance::query()->withTrashed()->find((int) $trigger['parent_instance_id'], ['id', 'root_instance_id', 'subject_resource', 'subject_uuid', 'chain_budget_usd'])
            : null;
        // Chain cost cap: a root run takes its version's, a child keeps its parent's (its own version's is ignored).
        $chainBudget = $parent !== null ? $parent->chain_budget_usd : ($graph['settings']['budget_max_cost_per_chain'] ?? null);
        $subjectResource = (string) ($subject['resource'] ?? '');
        $subjectUuid = (string) ($subject['uuid'] ?? '');

        return WorkflowInstance::query()->create([
            'project_id' => $locked->id,
            'root_instance_id' => $parent !== null ? ($parent->root_instance_id ?? $parent->id) : null,
            'parent_instance_id' => $parent?->id,
            'subject_resource' => $subjectResource !== '' && $subjectUuid !== '' ? mb_substr($subjectResource, 0, 100) : $parent?->subject_resource,
            'subject_uuid' => $subjectResource !== '' && $subjectUuid !== '' ? mb_substr($subjectUuid, 0, 64) : $parent?->subject_uuid,
            'chain_budget_usd' => $chainBudget,
            // No root record: authored project runs start from their trigger, not from a target row.
            'target_type' => WorkflowProject::class,
            'target_id' => null,
            'status' => 'pending',
            'resume_step_id' => $startStepId,
            'version_id' => $version->getKey(),
            'delegated_by_user_id' => $actor->getKey(),
            'context_snapshot' => [
                'trigger' => [
                    'event' => 'workflow.project.run',
                    'source' => $source,
                    'at' => now()->toISOString(),
                    'meta' => $trigger,
                ],
                'vars' => [],
            ],
        ] + ($startKey === null ? [] : ['start_key' => $startKey]));
    }

    /**
     * Start a run from a trigger nobody clicked (model event, app event, webhook, sub-workflow, error workflow).
     *
     * The run acts for $actor when given (sub-workflows act for the parent run's user, who must be allowed to update
     * the child project), else for the project's scheduler, who must pass schedulerMayRun() like a scheduled run.
     * The loop/depth guard (TriggerChain) is checked against $parentChain, by default the chain of the run executing
     * in this process.
     *
     * @param WorkflowProject           $project     Project to run.
     * @param string                    $source      model_event | event | webhook | sub_workflow | error.
     * @param array<string, mixed>      $meta        Trigger payload stored under context_snapshot.trigger.meta.
     * @param list<int>|null            $parentChain Chain of the run that caused this one (null = current run).
     * @param User|null                 $actor       User the run acts for (null = the project's scheduler).
     * @param string|null               $startKey    The one event this run is for (workflow_instances.start_key, unique):
     *                                               a second start with the same key fails and leaves no run.
     * @return WorkflowInstance
     *
     * @throws WorkflowTriggerRefused     Loop, depth, or nobody allowed to act.
     * @throws WorkflowAlreadyRunning|WorkflowProjectInactive|WorkflowProjectNotRunnable As start().
     */
    public function startTriggered(WorkflowProject $project, string $source, array $meta = [], ?array $parentChain = null, ?User $actor = null, ?string $startKey = null): WorkflowInstance
    {
        $parentChain ??= TriggerChain::current();
        $refusal = TriggerChain::refusal((int) $project->getKey(), $parentChain);
        if ($refusal !== null) {
            throw new WorkflowTriggerRefused($refusal);
        }

        if ($actor !== null) {
            if (! $this->schedulerMayRun($actor) && ! Gate::forUser($actor)->allows('update', $project)) {
                throw new WorkflowTriggerRefused('actor_not_allowed');
            }
        } else {
            $actor = $project->scheduledBy()->first();
            if (! $actor || ! $this->schedulerMayRun($actor)) {
                throw new WorkflowTriggerRefused('scheduler_not_allowed');
            }
        }

        $meta['chain'] = TriggerChain::extend($parentChain, (int) $project->getKey());

        // The key travels beside the capped payload, never inside it: the payload may come from outside.
        unset($meta['start_key']);
        $trigger = WorkflowTriggers::capPayload($meta) + ['chain' => $meta['chain']];

        return $this->start($project, $actor, $trigger + ($startKey === null ? [] : ['start_key' => $startKey]), $source);
    }

    /**
     * Start every scheduled project whose cron is due in the current minute, or whose last due minute a late pass
     * missed (bounded catch-up, see dueAt()).
     *
     * A project is started at most once per minute (last_scheduled_run_at,
     * claimed under the project lock), only for a scheduler who may still run
     * it (see schedulerMayRun()), and is skipped (not doubled) while a previous
     * run is in progress.
     *
     * @param CarbonInterface|null $now Current time (defaults to now()).
     * @return array{started: array<int, int>, skipped: array<int, string>} Project ids started, and skip reasons by project id.
     */
    public function runDue(?CarbonInterface $now = null): array
    {
        // Stored timestamps are written without a zone and read back in PHP's default zone.
        $now = ($now ? $now->copy() : now())->setTimezone(date_default_timezone_get());
        $started = [];
        $skipped = [];

        // The schedule and the start node come from the published version (a draft edit never changes them).
        $projects = WorkflowProject::query()
            ->whereNotNull('published_version_id')
            ->where('is_active', true)
            ->with(['scheduledBy', 'publishedVersion'])
            ->orderBy('id')
            ->get();

        foreach ($projects as $project) {
            $graph = $project->publishedVersion?->graphData() ?? [];
            $cron = (string) ($graph['settings']['schedule_cron'] ?? '');
            // Compare the stored wall-clock minute, which is how the timestamp was written.
            $lastRun = (string) $project->getRawOriginal('last_scheduled_run_at');
            $dueAt = $cron === '' ? null : $this->dueAt($cron, $graph['settings']['schedule_timezone'] ?? null, $now, $lastRun);
            if ($dueAt === null) {
                continue;
            }
            // Missed because of the emergency stop: the schedule goes on with its next time.
            if ($dueAt->lt($now) && app(EmergencyStop::class)->heldBack($dueAt)) {
                continue;
            }

            if ($lastRun !== '' && substr($lastRun, 0, 16) === $dueAt->format('Y-m-d H:i')) {
                continue;
            }

            // A graph whose start node is another trigger (webhook, model event, ...) never runs on the cron.
            $startType = RunGraph::triggerStart(RunGraph::hydrate($graph, (int) $project->id)['steps'])?->step_type;
            if ($startType !== null && $startType !== WorkflowTriggers::SCHEDULE) {
                $skipped[$project->id] = 'not_schedule_trigger';
                continue;
            }

            $actor = $project->scheduledBy;
            if (! $actor || ! $this->schedulerMayRun($actor)) {
                $skipped[$project->id] = 'scheduler_not_allowed';
                continue;
            }

            try {
                $this->start($project, $actor, ['cron' => $cron], 'schedule', $dueAt);
            } catch (WorkflowAlreadyRunning|WorkflowProjectInactive|WorkflowProjectNotRunnable $e) {
                $skipped[$project->id] = $e::CODE;
                continue;
            } catch (\Throwable $e) {
                Log::error('Scheduled workflow run failed to start', [
                    'project_id' => $project->id,
                    'error' => $e->getMessage(),
                ]);
                $skipped[$project->id] = 'start_failed';
                continue;
            }

            $started[] = $project->id;
        }

        return ['started' => $started, 'skipped' => $skipped];
    }

    /**
     * Settle runs whose worker is lost: it leaves the instance `running`, which blocks every new run of the project.
     *
     * - The lease of the run has ended: it is taken over and goes on or fails (WorkflowGraphExecutor::recover()).
     * - A run without a lease (started by an older release) is never taken over. With no activity (instance or step row
     *   update) for `core.workflow_schedule.stale_running_minutes` it is failed as `stale_running`. The status change is
     *   conditional (still `running`, still idle), so a run that wakes up in between is left alone.
     *
     * @param CarbonInterface|null $now Current time (defaults to now()); leases are compared with the database clock.
     * @return array<int, int> Ids of the instances failed.
     */
    public function failStaleRunning(?CarbonInterface $now = null): array
    {
        $now = ($now ? $now->copy() : now())->setTimezone(date_default_timezone_get());
        $cutoff = $now->copy()->subMinutes(max(1, (int) config('core.workflow_schedule.stale_running_minutes', 30)));
        $stepTable = (new WorkflowInstanceStep())->getTable();
        $instanceTable = (new WorkflowInstance())->getTable();

        $failed = [];
        foreach (WorkClaim::expired(WorkflowInstance::query(), 'running')->orderBy('id')->limit(100)->get() as $run) {
            try {
                if (app(WorkflowGraphExecutor::class)->recover($run) === 'failed') {
                    $failed[] = (int) $run->id;
                }
            } catch (\Throwable $e) {
                Log::warning('Workflow run of a lost worker not settled', ['instance_id' => $run->id, 'error' => $e->getMessage()]);
            }
        }

        $ids = WorkflowInstance::query()
            ->where('status', 'running')
            ->whereNull('lease_until')
            ->where('updated_at', '<', $cutoff)
            ->whereNotExists(fn ($query) => $query->selectRaw('1')
                ->from($stepTable)
                ->whereColumn($stepTable . '.instance_id', $instanceTable . '.id')
                ->where($stepTable . '.updated_at', '>=', $cutoff))
            ->orderBy('id')
            ->limit(100)
            ->pluck('id')
            ->all();

        foreach ($ids as $id) {
            $idle = WorkflowInstance::query()
                ->whereKey($id)
                ->where('status', 'running')
                ->whereNull('lease_until')
                ->where('updated_at', '<', $cutoff);
            if (! $this->failWithoutWorker((int) $id, $idle, 'stale_running', $now)) {
                continue;
            }

            try {
                app(AgentScheduleRuntimeSyncService::class)->syncFromWorkflowInstance(WorkflowInstance::query()->find($id));
            } catch (\Throwable $e) {
                Log::warning('Stale workflow run failed but its agent schedule state was not synced', [
                    'instance_id' => $id,
                    'error' => $e->getMessage(),
                ]);
            }

            // A conditional update fires no model events: cancel the run's open wait-mode and join children here.
            try {
                $stale = WorkflowInstance::query()->find($id);
                if ($stale) {
                    app(SubWorkflowService::class)->cancelChildrenOfEnded($stale);
                }
            } catch (\Throwable $e) {
                Log::warning('Children of a stale workflow run not cancelled', ['instance_id' => $id, 'error' => $e->getMessage()]);
            }

            $failed[] = (int) $id;
        }

        $this->settleStaleCancelling($cutoff);
        $this->endChildrenOfEndedRuns();
        $this->settleOrphanedParents($cutoff);

        return $failed;
    }

    /**
     * Queue runs again whose queued job is overdue by `core.workflow_schedule.overdue_minutes`: the job was lost
     * between the save and the dispatch, or with a cleared queue. A run that is not due, or whose due time is unknown,
     * is left alone, and so is every run of a switched-off project and all of them while workflows are paused. A run that
     * was due during an emergency stop is held for a person instead (HeldWorkflowRuns).
     *
     * A second job is harmless (the executor's claim lets one of them run). Queueing counts as the new due time, so a
     * run is queued at most once per overdue window however long the queue is.
     *
     * @return int Number of runs queued.
     */
    public function requeueOverdue(?CarbonInterface $now = null): int
    {
        if (app(WorkflowGlobalPause::class)->active()) {
            return 0;
        }

        $now = ($now ? $now->copy() : now())->setTimezone(date_default_timezone_get());

        return $this->queueAgain(self::overdue($now), $now);
    }

    /**
     * Queue the runs that waited while a safety limit had the workflow paused, as soon as a person turns it back on. Not
     * left to requeueOverdue(): until its next round the waiting run would refuse every new start, which a sync queue
     * does not try again, and a site may have the scheduler of the workflows switched off. What is beyond the first
     * hundred, or due during an emergency stop, stays with requeueOverdue().
     *
     * @return int Number of runs queued.
     */
    public function continueAfterLimit(WorkflowProject $project): int
    {
        if (app(WorkflowGlobalPause::class)->active()) {
            return 0;
        }

        $now = now()->setTimezone(date_default_timezone_get());

        return $this->queueAgain(WorkflowInstance::query()
            ->where('project_id', $project->getKey())
            ->where('status', 'waiting')
            ->where('resume_at', '<=', $now), $now);
    }

    /** @param Builder<WorkflowInstance> $runs */
    private function queueAgain(Builder $runs, CarbonInterface $now): int
    {
        $queued = 0;
        $stop = app(EmergencyStop::class);
        foreach ($runs->orderBy('resume_at')->limit(100)->get(['id', 'resume_at']) as $run) {
            if ($stop->heldBack($run->resume_at)) {
                app(HeldWorkflowRuns::class)->hold((int) $run->id);
                continue;
            }
            $taken = WorkflowInstance::query()
                ->whereKey($run->id)
                ->whereIn('status', WorkflowGraphExecutor::CLAIMABLE_STATUSES)
                ->where('resume_at', $run->getRawOriginal('resume_at'))
                ->update(['resume_at' => $now]);
            if ($taken !== 1) {
                continue;
            }

            try {
                RunWorkflowInstanceJob::dispatchAgain((int) $run->id);
                $queued++;
            } catch (\Throwable $e) {
                Log::warning('Overdue workflow run not queued', ['instance_id' => $run->id, 'error' => $e->getMessage()]);
            }
        }

        return $queued;
    }

    /**
     * Runs requeueOverdue() would queue at $now.
     *
     * @return Builder<WorkflowInstance>
     */
    public static function overdue(CarbonInterface $now): Builder
    {
        return WorkflowInstance::query()
            ->whereIn('status', WorkflowGraphExecutor::CLAIMABLE_STATUSES)
            ->where('resume_at', '<', $now->copy()->subMinutes(max(1, (int) config('core.workflow_schedule.overdue_minutes', 5))))
            ->whereHas('project', static fn ($query) => $query->where('is_active', true));
    }

    /**
     * Runs left in `cancelling` with no activity (instance or step row update) since $cutoff: the executor that should
     * have acknowledged the cancel died (e.g. a child a parent's cascade or a timeout cancelled while it ran). What it
     * left open is closed first (WorkflowGraphExecutor::settleCancelled()). The stop
     * is acknowledged through AgentRunControlService, an Eloquent save, so the run becomes `cancelled`, its agent run
     * closes, and its `updated` hook cascades to its children and wakes its waiting parent. A run with a lease is settled
     * once the lease has ended, however long it was idle.
     */
    protected function settleStaleCancelling(CarbonInterface $cutoff): void
    {
        $stepTable = (new WorkflowInstanceStep())->getTable();
        $instanceTable = (new WorkflowInstance())->getTable();

        $ids = WorkflowInstance::query()
            ->where('status', 'cancelling')
            ->where(fn ($run) => $run
                ->where(fn ($leased) => WorkClaim::expired($leased, 'cancelling'))
                ->orWhere(fn ($old) => $old
                    ->whereNull('lease_until')
                    ->where('updated_at', '<', $cutoff)
                    ->whereNotExists(fn ($query) => $query->selectRaw('1')
                        ->from($stepTable)
                        ->whereColumn($stepTable . '.instance_id', $instanceTable . '.id')
                        ->where($stepTable . '.updated_at', '>=', $cutoff))))
            ->orderBy('id')
            ->limit(100)
            ->pluck('id')
            ->all();

        foreach ($ids as $id) {
            try {
                app(AgentRunControlService::class)
                    ->acknowledgeRequestedStopForInstance((int) $id, 'Stale cancel acknowledged by the scheduler.');
            } catch (\Throwable $e) {
                Log::warning('Stale cancelling workflow run not settled', ['instance_id' => $id, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * Open wait-mode and join children of a run that was cancelled or failed: its process died after it had stored the
     * end and before it reached them. A run from before the claims keeps what it left; nobody withdraws old approvals.
     */
    protected function endChildrenOfEndedRuns(): void
    {
        $ended = static fn () => WorkflowInstance::query()->whereIn('status', ['cancelled', 'failed'])->where('claim_no', '>', 0);

        WorkflowInstance::query()
            ->whereIn('status', SubWorkflowService::CANCELLABLE_STATUSES)
            ->whereIn('parent_instance_id', $ended()->select('id'))
            ->select(['id', 'parent_instance_id', 'context_snapshot'])
            ->chunkById(200, static function ($children) use ($ended): void {
                $left = $children->filter(static fn (WorkflowInstance $child): bool => in_array(data_get($child->context_snapshot, 'trigger.meta.mode'), SubWorkflowService::CANCELLABLE_MODES, true));
                foreach ($ended()->whereKey($left->pluck('parent_instance_id')->unique()->all())->get() as $parent) {
                    try {
                        app(SubWorkflowService::class)->cancelChildrenOfEnded($parent);
                    } catch (\Throwable $e) {
                        Log::warning('Children of an ended workflow run not cancelled', ['instance_id' => $parent->id, 'error' => $e->getMessage()]);
                    }
                }
            });
    }

    /**
     * Fail a run that no worker holds, if it is still as $still describes it. The status, the row with the reason and the
     * message that starts the error workflow are stored together: a sweep that dies leaves all of them to the next one.
     *
     * @param Builder<WorkflowInstance> $still
     */
    protected function failWithoutWorker(int $id, Builder $still, string $reason, CarbonInterface $now): bool
    {
        return DB::transaction(static function () use ($id, $still, $reason, $now): bool {
            // Locked before the workflow run (RunOwnership).
            $agentRuns = AgentRun::query()->where('workflow_instance_id', $id)->whereIn('status', ['init', 'running'])->orderBy('id')->pluck('id');
            $agentRuns->isEmpty() || AgentRun::query()->whereKey($agentRuns->all())->orderBy('id')->lockForUpdate()->get(['id']);
            if ($still->update(['status' => 'failed', 'resume_step_id' => null, 'finished_at' => $now, 'updated_at' => $now]) !== 1) {
                return false;
            }
            WorkflowInstanceStep::query()->create([
                'instance_id' => $id,
                'step_id' => null,
                'status' => 'failed',
                'started_at' => $now,
                'finished_at' => $now,
                'error_message' => $reason,
            ]);
            WorkflowFailedMessages::put($id);
            app(AgentRunControlService::class)->closeRunsOfLostWorker($id, 'failed');

            return true;
        });
    }

    /**
     * Parents left in `awaiting_child` with no activity since $cutoff whose child already ended or is gone
     * (ResumeParentWorkflowJob gave up, e.g. the parent was still running all through its retries).
     *
     * - A parent paused by the current runner (`__awaiting_child.step_id` set) is only woken (`waiting` plus a
     *   RunWorkflowInstanceJob): its execute_workflow step runs again and routes the child's end, or
     *   `sub_workflow_missing` when the child row is gone, so its `error` edge applies.
     * - A parent paused before that (no `step_id`) gets the child's result handed over now, as the job would have
     *   (SubWorkflowService::resumeParent), and fails as `sub_workflow_missing` when the child row is gone.
     * - A parent waiting for a join group (`__awaiting_children`, wait_for_children) has no single child and is
     *   skipped here; wakeExpiredWaits() wakes it.
     *
     * Parents of a child still running are left alone, however long it takes (review finding 36), unless the step
     * set a `timeout` (wakeExpiredWaits()).
     */
    protected function settleOrphanedParents(CarbonInterface $cutoff): void
    {
        $parents = WorkflowInstance::query()
            ->where('status', SubWorkflowService::AWAITING_STATUS)
            ->where('updated_at', '<', $cutoff)
            ->orderBy('id')
            ->limit(100)
            ->get(['id', 'context_snapshot']);

        foreach ($parents as $parent) {
            $awaiting = data_get($parent->context_snapshot, 'vars.' . SubWorkflowService::AWAITING_VAR);
            $childId = (int) data_get($awaiting, 'instance_id');
            $child = $childId > 0 ? WorkflowInstance::query()->find($childId) : null;

            try {
                if ($child === null && (int) data_get($awaiting, 'step_id', 0) > 0) {
                    $this->wakeAwaitingParent((int) $parent->id);
                } elseif ($child === null && is_array(data_get($parent->context_snapshot, 'vars.' . SubWorkflowService::AWAITING_CHILDREN_VAR))) {
                    // A group waiter (wait_for_children) has no single child: wakeExpiredWaits settles it.
                    continue;
                } elseif ($child === null) {
                    $waiting = WorkflowInstance::query()->whereKey($parent->id)->where('status', SubWorkflowService::AWAITING_STATUS);
                    $this->failWithoutWorker((int) $parent->id, $waiting, 'sub_workflow_missing', now());
                } elseif (SubWorkflowService::isFinished($child)) {
                    app(SubWorkflowService::class)->resumeParent($childId);
                }
            } catch (\Throwable $e) {
                Log::warning('Waiting parent workflow run not settled', ['instance_id' => $parent->id, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * Parents in `awaiting_child` whose wait passed its deadline (`__awaiting_child.deadline`, set from the
     * execute_workflow `timeout`, or `__awaiting_children.deadline` of wait_for_children), and group waiters with a
     * finished child they have not seen (a wake-up whose resume jobs ran out). No `updated_at` gate: a deadline is the
     * author's limit. A single child still open is cancelled with reason `timed_out` (SubWorkflowService::cancelWithChildren
     * also cancels its own open wait-mode and join children, reason `parent_cancelled`); the parent is then woken (`waiting` plus a RunWorkflowInstanceJob) so its waiting step routes the
     * end. A child that is `running` only becomes `cancelling`: its parent is woken when it stops (its `updated`
     * hook), so the parent does not spend steps re-entering before that. Runs from `cms:workflow-run-scheduled`, so
     * a deadline may be passed by up to that command's cadence.
     *
     * @return int Number of parents woken.
     */
    public function wakeExpiredWaits(?CarbonInterface $now = null): int
    {
        $now = $now ? $now->copy() : now();
        $woken = 0;

        // While the emergency stop is on no wait ends by itself: a held child would be cancelled, its parent held.
        if (app(EmergencyStop::class)->active()) {
            return 0;
        }

        WorkflowInstance::query()
            ->where('status', SubWorkflowService::AWAITING_STATUS)
            ->select(['id', 'context_snapshot', 'resume_step_id'])
            ->chunkById(200, function ($parents) use ($now, &$woken): void {
                foreach ($parents as $parent) {
                    try {
                        if ($this->settleExpiredWait($parent, $now)) {
                            $woken++;
                        }
                    } catch (\Throwable $e) {
                        Log::warning('Expired workflow wait not settled', ['instance_id' => $parent->id, 'error' => $e->getMessage()]);
                    }
                }
            });

        return $woken;
    }

    /**
     * One parent of wakeExpiredWaits(): whether it was woken.
     */
    protected function settleExpiredWait(WorkflowInstance $parent, CarbonInterface $now): bool
    {
        $single = data_get($parent->context_snapshot, 'vars.' . SubWorkflowService::AWAITING_VAR);
        $multi = data_get($parent->context_snapshot, 'vars.' . SubWorkflowService::AWAITING_CHILDREN_VAR);

        if ($this->deadlinePassed(data_get($single, 'deadline'), $now)) {
            $child = WorkflowInstance::query()->find((int) data_get($single, 'instance_id'));
            if ($child && ! SubWorkflowService::isFinished($child)) {
                app(SubWorkflowService::class)->cancelWithChildren($child, 'timed_out');
                if (! SubWorkflowService::isFinished($child->refresh())) {
                    return false;
                }
            }

            return $this->wakeAwaitingParent((int) $parent->id);
        }

        // A group waiter paused on its wait_for_children step (a stale `__awaiting_children` left by an earlier loop
        // while the run waits elsewhere is not one): wake it past its deadline, or when a child of its group finished
        // that it has not seen (its resume jobs ran out while it was still running).
        if (is_array($multi) && (int) data_get($multi, 'step_id') > 0 && (int) $parent->resume_step_id === (int) data_get($multi, 'step_id')
            && ($this->deadlinePassed(data_get($multi, 'deadline'), $now) || $this->groupHasUnseenFinished($parent, $multi))) {
            return $this->wakeAwaitingParent((int) $parent->id);
        }

        return false;
    }

    /**
     * Whether a finished child of the parent's awaited join group (`__awaiting_children.token`) is not in its `seen`.
     *
     * @param array<string, mixed> $awaiting
     */
    protected function groupHasUnseenFinished(WorkflowInstance $parent, array $awaiting): bool
    {
        $token = $awaiting['token'] ?? null;
        if (! is_string($token) || $token === '') {
            return false;
        }
        $seen = array_map('intval', (array) ($awaiting['seen'] ?? []));

        return WorkflowInstance::query()
            ->where('parent_instance_id', $parent->id)
            ->whereNotNull('finished_at')
            ->whereNotIn('id', $seen === [] ? [0] : $seen)
            ->get(['id', 'status', 'finished_at', 'context_snapshot'])
            ->contains(fn (WorkflowInstance $child) => data_get($child->context_snapshot, 'trigger.meta.group_token') === $token
                && SubWorkflowService::isFinished($child));
    }

    /**
     * Whether a wait for a child is over. A deadline that passed while the emergency stop was on counts no more: the
     * parent waits until the child ends, which a person decides when the stop held it.
     */
    protected function deadlinePassed(mixed $deadline, CarbonInterface $now): bool
    {
        if (! is_string($deadline) || $deadline === '') {
            return false;
        }

        try {
            $deadline = \Carbon\Carbon::parse($deadline);

            return $now->gte($deadline) && ! app(EmergencyStop::class)->heldBack($deadline);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Move a parent from `awaiting_child` to `waiting` and queue it, so its waiting step runs again.
     */
    protected function wakeAwaitingParent(int $parentId): bool
    {
        $woken = WorkflowInstance::query()->whereKey($parentId)->where('status', SubWorkflowService::AWAITING_STATUS)
            ->update(['status' => 'waiting', 'finished_at' => null, 'resume_at' => now(), 'updated_at' => now()]) === 1;
        if ($woken) {
            RunWorkflowInstanceJob::dispatch($parentId);
        }

        return $woken;
    }

    /**
     * Whether a scheduled run may still act for this user.
     *
     * The user must be active and not deleted, admin-eligible (webmaster or admin type, the rule of the `api.admin`
     * gate) and hold the `workflow_project.update` permission (or be the webmaster). The policy's owner shortcut does
     * not count: owning a project is not a right to keep running it unattended.
     *
     * @param User $user The scheduler.
     * @return bool
     */
    public function schedulerMayRun(User $user): bool
    {
        if (method_exists($user, 'trashed') && $user->trashed()) {
            return false;
        }

        if (! in_array((int) ($user->type ?? -1), [UserType::WEBMASTER, UserType::ADMIN], true)) {
            return false;
        }

        if (! TokenGate::ownerIsActive($user)) {
            return false;
        }

        return $user->isWebmaster() || $user->hasRole('workflow_project.update');
    }

    /**
     * Whether a run of the project is still in progress.
     */
    public function hasRunInProgress(WorkflowProject $project): bool
    {
        return WorkflowInstance::query()
            ->where('project_id', $project->getKey())
            ->whereIn('status', self::IN_PROGRESS_STATUSES)
            ->exists();
    }

    /**
     * Whether the project is a system-managed agent schedule wrapper.
     */
    public function isSystemManaged(WorkflowProject $project): bool
    {
        $tags = $project->tags;

        return is_array($tags)
            && (in_array('system-managed', $tags, true) || in_array('schedule-wrapper', $tags, true));
    }

    /**
     * The due minute a pass should start: $now when the cron is due now, else the cron's previous due minute when a
     * late or overlapped pass missed it (after `last_scheduled_run_at`, within `catch_up_minutes`), else null.
     * Catch-up needs a recorded last run, so turning a schedule on never starts a run for a minute before it.
     */
    protected function dueAt(string $cron, ?string $timezone, CarbonInterface $now, string $lastRun): ?CarbonInterface
    {
        if ($this->isDue($cron, $timezone, $now)) {
            return $now;
        }

        $window = (int) config('core.workflow_schedule.catch_up_minutes', 10);
        if ($window <= 0 || $lastRun === '' || ! CronExpression::isValidExpression($cron)) {
            return null;
        }

        $timezone = $timezone ?: (string) config('app.timezone', 'UTC');
        try {
            $previous = (new CronExpression($cron))
                ->getPreviousRunDate($now->copy()->setTimezone($timezone)->toDateTimeImmutable(), 0, false, $timezone);
        } catch (\Throwable) {
            return null;
        }

        $previous = \Carbon\Carbon::instance($previous)->setTimezone($now->getTimezone());
        if ($previous->lt($now->copy()->subMinutes($window)) || substr($lastRun, 0, 16) >= $previous->format('Y-m-d H:i')) {
            return null;
        }

        return $previous;
    }

    /**
     * Whether a cron is due at $now, read in $timezone (null = the app timezone).
     */
    protected function isDue(string $cron, ?string $timezone, CarbonInterface $now): bool
    {
        if (! CronExpression::isValidExpression($cron)) {
            return false;
        }

        $timezone = $timezone ?: (string) config('app.timezone', 'UTC');

        try {
            return (new CronExpression($cron))->isDue($now->copy()->setTimezone($timezone)->toDateTimeImmutable(), $timezone);
        } catch (\Throwable) {
            return false;
        }
    }
}
