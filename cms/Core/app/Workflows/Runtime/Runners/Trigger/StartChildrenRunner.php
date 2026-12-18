<?php

namespace Cms\Core\Workflows\Runtime\Runners\Trigger;

use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Services\Workflow\Triggers\SubWorkflowService;
use Cms\Core\Services\Workflow\Triggers\WorkflowTriggerRefused;
use Cms\Core\Services\Workflow\Triggers\WorkflowTriggers;
use Cms\Core\Workflows\Expression\WorkflowExpressionEngine;
use Cms\Core\Workflows\Runtime\Contracts\StepRunner;
use Cms\Core\Workflows\Runtime\StepDefinition;
use Cms\Core\Workflows\Runtime\StepRunResult;
use Cms\Core\Workflows\Runtime\WorkflowContext;
use Illuminate\Support\Collection;

/**
 * `start_children` (orchestration O-2a): starts one child run of a project (start node `trigger_sub_workflow`) per
 * item, all in one join group, and goes on at once.
 *
 * Config: `project` (id or slug, as execute_workflow), `items` (expression giving a list; empty or null = exactly one
 * child), `item_var` (default `item`: while an item's input is built, `vars.<item_var>` holds the item and
 * `vars.<item_var>_index` its position; both are put back afterwards), `input` (key => expression, per item) and
 * `storeAs` (default `vars.children`, receives {token, instance_ids}).
 *
 * Group token `<step_code>#<n>`: n is one more than the highest n of this step's earlier groups, read from this parent's
 * child rows (`trigger.meta.group_token`), so it survives pauses and needs no counter in vars. Each child starts with
 * `trigger.meta.mode = join`, the token and `parent_instance_id`; it shares the parent's root (and so its chain budget).
 *
 * Limits: `max_children_per_group` and `max_children_per_parent` (join children over every group of the run) in
 * `core.workflow_nodes.triggers.settings`; passing one fails the step before any child starts (`too_many_children:
 * <n> of <max>`). Join children skip one-open-run but keep the chain depth, actor, breaker and cost checks. When child k
 * is refused, the children this call already started are cancelled (reason `group_start_failed`) and the step fails.
 * Never retried (safety `internal_write`).
 */
class StartChildrenRunner implements StepRunner
{
    public const MODE = 'join';
    public const CANCEL_REASON = 'group_start_failed';

    public function __construct(protected SubWorkflowService $subWorkflows)
    {
    }

    public function run(StepDefinition $step, WorkflowContext $context): StepRunResult
    {
        $config = $step->stepConfig;
        $storeAs = (string) ($config['storeAs'] ?? '') ?: 'vars.children';
        if (! str_starts_with($storeAs, 'vars.') || strlen($storeAs) <= 5 || WorkflowContext::isRuntimePath(substr($storeAs, 5))) {
            return StepRunResult::failed('start_children: storeAs must be a vars.* path');
        }
        $storePath = substr($storeAs, 5);

        $itemVar = (string) ($config['item_var'] ?? '') ?: 'item';
        if (preg_match('/^[A-Za-z][A-Za-z0-9_]{0,39}$/', $itemVar) !== 1) {
            return StepRunResult::failed('start_children: item_var must be a plain name');
        }

        $parent = WorkflowInstance::query()->find((int) $context->getVarPath('__runtime.instance_id', 0));
        if (! $parent) {
            return StepRunResult::failed('start_children: the calling run was not found');
        }

        try {
            $items = $this->items($config['items'] ?? null, $context);
        } catch (\Throwable $e) {
            return StepRunResult::failed('start_children: ' . $e->getMessage());
        }

        // Earlier join children of this parent: the per-parent limit and this step's next group number.
        $stepCode = $step->stepCode ?: 'step_' . $step->id;
        [$openedBefore, $lastGroup] = $this->earlierGroups($parent, $stepCode);

        $perGroup = max(1, (int) WorkflowTriggers::setting('max_children_per_group', 20));
        $perParent = max(1, (int) WorkflowTriggers::setting('max_children_per_parent', 50));
        if (count($items) > $perGroup) {
            return StepRunResult::failed('too_many_children: ' . count($items) . ' of ' . $perGroup);
        }
        if ($openedBefore + count($items) > $perParent) {
            return StepRunResult::failed('too_many_children: ' . ($openedBefore + count($items)) . ' of ' . $perParent);
        }

        try {
            $child = $this->subWorkflows->resolveChild($config['project'] ?? '');
            // Every input is built before the first child starts, so a bad expression starts nothing.
            $inputs = $this->inputs((array) ($config['input'] ?? []), $items, $itemVar, $context);
        } catch (WorkflowTriggerRefused $e) {
            return StepRunResult::failed('start_children: ' . $e->reason);
        } catch (\Throwable $e) {
            return StepRunResult::failed('start_children: ' . $e->getMessage());
        }

        $token = $stepCode . '#' . ($lastGroup + 1);
        $ids = [];
        foreach ($inputs as $input) {
            try {
                $ids[] = $this->subWorkflows->start($parent, $child, $input, self::MODE, $storePath, ['group_token' => $token])->id;
            } catch (\Throwable $e) {
                if ($ids !== []) {
                    $this->subWorkflows->cancelOpenChildren($parent, self::CANCEL_REASON, $token);
                }
                $reason = $e instanceof WorkflowTriggerRefused ? $e->reason : $e->getMessage();

                return StepRunResult::failed('start_children: ' . $reason);
            }
        }

        $result = ['token' => $token, 'instance_ids' => $ids];
        $context->setVarPath($storePath, $result);

        return StepRunResult::success($result, [
            ['level' => 'info', 'message' => 'Started ' . count($ids) . " child run(s) in group {$token}"],
        ]);
    }

