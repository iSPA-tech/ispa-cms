<?php

/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

namespace Cms\Core\Jobs;

use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Cms\Core\Models\Agents\AgentSchedule;
use Cms\Core\Services\Agentic\AgentScheduleService;

/**
 * Queued job that triggers the execution of a scheduled agent run.
 *
 * Dispatched by the scheduler when an AgentSchedule is due to run, and by the admin's manual run. Delegates to
 * AgentScheduleService, which starts one workflow run per queued job, and records any error on the schedule model
 * before re-throwing.
 * On job failure (after retries are exhausted) it transitions the schedule back to a
 * steady state (active or paused) and advances the next_run_at timestamp based on the
 * schedule's configured cadence_minutes.
 *
 * @see \Cms\Core\Models\Agents\AgentSchedule
 * @see \Cms\Core\Services\Agentic\AgentScheduleService
 * @package Cms\Core\Jobs
 * @author  iSPA Team
 * @since   8.0.0 (2026-03-17)
 */
class RunAgentScheduleJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Safe to retry: every attempt finds the run the first one started. */
    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 30, 60];

    /** The job only starts the run; RunWorkflowInstanceJob executes it. Stays below the queue's retry_after (90 s). */
    public int $timeout = 60;

    /**
     * Names this queued run, so a second delivery of the job does not start a second workflow run. Null in jobs queued
     * before the property existed: those use the queue's own job id, which a redelivery keeps too.
     */
    protected ?string $runKey = null;

    /** When the run was asked for (Unix time). Null in jobs queued before the property existed. */
    protected ?int $askedAt = null;

    /**
     * Create a new job instance.
     *
     * @param int    $scheduleId              Primary key of the AgentSchedule to execute
     * @param string $steadyStateAfterTerminal Status to set after the run completes ('active' or 'paused')
     * @param string|null $runKey              Key of the queued run (AgentSchedule::$run_key); a job sent again carries the same one
     * @param CarbonInterface|null $askedAt    When the run was asked for, for a job that is sent again; null: now
     */
    public function __construct(
        protected int $scheduleId,
        protected string $steadyStateAfterTerminal = 'active',
        ?string $runKey = null,
        ?CarbonInterface $askedAt = null,
    )
    {
        $this->runKey = $runKey ?? (string) Str::uuid();
        $this->askedAt = ($askedAt ?? now())->getTimestamp();
    }

    /**
     * Return the ID of the agent schedule this job will run.
     *
     * @return int AgentSchedule primary key
     */
    public function agentScheduleId(): int
    {
        return $this->scheduleId;
    }

    /**
     * Return the steady state the schedule should transition to after the run terminates.
     *
     * @return string Either 'active' or 'paused'
     */
    public function steadyStateAfterTerminal(): string
    {
        return $this->steadyStateAfterTerminal;
    }

    /**
     * Execute the job.
     *
     * Loads the schedule and delegates execution to AgentScheduleService. Records any
     * thrown exception on the schedule model before re-throwing.
     *
     * @param AgentScheduleService $scheduleService Agent schedule execution service
     * @return void
     */
    public function handle(AgentScheduleService $scheduleService): void
    {
        $schedule = AgentSchedule::query()->find($this->scheduleId);
        // A job that was delayed until another run was queued has nothing to do any more.
        if (! $schedule || ! $scheduleService->isCurrentRun($schedule, $this->runKey())) {
            return;
        }

        try {
            $scheduleService->execute($schedule, $this->steadyStateAfterTerminal, $this->runKey(), $this->askedAt === null ? null : Carbon::createFromTimestamp($this->askedAt));
        } catch (\Throwable $e) {
            $schedule->fill([
                'last_error' => $e->getMessage(),
            ])->save();

            Log::error('RunAgentScheduleJob failed', [
                'schedule_id' => $this->scheduleId,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Handle a job failure.
     *
     * Transitions the schedule from 'running' back to its steady state and advances
     * next_run_at based on cadence_minutes when the schedule is not paused. When this job already started a workflow
     * run, that run settles the schedule when it ends; only a run that never started is failed here.
     *
     * @param \Throwable $e The exception that caused the failure
     * @return void
     */
    public function failed(\Throwable $e): void
    {
        $schedule = AgentSchedule::query()->find($this->scheduleId);
        $service = app(AgentScheduleService::class);
        if (! $schedule || $schedule->status !== 'running' || ! $service->isCurrentRun($schedule, $this->runKey())) {
            return;
        }

        $instance = $service->startedInstance($schedule, $this->runKey());
        if ($instance) {
            if ($instance->status === 'pending') {
                (new RunWorkflowInstanceJob($instance->id))->failed($e);
            }

            return;
        }

        $schedule->fill([
            'status' => $this->steadyStateAfterTerminal === 'paused' ? 'paused' : 'active',
            'last_run_at' => now(),
            'last_outcome' => 'failed',
            'last_error' => $e->getMessage(),
            'next_run_at' => $this->steadyStateAfterTerminal === 'paused'
                ? $schedule->next_run_at
                : now()->addMinutes(max(1, (int) $schedule->cadence_minutes)),
        ])->save();
    }

    protected function runKey(): ?string
    {
        return $this->runKey ?? $this->job?->uuid();
    }
}
