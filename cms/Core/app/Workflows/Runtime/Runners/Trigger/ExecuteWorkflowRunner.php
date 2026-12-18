<?php

namespace Cms\Core\Workflows\Runtime\Runners\Trigger;

use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Services\Workflow\Triggers\SubWorkflowService;
use Cms\Core\Services\Workflow\Triggers\WorkflowTriggerRefused;
use Cms\Core\Services\Workflow\Versioning\RunGraph;
use Cms\Core\Workflows\Expression\WorkflowExpressionEngine;
use Cms\Core\Workflows\Runtime\Contracts\StepRunner;
use Cms\Core\Workflows\Runtime\Runners\Human\WorkflowApprovalGate;
use Cms\Core\Workflows\Runtime\Runners\Util\NodeHelpers;
use Cms\Core\Workflows\Runtime\StepDefinition;
use Cms\Core\Workflows\Runtime\StepRunResult;
use Cms\Core\Workflows\Runtime\WorkflowContext;

/**
 * `execute_workflow`: runs another project (start node `trigger_sub_workflow`) as a child run.
 *
 * Config: `project` (id or slug), `input` (key => expression), `mode` = `wait` (default: pause as `awaiting_child`
 * and continue with the child's result in `storeAs` once it finishes) or `fire` (store {instance_id} and go on),
 * `storeAs` (default `vars.child`), `timeout` (wait mode; seconds or `30m`, `4h`, `2d`; null = none). Loop and depth
 * limits: TriggerChain.
 *
 * Wait mode: the step pauses with resumeAtSelf(), so when the child ends (SubWorkflowService::resumeParent wakes the
 * run) this step runs again, finds its child in `__awaiting_child` (which this runner owns), stores the result and
 * routes: a completed child leaves by the plain output, any other end is a step failure (`error` edge, or the run
 * fails).
 *
 * Declared outcomes (O-3): a child whose start node declares `outcomes` ends with one of them (`end_with_outcome`).
 * When this step has `outcome:<key>` edges in the run's graph it receives {instance_id, status, outcome, output,
 * declared_outcomes} without `vars`, and a completed child leaves by `outcome:<key>`; an outcome with no edge here, a
 * missing one, one outside the child's list, or a child that declares no outcomes fails the step with
 * `outcome_undeclared:<value>` (never routed silently). A step without outcome edges keeps the plain output and the `vars` bag, as before.
 */
class ExecuteWorkflowRunner implements StepRunner
{
    use NodeHelpers;

    public function __construct(protected SubWorkflowService $subWorkflows)
    {
    }

    public function run(StepDefinition $step, WorkflowContext $context): StepRunResult
    {
        $config = $step->stepConfig;
        $mode = ($config['mode'] ?? 'wait') === 'fire' ? 'fire' : 'wait';
        $storeAs = (string) ($config['storeAs'] ?? 'vars.child');
        if (! str_starts_with($storeAs, 'vars.') || strlen($storeAs) <= 5 || WorkflowContext::isRuntimePath(substr($storeAs, 5))) {
            return StepRunResult::failed('execute_workflow: storeAs must be a vars.* path');
        }
        $storePath = substr($storeAs, 5);

        $parent = WorkflowInstance::query()->find((int) $context->getVarPath('__runtime.instance_id', 0));
        if (! $parent) {
            return StepRunResult::failed('execute_workflow: the calling run was not found');
        }

        // Woken after the child this step started: route its end instead of starting another child.
        $awaiting = $context->getVarPath(SubWorkflowService::AWAITING_VAR);
        if ($mode === 'wait' && is_array($awaiting) && (int) ($awaiting['step_id'] ?? 0) === $step->id) {
            return $this->afterChild($step, $parent, $awaiting, $context);
        }

        try {
            // `timeout` (same format as an approval's `expires_after`): a child still open after it is cancelled
            // (WorkflowProjectRunService::wakeExpiredWaits) and this step reports `sub_workflow_failed: timed_out`.
            $timeout = $mode === 'wait' ? WorkflowApprovalGate::parseDuration($config['timeout'] ?? null, null, null, 'timeout') : null;
        } catch (\InvalidArgumentException $e) {
            return StepRunResult::failed('execute_workflow: ' . $e->getMessage());
        }

        try {
            $child = $this->subWorkflows->resolveChild($config['project'] ?? '');
            $input = $this->input((array) ($config['input'] ?? []), $context);
            $instance = $this->subWorkflows->start($parent, $child, $input, $mode, $storePath);
        } catch (WorkflowTriggerRefused $e) {
            return StepRunResult::failed('execute_workflow: ' . $e->reason);
        } catch (\Throwable $e) {
            return StepRunResult::failed('execute_workflow: ' . $e->getMessage());
        }

        if ($mode === 'fire') {
            $result = ['instance_id' => $instance->id, 'status' => 'started'];
            $context->setVarPath($storePath, $result);

            return StepRunResult::success($result);
        }

        // A child that already ended (e.g. a sync queue) is answered at once.
        $instance->refresh();
        if (SubWorkflowService::isFinished($instance)) {
            return $this->finish($step, $parent, $instance, $storePath, $context);
        }

        $awaiting = ['instance_id' => $instance->id, 'store_path' => $storePath, 'step_id' => $step->id];
        if ($timeout !== null) {
            $awaiting['deadline'] = now()->addSeconds($timeout)->toIso8601String();
        }
        $context->setVarPath(SubWorkflowService::AWAITING_VAR, $awaiting);

        return $this->waiting($instance->id);
    }

