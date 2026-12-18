<?php

declare(strict_types=1);

namespace Cms\Core\Workflows\Runtime\Runners\Flow;

use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Services\Workflow\Triggers\SubWorkflowService;
use Cms\Core\Workflows\Runtime\Contracts\StepRunner;
use Cms\Core\Workflows\Runtime\StepDefinition;
use Cms\Core\Workflows\Runtime\StepRunResult;
use Cms\Core\Workflows\Runtime\WorkflowContext;

/**
 * `check_children` (orchestration O-2b): looks at how the children of a group ended and picks an output.
 *
 * Config: `from` (as wait_for_children; default `vars.children`), `rules` (a list of {outcome: {key, label},
 * when: any|all, child_outcome}), `cancel_rest_on_failure` (default true) and `storeAs` (default
 * `vars.children_status`, receives {total, finished, failed, pending, children: [{instance_id, status, outcome,
 * output}]}).
 *
 * A child is failed when it has finished and its status is not `completed` (a child row that is gone counts as failed).
 * The output is decided in this order:
 *   1. `failed`, if any child failed; with `cancel_rest_on_failure` the group's open children are cancelled
 *      (SubWorkflowService::cancelOpenChildren, reason `sibling_failed`);
 *   2. the `any` rules, in list order: `outcome:<key>` when a finished child ended with `child_outcome`;
 *   3. `pending`, if any child has not finished;
 *   4. the `all` rules, in list order: `outcome:<key>` when every child ended with `child_outcome`;
 *   5. `done`.
 * A rule key named `failed`, `pending`, `done` or `error`, or one that is not a valid outcome key, fails the step
 * (the editor's validator reports it as `outcome_reserved` before publish). Never retried (safety `internal_write`).
 *
 * @package Cms\Core\Workflows\Runtime\Runners\Flow
 * @since   2026.12 (2026-12-18)
 */
class CheckChildrenRunner implements StepRunner
{
    public const RESERVED_OUTCOMES = ['failed', 'pending', 'done', 'error'];
    public const CANCEL_REASON = 'sibling_failed';

    public function __construct(protected SubWorkflowService $subWorkflows)
    {
    }

    public function run(StepDefinition $step, WorkflowContext $context): StepRunResult
    {
        $config = $step->stepConfig;
        $from = (string) ($config['from'] ?? '') ?: 'vars.children';
        $storeAs = (string) ($config['storeAs'] ?? '') ?: 'vars.children_status';
        if (! str_starts_with($storeAs, 'vars.') || strlen($storeAs) <= 5 || WorkflowContext::isRuntimePath(substr($storeAs, 5))) {
            return StepRunResult::failed('check_children: storeAs must be a vars.* path');
        }

        $group = SubWorkflowService::groupAt($context, $from);
        if ($group === null) {
            return StepRunResult::failed('no_children: ' . $from);
        }
        [$token, $ids] = $group;

        $rules = [];
        foreach ((array) ($config['rules'] ?? []) as $rule) {
            $key = is_array($rule) ? data_get($rule, 'outcome.key') : null;
            if (! is_string($key) || preg_match(SubWorkflowService::OUTCOME_KEY_PATTERN, $key) !== 1 || in_array($key, self::RESERVED_OUTCOMES, true)) {
                return StepRunResult::failed('check_children: ' . (is_string($key) ? $key : '') . ' is not a usable outcome name');
            }
            $rules[] = [
                'key' => $key,
                'when' => ($rule['when'] ?? 'any') === 'all' ? 'all' : 'any',
                'child_outcome' => is_string($rule['child_outcome'] ?? null) ? $rule['child_outcome'] : '',
            ];
        }

        $rows = WorkflowInstance::query()->whereIn('id', $ids)->get()->keyBy('id');
        $children = [];
        $failed = 0;
        $pending = 0;
        foreach ($ids as $id) {
            $child = $rows->get($id);
            if ($child === null) {
                $children[] = ['instance_id' => $id, 'status' => 'missing', 'outcome' => null, 'output' => null];
                $failed++;
                continue;
            }
            if (! SubWorkflowService::isFinished($child)) {
                $children[] = ['instance_id' => $id, 'status' => $child->status, 'outcome' => null, 'output' => null];
                $pending++;
                continue;
            }
            $result = $this->subWorkflows->result($child, false);
            $children[] = ['instance_id' => $id, 'status' => $child->status, 'outcome' => $result['outcome'], 'output' => $result['output']];
            if ($child->status !== 'completed') {
                $failed++;
            }
        }

        $summary = [
            'total' => count($ids),
            'finished' => count($ids) - $pending,
            'failed' => $failed,
            'pending' => $pending,
            'children' => $children,
        ];
        $context->setVarPath(substr($storeAs, 5), $summary);

        return StepRunResult::success($summary)->withOutput($this->decide($rules, $children, $failed, $pending, $config, $context, $token));
    }

    /**
     * The output handle, in the documented order.
     *
     * @param list<array{key: string, when: string, child_outcome: string}> $rules
     * @param list<array<string, mixed>> $children
     * @param array<string, mixed> $config
     */
    protected function decide(array $rules, array $children, int $failed, int $pending, array $config, WorkflowContext $context, string $token): string
    {
        if ($failed > 0) {
            if ($pending > 0 && filter_var($config['cancel_rest_on_failure'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== false) {
                $parent = WorkflowInstance::query()->find((int) $context->getVarPath('__runtime.instance_id', 0));
                if ($parent) {
                    $this->subWorkflows->cancelOpenChildren($parent, self::CANCEL_REASON, $token);
                }
            }

            return 'failed';
        }

        $outcomes = array_column($children, 'outcome');
        foreach ($rules as $rule) {
            if ($rule['when'] === 'any' && in_array($rule['child_outcome'], $outcomes, true)) {
                return SubWorkflowService::OUTCOME_HANDLE_PREFIX . $rule['key'];
            }
        }

        if ($pending > 0) {
            return 'pending';
        }

        foreach ($rules as $rule) {
            if ($rule['when'] === 'all' && $outcomes !== [] && count(array_filter($outcomes, static fn ($o) => $o === $rule['child_outcome'])) === count($outcomes)) {
                return SubWorkflowService::OUTCOME_HANDLE_PREFIX . $rule['key'];
            }
        }

        return 'done';
    }
}
