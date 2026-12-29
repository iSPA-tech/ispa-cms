<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

namespace Cms\Core\Services\Agentic;

use Cms\Core\Jobs\RunWorkflowInstanceJob;
use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Services\Workflow\Guard\WorkflowAudit;
use Cms\Core\Services\Workflow\Triggers\SubWorkflowService;
use Cms\Core\Workflows\Runtime\WorkflowGraphExecutor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Workflow runs the {@see EmergencyStop} held: before their next step while it was on, or before they started again when
 * they had waited in the queue until it was over.
 *
 * A held run is `waiting` without a due time and carries `vars.__runtime.held_by` in its snapshot. No job moves it, not
 * even after the stop is switched off: hundreds of runs could have been about to publish or send. A person continues or
 * cancels each one (`cms:emergency-stop --continue=ID|all`, `--cancel=ID|all`); both are audited.
 */
class HeldWorkflowRuns
{
    /** Key below `vars.__runtime` of the run's snapshot. */
    public const RUNTIME_KEY = 'held_by';

    public function __construct(
        protected EmergencyStop $emergencyStop,
        protected SubWorkflowService $runs,
        protected AgentScheduleRuntimeSyncService $schedules,
    ) {
    }

    public static function isHeld(WorkflowInstance $run): bool
    {
        return data_get($run->context_snapshot, 'vars.__runtime.' . self::RUNTIME_KEY) === EmergencyStop::OUTCOME;
    }

    /**
     * @param array<string, mixed> $snapshot Context snapshot of a run
     * @return array<string, mixed> The same snapshot, marked as held
     */
    public static function mark(array $snapshot): array
    {
        Arr::set($snapshot, 'vars.__runtime.' . self::RUNTIME_KEY, EmergencyStop::OUTCOME);

        return $snapshot;
    }

    /**
     * Hold a run nobody is working on that was due while the stop was on. False when that is not so (any more).
     */
    public function hold(int $runId): bool
    {
        return DB::transaction(function () use ($runId): bool {
            $run = WorkflowInstance::query()->whereKey($runId)->whereIn('status', WorkflowGraphExecutor::CLAIMABLE_STATUSES)->lockForUpdate()->first();
            if ($run === null || self::isHeld($run) || ! $this->emergencyStop->heldBack($run->resume_at)) {
                return false;
            }
            $run->context_snapshot = self::mark((array) $run->context_snapshot);

            return $run->forceFill(['status' => 'waiting', 'resume_at' => null])->save();
        });
    }

    /**
     * @return Builder<WorkflowInstance>
     */
    public function query(): Builder
    {
        return WorkflowInstance::query()
            ->where('status', 'waiting')
            ->where('context_snapshot->vars->__runtime->' . self::RUNTIME_KEY, EmergencyStop::OUTCOME);
    }

    /**
     * Let a held run go on from the step it was held before. False when it is not held (any more), or the stop is on.
     */
    public function continue(int $runId): bool
    {
        if ($this->emergencyStop->active()) {
            return false;
        }

        $released = DB::transaction(function () use ($runId): bool {
            $run = $this->query()->whereKey($runId)->lockForUpdate()->first();
            if ($run === null) {
                return false;
            }
            $snapshot = (array) $run->context_snapshot;
            Arr::forget($snapshot, 'vars.__runtime.' . self::RUNTIME_KEY);
            $run->context_snapshot = $snapshot;
            $run->setAttribute('resume_at', now());

            return $run->save();
        });
        if ($released) {
            $this->audit($runId, 'continued');
            RunWorkflowInstanceJob::dispatch($runId);
        }

        return $released;
    }

    /**
     * Cancel a held run and its open children. False when it is not held (any more).
     */
    public function cancel(int $runId): bool
    {
        $run = $this->query()->whereKey($runId)->first();
        if ($run === null || ! $this->runs->cancelWithChildren($run, EmergencyStop::OUTCOME)) {
            return false;
        }
        $this->audit($runId, 'cancelled');
        // The cancel writes past the model events, and an agent schedule waits for the end of its run.
        $this->schedules->syncFromWorkflowInstance($run->fresh());

        return true;
    }

    private function audit(int $runId, string $decision): void
    {
        WorkflowAudit::log(EmergencyStop::AUDIT_RELEASED, ['decision' => $decision], WorkflowInstance::class, $runId);
    }
}