    /**
     * Re-entry while waiting: pause again until the child ends, then route its end.
     *
     * @param array<string, mixed> $awaiting `__awaiting_child` = {instance_id, store_path, step_id}
     */
    protected function afterChild(StepDefinition $step, WorkflowInstance $parent, array $awaiting, WorkflowContext $context): StepRunResult
    {
        $childId = (int) ($awaiting['instance_id'] ?? 0);
        $storePath = (string) ($awaiting['store_path'] ?? 'child');
        $child = WorkflowInstance::query()->find($childId);
        if (! $child) {
            $this->forgetAwaiting($context);

            return StepRunResult::failed('sub_workflow_missing');
        }

        if (! SubWorkflowService::isFinished($child)) {
            return $this->waiting($childId);
        }

        $this->forgetAwaiting($context);

        return $this->finish($step, $parent, $child, $storePath, $context);
    }

    /**
     * Store a finished child's result and route it (the one place every path routes a finished child): completed →
     * plain output, or `outcome:<key>` when this step branches on outcomes (routeOutcome); anything else → step failure.
     */
    protected function finish(StepDefinition $step, WorkflowInstance $parent, WorkflowInstance $child, string $storePath, WorkflowContext $context): StepRunResult
    {
        $outcomeHandles = $this->outcomeHandles($step, $parent);
        // A parent published before outcomes existed (no outcome edges) keeps receiving the child's vars.
        $result = $this->subWorkflows->result($child, $outcomeHandles === []);
        $context->setVarPath($storePath, $result);

        if ($child->status === 'completed') {
            // A step that branches on outcomes always routes by outcome: a child that declares none (e.g. republished
            // without them) fails with `outcome_undeclared:` instead of falling through to a lone outcome edge.
            return $outcomeHandles === [] ? StepRunResult::success($result) : $this->routeOutcome($result, $outcomeHandles);
        }

        // A child cancelled for a reason (e.g. `timed_out`) reports that reason instead of its status.
        $reason = data_get($child->context_snapshot, SubWorkflowService::CANCEL_REASON_PATH);

        return StepRunResult::failed('sub_workflow_failed: ' . (is_string($reason) && $reason !== '' ? $reason : $child->status));
    }

    /**
     * Route a completed child that declares outcomes: its outcome must be one it declares and have an edge here.
     *
     * @param array<string, mixed> $result SubWorkflowService::result()
     * @param list<string> $outcomeHandles
     */
    protected function routeOutcome(array $result, array $outcomeHandles): StepRunResult
    {
        $outcome = is_string($result['outcome'] ?? null) ? $result['outcome'] : '';
        $handle = SubWorkflowService::OUTCOME_HANDLE_PREFIX . $outcome;
        if ($outcome === '' || ! in_array($outcome, $result['declared_outcomes'], true) || ! in_array($handle, $outcomeHandles, true)) {
            return StepRunResult::failed('outcome_undeclared:' . $outcome);
        }

        return StepRunResult::success($result)->withOutput($handle);
    }

    /**
     * The `outcome:*` handles of this step's edges in the run's graph (RunGraph, never the draft rows: $parent's
     * version is read when no executor frame is active).
     *
     * @return list<string>
     */
    protected function outcomeHandles(StepDefinition $step, WorkflowInstance $parent): array
    {
        if ($step->id === null) {
            return [];
        }

        return RunGraph::edgesFrom((int) $step->id, $parent)
            ->map(fn ($edge) => self::edgeHandle($edge->condition))
            ->filter(fn ($handle) => is_string($handle) && str_starts_with($handle, SubWorkflowService::OUTCOME_HANDLE_PREFIX))
            ->unique()->values()->all();
    }

    protected function waiting(int $childId): StepRunResult
    {
        return StepRunResult::paused(SubWorkflowService::AWAITING_STATUS, ['instance_id' => $childId], [
            ['level' => 'info', 'message' => "Waiting for sub-workflow run {$childId}"],
        ])->resumeAtSelf();
    }

    protected function forgetAwaiting(WorkflowContext $context): void
    {
        $vars = $context->getVars();
        unset($vars[SubWorkflowService::AWAITING_VAR]);
        $context->setVars($vars);
    }

    /**
     * @param array<string|int, mixed> $map
     * @return array<string, mixed>
     */
    protected function input(array $map, WorkflowContext $context): array
    {
        $engine = new WorkflowExpressionEngine();
        $input = [];
        foreach ($map as $key => $value) {
            if (! is_string($key) || $key === '') {
                continue;
            }
            $input[$key] = is_string($value) && trim($value) !== '' ? $engine->evaluate($value, $context, true) : $value;
        }

        return $input;
    }
}
