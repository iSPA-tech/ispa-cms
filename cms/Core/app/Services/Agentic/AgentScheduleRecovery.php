<?php

declare(strict_types=1);

namespace Cms\Core\Services\Agentic;

use Cms\Core\Contracts\Recovery\RecoveryAction;
use Cms\Core\Contracts\Recovery\RecoveryOutcome;
use Cms\Core\Jobs\RunAgentScheduleJob;
use Cms\Core\Models\Agents\AgentSchedule;
use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Services\Recovery\OverdueRecovery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Recovery of agent schedules that stayed `running` because their job was lost (`cms:recover`). The job is sent again under
 * the same run key, which can start one workflow run only, so the agent never runs twice. A run that exists has its own
 * recovery: here it is only waited for, and its result is written to the schedule when that did not happen.
 */
final class AgentScheduleRecovery extends OverdueRecovery
{
    public const KEY = 'core.agent-schedule';
    private const WAIT_FOR_RUN_MINUTES = 60;

    public function __construct(private readonly AgentScheduleService $schedules, private readonly AgentScheduleRuntimeSyncService $sync)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function states(): array
    {
        return ['running' => RecoveryAction::DispatchAgain];
    }

    protected function open(): Builder
    {
        return AgentSchedule::query()->where('status', 'running');
    }

    /** @param AgentSchedule $row */
    protected function act(Model $row): RecoveryOutcome
    {
        $run = $row->run_key !== null
            ? $this->schedules->startedInstance($row, $row->run_key)
            // From before the run key: any run of its wrapper that is still open belongs to it.
            : ($row->workflow_project_id === null ? null : WorkflowInstance::query()->where('project_id', $row->workflow_project_id)->whereNull('finished_at')->latest('id')->first());
        if ($run !== null && ! $run->trashed() && ! $this->sync->isWorkflowTerminal($run)) {
            return $this->postpone($row, self::WAIT_FOR_RUN_MINUTES);
        }
        if ($run === null && $row->run_key !== null) {
            // With the time of the first request: a run missed by an emergency stop is not made up for, its schedule gets its next time.
            return $this->dispatch($row, new RunAgentScheduleJob($row->id, $row->run_steady_state ?? 'active', $row->run_key, AgentScheduleService::askedAt($row->run_key)));
        }

        return DB::transaction(function () use ($row, $run): RecoveryOutcome {
            $current = AgentSchedule::query()->whereKey($row->id)->lockForUpdate()->first();
            if ($current === null || $current->status !== 'running' || $current->run_key !== $row->run_key) {
                return RecoveryOutcome::Skipped;
            }
            if ($run !== null && ! $run->trashed()) {
                $this->sync->syncFromWorkflowInstance($run);
            } else {
                // Nobody knows whether this run took place, so the agent is not started for it. A schedule that was due goes
                // on with its next time; one that was started by hand may have been paused before, and stays paused.
                $due = $current->next_run_at?->isPast() === true && $current->run_steady_state !== 'paused';
                $current->fill(['status' => $due ? 'active' : 'paused', 'last_outcome' => 'failed', 'last_error' => 'The job of this run was lost.']
                    + ($due ? ['next_run_at' => now()->addMinutes(max(1, (int) $current->cadence_minutes))] : []))->save();
            }

            return RecoveryOutcome::Recovered;
        });
    }
}
