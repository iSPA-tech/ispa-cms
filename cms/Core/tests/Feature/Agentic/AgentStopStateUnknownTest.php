<?php

declare(strict_types=1);

use App\Models\User;
use Cms\Core\Jobs\RunWorkflowInstanceJob;
use Cms\Core\Models\Agents\AgentRun;
use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Models\Workflows\WorkflowProject;
use Cms\Core\Models\Workflows\WorkflowStep;
use Cms\Core\Services\Agentic\AgentRunControlService;
use Cms\Core\Tests\Support\WorkflowTestVersions;
use Cms\Core\Workflows\Runtime\Contracts\StepRunner;
use Cms\Core\Workflows\Runtime\StepDefinition;
use Cms\Core\Workflows\Runtime\StepRunnerRegistry;
use Cms\Core\Workflows\Runtime\StepRunResult;
use Cms\Core\Workflows\Runtime\WorkflowContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

/*
 * "Nobody asked to stop" and "the site cannot read whether somebody asked" are two different answers. The second one is
 * an error, never a permission to go on.
 */

uses(Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

/** A step with an effect outside the site: it only counts how often it ran. */
final class StopStateEffectRunner implements StepRunner
{
    public static int $sent = 0;

    public function run(StepDefinition $step, WorkflowContext $context): StepRunResult
    {
        self::$sent++;

        return StepRunResult::success();
    }
}

/** The whole table: SQLite reads the quoted name of a missing column as a text and answers "no" instead of an error. */
function hideStopRequests(): void
{
    $table = (new AgentRun())->getTable();
    Schema::rename($table, $table . '_gone');
}

it('answers no for a run nobody asked to stop, and yes for the other one', function (): void {
    $run = AgentRun::query()->create(['status' => 'running', 'input_goal' => 'Test', 'started_at' => now()]);
    $control = app(AgentRunControlService::class);
    expect($control->shouldStopRun($run))->toBeFalse()
        ->and($control->shouldStopRun(null))->toBeFalse()
        ->and($control->shouldStopWorkflowInstance(null))->toBeFalse();

    $control->requestStop($run);
    expect($control->shouldStopRun($run))->toBeTrue();
});

it('gives no answer when the stop request cannot be read', function (): void {
    $run = AgentRun::query()->create(['status' => 'running', 'input_goal' => 'Test', 'started_at' => now()]);
    hideStopRequests();

    expect(fn () => app(AgentRunControlService::class)->shouldStopRun($run))->toThrow(QueryException::class)
        ->and(fn () => app(AgentRunControlService::class)->shouldStopWorkflowInstance(1))->toThrow(QueryException::class);
});

it('runs no step while the stop request cannot be read, and the run ends with the reason', function (): void {
    Queue::fake();
    StopStateEffectRunner::$sent = 0;
    app(StepRunnerRegistry::class)->register('test_stop_state', new StopStateEffectRunner());
    $project = WorkflowProject::query()->create(['name' => 'Stop state', 'slug' => 'stop-state', 'trigger_event' => 'manual', 'target_entity_type' => User::class, 'is_active' => true]);
    WorkflowStep::query()->create(['project_id' => $project->id, 'step_type' => 'test_stop_state', 'step_code' => 'send', 'step_config' => [], 'position_x' => 1, 'is_start' => true]);
    $instance = WorkflowTestVersions::instance(['project_id' => $project->id, 'target_type' => WorkflowProject::class, 'target_id' => $project->id, 'status' => 'pending']);
    hideStopRequests();

    $job = new RunWorkflowInstanceJob($instance->id);
    try {
        app()->call([$job, 'handle']);
        $this->fail('Expected the job to fail.');
    } catch (QueryException $e) {
        $job->failed($e);
    }

    expect(StopStateEffectRunner::$sent)->toBe(0)
        ->and(WorkflowInstance::query()->findOrFail($instance->id)->status)->toBe('failed');
});
