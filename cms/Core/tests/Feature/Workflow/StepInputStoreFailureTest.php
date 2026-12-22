<?php

namespace Cms\Core\Tests\Feature\Workflow;

use Cms\Core\Models\Workflows\WorkflowInstanceStep;
use Cms\Core\Models\Workflows\WorkflowProject;
use Cms\Core\Services\Workflow\StepInputs\WorkflowStepInputStore;
use Cms\Core\Tests\Feature\Workflow\Concerns\BuildsWorkflowRuntimeTables;
use Cms\Core\Tests\TestCase;
use Cms\Core\Workflows\Runtime\Contracts\StepRunner;
use Cms\Core\Workflows\Runtime\StepDefinition;
use Cms\Core\Workflows\Runtime\StepRunnerRegistry;
use Cms\Core\Workflows\Runtime\StepRunResult;
use Cms\Core\Workflows\Runtime\WorkflowContext;
use Cms\Core\Workflows\Runtime\WorkflowGraphExecutor;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Keeping a step's recorded inputs is best effort: when the store fails, the error is reported and the executed step
 * and the run go on as if nothing had been stored.
 */
class StepInputStoreFailureTest extends TestCase
{
    use BuildsWorkflowRuntimeTables;

    public function test_a_failing_input_store_does_not_fail_the_step_or_the_run(): void
    {
        Http::preventStrayRequests();
        Exceptions::fake();
        $this->createWorkflowRuntimeTables();
        app(StepRunnerRegistry::class)->register('test_recording', new RecordingInputsRunner());
        app()->instance(WorkflowStepInputStore::class, new class {
            public function store(): never
            {
                throw new RuntimeException('step input store is down');
            }
        });

        $project = WorkflowProject::create(['name' => 'Inputs store down']);
        $first = $this->makeStep($project, 'test_recording', 'first', 1);
        $second = $this->makeStep($project, 'test_recording', 'second', 2);
        $this->connect($project, $first, $second);

        $instance = \Cms\Core\Tests\Support\WorkflowTestVersions::instance(['project_id' => $project->id, 'status' => 'pending']);
        app(WorkflowGraphExecutor::class)->execute($instance->id);
        $instance = $instance->fresh();

        $this->assertSame('completed', $instance->status);
        foreach ([$first, $second] as $step) {
            $row = WorkflowInstanceStep::where('instance_id', $instance->id)->where('step_id', $step->id)->first();
            $this->assertSame('success', $row?->status);
            $this->assertSame(['text' => 'ok'], data_get($row->result_data, 'result.payload'));
        }
        Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'step input store is down');
    }
}

/** A step that succeeds and asks for its inputs to be kept. */
class RecordingInputsRunner implements StepRunner
{
    public function run(StepDefinition $step, WorkflowContext $context): StepRunResult
    {
        return StepRunResult::success(['text' => 'ok'])->withRecordedInputs(['untrusted' => ['draft' => 'x'], 'prompt_sha256' => 'h']);
    }
}