    /**
     * The items to start children for; an empty or missing list gives one child (item null).
     *
     * @return list<mixed>
     */
    protected function items(mixed $expression, WorkflowContext $context): array
    {
        $items = is_string($expression) && trim($expression) !== ''
            ? (new WorkflowExpressionEngine())->evaluate($expression, $context, true)
            : $expression;

        if ($items instanceof Collection) {
            $items = $items->all();
        }
        if ($items === null || $items === []) {
            return [null];
        }
        if (! is_array($items)) {
            throw new \InvalidArgumentException('items must be a list');
        }

        return array_values($items);
    }

    /**
     * Number of this parent's join children (every group), and the highest group number this step used so far.
     *
     * @return array{0: int, 1: int}
     */
    protected function earlierGroups(WorkflowInstance $parent, string $stepCode): array
    {
        $count = 0;
        $last = 0;
        $prefix = $stepCode . '#';
        $rows = WorkflowInstance::query()->where('parent_instance_id', $parent->id)->get(['id', 'context_snapshot']);
        foreach ($rows as $row) {
            $meta = (array) data_get($row->context_snapshot, 'trigger.meta', []);
            if (($meta['mode'] ?? null) !== self::MODE) {
                continue;
            }
            $count++;
            $token = (string) ($meta['group_token'] ?? '');
            if (str_starts_with($token, $prefix) && ctype_digit($n = substr($token, strlen($prefix)))) {
                $last = max($last, (int) $n);
            }
        }

        return [$count, $last];
    }

    /**
     * One input per item, built with `vars.<item_var>` / `vars.<item_var>_index` set; their earlier values are put back.
     *
     * @param array<string|int, mixed> $map
     * @param list<mixed> $items
     * @return list<array<string, mixed>>
     */
    protected function inputs(array $map, array $items, string $itemVar, WorkflowContext $context): array
    {
        $engine = new WorkflowExpressionEngine();
        $indexVar = $itemVar . '_index';
        $before = $context->getVars();
        $inputs = [];

        try {
            foreach ($items as $index => $item) {
                $context->setVarPath($itemVar, $item);
                $context->setVarPath($indexVar, $index);
                $input = [];
                foreach ($map as $key => $value) {
                    if (! is_string($key) || $key === '') {
                        continue;
                    }
                    $input[$key] = is_string($value) && trim($value) !== '' ? $engine->evaluate($value, $context, true) : $value;
                }
                $inputs[] = $input;
            }
        } finally {
            $vars = $context->getVars();
            foreach ([$itemVar, $indexVar] as $name) {
                if (array_key_exists($name, $before)) {
                    $vars[$name] = $before[$name];
                } else {
                    unset($vars[$name]);
                }
            }
            $context->setVars($vars);
        }

        return $inputs;
    }
}
