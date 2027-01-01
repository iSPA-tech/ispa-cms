<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

namespace Cms\Core\Workflows\Runtime;

use Cms\Core\Models\Agents\AgentApproval;
use Cms\Core\Models\Agents\AgentRun;
use Cms\Core\Services\Ai\Usage\AiBudgetReservations;
use Cms\Core\Services\Ai\Usage\AiBudgetScopes;
use Cms\Core\Services\Agentic\AgentRunControlService;
use Cms\Core\Services\Agentic\AgentRunOperationsService;
use Cms\Core\Services\Agentic\AgentScheduleRuntimeSyncService;
use Cms\Core\Services\Agentic\EmergencyStop;
use Cms\Core\Services\Agentic\HeldWorkflowRuns;
use Cms\Core\Jobs\RunWorkflowInstanceJob;
use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Models\Workflows\WorkflowInstanceStep;
use Cms\Core\Models\Workflows\WorkflowProject;
use Cms\Core\Models\Workflows\WorkflowStep;
use Cms\Core\Workflows\Nodes\NodeDefinition;
use Cms\Core\Workflows\Runtime\Contracts\FollowsOpenRequest;
use Cms\Core\Workflows\Runtime\Contracts\StepRunner;
use Cms\Core\Workflows\Runtime\Runners\Human\WorkflowApprovalGate;
use Cms\Core\Workflows\Runtime\StepRunnerRegistry;
use Cms\Core\Workflows\Runtime\StepRunResult;
use Cms\Core\Workflows\Runtime\RootModelLoader;
use Cms\Core\Workflows\Upgrade\StepConfigUpgrader;
use Cms\Core\Workflows\Logging\StepLogFormatter;
use Cms\Core\Services\Agentic\AgentApprovalService;
use Cms\Core\Services\Execution\ClaimLost;
use Cms\Core\Services\Execution\EffectLedger;
use Cms\Core\Services\Execution\EffectPermit;
use Cms\Core\Services\Execution\WorkClaim;
use Cms\Core\Workflows\Runtime\Contracts\KeepsPublishReceipt;
use Cms\Core\Services\Workflow\AutoApproval\WorkflowAutoApproval;
use Cms\Core\Services\Workflow\Exceptions\WorkflowIntegrityException;
use Cms\Core\Services\Workflow\Exceptions\WorkflowProjectNotPublished;
use Cms\Core\Services\Workflow\Guard\WorkflowCircuitBreaker;
use Cms\Core\Services\Workflow\Guard\WorkflowGlobalPause;
use Cms\Core\Services\Workflow\Triggers\TriggerChain;
use Cms\Core\Services\Workflow\Versioning\RunGraph;
use Cms\Core\Services\Workflow\Versioning\WorkflowIntegrity;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * Executes a workflow instance by traversing the step graph from start to completion.
 *
 * Manages the full lifecycle: loading the root model, restoring context, running steps
 * through the StepRunnerRegistry, handling retries, timeouts, delays, pausing for
 * approvals, and persisting execution state at each step.
 *
 * @see StepRunnerRegistry
 * @see WorkflowContext
 * @package Cms\Core\Workflows\Runtime
 * @author  iSPA Team
 * @since   8.0.0 (2026-03-17)
 */
class WorkflowGraphExecutor
{
    /**
     * Statuses from which an execution may claim (start or resume) an instance.
     * `awaiting_approval` / `awaiting_apply` resume only after apply sets `applied`.
     */
    public const CLAIMABLE_STATUSES = ['pending', 'queued', 'waiting', 'applied'];

    /** `core_effects.owner_type` of an outside step of a run. */
    public const EFFECT_OWNER = 'workflow_instance';

    /** Machine-readable ends of a run whose worker was lost ({@see recover()}). */
    public const STALE_RUNNING = 'stale_running';
    public const OUTCOME_UNKNOWN = 'outcome_unknown';
    public const EFFECT_ALREADY_SENT = 'effect_already_sent';

    /** `error_message` of the step row of a lost worker whose step is run again. */
    public const INTERRUPTED = 'interrupted';

    /** Statuses in which the owner of a run still records the step it just ran, and nothing else. */
    protected const STOPPED_STATUSES = ['cancelling', 'cancelled'];

    /** Output handle a failed step leaves from when it has an edge on it. */
    public const ERROR_OUTPUT = 'error';

    /**
     * Named outputs that are specific branches. A lone edge on one of them is not a catch-all.
     * `case:<key>` and `outcome:<key>` handles count too.
     *
     * These names are shared by every node type: a name added for one node (orchestration added `timed_out`,
     * `failed` and `pending`) is a branch, and strict when listed in STRICT_OUTPUTS, for any node that returns it.
     */
    public const BRANCH_OUTPUTS = [
        'true', 'false', 'yes', 'no', 'default', 'each', 'loop', 'done',
        'approved', 'rejected', 'expired', 'changes_requested', 'no_proposal', self::ERROR_OUTPUT,
        // Flow and utility nodes (lock, rate_limit, json_transform, dedupe, split_in_batches).
        'acquired', 'busy', 'ok', 'limited', 'valid', 'invalid', 'new', 'seen', 'batch',
        // Orchestration (wait_for_children, check_children).
        'timed_out', 'failed', 'pending',
    ];

    /**
     * Outputs that follow only their own edge or the `default` edge, never a legacy fallback edge:
     * "nothing to do" or "not approved" must not run the steps meant for the normal path.
     * Shared by every node type, like BRANCH_OUTPUTS (orchestration added `timed_out`, `failed` and `pending`).
     */
    public const STRICT_OUTPUTS = ['no_proposal', 'rejected', 'expired', 'changes_requested', self::ERROR_OUTPUT, 'busy', 'limited', 'invalid', 'seen', 'timed_out', 'failed', 'pending'];

    /** Legacy runner outputs and the catalog handle names they are equal to. */
    /** Edge handles that mean the step's plain output (no named branch). */
    public const PLAIN_OUTPUT_HANDLES = ['output', 'main'];

    public const OUTPUT_ALIASES = [
        'yes' => ['true'],
        'no' => ['false'],
        'true' => ['yes'],
        'false' => ['no'],
        'loop' => ['each'],
        'each' => ['loop'],
    ];

    protected int $maxSteps;
    protected int $maxDurationSeconds;
    protected int $maxDurationContinuations;
    protected int $maxRetryAttempts;
    protected int $pausedRecheckSeconds;

    /**
     * Initialize the executor with its runtime dependencies.
     *
     * @param StepRunnerRegistry              $registry            Registry mapping step types to runners.
     * @param RootModelLoader                 $rootLoader          Loader for the workflow's root Eloquent model.
     * @param StepConfigUpgrader              $upgrader            Upgrades legacy step configurations.
     * @param AgentRunControlService          $runControlService   Handles operator stop/cancel requests.
     * @param AgentScheduleRuntimeSyncService $scheduleRuntimeSync Synchronizes schedule state after execution.
     *
     * @author  iSPA Team
     * @since   8.0.0 (2026-03-17)
     */
    public function __construct(
        protected StepRunnerRegistry $registry,
        protected RootModelLoader $rootLoader,
        protected StepConfigUpgrader $upgrader,
        protected AgentRunControlService $runControlService,
        protected AgentScheduleRuntimeSyncService $scheduleRuntimeSync,
    ) {
        // Run-wide: counted in `__runtime.steps` across continuations, delays and retries (review finding 20).
        $this->maxSteps = (int) config('core.workflow.max_steps', 2000);
        $this->maxRetryAttempts = max(1, (int) config('core.workflow.max_retry_attempts', 10));
        $this->pausedRecheckSeconds = max(1, (int) config('core.workflow_guard.paused_recheck_seconds', 60));
        $this->maxDurationSeconds = (int) config('core.workflow.max_duration_seconds', 60);
        $this->maxDurationContinuations = (int) config('core.workflow.max_duration_continuations', 20);
    }

    /**
     * Execute a workflow instance end-to-end.
     *
     * @param  int  $workflowInstanceId The ID of the workflow instance to execute.
     * @param  bool $queued             Whether this execution was dispatched via queue.
     * @return void
     */
    public function execute(int $workflowInstanceId, bool $queued = false): void
    {
        // The graph comes from the run's version (RunGraph), never from the project's draft rows.
        $instance = WorkflowInstance::query()
            ->with(['project'])
            ->find($workflowInstanceId);

        if (!$instance) {
            Log::warning('Workflow instance not found', ['id' => $workflowInstanceId]);
            return;
        }

        if (in_array($instance->status, ['completed', 'cancelled', 'failed'], true)) {
            return;
        }

        if ($this->runControlService->shouldStopWorkflowInstance($instance)) {
            $this->runControlService->acknowledgeRequestedStopForInstance(
                $instance,
                'Stop acknowledged before workflow execution started.'
            );
            return;
        }

        // Held by the emergency stop: only a person lets it go on (HeldWorkflowRuns), never a job that comes late.
        if (HeldWorkflowRuns::isHeld($instance)) {
            return;
        }

        // An execution of this run further up in this process (a child on a sync queue wakes its parent) keeps its claim.
        $outer = RunOwnership::of((int) $instance->id);
        if (!$this->claimInstance($instance)) {
            Log::info('Workflow instance not claimable; another execution owns it or it is not resumable', [
                'id' => $instance->id,
                'status' => $instance->status,
            ]);
            return;
        }

        try {
            $this->executeClaimed($instance, $queued);
        } catch (ClaimLost) {
            $this->yieldRun($instance);
        }
        // Not after another exception: the claim stays known for RunWorkflowInstanceJob::failed().
        $this->restoreOwnership((int) $instance->id, $outer);
    }

