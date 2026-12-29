<?php

declare(strict_types=1);

namespace Cms\Core\Workflows\Runtime\Runners\Flow;

use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Services\Agentic\EmergencyStop;
use Cms\Core\Services\Workflow\Triggers\SubWorkflowService;
use Cms\Core\Workflows\Runtime\Contracts\StepRunner;
use Cms\Core\Workflows\Runtime\Runners\Human\WorkflowApprovalGate;
use Cms\Core\Workflows\Runtime\StepDefinition;
use Cms\Core\Workflows\Runtime\StepRunResult;
use Cms\Core\Workflows\Runtime\WorkflowContext;

/**
 * `wait_for_children` (orchestration O-2b): waits until a child of the group `start_children` started has finished.
 *
 * Config: `from` (the `vars.*` path where start_children stored {token, instance_ids}; default `vars.children`) and
 * `timeout` (seconds or `30m`, `4h`, `2d`; null = none). The children are read by those ids, never by a group name.
 *
 * It keeps `__awaiting_children` = {token, step_id, seen, deadline}: `seen` (child ids already reported) resets when
 * the token changes (the coordinator looped back through start_children), and `deadline` is set once, at the first
 * entry for a token, and kept across `pending` loops. A finished child not in `seen` is new: when there is one, or
 * every child has finished, they are added to `seen` and the step leaves by `main`. Past the deadline it leaves by
 * `timed_out` and cancels the group's children still open (SubWorkflowService::cancelOpenChildren, reason
 * `timed_out`, limited to this group's token; their own children follow). An unreadable deadline counts as none, as in
 * the sweep. Otherwise it pauses as `awaiting_child` and runs again when woken (resumeAtSelf): a join child that
 * finishes wakes it through SubWorkflowService::resumeParent, and WorkflowProjectRunService::wakeExpiredWaits wakes it
 * for a missed wake-up or a passed deadline. A typical loop draws check_children's `pending` edge back to this node.
 * Never retried (safety `internal_write`).
 *
 * @package Cms\Core\Workflows\Runtime\Runners\Flow
 * @since   2026.12 (2026-12-18)
 */
class WaitForChildrenRunner implements StepRunner
{
    public const OUTPUT_TIMED_OUT = 'timed_out';
    public const CANCEL_REASON = 'timed_out';

    public function __construct(protected SubWorkflowService $subWorkflows)
    {
    }

    public function run(StepDefinition $step, WorkflowContext $context): StepRunResult
    {
        $config = $step->stepConfig;
        $from = (string) ($config['from'] ?? '') ?: 'vars.children';
        $group = SubWorkflowService::groupAt($context, $from);
        if ($group === null) {
            return StepRunResult::failed('no_children: ' . $from);
        }
        [$token, $ids] = $group;

        try {
            $timeout = WorkflowApprovalGate::parseDuration($config['timeout'] ?? null, null, null, 'timeout');
        } catch (\InvalidArgumentException $e) {
            return StepRunResult::failed('wait_for_children: ' . $e->getMessage());
        }

        $awaiting = $context->getVarPath(SubWorkflowService::AWAITING_CHILDREN_VAR);
        if (! is_array($awaiting) || ($awaiting['token'] ?? null) !== $token) {
            // A new group: nothing seen yet, and its deadline starts now.
            $awaiting = [
                'token' => $token,
                'seen' => [],
                'deadline' => $timeout !== null ? now()->addSeconds($timeout)->toIso8601String() : null,
            ];
        }
        $awaiting['step_id'] = $step->id;
        $seen = array_values(array_map('intval', (array) ($awaiting['seen'] ?? [])));

        $rows = WorkflowInstance::query()->whereIn('id', $ids)->get()->keyBy('id');
        // A child row that is gone counts as finished, so the wait can not hang on it (check_children reports it failed).
        $finished = array_values(array_filter($ids, static fn (int $id) => ! $rows->has($id) || SubWorkflowService::isFinished($rows->get($id))));
        $new = array_values(array_diff($finished, $seen));

        if ($new !== [] || count($finished) === count($ids)) {
            $awaiting['seen'] = array_values(array_unique(array_merge($seen, $new)));
            $context->setVarPath(SubWorkflowService::AWAITING_CHILDREN_VAR, $awaiting);

            return StepRunResult::success(['token' => $token, 'new' => $new, 'finished' => count($finished), 'total' => count($ids)]);
        }

        $context->setVarPath(SubWorkflowService::AWAITING_CHILDREN_VAR, $awaiting);

        if ($this->deadlinePassed($awaiting['deadline'] ?? null)) {
            $parent = WorkflowInstance::query()->find((int) $context->getVarPath('__runtime.instance_id', 0));
            if ($parent) {
                $this->subWorkflows->cancelOpenChildren($parent, self::CANCEL_REASON, $token);
            }

            return StepRunResult::success(['token' => $token, 'new' => [], 'finished' => count($finished), 'total' => count($ids)])
                ->withOutput(self::OUTPUT_TIMED_OUT);
        }

        return StepRunResult::paused(SubWorkflowService::AWAITING_STATUS, ['token' => $token], [
            ['level' => 'info', 'message' => 'Waiting for child runs of group ' . $token . ' (' . count($finished) . ' of ' . count($ids) . ' finished)'],
        ])->resumeAtSelf();
    }

    /**
     * Whether the stored deadline has passed. A missing or unreadable deadline counts as no deadline, and so does one
     * that passed while the emergency stop was on.
     */
    protected function deadlinePassed(mixed $deadline): bool
    {
        if (! is_string($deadline) || $deadline === '') {
            return false;
        }

        try {
            $deadline = \Carbon\Carbon::parse($deadline);

            return now()->gte($deadline) && ! app(EmergencyStop::class)->heldBack($deadline);
        } catch (\Throwable) {
            return false;
        }
    }
}
