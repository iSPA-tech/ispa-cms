<?php

declare(strict_types=1);

use Carbon\Carbon;
use Cms\Core\Console\Commands\WorkflowRunScheduledCommand;
use Cms\Core\Jobs\RunWorkflowInstanceJob;
use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Models\Workflows\WorkflowProject;
use Cms\Core\Models\Workflows\WorkflowStep;
use Cms\Core\Services\Workflow\Guard\WorkflowGlobalPause;
use Cms\Core\Tests\Support\WorkflowTestVersions;
use Cms\Core\Workflows\Runtime\Contracts\StepRunner;
use Cms\Core\Workflows\Runtime\StepDefinition;
use Cms\Core\Workflows\Runtime\StepRunnerRegistry;
use Cms\Core\Workflows\Runtime\StepRunResult;
use Cms\Core\Workflows\Runtime\WorkflowContext;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * A run whose queue message was lost (Redis down after the save, a cleared queue) is queued again by the minute command
 * once it is overdue. A run that is not due, or whose due time is unknown, is left alone.
 */

uses(Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    DB::statement('PRAGMA defer_foreign_keys = ON');
    config(['core.workflow_schedule.enabled' => true, 'core.workflow_schedule.overdue_minutes' => 5]);
    $this->travelTo(Carbon::parse('2026-12-27 08:00:00', 'UTC'));

    $this->runner = new class implements StepRunner {
        public int $calls = 0;

        public ?int $delay = null;

        public function run(StepDefinition $step, WorkflowContext $context): StepRunResult
        {
            $this->calls++;

            return $this->delay === null ? StepRunResult::success() : StepRunResult::rescheduled($this->delay);
        }
    };
    app(StepRunnerRegistry::class)->register('test_overdue', $this->runner);

    $command = app(WorkflowRunScheduledCommand::class);
    if (! isset(Artisan::all()[$command->getName()])) {
        app(ConsoleKernel::class)->registerCommand($command);
    }
});

function overdueRun(string $status, array $project = [], int $steps = 1): WorkflowInstance
{
    $model = WorkflowProject::query()->forceCreate($project + [
        'name' => 'Overdue', 'slug' => 'overdue-' . Str::lower(Str::random(6)), 'trigger_event' => 'manual',
        'target_entity_type' => 'none', 'is_active' => true,
    ]);
    $previous = null;
    for ($i = 0; $i < $steps; $i++) {
        $step = WorkflowStep::create(['project_id' => $model->id, 'step_type' => 'test_overdue', 'step_code' => 's' . $i, 'step_config' => [], 'position_x' => $i]);
        if ($previous) {
            \Cms\Core\Models\Workflows\WorkflowConnection::create(['project_id' => $model->id, 'from_step_id' => $previous->id, 'to_step_id' => $step->id]);
        }
        $previous = $step;
    }

    return WorkflowTestVersions::instance(['project_id' => $model->id, 'target_type' => WorkflowProject::class, 'status' => $status]);
}

function overduePass(): void
{
    test()->artisan('cms:workflow-run-scheduled')->assertSuccessful();
}

it('queues an overdue run once and completes it once', function (string $status) {
    $run = overdueRun($status);

    overduePass();
    Queue::assertNothingPushed();

    $this->travel(6)->minutes();
    expect(WorkflowRunScheduledCommand::hasWork())->toBeTrue();
    overduePass();
    Queue::assertPushed(RunWorkflowInstanceJob::class, 1);

    // The next minute does not queue it again, even when the queue's own uniqueness lock is gone.
    Cache::flush();
    $this->travel(1)->minutes();
    overduePass();
    Queue::assertPushed(RunWorkflowInstanceJob::class, 1);

    // The lost message turns up after all: the claim lets one of the two jobs run.
    app()->call([new RunWorkflowInstanceJob($run->id), 'handle']);
    app()->call([new RunWorkflowInstanceJob($run->id), 'handle']);
    expect($run->fresh()->status)->toBe('completed')->and($this->runner->calls)->toBe(1);
})->with(['pending', 'queued', 'waiting', 'applied']);

it('does not cut a long delay short', function () {
    $this->runner->delay = 86400;
    $run = overdueRun('pending', steps: 2);
    app()->call([new RunWorkflowInstanceJob($run->id), 'handle']);
    expect($run->fresh()->status)->toBe('waiting')
        ->and($run->fresh()->resume_at->utc()->toDateTimeString())->toBe('2026-12-28 08:00:00');
    Queue::assertPushed(RunWorkflowInstanceJob::class, 1);
    Cache::flush();

    // Neither the sweep nor a late second copy of an earlier job wakes it before its time.
    $this->travel(12)->hours();
    overduePass();
    app()->call([new RunWorkflowInstanceJob($run->id), 'handle']);
    Queue::assertPushed(RunWorkflowInstanceJob::class, 1);
    expect($run->fresh()->status)->toBe('waiting')->and($this->runner->calls)->toBe(1);

    $this->travel(12)->hours();
    $this->travel(6)->minutes();
    overduePass();
    Queue::assertPushed(RunWorkflowInstanceJob::class, 2);
});

it('leaves a run whose due time is unknown alone', function () {
    $run = overdueRun('waiting');
    DB::table('workflow_instances')->where('id', $run->id)->update(['resume_at' => null]);

    $this->travel(3)->days();
    overduePass();

    Queue::assertNothingPushed();
});

it('queues nothing for a project that is held or while all workflows are paused', function () {
    overdueRun('waiting', ['is_active' => false, 'paused_reason' => 'breaker:runs_per_hour']);
    $this->travel(1)->hours();
    overduePass();
    Queue::assertNothingPushed();

    overdueRun('waiting');
    $this->travel(1)->hours();
    $this->mock(WorkflowGlobalPause::class)->shouldReceive('active')->andReturn(true);
    overduePass();
    Queue::assertNothingPushed();
});