    /** The run belongs to this execution. Every write goes through its claim; ClaimLost ends the execution quietly. */
    protected function executeClaimed(WorkflowInstance $instance, bool $queued): void
    {
        // The instance was read before the claim; another execution may have advanced the cursor
        // and context since (e.g. it rescheduled the run to `waiting`). Continue from what is stored now.
        $instance->refresh();
        $project = $instance->project;
        if (!$project) {
            $this->markInstanceFailed($instance, 'Workflow project not found');
            return;
        }

        // Held after this job had read it, or due during a stop that is over and never looked at while it was on (the
        // workers were stopped too): a person lets it go on, not the job that comes late.
        if (HeldWorkflowRuns::isHeld($instance) || app(EmergencyStop::class)->heldBack($instance->resume_at)) {
            $this->hold($instance);
            return;
        }

        // A safety limit switched the workflow off, not a person: what was started or decided before waits for the person
        // who turns it back on (continueAfterLimit() then queues it). A decided request must not end without its last steps.
        if (WorkflowCircuitBreaker::paused($project)) {
            $this->waitWithoutJob($instance);
            return;
        }

        $rootModel = $this->loadRoot($instance);
        $context = $this->restoreContext($instance, $rootModel);
        $context->setRuntime('instance_id', $instance->id);
        $context->setRuntime('queued', $queued);
        if (RecordsAskedAbout::resume($context)) {
            // Stored with the start below, so that a run taken over later does not take its own writes for somebody else's.
            $instance->context_snapshot = $context->toArray();
        }

        if ($project->is_active === false) {
            $this->markInstanceTerminated($instance, 'cancelled', 'project_inactive');
            return;
        }

        // Every execution (start and every resume) verifies the version it runs: hash, seal, owner (B2).
        try {
            $graph = RunGraph::forInstance($instance);
        } catch (WorkflowIntegrityException $e) {
            $this->markInstanceFailed($instance, WorkflowIntegrityException::CODE);
            WorkflowIntegrity::violated($e, (int) $instance->id, 'executor');
            return;
        } catch (WorkflowProjectNotPublished $e) {
            $this->markInstanceFailed($instance, 'version_missing');
            return;
        }

        // Budget caps are run settings of the version, not of the editable project row.
        $project = clone $project;
        $project->budget_max_cost_per_run = $graph['settings']['budget_max_cost_per_run'] ?? null;
        $project->budget_max_runs_per_day = $graph['settings']['budget_max_runs_per_day'] ?? null;
        $project->budget_max_cost_per_day = $graph['settings']['budget_max_cost_per_day'] ?? null;
        $project->budget_max_cost_per_chain = $graph['settings']['budget_max_cost_per_chain'] ?? null;

        $instance->started_at = $instance->started_at ?: now();
        if (!$this->saveClaimed($instance)) {
            return;
        }

        RunGraph::enter($graph);
        // Writes of this run see its trigger chain even outside its queued job (inline runs, finding 29).
        TriggerChain::enter((int) $instance->id);
        // Writes the row of the step that just ran. It is stored in the same transaction as the cursor or status that
        // follows from it, so a row of this claim that is still `running` always means an interrupted step.
        $stepWrite = null;
        try {
            $steps = $graph['steps'];
            $connections = $graph['connections'];

            $stepMap = $steps->keyBy('id');

            $current = $this->pickExecutionStartStep($instance, $steps, $stepMap);
            if (!$current) {
                throw new \RuntimeException('No start step found');
            }

            $executionStartedAt = CarbonImmutable::now();
            $visited = 0;
            while ($current) {
                if ($this->runControlService->shouldStopWorkflowInstance($instance)) {
                    $this->runControlService->acknowledgeRequestedStopForInstance(
                        $instance,
                        'Stop acknowledged before next workflow step.'
                    );
                    return;
                }

                // Heartbeat. A cancel written by another process (a parent's cancel cascade, a stop) is acknowledged; a
                // run taken over or ended meanwhile just stops here.
                if (!RunOwnership::renew((int) $instance->id)) {
                    throw new ClaimLost("Workflow run {$instance->id} no longer belongs to this execution.");
                }

                // The emergency stop holds the run here, and lifting it does not start it again: a person does.
                if (app(EmergencyStop::class)->active()) {
                    $this->holdBefore($instance, $context, $current->id);
                    return;
                }

                // Pause-all also holds runs already in flight (delays, retries, continuations, approval resumes): the
                // run goes back to `waiting` on this step and checks again later (review finding 11).
                if (app(WorkflowGlobalPause::class)->active()) {
                    $this->setResumeState($instance, $context, $current->id, true);
                    $this->rescheduleInstance($instance, $this->pausedRecheckSeconds);
                    return;
                }

                if ($visited > 0 && $executionStartedAt->diffInSeconds(CarbonImmutable::now()) > $this->maxDurationSeconds) {
                    // Out of time for this execution: continue in a new queued job instead of failing,
                    // up to a bounded number of continuations per instance.
                    $continuations = (int) $context->getVarPath('__runtime.duration_continuations', 0);
                    if (!$queued || $continuations >= $this->maxDurationContinuations) {
                        throw new \RuntimeException('Workflow execution timeout');
                    }

                    $context->setRuntime('duration_continuations', $continuations + 1);
                    $this->setResumeState($instance, $context, $current->id, true);
                    $this->rescheduleInstance($instance, 0);
                    return;
                }

                // A step resumed after a person's decision (awaiting_approval) does not call AI again. An ai_action is
                // pointed back at itself only for a requested rewrite, which calls its tool again: the budget gate applies.
                $resumingDecision = $context->getStep($this->resolveStepCode($current))?->getStatus() === 'awaiting_approval'
                    && $current->step_type !== 'ai_action';
                $spendsAi = !$resumingDecision
                    && $this->isAiSpendStep((string) $current->step_type, is_array($current->step_config) ? $current->step_config : []);
                if ($spendsAi) {
                    $budgetStop = $this->budgetStopReason($instance, $project, $current);
                    if ($budgetStop !== null) {
                        $this->setResumeState($instance, $context, $current->id, true);
                        $this->markInstanceTerminated($instance, 'budget_exceeded', $budgetStop);
                        return;
                    }
                }

                // One step budget for the whole run, so a cycle through a delay node or a long loop ends (finding 20).
                $runSteps = (int) $context->getVarPath('__runtime.steps', 0);
                if ($runSteps >= $this->maxSteps) {
                    $this->markInstanceFailed($instance, 'Max step count exceeded');
                    return;
                }
                $context->setRuntime('steps', $runSteps + 1);

                // Outside calls and publishes are capped per run as well as per hour (review finding 26).
                if (WorkflowCircuitBreaker::countsAsAction((string) $current->step_type, is_array($current->step_config) ? $current->step_config : [])) {
                    $runActions = (int) $context->getVarPath('__runtime.actions', 0);
                    $actionsCap = (int) config('core.workflow_guard.breaker.actions_per_run', 30);
                    if ($actionsCap > 0 && $runActions >= $actionsCap) {
                        $this->markInstanceFailed($instance, "breaker: actions_per_run ({$runActions} of {$actionsCap})");
                        return;
                    }
                    $context->setRuntime('actions', $runActions + 1);
                }

                $visited++;
                $instanceStep = $this->beginStepExecution($instance, $current);
                $context->setRuntime('current_instance_step_id', $instanceStep->id);
                [$result, $attempt] = [null, 0];
                $stepWrite = function () use ($instanceStep, $current, &$result, &$attempt): void {
                    $this->persistStepExecution(clone $instanceStep, $current, $result ?? StepRunResult::failed('The step did not start.'), $attempt);
                };

                if ($this->runControlService->shouldStopWorkflowInstance($instance)) {
                    $cancelledResult = StepRunResult::cancelled(
                        'Operator stop acknowledged before step execution started.',
                        [
                            'operator_request_state' => 'stop_requested',
                        ],
                        [
                            ['level' => 'warning', 'message' => 'Operator stop acknowledged before step execution started.'],
                        ]
                    );
                    $this->claimOf($instance)->locked(
                        fn () => $this->persistStepExecution(clone $instanceStep, $current, $cancelledResult),
                        self::STOPPED_STATUSES,
                    );
                    $this->runControlService->acknowledgeRequestedStopForInstance(
                        $instance,
                        'Operator stop acknowledged before step execution started.'
                    );

                    return;
                }

                [$definition, $upgradeLog] = $this->definitionOf($current);

                $runner = $this->registry->get($definition->stepType);

                // Attempts made by earlier executions of this step (a backoff reschedules the run): without them every
                // resumed job started again at attempt 1 and a failing step retried forever (review finding 8).
                $retryCode = $this->resolveStepCode($current);
                $retryState = (array) $context->getVarPath('__runtime.retry', []);
                $attempt = max(0, (int) ($retryState[$retryCode] ?? 0));
                $maxRetry = min((int) ($definition->stepConfig['retry']['max'] ?? 0), $this->maxRetryAttempts);
                $backoffs = $definition->stepConfig['retry']['backoffSeconds'] ?? [];
                $eligible = !in_array($definition->stepType, ['decision', 'condition', 'set_variable'], true);
                // Run a step again only when that is harmless: a step that writes, publishes or sends may already have
                // taken effect before it failed (P0-3).
                $retrySafe = RetryPolicy::allows($this->nodeDefinition($definition->stepType), $definition->stepConfig, $runner);
                $stepTimeout = isset($definition->stepConfig['timeoutSeconds']) ? (int) $definition->stepConfig['timeoutSeconds'] : null;

                // An outside step that may not be repeated is recorded before it starts. Such a step has one attempt.
                $permit = $retrySafe ? null : $this->openEffect($instance, $context, $current, $definition, $runner);

                do {
                    $attempt++;
                    // AI calls made by the step are attributed to this run and step (AiCallLog reads hidden Context).
                    $previousAttribution = $this->enterStepAttribution((int) $instance->id, $this->resolveStepCode($current));
                    try {
                        $result = $permit !== null && !$permit->allowed()
                            ? StepRunResult::failed($permit->alreadySent()
                                ? self::EFFECT_ALREADY_SENT . ': ' . ($permit->reference ?? $permit->effectId)
                                : self::OUTCOME_UNKNOWN)
                            : $this->runStep($runner, $definition, $context, $attempt, $maxRetry);
                    } catch (ClaimLost $e) {
                        $permit?->allowed() && app(EffectLedger::class)->uncertain($permit);
                        throw $e;
                    } finally {
                        $this->leaveStepAttribution($previousAttribution);
                    }
                    if ($permit?->allowed()) {
                        $this->settleEffect($permit, $result);
                    }
                    $timedOut = false;

                    if ($stepTimeout && $result->startedAt && $result->finishedAt) {
                        $elapsed = $result->finishedAt->diffInSeconds($result->startedAt, true);
                        if ($elapsed > $stepTimeout) {
                            $timedOut = true;
                            $result->status = 'failed';
                            $result->error = ['message' => 'Step timeout exceeded'];
                            $result->logs[] = ['level' => 'error', 'message' => "Step timeout {$elapsed}s > {$stepTimeout}s"];
                        }
                    }

                    // A step that finished late may have taken effect (a slow POST or email): run it again only when its
                    // RetryPolicy says running twice is harmless (review finding 19, P0-3).
                    if ($timedOut && !$retrySafe) {
                        $result->logs[] = ['level' => 'warning', 'message' => 'Not retried: a step that ran past its timeout may already have taken effect.'];
                        break;
                    }

                    if ($result->status !== 'failed' || !$eligible || $attempt >= $maxRetry) {
                        break;
                    }

                    if (!$retrySafe) {
                        $result->logs[] = ['level' => 'warning', 'message' => "Not retried: {$definition->stepType} may write, publish or send."];
                        break;
                    }

                    $delay = $backoffs[$attempt - 1] ?? 0;
                    $result->logs[] = [
                        'level' => 'warning',
                        'message' => "Retrying step (attempt {$attempt} of {$maxRetry}) after {$delay}s",
                    ];

                    if ($delay > 1 && !$queued) {
                        $result->logs[] = [
                            'level' => 'error',
                            'message' => 'Retry requires async execution; aborting.',
                        ];
                        break;
                    }

                    // This attempt will be retried, so record its usage now: a failed attempt may have made paid calls,
                    // and only the last attempt is recorded after the loop (final review F1).
                    $this->recordUsage($instance, $context, (string) $current->step_type, $result, $spendsAi);

                    if ($queued && $delay > 0) {
                        // The resumed run passes the pre-step budget check before the next attempt.
                        $retryState[$retryCode] = $attempt;
                        $context->setRuntime('retry', $retryState);
                        $this->setResumeState($instance, $context, $current->id, true);
                        $this->rescheduleInstance($instance, (int) $delay, $stepWrite);
                        return;
                    }

                    // An inline re-attempt of a paid step passes the same budget gate as the first attempt.
                    if ($spendsAi) {
                        $budgetStop = $this->budgetStopReason($instance, $project, $current);
                        if ($budgetStop !== null) {
                            $result->logs[] = ['level' => 'error', 'message' => 'Not retried: ' . $budgetStop];
                            $this->setResumeState($instance, $context, $current->id, true);
                            $this->markInstanceTerminated($instance, 'budget_exceeded', $budgetStop, $stepWrite);
                            return;
                        }
                    }

                    if ($delay > 0) {
                        sleep($delay);
                    }

                    if (app(EmergencyStop::class)->active()) {
                        $result->logs[] = ['level' => 'warning', 'message' => 'Not retried: the emergency stop is on.'];
                        $this->holdBefore($instance, $context, $current->id, $stepWrite);
                        return;
                    }
                } while ($result->status === 'failed' && $attempt < $maxRetry);

                if (array_key_exists($retryCode, $retryState)) {
                    // The step is done retrying; a later visit (e.g. the next loop item) starts with a fresh count.
                    unset($retryState[$retryCode]);
                    $context->setRuntime('retry', $retryState);
                }
                if (!empty($upgradeLog)) {
                    $result->logs = array_merge(
                        array_map(fn($l) => array_merge(['level' => 'warning'], $l), $upgradeLog),
                        $result->logs
                    );
                }

                // Alias warning
                if (!$this->registry->has($definition->stepType) && config('core.workflow_step_aliases.' . $definition->stepType)) {
                    $alias = config('core.workflow_step_aliases.' . $definition->stepType);
                    $result->logs[] = [
                        'level' => 'warning',
                        'message' => "Legacy step_type '{$definition->stepType}' mapped to '{$alias}'",
                    ];
                }
                $this->recordUsage($instance, $context, (string) $current->step_type, $result, $spendsAi);

                $stepCode = $this->resolveStepCode($current);
                $this->endVisit($context, $stepCode, $result);

                if ($result->status === 'cancelled') {
                    $this->claimOf($instance)->locked($stepWrite, self::STOPPED_STATUSES);
                    $this->runControlService->acknowledgeRequestedStopForInstance(
                        $instance,
                        $result->error['message'] ?? 'Operator stop acknowledged during step execution.'
                    );

                    return;
                }

                $nextId = null;
                $errorStepId = $result->status === 'failed' ? $this->errorStepId($current->id, $connections) : null;
                if ($errorStepId !== null) {
                    // on_error = route: the failure is handled by the `error` branch, the run goes on.
                    $context->setVarPath('__error', [
                        'step_code' => $stepCode,
                        'message' => (string) ($result->error['message'] ?? 'Step failed'),
                    ]);
                    $nextId = $errorStepId;
                    $this->setResumeState($instance, $context, $nextId);
                    $current = $stepMap->get($nextId);
                    if ($current && !$this->saveClaimed($instance, $stepWrite)) {
                        return;
                    }
                    $stepWrite = $current ? null : $stepWrite;
                    continue;
                }

                if ($result->resumesAtSelf()) {
                    // The step runs again when the run wakes and routes then (execute_workflow waiting for its child).
                    $this->setResumeState($instance, $context, $current->id, true);
                } elseif (!$this->isTermination($definition, $result) && $result->status !== 'failed') {
                    $nextId = $this->nextStepId($current->id, $connections, $result->nextEdgeHint);
                    $this->setResumeState($instance, $context, $nextId, $result->paused || $result->status === 'rescheduled', self::requestOf($result));
                }

                if ($this->isTermination($definition, $result)) {
                    // runStep() wrapped the runner's data as {payload, retry}: the status and message are in payload.
                    $status = (string) (data_get($result->resultData, 'payload.status') ?? 'success');
                    $message = data_get($result->resultData, 'payload.message');
                    // `success` is the node's default and means a good end: store it as `completed`, the status a
                    // waiting parent and the run lists read as finished well.
                    $this->markInstanceTerminated($instance, $status === 'success' ? 'completed' : $status, is_string($message) && $message !== '' ? $message : null, $stepWrite);
                    return;
                }

                if ($result->paused) {
                    $this->markInstancePaused($instance, $result, $stepWrite);
                    return;
                }

                if ($result->status === 'failed') {
                    $this->markInstanceFailed($instance, $result->error['message'] ?? 'Step failed', $stepWrite);
                    return;
                }

                if ($result->status === 'rescheduled' && $nextId) {
                    $this->rescheduleInstance($instance, (int) ($result->delaySeconds ?? 0), $stepWrite);
                    return;
                }

                $current = $nextId && $stepMap->has($nextId) ? $stepMap->get($nextId) : null;
                if ($current) {
                    if (!$this->saveClaimed($instance, $stepWrite)) {
                        return;
                    }
                    $stepWrite = null;
                }
            }

            $instance->status = 'completed';
            $instance->resume_step_id = null;
            $instance->finished_at = now();
            if (!$this->saveClaimed($instance, $stepWrite)) {
                return;
            }
            $this->scheduleRuntimeSync->syncFromWorkflowInstance($instance->fresh());
            $this->afterTerminal($instance);
        } catch (ClaimLost $e) {
            throw $e;
        } catch (\Throwable $e) {
            try {
                $this->markInstanceFailed($instance, $e->getMessage(), $stepWrite);
            } catch (ClaimLost $lost) {
                throw $lost;
            } catch (\Throwable $second) {
                if ($stepWrite === null) {
                    throw $second;
                }
                // The step's own row may be what cannot be written.
                $this->markInstanceFailed($instance, $e->getMessage());
            }
            Log::error('Workflow execution failed', [
                'instance_id' => $instance->id,
                'error' => $e->getMessage(),
            ]);
        } finally {
            TriggerChain::leave((int) $instance->id);
            RunGraph::leave();
        }
    }

