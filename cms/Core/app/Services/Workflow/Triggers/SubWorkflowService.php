<?php

namespace Cms\Core\Services\Workflow\Triggers;

use Cms\Core\Jobs\RunWorkflowInstanceJob;
use Cms\Core\Models\Agents\AgentRun;
use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Models\Workflows\WorkflowInstanceStep;
use Cms\Core\Models\Workflows\WorkflowProject;
use Cms\Core\Services\Agentic\AgentRunOperationsService;
use Cms\Core\Services\Agentic\Exceptions\NoLongerPossible;
use Cms\Core\Services\Workflow\Versioning\RunGraph;
use Cms\Core\Services\Workflow\WorkflowProjectRunService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Calls one workflow project from another (`execute_workflow` → `trigger_sub_workflow`).
 *
 * The child runs as its own instance, acting for the parent run's user, with the parent's chain (loop and depth
 * guard, TriggerChain). In `wait` mode the parent pauses as `awaiting_child`; when the child finishes,
 * WorkflowInstance's `updated` event queues ResumeParentWorkflowJob, which wakes the parent: its execute_workflow step
 * runs again and routes the child's end. A parent paused before that change (no `step_id` in `__awaiting_child`) is
 * continued the old way: the child's result is written into its `storeAs` var here, and a child that did not
 * complete fails it. A parent that is cancelled or fails cancels its open wait-mode and join children
 * (cancelOpenChildren, called from WorkflowInstance's `updated` hook). A finished `join` child (start_children) wakes a
 * parent whose wait_for_children step waits for its group (resumeParent).
 *
 * @package Cms\Core\Services\Workflow\Triggers
 * @since   2026.11 (2026-11-24)
 */
class SubWorkflowService
{
    public const AWAITING_STATUS = 'awaiting_child';
    public const AWAITING_VAR = '__awaiting_child';
    /** What wait_for_children keeps while it waits for a join group: {token, step_id, seen, deadline}. */
    public const AWAITING_CHILDREN_VAR = '__awaiting_children';
    /** Where a cancelled child keeps why it was cancelled (`vars.__runtime.cancel_reason`); its parent reports it. */
    public const CANCEL_REASON_PATH = 'vars.__runtime.cancel_reason';
    /** An outcome key a child declares (`trigger_sub_workflow.outcomes[].key`); its parent edge is `outcome:<key>`. */
    public const OUTCOME_KEY_PATTERN = '/^[a-z0-9_]{1,40}$/';
    /** Handle prefix of a parent's edge for one child outcome, like `case:` for a switch. */
    public const OUTCOME_HANDLE_PREFIX = 'outcome:';
    /** Child modes a parent's cancel or failure reaches; `fire` children live on their own. */
    public const CANCELLABLE_MODES = ['wait', 'join'];
    /** In-progress statuses a cancelled child moves to `cancelled` directly. */
    protected const CANCEL_AT_ONCE_STATUSES = ['pending', 'queued', 'waiting', 'applied', self::AWAITING_STATUS];
    /**
     * An approved change met a conflict or could not be applied. The run has a `finished_at`, and yet it goes on as soon
     * as a person applies or closes the change.
     */
    public const UNSETTLED_STATUSES = ['approval_stale', 'apply_failed'];
    /** Statuses in which a person has the next word; such a run is cancelled together with its approval. */
    protected const WAITING_PERSON_STATUSES = ['awaiting_approval', 'awaiting_apply', ...self::UNSETTLED_STATUSES];
    /** Statuses in which the end of the parent ends a child. */
    public const CANCELLABLE_STATUSES = ['running', ...self::CANCEL_AT_ONCE_STATUSES, ...self::WAITING_PERSON_STATUSES];

    public function __construct(protected WorkflowProjectRunService $runService)
    {
    }

    /**
     * Resolve the child project by id or slug; it must be active and start with `trigger_sub_workflow`.
     *
     * @throws WorkflowTriggerRefused
     */
    public function resolveChild(string|int $reference): WorkflowProject
    {
        $reference = is_string($reference) ? trim($reference) : $reference;
        $child = (is_int($reference) || ctype_digit((string) $reference))
            ? WorkflowProject::query()->find((int) $reference)
            : WorkflowProject::query()->where('slug', (string) $reference)->first();

        if (! $child) {
            throw new WorkflowTriggerRefused('sub_workflow_not_found');
        }

        if (! WorkflowTriggers::publishedStartsWith($child, WorkflowTriggers::SUB_WORKFLOW)) {
            throw new WorkflowTriggerRefused('wrong_trigger');
        }

        return $child;
    }

    /**
     * Start the child run for $parent.
     *
     * $mode `wait` / `fire` (execute_workflow) or `join` (start_children: one of a group the parent collects later;
     * a join child is exempt from the project's one-open-run rule). $extraMeta is merged into the child's trigger meta
     * (e.g. `group_token`); it never replaces the keys set here.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $extraMeta
     */
    public function start(WorkflowInstance $parent, WorkflowProject $child, array $input, string $mode, string $storePath, array $extraMeta = []): WorkflowInstance
    {
        $actor = $parent->activeDelegate();
        if (! $actor) {
            throw new WorkflowTriggerRefused('actor_not_allowed');
        }

        return $this->runService->startTriggered($child, 'sub_workflow', [
            'input' => $input,
            'parent_instance_id' => $parent->id,
            'mode' => $mode,
            'store_path' => $storePath,
        ] + $extraMeta, TriggerChain::of($parent), $actor);
    }

    /**
     * The join group start_children stored at $from (a `vars.*` path): [token, instance ids], or null when the path is
     * not a vars path or holds no ids.
     *
     * @return array{0: string, 1: list<int>}|null
     */
    public static function groupAt(\Cms\Core\Workflows\Runtime\WorkflowContext $context, string $from): ?array
    {
        if (! str_starts_with($from, 'vars.') || strlen($from) <= 5) {
            return null;
        }
        $group = $context->getVarPath(substr($from, 5));
        $ids = is_array($group) ? array_values(array_unique(array_filter(array_map('intval', (array) ($group['instance_ids'] ?? [])), static fn (int $id) => $id > 0))) : [];
        if ($ids === []) {
            return null;
        }

        return [(string) ($group['token'] ?? ''), $ids];
    }

    /**
     * Whether a run has ended (completed, failed, cancelled, terminated): it has a finished_at and nobody can move it on.
     */
    public static function isFinished(WorkflowInstance $instance): bool
    {
        return $instance->finished_at !== null
            && ! in_array($instance->status, ['pending', 'queued', 'running', 'waiting', 'cancelling', 'applied', ...self::UNSETTLED_STATUSES], true);
    }

    /**
     * What the parent receives from a finished child: {instance_id, status, outcome, output, declared_outcomes}, plus
     * its vars (internal `__*` vars left out) when $withVars.
     *
     * `outcome` / `output` are what the child's `end_with_outcome` step set (`__runtime.outcome` / `__runtime.output`)
     * and `declared_outcomes` the keys its start node declares in the child's own version; null, null and [] when the
     * child declares no outcomes.
     *
     * @return array<string, mixed>
     */
    public function result(WorkflowInstance $child, bool $withVars = true): array
    {
        $declared = self::declaredOutcomes($child);
        $outcome = $declared === [] ? null : data_get($child->context_snapshot, 'vars.__runtime.outcome');
        $output = $declared === [] ? null : data_get($child->context_snapshot, 'vars.__runtime.output');

        $result = [
            'instance_id' => $child->id,
            'status' => $child->status,
            'outcome' => is_string($outcome) ? $outcome : null,
            'output' => is_array($output) ? $output : null,
            'declared_outcomes' => $declared,
        ];

        if ($withVars) {
            $vars = (array) data_get($child->context_snapshot, 'vars', []);
            $vars = array_filter($vars, static fn ($key) => ! str_starts_with((string) $key, '__'), ARRAY_FILTER_USE_KEY);
            $result['vars'] = WorkflowTriggers::capPayload($vars);
        }

        return $result;
    }

    /**
     * Outcome keys a run's start node declares (`trigger_sub_workflow.outcomes`) in the run's own version, in order;
     * malformed and repeated keys are left out. [] when it declares none or its version can not be read.
     *
     * @return list<string>
     */
    public static function declaredOutcomes(WorkflowInstance $run): array
    {
        try {
            $start = RunGraph::triggerStart(RunGraph::forInstance($run)['steps']);
        } catch (\Throwable) {
            return [];
        }
        if (! $start || $start->step_type !== WorkflowTriggers::SUB_WORKFLOW) {
            return [];
        }

        $keys = [];
        foreach ((array) data_get($start->step_config, 'outcomes', []) as $row) {
            $key = is_array($row) ? ($row['key'] ?? null) : null;
            if (is_string($key) && preg_match(self::OUTCOME_KEY_PATTERN, $key) === 1 && ! in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * The outcomes ({key, label}) a project's PUBLISHED start node declares, for the editor's outcome handles. [] when
     * the project is unpublished, starts with another trigger or declares none; malformed and repeated keys are left
     * out, and a missing label falls back to the key.
     *
     * @return list<array{key: string, label: string}>
     */
    public static function publishedOutcomes(WorkflowProject $project): array
    {
        try {
            $start = WorkflowTriggers::publishedStartStep($project);
        } catch (\Throwable) {
            return [];
        }
        if (! $start || $start->step_type !== WorkflowTriggers::SUB_WORKFLOW) {
            return [];
        }

        $rows = [];
        foreach ((array) data_get($start->step_config, 'outcomes', []) as $row) {
            $key = is_array($row) ? ($row['key'] ?? null) : null;
            if (is_string($key) && preg_match(self::OUTCOME_KEY_PATTERN, $key) === 1 && ! isset($rows[$key])) {
                $label = trim((string) ($row['label'] ?? ''));
                $rows[$key] = ['key' => $key, 'label' => $label !== '' ? $label : $key];
            }
        }

        return array_values($rows);
    }

    /**
     * Cancel the open wait-mode and join children of $parent, and theirs in turn.
     *
     * Each child gets a conditional update (it must still be in the status read), so a child that ends meanwhile is
     * left alone: a `running` child becomes `cancelling` (its executor stops before its next step and never writes a
     * terminal status over it), a child waiting for a person is cancelled through AgentRunOperationsService so its
     * open approval is cancelled too, and any other in-progress child becomes `cancelled`. The reason is written to
     * CANCEL_REASON_PATH. A query-builder update fires no model event, so the cascade to grandchildren is explicit:
     * level by level, bounded by the trigger chain depth (`core.workflow_nodes.triggers.settings.max_chain_depth`).
     *
     * $groupToken limits the first level to the children of one join group (`trigger.meta.group_token`), so a
     * group that failed to start can be cancelled without touching the parent's other children.
     *
     * @return int Number of runs changed.
     */
    public function cancelOpenChildren(WorkflowInstance $parent, string $reason, ?string $groupToken = null): int
    {
        $levels = max(1, (int) WorkflowTriggers::setting('max_chain_depth', 5));
        $parentIds = [(int) $parent->id];
        $changed = 0;

        for ($depth = 0; $depth < $levels && $parentIds !== []; $depth++) {
            $children = WorkflowInstance::query()
                ->whereIn('parent_instance_id', $parentIds)
                ->whereIn('status', self::CANCELLABLE_STATUSES)
                ->orderBy('id')
                ->get();

            $parentIds = [];
            foreach ($children as $child) {
                if (! in_array(data_get($child->context_snapshot, 'trigger.meta.mode'), self::CANCELLABLE_MODES, true)) {
                    continue;
                }
                if ($depth === 0 && $groupToken !== null && data_get($child->context_snapshot, 'trigger.meta.group_token') !== $groupToken) {
                    continue;
                }
                if ($this->cancelRun($child, $reason)) {
                    $changed++;
                    $parentIds[] = (int) $child->id;
                }
            }
        }

        return $changed;
    }

    /** What the end of a cancelled or failed run does to its open wait-mode and join children. */
    public function cancelChildrenOfEnded(WorkflowInstance $parent): int
    {
        return $this->cancelOpenChildren($parent, $parent->status === 'failed' ? 'parent_failed' : 'parent_cancelled');
    }

    /**
     * Cancel one in-progress run and, when its row changed, its own open wait-mode and join children (reason
     * `parent_cancelled`, cascading further down). cancelRun() alone writes with the query builder, so no model
     * event cascades for it. Returns whether the run's row changed.
     */
    public function cancelWithChildren(WorkflowInstance $run, string $reason): bool
    {
        if (! $this->cancelRun($run, $reason)) {
            return false;
        }

        $this->cancelOpenChildren($run, 'parent_cancelled');

        return true;
    }

    /**
     * Cancel one in-progress run (see cancelOpenChildren()). Returns whether its row changed. Its children are not
     * touched: use cancelWithChildren() for that.
     */
    public function cancelRun(WorkflowInstance $run, string $reason): bool
    {
        $snapshot = (array) $run->context_snapshot;
        Arr::set($snapshot, self::CANCEL_REASON_PATH, $reason);
        $encoded = json_encode($snapshot);

        if (in_array($run->status, self::WAITING_PERSON_STATUSES, true)) {
            return $this->cancelWaitingForPerson($run, $encoded, $reason);
        }

        $update = $run->status === 'running'
            ? ['status' => 'cancelling']
            : ['status' => 'cancelled', 'finished_at' => now(), 'resume_step_id' => null];

        return WorkflowInstance::query()
            ->whereKey($run->id)
            ->where('status', $run->status)
            ->whereIn('status', array_merge(self::CANCEL_AT_ONCE_STATUSES, ['running']))
            ->update($update + ['context_snapshot' => $encoded, 'updated_at' => now()]) === 1;
    }

    /**
     * A run waiting for a person: record the reason, then cancel its agent run, approval and instance through the
     * operator cancel path. Without an agent run to cancel, the instance alone is cancelled. The person may have approved
     * since the run was read: it still waits for a person then.
     */
    protected function cancelWaitingForPerson(WorkflowInstance $run, string|false $encoded, string $reason): bool
    {
        $marked = WorkflowInstance::query()->whereKey($run->id)->whereIn('status', self::WAITING_PERSON_STATUSES)
            ->update(['context_snapshot' => $encoded, 'updated_at' => now()]);
        if ($marked !== 1) {
            return false;
        }

        $agentRun = AgentRun::query()
            ->where('workflow_instance_id', $run->id)
            ->where(static fn ($query) => $query->whereIn('status', ['awaiting_approval', 'awaiting_apply'])
                ->orWhere(static fn ($failed) => $failed->where('status', 'failed')->whereIn('post_approval_outcome', self::UNSETTLED_STATUSES)))
            ->latest('id')
            ->first();

        if ($agentRun) {
            try {
                app(AgentRunOperationsService::class)->cancel($agentRun, null, $reason);
            } catch (NoLongerPossible) {
                // Decided meanwhile: the run goes on, or it has ended.
                return false;
            }

            return WorkflowInstance::query()->whereKey($run->id)->value('status') === 'cancelled';
        }

        return WorkflowInstance::query()->whereKey($run->id)->whereIn('status', self::WAITING_PERSON_STATUSES)
            ->update(['status' => 'cancelled', 'finished_at' => now(), 'resume_step_id' => null, 'updated_at' => now()]) === 1;
    }

    /**
     * Continue a parent waiting for $childId (a `wait` child of execute_workflow, or a `join` child of start_children
     * whose group the parent's wait_for_children step waits for: matching `__awaiting_children.token`, paused on that
     * step).
     *
     * @return string resumed | completed | failed | not_ready (parent has not paused yet) | ignored
     */
    public function resumeParent(int $childId): string
    {
        $child = WorkflowInstance::query()->find($childId);
        $mode = $child ? data_get($child->context_snapshot, 'trigger.meta.mode') : null;
        if (! $child || ! self::isFinished($child) || ! in_array($mode, ['wait', 'join'], true)) {
            return 'ignored';
        }

        $parentId = (int) data_get($child->context_snapshot, 'trigger.meta.parent_instance_id');
        if ($parentId <= 0) {
            return 'ignored';
        }

        $outcome = DB::transaction(function () use ($parentId, $child, $mode) {
            $parent = WorkflowInstance::query()->lockForUpdate()->find($parentId);
            if (! $parent) {
                return 'ignored';
            }

            // Still running the step that started the child (another worker): try again shortly.
            if (in_array($parent->status, ['pending', 'queued', 'running'], true)) {
                return 'not_ready';
            }

            $snapshot = (array) $parent->context_snapshot;

            // A join child: wake a parent whose wait_for_children step waits for this child's group (it re-reads every
            // child of the group, so one wake-up covers children that finished together).
            if ($mode === 'join') {
                $group = data_get($snapshot, 'vars.' . self::AWAITING_CHILDREN_VAR);
                $token = data_get($child->context_snapshot, 'trigger.meta.group_token');
                if ($parent->status !== self::AWAITING_STATUS || ! is_string($token) || $token === ''
                    || data_get($group, 'token') !== $token
                    || (int) $parent->resume_step_id !== (int) data_get($group, 'step_id')) {
                    return 'ignored';
                }
                $parent->forceFill(['status' => 'waiting', 'finished_at' => null])->save();

                return 'resumed';
            }

            $awaiting = data_get($snapshot, 'vars.' . self::AWAITING_VAR);
            if ($parent->status !== self::AWAITING_STATUS || (int) data_get($awaiting, 'instance_id') !== $child->id) {
                return 'ignored';
            }

            // Paused by the current runner (it records its step): only wake the parent. The execute_workflow step
            // runs again, reads its child and routes its end (plain or error edge); it owns `__awaiting_child`.
            if ((int) data_get($awaiting, 'step_id', 0) > 0) {
                $parent->forceFill(['status' => 'waiting', 'finished_at' => null])->save();

                return 'resumed';
            }

            // A parent paused before the runner re-entered its step: the old path (result written here, a child that
            // did not complete fails the parent).
            $vars = (array) ($snapshot['vars'] ?? []);
            unset($vars[self::AWAITING_VAR]);
            $storePath = (string) data_get($awaiting, 'store_path', 'child');
            Arr::set($vars, $storePath, $this->result($child));
            $snapshot['vars'] = $vars;
            $parent->context_snapshot = $snapshot;

            if ($child->status !== 'completed') {
                $parent->forceFill(['status' => 'failed', 'resume_step_id' => null, 'finished_at' => now()])->save();
                WorkflowInstanceStep::query()->create([
                    'instance_id' => $parent->id,
                    'step_id' => null,
                    'status' => 'failed',
                    'started_at' => now(),
                    'finished_at' => now(),
                    'error_message' => 'sub_workflow_failed: ' . $child->status,
                ]);

                return 'failed';
            }

            if ($parent->resume_step_id === null) {
                // The call was the last step: nothing left to run.
                $parent->forceFill(['status' => 'completed', 'finished_at' => now()])->save();

                return 'completed';
            }

            $parent->forceFill(['status' => 'waiting', 'finished_at' => null])->save();

            return 'resumed';
        });

        if ($outcome === 'resumed') {
            RunWorkflowInstanceJob::dispatch($parentId);
        }

        return $outcome;
    }
}
