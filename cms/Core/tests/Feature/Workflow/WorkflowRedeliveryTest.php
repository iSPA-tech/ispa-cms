<?php

declare(strict_types=1);

namespace Cms\Core\Tests\Feature\Workflow;

use Cms\Core\Jobs\RunWorkflowInstanceJob;
use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Models\Workflows\WorkflowProject;
use Cms\Core\Tests\Feature\Workflow\Concerns\BuildsWorkflowRuntimeTables;
use Cms\Core\Tests\Support\WorkflowTestVersions;
use Cms\Core\Tests\TestCase;
use Cms\Core\Workflows\Runtime\Contracts\StepRunner;
use Cms\Core\Workflows\Runtime\StepDefinition;
use Cms\Core\Workflows\Runtime\StepRunnerRegistry;
use Cms\Core\Workflows\Runtime\StepRunResult;
use Cms\Core\Workflows\Runtime\WorkflowContext;
use Cms\Core\Workflows\Runtime\WorkflowGraphExecutor;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;

/**
 * A queue that delivers the job of a long run a second time must not end the run another process still executes, and
 * a run that was ended while it ran must not start its next step.
 */
class WorkflowRedeliveryTest extends TestCase
{
    use BuildsWorkflowRuntimeTables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createWorkflowRuntimeTables();
    }

    public function test_a_second_delivery_leaves_a_live_run_alone(): void
    {
        $instance = $this->makeInstance('running');

        $this->travel(5)->minutes();
        (new RunWorkflowInstanceJob($instance->id))->failed(new MaxAttemptsExceededException());

        $this->assertSame('running', $instance->fresh()->status);
        $this->assertSame(0, $instance->steps()->count());
    }

    public function test_a_second_delivery_leaves_a_run_that_waits_for_its_next_job_alone(): void
    {
        foreach (['pending', 'waiting', 'awaiting_approval', 'awaiting_child', 'cancelling'] as $status) {
            $instance = $this->makeInstance($status);
            (new RunWorkflowInstanceJob($instance->id))->failed(new MaxAttemptsExceededException());
            $this->assertSame($status, $instance->fresh()->status);
        }
    }

    public function test_a_second_delivery_ends_a_run_past_the_job_timeout(): void
    {
        $instance = $this->makeInstance('running');

        $this->travel(16)->minutes();
        (new RunWorkflowInstanceJob($instance->id))->failed(new MaxAttemptsExceededException());

        $this->assertSame('failed', $instance->fresh()->status);
    }

    public function test_the_executing_job_still_fails_its_own_run(): void
    {
        foreach ([new TimeoutExceededException(), new \RuntimeException('broken')] as $error) {
            $instance = $this->makeInstance('running');
            (new RunWorkflowInstanceJob($instance->id))->failed($error);
            $this->assertSame('failed', $instance->fresh()->status);
        }
    }

    public function test_a_run_ended_during_a_step_does_not_start_the_next_step(): void
    {
        $runner = new class implements StepRunner {
            /** @var list<string> */
            public array $ran = [];

            public function run(StepDefinition $step, WorkflowContext $context): StepRunResult
            {
                $this->ran[] = (string) $step->stepCode;
                WorkflowInstance::query()->whereKey($context->getVarPath('__runtime.instance_id'))
                    ->update(['status' => 'failed', 'resume_step_id' => null, 'finished_at' => now()]);

                return StepRunResult::success();
            }
        };
        app(StepRunnerRegistry::class)->register('test_ended_meanwhile', $runner);
        $project = WorkflowProject::create(['name' => 'Ended', 'is_active' => true]);
        $first = $this->makeStep($project, 'test_ended_meanwhile', 'first', 0);
        $this->connect($project, $first, $this->makeStep($project, 'test_ended_meanwhile', 'second', 1));
        $instance = WorkflowTestVersions::instance(['project_id' => $project->id, 'status' => 'pending']);

        app(WorkflowGraphExecutor::class)->execute($instance->id, true);

        $this->assertSame(['first'], $runner->ran);
        $this->assertSame('failed', $instance->fresh()->status);
    }

    private function makeInstance(string $status): WorkflowInstance
    {
        return WorkflowInstance::query()->create(['project_id' => null, 'status' => $status]);
    }
}