    protected function loadRoot(WorkflowInstance $instance)
    {
        try {
            if ($instance->target_type && $instance->target_id) {
                return $this->rootLoader->load($instance->target_type, $instance->target_id, true);
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to load workflow root model', [
                'instance_id' => $instance->id,
                'error' => $e->getMessage(),
            ]);
        }

        return new class extends \Illuminate\Database\Eloquent\Model {
            protected $table = 'workflow_dummy_root';
            protected $guarded = [];
        };
    }

    protected function pickStartStep(EloquentCollection $steps): ?WorkflowStep
    {
        if ($steps->isEmpty()) {
            return null;
        }

        $byType = $steps->first(fn($s) => ($s->step_type ?? null) === 'input');
        if ($byType) {
            return $byType;
        }

        $byKey = $steps->first(fn($s) => ($s->step_code ?? null) === 'input');
        if ($byKey) {
            return $byKey;
        }

        // Graphs read top to bottom (designer Tidy up, WorkflowGraphLayout::tidy()), so the start card is often not
        // the leftmost one: the trigger node first, then the step marked as start, the leftmost card last (legacy).
        return RunGraph::triggerStart($steps)
            ?? $steps->filter(fn($s) => (bool) ($s->is_start ?? false))->sortBy('id')->first()
            ?? $steps->sortBy('position_x')->first();
    }

    protected function pickExecutionStartStep(
        WorkflowInstance $instance,
        EloquentCollection $steps,
        EloquentCollection $stepMap,
    ): ?WorkflowStep {
        $resumeStepId = $instance->resume_step_id;

        if ($resumeStepId && $stepMap->has($resumeStepId)) {
            return $stepMap->get($resumeStepId);
        }

        return $this->pickStartStep($steps);
    }

    protected function runStep(StepRunner $runner, StepDefinition $definition, WorkflowContext $context, int $attempt = 1, int $maxRetry = 0): StepRunResult
    {
        $started = CarbonImmutable::now();

        try {
            $result = $runner->run($definition, $context);
        } catch (\Throwable $e) {
            // A runner may also lose a claim of its own (a job row of its module): that is an ordinary failure here.
            if ($e instanceof ClaimLost && RunOwnership::of((int) $context->getVarPath('__runtime.instance_id'))?->stillMine() === false) {
                throw $e;
            }

            return StepRunResult::failed($e->getMessage(), [
                ['level' => 'error', 'message' => $e->getMessage()],
            ], ['exception' => get_class($e)]);
        }

        // Ensure timestamps
        $result->startedAt = $started;
        $result->finishedAt = CarbonImmutable::now();

        $result->logs[] = [
            'level' => 'info',
            'message' => 'Step attempt',
            'context' => ['attempt' => $attempt, 'max' => $maxRetry],
        ];
        $result->resultData = [
            'payload' => $result->resultData,
            'retry' => ['attempt' => $attempt, 'max' => $maxRetry],
        ];

        return $result;
    }

    protected function beginStepExecution(WorkflowInstance $instance, WorkflowStep $step): WorkflowInstanceStep
    {
        $claim = $this->claimOf($instance);

        return $claim->locked(static fn (): WorkflowInstanceStep => WorkflowInstanceStep::create([
            'instance_id' => $instance->id,
            'step_id' => $step->id,
            'claim_no' => $claim->number,
            'status' => 'running',
            'started_at' => now(),
        ]));
    }

    /** @return array{0: StepDefinition, 1: array<int, mixed>} the step with its upgraded config, and the upgrade log */
    protected function definitionOf(WorkflowStep $step): array
    {
        $definition = StepDefinition::fromModel($step);
        $upgrade = $this->upgrader->upgrade($definition->stepConfig, $definition->stepType);

        return [new StepDefinition(
            $definition->id,
            $definition->projectId,
            $definition->stepType,
            $definition->stepCode,
            $definition->stepKey,
            $definition->stepName,
            $upgrade['config'] ?? $definition->stepConfig,
            $definition->order,
        ), $upgrade['_upgrade_log'] ?? []];
    }

    /** Which time the run is at this step: grows when a visit ends, so a retry or a recovery is the same visit. */
    protected function visit(WorkflowContext $context, string $stepCode): int
    {
        return (int) (((array) $context->getVarPath('__runtime.visits', []))[$stepCode] ?? 0) + 1;
    }

    /** The result of a step in the context. Merged with the meta a runner already stored (e.g. loop progress). */
    protected function endVisit(WorkflowContext $context, string $stepCode, StepRunResult $result): void
    {
        $context->setRuntime('visits', [$stepCode => $this->visit($context, $stepCode)] + (array) $context->getVarPath('__runtime.visits', []));
        $context->setStepResult($stepCode, $result->resultData, $result->status, array_merge($context->getStep($stepCode)?->getMeta() ?? [], [
            'logs' => $result->logs,
            'error' => $result->error,
            'next_edge_hint' => $result->nextEdgeHint,
            'usage' => $result->usage(),
        ]));
    }

    /** Names the intention "this step of this run, this time"; the same for every worker, never with a claim number. */
    protected function effectKey(WorkflowInstance $instance, WorkflowContext $context, WorkflowStep $step): string
    {
        $code = $this->resolveStepCode($step);

        return "run:{$instance->id}:step:" . (strlen($code) > 100 ? sha1($code) : $code) . ':' . $this->visit($context, $code);
    }

    /** Record an outside step before it starts (null: the step has no outside effect, or its runner keeps a receipt). */
    protected function openEffect(WorkflowInstance $instance, WorkflowContext $context, WorkflowStep $step, StepDefinition $definition, StepRunner $runner): ?EffectPermit
    {
        if (!WorkflowCircuitBreaker::countsAsAction((string) $step->step_type, $definition->stepConfig)
            || ($runner instanceof KeepsPublishReceipt && $runner->keepsReceipt($definition->stepConfig))) {
            return null;
        }
        $claim = $this->claimOf($instance);
        $permit = app(EffectLedger::class)->open(
            $this->effectKey($instance, $context, $step),
            'workflow_step',
            mb_substr((string) $step->step_type, 0, 60),
            self::EFFECT_OWNER,
            $instance->id,
            $claim->number,
            (string) json_encode([$instance->version_id, $definition->stepConfig]),
        );
        if ($permit->allowed() && !$claim->renew()) {
            app(EffectLedger::class)->refuse($permit);
            throw new ClaimLost("Workflow run {$instance->id} was taken over before its outside step.");
        }

        return $permit;
    }

    /** The answer of an outside step. Recorded also when the claim is lost by now: it is a fact about the outside. */
    protected function settleEffect(EffectPermit $permit, StepRunResult $result): void
    {
        $ledger = app(EffectLedger::class);
        $data = (array) data_get($result->resultData, 'payload', []);
        $status = $data['status'] ?? $result->error['status'] ?? null;
        $http = is_int($status) ? $status : null;

        if ($result->sentNothing() || $result->status === 'skipped' || ($data['sent'] ?? null) === false || ($data['posted'] ?? null) === false) {
            $ledger->refuse($permit, $http);
        } elseif (in_array($result->status, ['failed', 'cancelled'], true) || ($http !== null && $http >= 500)) {
            $ledger->uncertain($permit, $http);
        } else {
            $reference = $data['message_id'] ?? $data['post_id'] ?? $data['external_id'] ?? $data['id'] ?? null;
            $ledger->confirm($permit, is_scalar($reference) && (string) $reference !== '' ? mb_substr((string) $reference, 0, 191) : null, $http);
        }
    }

    protected function persistStepExecution(
        WorkflowInstanceStep $instanceStep,
        WorkflowStep $step,
        StepRunResult $result,
        ?int $attempt = null,
    ): void
    {
        $context = [
            'step_type' => $step->step_type,
            'step_code' => $this->resolveStepCode($step),
        ];

        $logs = collect($result->logs)->map(fn($log) => StepLogFormatter::format($log, $context))->all();

        $payload = [
            'status' => $result->status,
            'started_at' => $result->startedAt,
            'finished_at' => $result->finishedAt,
            'result_data' => [
                'result' => $result->resultData,
                'logs' => $logs,
                'next_edge_hint' => $result->nextEdgeHint,
                'duration_ms' => $this->calculateDurationMs($result->startedAt, $result->finishedAt),
                'usage' => $result->usage(),
            ],
            'error_message' => $result->error['message'] ?? null,
        ];

        if (Schema::hasColumn($instanceStep->getTable(), 'retry_count')) {
            $payload['retry_count'] = $attempt ? max(0, $attempt - 1) : $instanceStep->retry_count;
        }

        $instanceStep->fill($payload);
        $instanceStep->save();

        if ($result->recordedInputs() !== null) {
            // Best effort: keeping the inputs for replay must never fail a step that already ran (and may have spent).
            try {
                // In its own savepoint: its failure must not take the step's row with it.
                DB::transaction(static fn () => app(\Cms\Core\Services\Workflow\StepInputs\WorkflowStepInputStore::class)->store($instanceStep, (string) $context['step_code'], $result->recordedInputs()));
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * Where the run goes on. Stored by the save that follows, together with the step's row and the run's status.
     *
     * @param bool $waits the run stops here, for however long
     * @param int|null $approvalId the request it stops for
     */
    protected function setResumeState(WorkflowInstance $instance, WorkflowContext $context, ?int $resumeStepId, bool $waits = false, ?int $approvalId = null): void
    {
        // What a workflow writes that this run started belongs to the run, and nobody can tell it from the write of a person
        // afterwards: while one is open, nothing is noted. A request is another matter: whoever writes meanwhile, the
        // person decides about what was there before.
        if ($waits && ($approvalId !== null || ($context->getVarPath('__runtime.' . RecordsAskedAbout::KEY) !== null && !$this->hasOpenChildren($instance)))) {
            RecordsAskedAbout::hold($context, RunGraph::forInstance($instance)['steps']->map(fn (WorkflowStep $step): StepDefinition => $this->definitionOf($step)[0]), $approvalId);
        }
        $instance->context_snapshot = $context->toArray();
        $instance->resume_step_id = $resumeStepId;
    }

    private function hasOpenChildren(WorkflowInstance $instance): bool
    {
        return WorkflowInstance::query()->where('parent_instance_id', $instance->id)->whereIn('status', \Cms\Core\Services\Workflow\Triggers\SubWorkflowService::CANCELLABLE_STATUSES)->exists();
    }

    /** The request a step has put before a person and waits for. */
    private static function requestOf(StepRunResult $result): ?int
    {
        $id = $result->status === 'awaiting_approval' ? data_get($result->resultData, 'payload.approval_id') : null;

        return is_numeric($id) ? (int) $id : null;
    }

    /** @throws ClaimLost */
    protected function claimOf(WorkflowInstance $instance): WorkClaim
    {
        return RunOwnership::of((int) $instance->id)
            ?? throw new ClaimLost("Workflow run {$instance->id} is not claimed by this execution.");
    }

    /**
     * Save the changes of a run this execution claimed, in one transaction that has compared the claim. A cancel written
     * meanwhile (`cancelling`) is never overwritten: then only the step's row is kept, and the stop is acknowledged.
     * The current row is written, not the given model, so a transaction repeated after a deadlock writes again.
     *
     * @param \Closure|null $stepWrite writes the row of the step that just ran
     * @param (\Closure(WorkflowInstance): void)|null $with more rows that belong to the new status
     * @return bool false when the run is being stopped
     * @throws ClaimLost when the run was taken over or ended
     */
    protected function saveClaimed(WorkflowInstance $instance, ?\Closure $stepWrite = null, ?\Closure $with = null): bool
    {
        $changes = $instance->getDirty();
        if (($changes['status'] ?? 'running') !== 'running') {
            $changes['lease_until'] = null;
        }

        $row = $this->claimOf($instance)->locked(static function (WorkflowInstance $row) use ($changes, $stepWrite, $with): ?WorkflowInstance {
            $stepWrite && $stepWrite();
            if ($row->status !== 'running') {
                return null;
            }
            $row->setRawAttributes(array_merge($row->getAttributes(), $changes))->save();
            $with && $with($row);

            return $row;
        }, self::STOPPED_STATUSES);

        if ($row === null) {
            $this->yieldRun($instance);

            return false;
        }
        $instance->setRawAttributes($row->getAttributes(), true);

        return true;
    }

    /** The run no longer belongs to this execution. A requested stop is acknowledged; anything else is somebody else's. */
    protected function yieldRun(WorkflowInstance $instance): void
    {
        try {
            $status = $this->claimOf($instance)->locked(static fn (WorkflowInstance $row): string => $row->status, self::STOPPED_STATUSES);
        } catch (ClaimLost) {
            Log::warning('Workflow execution stopped: the run was taken over or has ended', ['id' => $instance->id]);

            return;
        }
        if (in_array($status, self::STOPPED_STATUSES, true)) {
            $this->runControlService->acknowledgeRequestedStopForInstance($instance, 'Cancel acknowledged; the run was cancelled while it ran.');
        }
    }

    protected function restoreOwnership(int $instanceId, ?WorkClaim $outer): void
    {
        $outer === null ? RunOwnership::release($instanceId) : RunOwnership::hold($instanceId, $outer);
    }

    /**
     * Set the hidden Context keys that attribute AI calls to the running step.
     *
     * @return array<string, mixed> The values they had before (absent keys are not listed).
     */
    protected function enterStepAttribution(int $instanceId, string $stepCode): array
    {
        $previous = [];
        foreach (['workflow_instance_id', 'workflow_step_code'] as $key) {
            if (Context::hasHidden($key)) {
                $previous[$key] = Context::getHidden($key);
            }
        }
        Context::addHidden('workflow_instance_id', $instanceId);
        Context::addHidden('workflow_step_code', $stepCode);

        return $previous;
    }

    /**
     * Give back the attribution that was set before the step: a child run executed inline inside a parent's step must
     * not erase the parent step's attribution for the AI calls it makes after the child returns.
     *
     * @param array<string, mixed> $previous What enterStepAttribution() returned.
     */
    protected function leaveStepAttribution(array $previous): void
    {
        foreach (['workflow_instance_id', 'workflow_step_code'] as $key) {
            if (array_key_exists($key, $previous)) {
                Context::addHidden($key, $previous[$key]);
            } else {
                Context::forgetHidden($key);
            }
        }
    }

    protected function resolveStepCode(WorkflowStep $step): string
    {
        return $step->step_code ?: ('step_' . $step->id);
    }

    protected function calculateDurationMs(?CarbonImmutable $start, ?CarbonImmutable $end): ?int
    {
        if (!$start || !$end) {
            return null;
        }
        return $end->diffInMilliseconds($start, true);
    }

    /**
     * Pick the next step from the current step's output handle.
     *
     * Edge convention: a connection's `source_handle` (stored with the derived
     * `condition_type=equals`, `condition_value=<handle>`) names the output it leaves from.
     * Order: exact handle (or its legacy alias, e.g. `yes` = `true`) → the `default` edge →
     * (outputs other than {@see STRICT_OUTPUTS}) the legacy fallbacks: a single edge that is not
     * a different named branch, then an edge without a condition. Edges on the `error` handle
     * are taken only by {@see errorStepId()}. A named output with no matching edge ends the branch.
     *
     * Public since 2026-12-07: the in-memory walk of a check before an action (PreActionChecker) picks its next step
     * with the same rule as a run.
     */
    public function nextStepId(int $currentId, EloquentCollection $connections, ?string $hint): ?int
    {
        $outgoing = $connections
            ->filter(fn($c) => (int) $c->from_step_id === $currentId)
            ->reject(fn($c) => $this->connectionHandle($c) === self::ERROR_OUTPUT)
            ->values();

        if ($outgoing->isEmpty()) {
            return null;
        }

        if ($hint) {
            $accepted = $this->handleAliases($hint);
            $matched = $outgoing->first(fn($conn) => in_array($this->connectionHandle($conn), $accepted, true));
            if ($matched) {
                return $matched->to_step_id;
            }

            $default = $outgoing->first(fn($conn) => $this->connectionHandle($conn) === 'default');
            if ($default) {
                return $default->to_step_id;
            }

            if (in_array($hint, self::STRICT_OUTPUTS, true)) {
                return null;
            }
        }

        if ($outgoing->count() === 1) {
            $only = $outgoing->first();
            $handle = $this->connectionHandle($only);
            if ($hint && $handle !== null && $this->isBranchHandle($handle)) {
                // The only edge belongs to another named output (e.g. a `true` edge after `false`).
                return null;
            }

            return $only->to_step_id;
        }

        $unconditioned = $outgoing->first(fn($conn) => $this->connectionHandle($conn) === null);
        if ($unconditioned) {
            return $unconditioned->to_step_id;
        }

        $default = $outgoing->first(fn($conn) => $this->connectionHandle($conn) === 'default');
        if ($default) {
            return $default->to_step_id;
        }

        if ($hint && $outgoing->every(fn($conn) => $this->isBranchHandle((string) $this->connectionHandle($conn)))) {
            return null;
        }

        throw new \RuntimeException('Ambiguous next step: multiple outgoing edges without hint or default edge');
    }

    /**
     * Whether a step type spends AI budget (safety class `ai_spend`).
     *
     * Asks the node registry (lane N0a) when it exists and knows the type; otherwise uses the
     * temporary `core.workflow_budget.ai_spend_step_types` list. A definition's `safety_when` makes it depend on the
     * step config (e.g. `approval` in `mode: jev` calls the judge, so it spends).
     *
     * @param array<string, mixed> $config
     */
    protected function isAiSpendStep(string $stepType, array $config = []): bool
    {
        $stepType = trim($stepType);
        if ($stepType === '') {
            return false;
        }

        $definition = $this->nodeDefinition($stepType);
        if ($definition !== null) {
            return in_array('ai_spend', RetryPolicy::safety($definition, $config), true);
        }

        $alias = config('core.workflow_step_aliases.' . $stepType);
        $types = array_values(array_unique(array_filter([$stepType, is_string($alias) ? $alias : null])));
        $spendTypes = (array) config('core.workflow_budget.ai_spend_step_types', []);

        return array_intersect($types, $spendTypes) !== [];
    }

    /**
     * The node definition of a step type (or of its legacy alias), or null when the node registry does not know it.
     */
    protected function nodeDefinition(string $stepType): ?NodeDefinition
    {
        $stepType = trim($stepType);
        if ($stepType === '') {
            return null;
        }

        $alias = config('core.workflow_step_aliases.' . $stepType);
        $types = array_values(array_unique(array_filter([$stepType, is_string($alias) ? $alias : null])));

        $registryClass = 'Cms\\Core\\Workflows\\Nodes\\NodeRegistry';
        if (!class_exists($registryClass)) {
            return null;
        }

        try {
            $registry = app($registryClass);
            foreach (['definition', 'get', 'find'] as $method) {
                if (!method_exists($registry, $method)) {
                    continue;
                }
                foreach ($types as $type) {
                    $definition = $registry->{$method}($type);
                    if ($definition instanceof NodeDefinition) {
                        return $definition;
                    }
                }
                break;
            }
        } catch (\Throwable) {
            // Registry not usable for this type: callers fall back to their own default.
        }

        return null;
    }

    /**
     * Why the run must stop before this ai_spend step, or null when it may run.
     *
     * Caps, checked in this order:
     * - runs per day: the version's `budget_max_runs_per_day`, else the config default;
     * - cost per day: the version's `budget_max_cost_per_day`, else the config default; spend of the project's runs
     *   started today (app timezone), this run included;
     * - cost per run chain: the run's `chain_budget_usd` (copied from the root's version when the chain started);
     *   spend of the root run and every run with that root;
     * - cost per run: the version's `budget_max_cost_per_run`, else the config default.
     * Null means no cap. Totals are read fresh from the database inside the claimed run. Each run's own columns hold
     * only its own steps' usage (nothing is rolled up into a parent), so summing runs counts every call once.
     * A cost cap stops the run when spent >= cap or spent + the step's estimate (`limits.usd_per_call`, else the
     * config default) > cap. Unknown spend (an ai_spend step that reported no cost) stops the run against the run and
     * chain caps; it is never treated as free. An enforced cap also counts what running and uncertain AI calls reserved.
     */
    protected function budgetStopReason(WorkflowInstance $instance, WorkflowProject $project, WorkflowStep $step): ?string
    {
        $maxCost = $project->budget_max_cost_per_run ?? config('core.workflow_budget.default_max_cost_per_run');
        $maxRuns = $project->budget_max_runs_per_day ?? config('core.workflow_budget.default_max_runs_per_day');
        $maxDay = $project->budget_max_cost_per_day ?? config('core.workflow_budget.default_max_cost_per_day');
        $maxChain = $instance->chain_budget_usd;

        if ($maxRuns !== null && $maxRuns !== '') {
            $maxRuns = (int) $maxRuns;
            // Soft-deleted runs still count: deleting runs must not loosen a cap (final review F3).
            $runsToday = WorkflowInstance::query()->withTrashed()
                ->where('project_id', $project->id)
                ->where(fn($q) => $q->where('started_at', '>=', now()->startOfDay())->orWhereKey($instance->id))
                ->count();

            if ($runsToday > $maxRuns) {
                return "budget_exceeded: {$runsToday} runs today, daily cap is {$maxRuns}";
            }
        }

        $config = is_array($step->step_config) ? $step->step_config : [];
        // A step that declares no per-call price is not assumed free against a cap (review finding 26).
        $estimate = data_get($config, 'limits.usd_per_call');
        $estimate = is_numeric($estimate)
            ? max(0.0, (float) $estimate)
            : max(0.0, (float) config('core.workflow_budget.default_usd_per_call', 0.01));
        $over = static fn(float $spent, float $cap): bool => $spent >= $cap || $spent + $estimate > $cap;
        $reservations = app(AiBudgetReservations::class);

        if ($maxDay !== null && $maxDay !== '') {
            $maxDay = (float) $maxDay;
            $spentToday = (float) WorkflowInstance::query()->withTrashed()
                ->where('project_id', $project->id)
                ->where(fn($q) => $q->where('started_at', '>=', now()->startOfDay())->orWhereKey($instance->id))
                ->sum('usage_cost_usd');
            $spentToday = $reservations->used(AiBudgetScopes::WORKFLOW_DAY, AiBudgetScopes::dayKey((int) $project->id), $spentToday);

            if ($over($spentToday, $maxDay)) {
                return sprintf(
                    'budget_exceeded: project spent %.6f USD today, next AI step may add %.6f, daily cap is %.6f',
                    $spentToday,
                    $estimate,
                    $maxDay
                );
            }
        }

        if ($maxChain !== null && $maxChain !== '') {
            $maxChain = (float) $maxChain;
            $rootId = (int) ($instance->root_instance_id ?? $instance->id);
            $chain = WorkflowInstance::query()->withTrashed()
                ->where(fn($q) => $q->whereKey($rootId)->orWhere('root_instance_id', $rootId))
                ->selectRaw('COALESCE(SUM(usage_cost_usd), 0) AS cost_usd, COALESCE(SUM(usage_unknown_calls), 0) AS unknown_calls')
                ->first();

            if ((int) ($chain?->unknown_calls ?? 0) > 0) {
                return 'budget_exceeded: a run in this chain reported no cost, so spend against the chain cap '
                    . "of {$maxChain} USD is unknown";
            }

            $spentChain = $reservations->used(AiBudgetScopes::WORKFLOW_CHAIN, AiBudgetScopes::chainKey($rootId), (float) ($chain?->cost_usd ?? 0));
            if ($over($spentChain, $maxChain)) {
                return sprintf(
                    'budget_exceeded: run chain spent %.6f USD, next AI step may add %.6f, chain cap is %.6f',
                    $spentChain,
                    $estimate,
                    $maxChain
                );
            }
        }

        if ($maxCost === null || $maxCost === '') {
            return null;
        }

        $maxCost = (float) $maxCost;
        $totals = $this->usageTotals($instance);

        if ($totals['unknown_calls'] > 0) {
            return 'budget_exceeded: an earlier AI step reported no cost, so spend against the cap '
                . "of {$maxCost} USD is unknown";
        }

        $spentRun = $reservations->used(AiBudgetScopes::WORKFLOW_RUN, AiBudgetScopes::runKey((int) $instance->id), $totals['cost_usd']);
        if ($over($spentRun, $maxCost)) {
            return sprintf(
                'budget_exceeded: run spent %.6f USD, next AI step may add %.6f, cap is %.6f',
                $spentRun,
                $estimate,
                $maxCost
            );
        }

        return null;
    }

    /**
     * Sum a step's reported usage onto the run (database columns and `vars.__runtime.usage`).
     *
     * An ai_spend step that ran without reporting `cost_usd` counts as an unknown call.
     */
    protected function recordUsage(WorkflowInstance $instance, WorkflowContext $context, string $stepType, StepRunResult $result, ?bool $isSpend = null): void
    {
        if (in_array($result->status, ['skipped', 'cancelled'], true)) {
            return;
        }

        $usage = $result->usage();
        $isSpend ??= $this->isAiSpendStep($stepType);
        $tokensIn = max(0, (int) ($usage['tokens_in'] ?? 0));
        $tokensOut = max(0, (int) ($usage['tokens_out'] ?? 0));
        $cost = isset($usage['cost_usd']) && is_numeric($usage['cost_usd']) ? max(0.0, (float) $usage['cost_usd']) : null;
        $unknown = $isSpend && $cost === null ? 1 : 0;

        if ($usage === null && $unknown === 0) {
            return;
        }

        $runtime = (array) $context->getVarPath('__runtime.usage', []);
        $context->setRuntime('usage', [
            'tokens_in' => (int) ($runtime['tokens_in'] ?? 0) + $tokensIn,
            'tokens_out' => (int) ($runtime['tokens_out'] ?? 0) + $tokensOut,
            'cost_usd' => round((float) ($runtime['cost_usd'] ?? 0) + (float) $cost, 6),
            'unknown_calls' => (int) ($runtime['unknown_calls'] ?? 0) + $unknown,
        ]);

        if (!Schema::hasColumn($instance->getTable(), 'usage_cost_usd')) {
            return;
        }

        // Atomic increments: totals stay right even if the instance model in memory is stale. In its own transaction: the
        // money is spent, also when the step's row cannot be written.
        $this->claimOf($instance)->locked(static fn () => WorkflowInstance::query()->whereKey($instance->getKey())->update([
            'usage_tokens_in' => DB::raw('usage_tokens_in + ' . $tokensIn),
            'usage_tokens_out' => DB::raw('usage_tokens_out + ' . $tokensOut),
            'usage_cost_usd' => DB::raw('usage_cost_usd + ' . sprintf('%.6F', (float) $cost)),
            'usage_unknown_calls' => DB::raw('usage_unknown_calls + ' . $unknown),
        ]), self::STOPPED_STATUSES);
    }

    /**
     * Fresh usage totals of the run: database columns when present, else the context runtime vars.
     *
     * @return array{cost_usd: float, unknown_calls: int}
     */
    protected function usageTotals(WorkflowInstance $instance): array
    {
        if (Schema::hasColumn($instance->getTable(), 'usage_cost_usd')) {
            $row = WorkflowInstance::query()
                ->whereKey($instance->getKey())
                ->first(['usage_cost_usd', 'usage_unknown_calls']);

            return [
                'cost_usd' => (float) ($row?->usage_cost_usd ?? 0),
                'unknown_calls' => (int) ($row?->usage_unknown_calls ?? 0),
            ];
        }

        $snapshot = WorkflowInstance::query()->whereKey($instance->getKey())->value('context_snapshot');
        $snapshot = is_string($snapshot) ? json_decode($snapshot, true) : $snapshot;
        $usage = (array) data_get($snapshot, 'vars.__runtime.usage', []);

        return [
            'cost_usd' => (float) ($usage['cost_usd'] ?? 0),
            'unknown_calls' => (int) ($usage['unknown_calls'] ?? 0),
        ];
    }

    /**
     * Target of the current step's `error` edge, or null when the step has none (the run then fails).
     */
    protected function errorStepId(int $currentId, EloquentCollection $connections): ?int
    {
        $edge = $connections->first(fn($c) => (int) $c->from_step_id === $currentId
            && $this->connectionHandle($c) === self::ERROR_OUTPUT);

        return $edge && $edge->to_step_id ? (int) $edge->to_step_id : null;
    }

    /**
     * Output handle a connection leaves from: the equals value of its normalized condition, or null.
     */
    protected function connectionHandle(mixed $connection): ?string
    {
        $condition = $this->normalizeConnectionCondition($connection->condition ?? null);
        $handle = ($condition['condition_type'] ?? null) === 'equals' ? ($condition['condition_value'] ?? null) : null;

        // The plain output: older designer saves stored it as `output` (or `main`); a step with a second output edge
        // then had no unconditioned edge and failed with "Ambiguous next step".
        return in_array($handle, self::PLAIN_OUTPUT_HANDLES, true) ? null : $handle;
    }

    /**
     * Handle names that satisfy an output, including legacy runner outputs (`yes`/`no`, `loop`).
     *
     * @return array<int, string>
     */
    protected function handleAliases(string $output): array
    {
        return array_values(array_unique(array_merge([$output], self::OUTPUT_ALIASES[$output] ?? [])));
    }

    /**
     * Whether a handle names a specific branch (so a lone edge on it must not catch other outputs).
     */
    protected function isBranchHandle(string $handle): bool
    {
        return in_array($handle, self::BRANCH_OUTPUTS, true) || str_starts_with($handle, 'case:')
            || str_starts_with($handle, \Cms\Core\Services\Workflow\Triggers\SubWorkflowService::OUTCOME_HANDLE_PREFIX);
    }

    /**
     * Take the run for this execution: only one can win, and it owns the run until its lease ends without a heartbeat.
     */
    protected function claimInstance(WorkflowInstance $instance): bool
    {
        $claim = WorkClaim::take($instance, self::CLAIMABLE_STATUSES, 'running', RunOwnership::lease());
        if ($claim === null) {
            return false;
        }
        RunOwnership::hold((int) $instance->id, $claim);

        return true;
    }

    /**
     * Take over a run whose worker is lost (its lease ended) and decide how it goes on:
     *
     * - the interrupted step had already asked a person: the run follows that request, whatever became of it meanwhile;
     * - no step was interrupted, or the interrupted step may be repeated: the run is queued again at its cursor, at most
     *   `core.workflow.max_recoveries` times at the same step;
     * - the step's outside effect is unknown, or it was a paid AI call: `failed`, reason `outcome_unknown`;
     * - its effect is known to have happened: `failed`, reason `effect_already_sent: <reference>`;
     * - any other step: `failed`, reason `stale_running`.
     *
     * A run that could go on is held for a person instead while the emergency stop is on, and also after it when the stop
     * was on at any time since the interrupted step began.
     *
     * @return string|null `resumed`, `held` or `failed`; null when the run is not free (alive, taken by another sweeper, ended)
     */
    public function recover(WorkflowInstance $instance): ?string
    {
        $lastWrite = $instance->updated_at;
        $claim = WorkClaim::takeOver($instance, 'running', RunOwnership::lease());
        if ($claim === null) {
            return null;
        }
        $id = (int) $instance->id;
        $outer = RunOwnership::of($id);
        RunOwnership::hold($id, $claim);
        try {
            return $this->settleInterrupted($instance->refresh(), $claim, $lastWrite);
        } catch (ClaimLost) {
            $this->yieldRun($instance);

            return null;
        } finally {
            $this->restoreOwnership($id, $outer);
        }
    }

    protected function settleInterrupted(WorkflowInstance $instance, WorkClaim $claim, ?CarbonInterface $lastWrite): ?string
    {
        $effects = app(EffectLedger::class)->abandon(self::EFFECT_OWNER, $instance->id, $claim->number);
        $row = $this->interruptedRow($instance);
        $this->runControlService->closeRunsOfLostWorker((int) $instance->id, 'failed');
        $context = $this->restoreContext($instance, $this->loadRoot($instance));

        $reason = $instance->project_id === null ? self::STALE_RUNNING : null;
        [$receiptId, $request] = [null, null];
        if ($row !== null && $reason === null) {
            try {
                $step = RunGraph::forInstance($instance)['steps']->firstWhere('id', $row->step_id);
            } catch (WorkflowIntegrityException|WorkflowProjectNotPublished) {
                $step = null;
            }
            $request = $step === null ? null : $this->requestOpenedBy($instance, $step, $row);
            [$reason, $receiptId] = match (true) {
                $step === null => [self::STALE_RUNNING, null],
                $request !== null => [null, null],
                default => $this->interruptedReason($instance, $context, $step, $row, $effects),
            };
        }

        $cursor = (int) ($instance->resume_step_id ?? 0);
        $recoveries = (array) $context->getVarPath('__runtime.recoveries', []);
        $count = (int) ($recoveries['step'] ?? 0) === $cursor ? (int) ($recoveries['count'] ?? 0) : 0;
        if ($reason === null && $request === null && $count >= max(0, (int) config('core.workflow.max_recoveries', 3))) {
            $reason = self::STALE_RUNNING;
        }

        $stepWrite = $row === null ? null : fn () => $this->closeInterruptedRow($row, 'failed', $reason ?? self::INTERRUPTED, $receiptId);

        if ($reason !== null) {
            $this->markInstanceFailed($instance, $reason, $stepWrite);
            $this->cancelOpenApprovalsOfStoppedRun($instance);

            return 'failed';
        }

        $context->setRuntime('recoveries', ['step' => $cursor, 'count' => $count + 1]);
        $stop = app(EmergencyStop::class);
        $held = $stop->active() || $stop->heldBack($row?->started_at ?? $lastWrite);
        if ($request !== null) {
            if (!app(AgentApprovalService::class)->isWorkflowNodeRun($request->run)) {
                return $this->pauseForRequest($instance, $context, $step, $row, $request, $held);
            }
            $this->countSpend($instance, $context, $step, StepRunResult::failed(self::INTERRUPTED));
            // The node finds its request in its last result, as after an ordinary pause, and goes on from there.
            $code = $this->resolveStepCode($step);
            $context->setStepResult($code, ['approval_id' => (int) $request->id, WorkflowApprovalGate::INTERRUPTED => true], WorkflowApprovalGate::PAUSED_STATUS, $context->getStep($code)?->getMeta() ?? []);
        }
        if ($held) {
            $this->holdBefore($instance, $context, $instance->resume_step_id, $stepWrite);

            return 'held';
        }
        $this->setResumeState($instance, $context, $instance->resume_step_id);
        $instance->status = 'waiting';
        $instance->resume_at = now();
        if (!$this->saveClaimed($instance, $stepWrite)) {
            return null;
        }
        RunWorkflowInstanceJob::dispatchAgain((int) $instance->id);

        return 'resumed';
    }

    /**
     * End a run that was asked to stop and whose worker is lost. What that worker left open is closed with what is known
     * about it, so that a person sees an outside step with an unknown outcome; then the stop is acknowledged.
     */
    public function settleCancelled(WorkflowInstance $instance, ?string $note): ?AgentRun
    {
        $claim = WorkClaim::takeOver($instance, 'cancelling', RunOwnership::lease());
        if ($claim === null) {
            return null;
        }
        $id = (int) $instance->id;
        $outer = RunOwnership::of($id);
        RunOwnership::hold($id, $claim);
        try {
            $instance->refresh();
            $effects = app(EffectLedger::class)->abandon(self::EFFECT_OWNER, $id, $claim->number);
            $row = $this->interruptedRow($instance);
            if ($row !== null) {
                try {
                    $step = $instance->project_id === null ? null : RunGraph::forInstance($instance)['steps']->firstWhere('id', $row->step_id);
                } catch (WorkflowIntegrityException|WorkflowProjectNotPublished) {
                    $step = null;
                }
                [$reason, $receiptId] = $step === null ? [null, null] : $this->interruptedReason($instance, $this->restoreContext($instance, $this->loadRoot($instance)), $step, $row, $effects);
                // Only what a person has to look at counts as a failure; the rest ended because the run was cancelled.
                $failure = $reason === self::STALE_RUNNING ? null : $reason;
                $claim->locked(fn () => $this->closeInterruptedRow($row, $failure === null ? 'cancelled' : 'failed', $failure ?? self::INTERRUPTED, $receiptId));
            }
            $this->runControlService->closeRunsOfLostWorker($id, 'cancelled');
            $run = $this->runControlService->acknowledgeRequestedStopForInstance($instance, $note);
            $this->cancelOpenApprovalsOfStoppedRun($instance);

            return $run;
        } catch (ClaimLost) {
            return null;
        } finally {
            $this->restoreOwnership($id, $outer);
        }
    }

    protected function closeInterruptedRow(WorkflowInstanceStep $row, string $status, string $message, ?int $receiptId): void
    {
        $values = ['status' => $status, 'finished_at' => now(), 'error_message' => $message];
        if ($receiptId !== null) {
            // Where the run's page looks for the receipt a person may release.
            $values['result_data'] = ['result' => ['payload' => ['receipt_id' => $receiptId]]];
        }
        (clone $row)->fill($values)->save();
    }

    /** The row of the step that a lost worker did not finish. */
    protected function interruptedRow(WorkflowInstance $instance): ?WorkflowInstanceStep
    {
        return WorkflowInstanceStep::query()->where('instance_id', $instance->id)->where('status', 'running')
            ->whereNotNull('claim_no')->latest('id')->first();
    }

    /**
     * The request that the interrupted step had opened for a person: agent run and approval are stored together, with the
     * row of the step that asked. Null when it opened none, or when its runner cannot go on from one.
     */
    protected function requestOpenedBy(WorkflowInstance $instance, WorkflowStep $step, WorkflowInstanceStep $row): ?AgentApproval
    {
        $request = AgentApproval::query()->with(['artifact', 'run'])->where('status', '!=', 'cancelled')
            ->whereHas('run', static fn ($run) => $run->where('workflow_instance_id', $instance->id)->where('parent_workflow_step_id', $row->id))
            ->latest('id')->first();
        if ($request === null || app(AgentApprovalService::class)->isWorkflowNodeRun($request->run)) {
            return $request;
        }

        return $this->registry->get($this->definitionOf($step)[0]->stepType) instanceof FollowsOpenRequest ? $request : null;
    }

    /** A paid step was lost with what it had spent: without usage in $result its cost counts as unknown, never as free. */
    protected function countSpend(WorkflowInstance $instance, WorkflowContext $context, WorkflowStep $step, StepRunResult $result): void
    {
        [$definition] = $this->definitionOf($step);
        if ($this->isAiSpendStep($definition->stepType, $definition->stepConfig) && WorkflowAutoApproval::verdictFrom($definition->stepConfig) === null) {
            $this->recordUsage($instance, $context, $definition->stepType, $result, true);
        }
    }

    /**
     * Pause a run at the request that its lost worker had opened, as that worker would have done, and follow a decision
     * that is stored by now.
     */
    protected function pauseForRequest(WorkflowInstance $instance, WorkflowContext $context, WorkflowStep $step, WorkflowInstanceStep $row, AgentApproval $request, bool $held): string
    {
        [$definition] = $this->definitionOf($step);
        /** @var FollowsOpenRequest $runner */
        $runner = $this->registry->get($definition->stepType);
        $result = $runner->pausedFor($definition, $context, $request);
        $this->countSpend($instance, $context, $step, $result);
        $result->startedAt = $row->started_at?->toImmutable();
        $result->resultData = ['payload' => $result->resultData, 'retry' => ['attempt' => 1, 'max' => 0]];
        $result->logs[] = ['level' => 'warning', 'message' => 'The worker was lost after it had asked; the run goes on from its request.'];
        $this->endVisit($context, $this->resolveStepCode($step), $result);
        $this->setResumeState($instance, $context, $this->nextStepId((int) $step->id, RunGraph::forInstance($instance)['connections'], $result->nextEdgeHint), true, self::requestOf($result));
        $this->markInstancePaused($instance, $result, fn () => $this->persistStepExecution(clone $row, $step, $result, 1), $held);

        return 'resumed';
    }

    /**
     * Why a run may not go on after its worker was lost in this step (null: the step may run again), and the receipt.
     *
     * @param \Illuminate\Support\Collection<int, object> $effects
     * @return array{0: string|null, 1: int|null}
     */
    protected function interruptedReason(WorkflowInstance $instance, WorkflowContext $context, WorkflowStep $step, WorkflowInstanceStep $row, \Illuminate\Support\Collection $effects): array
    {
        [$definition] = $this->definitionOf($step);
        $runner = $this->registry->get($definition->stepType);
        $receiptId = null;

        if ($runner instanceof KeepsPublishReceipt && $runner->keepsReceipt($definition->stepConfig)) {
            $receipt = $runner->interruptedReceipt((int) $instance->id, $row->started_at ?? $row->created_at);
            [$state, $reference, $receiptId] = [$receipt['state'] ?? null, $receipt['reference'] ?? null, $receipt['receipt_id'] ?? null];
        } else {
            $effect = $effects->firstWhere('effect_key', $this->effectKey($instance, $context, $step));
            [$state, $reference] = [$effect?->state, $effect?->provider_ref];
        }
        if ($state === EffectLedger::SENT) {
            return [self::EFFECT_ALREADY_SENT . ($reference !== null ? ': ' . $reference : ''), $receiptId];
        }
        if ($state === EffectLedger::UNKNOWN || $state === EffectLedger::SENDING) {
            return [self::OUTCOME_UNKNOWN, $receiptId];
        }

        // Back at a step that waited for a person: it only reads the stored decision and routes it.
        $resumesDecision = $context->getStep($this->resolveStepCode($step))?->getStatus() === 'awaiting_approval' && $step->step_type !== 'ai_action';
        if ($resumesDecision) {
            return [null, null];
        }
        if (!RetryPolicy::allows($this->nodeDefinition($definition->stepType), $definition->stepConfig, $runner)) {
            return [self::STALE_RUNNING, null];
        }

        // A paid call may have been made and nobody knows its cost: not repeated without a person.
        return [$this->isAiSpendStep($definition->stepType, $definition->stepConfig) ? self::OUTCOME_UNKNOWN : null, null];
    }

    /**
     * Stop this execution and continue the run from its saved cursor in a new queued job.
     *
     * The resume cursor and context must already be saved. The instance is left `waiting`
     * so the next job can claim it.
     */
    protected function rescheduleInstance(WorkflowInstance $instance, int $delaySeconds, ?\Closure $stepWrite = null): void
    {
        if (!$this->waitWithoutJob($instance, $delaySeconds, $stepWrite)) {
            return;
        }

        $pending = RunWorkflowInstanceJob::dispatch($instance->id);
        if ($delaySeconds > 0) {
            $pending->delay(now()->addSeconds($delaySeconds));
        }
    }

    /** Give a claimed run back as `waiting` with a due time. Without a job of its own, requeueOverdue() queues it. */
    private function waitWithoutJob(WorkflowInstance $instance, int $delaySeconds = 0, ?\Closure $stepWrite = null): bool
    {
        $instance->status = 'waiting';
        $instance->finished_at = null;
        if (Schema::hasColumn($instance->getTable(), 'resume_at')) {
            $instance->resume_at = now()->addSeconds(max(0, $delaySeconds));
        }
        if (!$this->saveClaimed($instance, $stepWrite)) {
            return false;
        }
        $this->scheduleRuntimeSync->syncFromWorkflowInstance($instance->fresh());

        return true;
    }

    /**
     * Hold the run before a step because the emergency stop is on.
     */
    protected function holdBefore(WorkflowInstance $instance, WorkflowContext $context, ?int $stepId, ?\Closure $stepWrite = null): void
    {
        $this->setResumeState($instance, $context, $stepId, true);
        $this->hold($instance, $stepWrite);
    }

    /**
     * Give a claimed run back as held by the emergency stop: `waiting`, without a due time and without a job, and marked
     * so that nothing but {@see HeldWorkflowRuns} moves it.
     */
    protected function hold(WorkflowInstance $instance, ?\Closure $stepWrite = null): void
    {
        $instance->context_snapshot = HeldWorkflowRuns::mark((array) $instance->context_snapshot);
        $instance->status = 'waiting';
        $instance->finished_at = null;
        if (Schema::hasColumn($instance->getTable(), 'resume_at')) {
            $instance->resume_at = null;
        }
        if ($this->saveClaimed($instance, $stepWrite)) {
            $this->scheduleRuntimeSync->syncFromWorkflowInstance($instance->fresh());
        }
    }

    protected function markInstanceFailed(WorkflowInstance $instance, string $message, ?\Closure $stepWrite = null): void
    {
        // Record the error workflow of the run's version on the failed run; starting it belongs to lane N3.
        $errorWorkflowId = $instance->version_id
            ? (RunGraph::settingsOf((int) $instance->version_id)['error_workflow_project_id'] ?? null)
            : null;
        if ($errorWorkflowId && Schema::hasColumn($instance->getTable(), 'error_workflow_project_id')) {
            $instance->error_workflow_project_id = (int) $errorWorkflowId;
        }

        $instance->status = 'failed';
        $instance->resume_step_id = null;
        $instance->finished_at = now();
        if (!$this->saveClaimed($instance, $stepWrite, $this->messageRow('failed', $message))) {
            return;
        }
        $this->scheduleRuntimeSync->syncFromWorkflowInstance($instance->fresh());
        $this->afterTerminal($instance);
    }

    /**
     * A run reached a terminal status: the error-rate breaker looks at the project's last runs (guardrails B7). A
     * breaker failure never changes the run's outcome. System-managed agent schedule wrappers are left out.
     */
    protected function afterTerminal(WorkflowInstance $instance): void
    {
        if (!$instance->project_id) {
            return;
        }

        try {
            // Agent schedule wrappers are generated by code and start through their schedule, not WorkflowProjectRunService.
            $project = $instance->relationLoaded('project') ? $instance->project : $instance->project()->first();
            if ($project && app(\Cms\Core\Services\Workflow\WorkflowProjectRunService::class)->isSystemManaged($project)) {
                return;
            }
            app(WorkflowCircuitBreaker::class)->afterRun($instance);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * A person may have decided while the step still ran (its request was visible, the run not paused yet). That decision
     * is stored on the approval only; it is followed here, in the transaction that pauses the run, so whichever of the
     * two comes first the run goes on with it.
     *
     * @param bool $held the emergency stop was on meanwhile: a run that could go on is held for a person
     */
    protected function markInstancePaused(WorkflowInstance $instance, StepRunResult $result, ?\Closure $stepWrite = null, bool $held = false): void
    {
        $instance->status = $result->status;
        $instance->finished_at = null;
        $goesOn = false;
        $approvalId = data_get($result->resultData, 'payload.approval_id');
        $follow = static function (WorkflowInstance $row) use ($approvalId, $held, &$goesOn): void {
            $goesOn = app(AgentApprovalService::class)->followStoredDecision($row, $approvalId);
            if ($goesOn && $held) {
                $goesOn = false;
                $row->context_snapshot = HeldWorkflowRuns::mark((array) $row->context_snapshot);
                $row->status = 'waiting';
                $row->resume_at = null;
                $row->save();
            }
        };
        if (!$this->saveClaimed($instance, $stepWrite, $result->status === 'awaiting_approval' ? $follow : null)) {
            $this->cancelOpenApprovalsOfStoppedRun($instance);

            return;
        }
        $this->scheduleRuntimeSync->syncFromWorkflowInstance($instance->fresh());
        if ($goesOn) {
            RunWorkflowInstanceJob::dispatch($instance->id);
        }
    }

    /**
     * A run was cancelled while its step ran, or failed because its worker was lost: an approval that step opened would
     * stay pending on an ended run, so its agent run and approval are cancelled through the operator cancel path.
     * A failure is reported and never changes the run's status.
     */
    protected function cancelOpenApprovalsOfStoppedRun(WorkflowInstance $instance): void
    {
        try {
            $stored = WorkflowInstance::query()->whereKey($instance->getKey())->first(['id', 'status', 'context_snapshot']);
            if (!$stored || !in_array($stored->status, ['cancelled', 'failed'], true)) {
                return;
            }
            $reason = data_get($stored->context_snapshot, 'vars.__runtime.cancel_reason');
            $operations = app(AgentRunOperationsService::class);
            AgentRun::query()
                ->where('workflow_instance_id', $stored->id)
                ->whereIn('status', ['awaiting_approval', 'awaiting_apply'])
                ->orderBy('id')
                ->get()
                ->each(fn (AgentRun $run) => $operations->cancel($run, null, is_string($reason) ? $reason : "The run ended ({$stored->status}) while its step ran."));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    protected function markInstanceTerminated(WorkflowInstance $instance, string $status, ?string $message = null, ?\Closure $stepWrite = null): void
    {
        $instance->status = $status;
        $instance->resume_step_id = null;
        $instance->finished_at = now();
        if (!$this->saveClaimed($instance, $stepWrite, $message ? $this->messageRow($status, $message) : null)) {
            return;
        }
        $this->scheduleRuntimeSync->syncFromWorkflowInstance($instance->fresh());
        $this->afterTerminal($instance);
    }

    /** Why the run ended, as a step row without a step. */
    protected function messageRow(string $status, string $message): \Closure
    {
        return static function (WorkflowInstance $row) use ($status, $message): void {
            WorkflowInstanceStep::create([
                'instance_id' => $row->id,
                'step_id' => null,
                'claim_no' => $row->claim_no,
                'status' => $status,
                'started_at' => now(),
                'finished_at' => now(),
                'error_message' => $message,
            ]);
        };
    }

    protected function isTermination(StepDefinition $definition, StepRunResult $result): bool
    {
        if ($definition->stepType === 'terminate_workflow') {
            return true;
        }

        return (bool) data_get($result->resultData, 'payload.terminated', false);
    }

    protected function restoreContext(WorkflowInstance $instance, $rootModel): WorkflowContext
    {
        $snapshot = $instance->context_snapshot;

        if (is_array($snapshot) && !empty($snapshot)) {
            return WorkflowContext::fromArray($snapshot, $rootModel);
        }

        return new WorkflowContext($rootModel, trigger: [], vars: [], steps: []);
    }

    /**
     * @param array<string, mixed>|mixed $condition
     * @return array<string, mixed>
     */
    protected function normalizeConnectionCondition(mixed $condition): array
    {
        $condition = is_array($condition) ? $condition : [];

        $type = $condition['condition_type'] ?? null;
        $value = $condition['condition_value'] ?? null;
        $sourceHandle = $condition['source_handle'] ?? null;
        $label = $condition['condition'] ?? null;

        if ((! is_string($type) || trim($type) === '') && is_string($sourceHandle) && trim($sourceHandle) !== '') {
            $type = 'equals';
            $value = is_string($value) && trim($value) !== '' ? trim($value) : trim($sourceHandle);
        }

        if ((! is_string($type) || trim($type) === '') && is_string($label) && trim($label) !== '') {
            $type = 'equals';
            $value = trim($label);
        }

        return [
            'condition_type' => is_string($type) && trim($type) !== '' ? trim($type) : null,
            'condition_value' => is_string($value) && trim($value) !== '' ? trim($value) : null,
        ];
    }
}
