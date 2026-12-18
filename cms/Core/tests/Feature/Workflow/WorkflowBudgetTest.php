<?php

namespace Cms\Core\Tests\Feature\Workflow;

use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Models\Workflows\WorkflowInstanceStep;
use Cms\Core\Models\Workflows\WorkflowProject;
use Cms\Core\Tests\Feature\Workflow\Concerns\BuildsWorkflowRuntimeTables;
use Cms\Core\Tests\TestCase;
use Cms\Core\Workflows\Runtime\Contracts\StepRunner;
use Cms\Core\Workflows\Runtime\StepDefinition;
use Cms\Core\Workflows\Runtime\StepRunnerRegistry;
use Cms\Core\Workflows\Runtime\StepRunResult;
use Cms\Core\Workflows\Runtime\WorkflowContext;
use Cms\Core\Workflows\Runtime\WorkflowGraphExecutor;

/**
 * Usage is summed onto the run and budget caps stop a run before an ai_spend step would pass them.
 */
class WorkflowBudgetTest extends TestCase
{
    use BuildsWorkflowRuntimeTables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createWorkflowRuntimeTables();
        (require base_path('cms/Core/database/migrations/2026_11_24_000011_add_budget_and_usage_to_workflows.php'))->up();
        (require base_path('cms/Core/database/migrations/2026_12_18_000100_add_run_attribution_to_workflow_instances_and_ai_call_logs.php'))->up();
        (require base_path('cms/Core/database/migrations/2026_12_18_000200_add_day_and_chain_budgets_to_workflows.php'))->up();

        config()->set('core.workflow_budget.ai_spend_step_types', ['test_ai']);
        config()->set('core.workflow_budget.default_max_cost_per_run', null);
        config()->set('core.workflow_budget.default_max_runs_per_day', null);
        config()->set('core.workflow_budget.default_max_cost_per_day', null);

        app(StepRunnerRegistry::class)->register('test_ai', new BudgetAiRunner());
        app(StepRunnerRegistry::class)->register('test_ai_flaky', new PaidFlakyAiRunner());
        config()->set('core.workflow_budget.ai_spend_step_types', ['test_ai', 'test_ai_flaky']);
        PaidFlakyAiRunner::$attempts = 0;
    }

    /** Final review F1: every paid attempt of a retried step counts, and the cap is checked before each re-attempt. */
    public function test_every_retried_attempt_counts_and_the_cap_stops_the_next_attempt(): void
    {
        $project = WorkflowProject::create(['name' => 'Retry spend']);
        $project->budget_max_cost_per_run = 1.00;
        $project->save();
        // Each attempt fails after a paid call of 0.40. Before attempt 3: 0.80 spent + 0.30 estimate > 1.00.
        $only = $this->makeStep($project, 'test_ai_flaky', 'only', 1, [
            'cost' => 0.40,
            'retry' => ['max' => 3, 'backoffSeconds' => [0, 0]],
            'limits' => ['usd_per_call' => 0.30],
        ]);

        $instance = $this->runProject($project);

        $this->assertSame(2, PaidFlakyAiRunner::$attempts);
        $this->assertSame('budget_exceeded', $instance->status);
        $this->assertEqualsWithDelta(0.80, (float) $instance->usage_cost_usd, 0.000001);
        $this->assertEqualsWithDelta(0.80, (float) data_get($instance->context_snapshot, 'vars.__runtime.usage.cost_usd'), 0.000001);
        $this->assertStringContainsString(
            'budget_exceeded: run spent 0.800000 USD, next AI step may add 0.300000, cap is 1.000000',
            $this->stopMessage($instance)
        );
        $this->assertSame('failed', WorkflowInstanceStep::where('instance_id', $instance->id)->where('step_id', $only->id)->value('status'));
    }

    /** Final review F1: a failed paid attempt followed by a success is counted once each, never twice. */
    public function test_a_failed_attempt_and_the_successful_retry_are_each_counted_once(): void
    {
        $project = WorkflowProject::create(['name' => 'Retry success']);
        $this->makeStep($project, 'test_ai_flaky', 'only', 1, [
            'cost' => 0.40,
            'success_cost' => 0.10,
            'succeed_on' => 2,
            'retry' => ['max' => 3, 'backoffSeconds' => [0, 0]],
        ]);

        $instance = $this->runProject($project);

        $this->assertSame(2, PaidFlakyAiRunner::$attempts);
        $this->assertSame('completed', $instance->status);
        $this->assertEqualsWithDelta(0.50, (float) $instance->usage_cost_usd, 0.000001);
        $this->assertEqualsWithDelta(0.50, (float) data_get($instance->context_snapshot, 'vars.__runtime.usage.cost_usd'), 0.000001);
    }

    /** Final review F1: a retry queued with a backoff records the failed attempt's usage before it reschedules. */
    public function test_a_queued_retry_records_the_failed_attempt_before_rescheduling(): void
    {
        \Illuminate\Support\Facades\Queue::fake();

        $project = WorkflowProject::create(['name' => 'Queued retry spend']);
        $this->makeStep($project, 'test_ai_flaky', 'only', 1, [
            'cost' => 0.40,
            'retry' => ['max' => 3, 'backoffSeconds' => [5, 5]],
        ]);
        $instance = \Cms\Core\Tests\Support\WorkflowTestVersions::instance(['project_id' => $project->id, 'status' => 'pending']);

        app(WorkflowGraphExecutor::class)->execute($instance->id, true);
        $instance = $instance->fresh();

        $this->assertSame('waiting', $instance->status);
        $this->assertEqualsWithDelta(0.40, (float) $instance->usage_cost_usd, 0.000001);
    }

    /** Final review F3: deleting a run does not loosen the daily cap. */
    public function test_a_soft_deleted_run_still_counts_against_the_daily_cap(): void
    {
        $project = WorkflowProject::create(['name' => 'Deleted run']);
        $project->forceFill(['budget_max_cost_per_day' => 1.00])->save();
        $this->makeStep($project, 'test_ai', 'only', 1, ['cost' => 0.01, 'limits' => ['usd_per_call' => 0.10]]);

        \Cms\Core\Tests\Support\WorkflowTestVersions::instance(['project_id' => $project->id, 'status' => 'completed', 'started_at' => now()])->forceFill(['usage_cost_usd' => 0.95])->save();
        WorkflowInstance::query()->where('project_id', $project->id)->first()->delete();

        $this->assertSame('budget_exceeded', $this->runProject($project)->status);
    }

    public function test_usage_of_steps_is_summed_onto_the_instance_and_the_step_record(): void
    {
        $project = WorkflowProject::create(['name' => 'Usage']);
        $first = $this->makeStep($project, 'test_ai', 'first', 1, ['cost' => 0.02, 'tokens_in' => 100, 'tokens_out' => 40]);
        $second = $this->makeStep($project, 'test_ai', 'second', 2, ['cost' => 0.03, 'tokens_in' => 50, 'tokens_out' => 10]);
        $this->connect($project, $first, $second);

        $instance = $this->runProject($project);

        $this->assertSame('completed', $instance->status);
        $this->assertSame(150, (int) $instance->usage_tokens_in);
        $this->assertSame(50, (int) $instance->usage_tokens_out);
        $this->assertEqualsWithDelta(0.05, (float) $instance->usage_cost_usd, 0.000001);
        $this->assertEqualsWithDelta(0.05, (float) data_get($instance->context_snapshot, 'vars.__runtime.usage.cost_usd'), 0.000001);

        $stepRow = WorkflowInstanceStep::where('instance_id', $instance->id)->where('step_id', $second->id)->first();
        $this->assertEqualsWithDelta(0.03, (float) data_get($stepRow->result_data, 'usage.cost_usd'), 0.000001);
    }

    public function test_run_stops_before_the_ai_step_that_would_pass_the_cost_cap(): void
    {
        $project = WorkflowProject::create(['name' => 'Cost cap']);
        $project->budget_max_cost_per_run = 0.05;
        $project->save();

        $first = $this->makeStep($project, 'test_ai', 'first', 1, ['cost' => 0.04]);
        $second = $this->makeStep($project, 'test_ai', 'second', 2, ['cost' => 0.01, 'limits' => ['usd_per_call' => 0.02]]);
        $this->connect($project, $first, $second);

        $instance = $this->runProject($project);

        $this->assertSame('budget_exceeded', $instance->status);
        $this->assertSame(0, WorkflowInstanceStep::where('instance_id', $instance->id)->where('step_id', $second->id)->count());
    }

    public function test_config_default_cost_cap_applies_when_the_project_has_none(): void
    {
        config()->set('core.workflow_budget.default_max_cost_per_run', 0.01);

        $project = WorkflowProject::create(['name' => 'Default cap']);
        $first = $this->makeStep($project, 'test_ai', 'first', 1, ['cost' => 0.01]);
        $second = $this->makeStep($project, 'test_ai', 'second', 2, ['cost' => 0.01]);
        $this->connect($project, $first, $second);

        $instance = $this->runProject($project);

        $this->assertSame('budget_exceeded', $instance->status);
        $this->assertSame(1, WorkflowInstanceStep::where('instance_id', $instance->id)->where('step_id', $first->id)->count());
        $this->assertSame(0, WorkflowInstanceStep::where('instance_id', $instance->id)->where('step_id', $second->id)->count());
    }

    public function test_missing_usage_on_a_paid_step_stops_the_next_ai_step_when_a_cost_cap_is_set(): void
    {
        $project = WorkflowProject::create(['name' => 'Unknown usage']);
        $project->budget_max_cost_per_run = 5;
        $project->save();

        $first = $this->makeStep($project, 'test_ai', 'first', 1, ['report' => false]);
        $second = $this->makeStep($project, 'test_ai', 'second', 2, ['cost' => 0.01]);
        $this->connect($project, $first, $second);

        $instance = $this->runProject($project);

        $this->assertSame('budget_exceeded', $instance->status);
        $this->assertSame(1, (int) $instance->usage_unknown_calls);
        $this->assertSame(0, WorkflowInstanceStep::where('instance_id', $instance->id)->where('step_id', $second->id)->count());
    }

    public function test_missing_usage_does_not_stop_a_run_without_a_cost_cap(): void
    {
        $project = WorkflowProject::create(['name' => 'No cap']);
        $first = $this->makeStep($project, 'test_ai', 'first', 1, ['report' => false]);
        $second = $this->makeStep($project, 'test_ai', 'second', 2, ['cost' => 0.01]);
        $this->connect($project, $first, $second);

        $this->assertSame('completed', $this->runProject($project)->status);
    }

    public function test_runs_per_day_cap_stops_a_run_before_its_ai_step(): void
    {
        $project = WorkflowProject::create(['name' => 'Daily cap']);
        $project->budget_max_runs_per_day = 1;
        $project->save();
        $this->makeStep($project, 'test_ai', 'only', 1, ['cost' => 0.01]);

        \Cms\Core\Tests\Support\WorkflowTestVersions::instance(['project_id' => $project->id, 'status' => 'completed', 'started_at' => now()]);

        $instance = $this->runProject($project);

        $this->assertSame('budget_exceeded', $instance->status);
    }

    public function test_an_approval_in_jev_mode_is_budget_checked_like_an_ai_step_and_other_modes_are_not(): void
    {
        // The runner is replaced so the test needs no approval tables; the safety comes from the node definition.
        app(StepRunnerRegistry::class)->register('approval', new BudgetAiRunner());

        foreach (['jev' => 'budget_exceeded', 'human' => 'completed'] as $mode => $expected) {
            $project = WorkflowProject::create(['name' => 'Approval ' . $mode]);
            $project->budget_max_runs_per_day = 1;
            $project->save();
            $this->makeStep($project, 'approval', 'approve', 1, ['mode' => $mode]);
            \Cms\Core\Tests\Support\WorkflowTestVersions::instance(['project_id' => $project->id, 'status' => 'completed', 'started_at' => now()]);

            $this->assertSame($expected, $this->runProject($project)->status, "mode {$mode}");
        }
    }

    /** Review finding 26: with a cost cap, an AI step that declares no `limits.usd_per_call` is not assumed free. */
    public function test_a_step_without_a_per_call_estimate_uses_the_default_estimate_against_the_cap(): void
    {
        config()->set('core.workflow_budget.default_usd_per_call', 0.02);

        $project = WorkflowProject::create(['name' => 'Default estimate']);
        $project->budget_max_cost_per_run = 0.05;
        $project->save();

        $first = $this->makeStep($project, 'test_ai', 'first', 1, ['cost' => 0.04]);
        $second = $this->makeStep($project, 'test_ai', 'second', 2, ['cost' => 0.04]);
        $this->connect($project, $first, $second);

        $instance = $this->runProject($project);

        $this->assertSame('budget_exceeded', $instance->status);
        $this->assertSame(0, WorkflowInstanceStep::where('instance_id', $instance->id)->where('step_id', $second->id)->count());
    }

    public function test_daily_cost_cap_stops_the_run_when_the_project_spent_it_today(): void
    {
        $project = WorkflowProject::create(['name' => 'Daily cost cap']);
        $project->forceFill(['budget_max_cost_per_day' => 1.00])->save();
        $only = $this->makeStep($project, 'test_ai', 'only', 1, ['cost' => 0.01, 'limits' => ['usd_per_call' => 0.10]]);

        \Cms\Core\Tests\Support\WorkflowTestVersions::instance(['project_id' => $project->id, 'status' => 'completed', 'started_at' => now()])->forceFill(['usage_cost_usd' => 0.95])->save();

        $instance = $this->runProject($project);

        $this->assertSame('budget_exceeded', $instance->status);
        $this->assertSame(0, WorkflowInstanceStep::where('instance_id', $instance->id)->where('step_id', $only->id)->count());
        $this->assertStringContainsString(
            'budget_exceeded: project spent 0.950000 USD today, next AI step may add 0.100000, daily cap is 1.000000',
            $this->stopMessage($instance)
        );
    }

    public function test_runs_from_yesterday_do_not_count_against_the_daily_cap(): void
    {
        $project = WorkflowProject::create(['name' => 'Yesterday']);
        $project->forceFill(['budget_max_cost_per_day' => 1.00])->save();
        $this->makeStep($project, 'test_ai', 'only', 1, ['cost' => 0.01, 'limits' => ['usd_per_call' => 0.10]]);

        \Cms\Core\Tests\Support\WorkflowTestVersions::instance(['project_id' => $project->id, 'status' => 'completed', 'started_at' => now()->subDay()->startOfDay()->addHour()])->forceFill(['usage_cost_usd' => 0.95])->save();

        $this->assertSame('completed', $this->runProject($project)->status);
    }

    public function test_config_default_daily_cap_applies_when_the_version_has_none(): void
    {
        config()->set('core.workflow_budget.default_max_cost_per_day', 1.00);

        $project = WorkflowProject::create(['name' => 'Default daily cap']);
        $this->makeStep($project, 'test_ai', 'only', 1, ['cost' => 0.01, 'limits' => ['usd_per_call' => 0.10]]);
        \Cms\Core\Tests\Support\WorkflowTestVersions::instance(['project_id' => $project->id, 'status' => 'completed', 'started_at' => now()])->forceFill(['usage_cost_usd' => 0.95])->save();

        $this->assertSame('budget_exceeded', $this->runProject($project)->status);
    }

    public function test_chain_cap_counts_child_runs(): void
    {
        $project = WorkflowProject::create(['name' => 'Chain root']);
        $only = $this->makeStep($project, 'test_ai', 'only', 1, ['cost' => 0.01, 'limits' => ['usd_per_call' => 0.10]]);
        $root = \Cms\Core\Tests\Support\WorkflowTestVersions::instance(['project_id' => $project->id, 'status' => 'pending', 'chain_budget_usd' => 1.00]);

        $childProject = WorkflowProject::create(['name' => 'Chain child']);
        WorkflowInstance::query()->forceCreate(['project_id' => $childProject->id, 'root_instance_id' => $root->id, 'status' => 'completed', 'usage_cost_usd' => 0.95]);
        // An unrelated run of another chain does not count.
        WorkflowInstance::query()->forceCreate(['project_id' => $childProject->id, 'status' => 'completed', 'usage_cost_usd' => 50]);

        app(WorkflowGraphExecutor::class)->execute($root->id);
        $root = $root->fresh();

        $this->assertSame('budget_exceeded', $root->status);
        $this->assertSame(0, WorkflowInstanceStep::where('instance_id', $root->id)->where('step_id', $only->id)->count());
        // 0.95 counted once: neither the root nor the executor rolls a child's cost into its parent.
        $this->assertStringContainsString(
            'budget_exceeded: run chain spent 0.950000 USD, next AI step may add 0.100000, chain cap is 1.000000',
            $this->stopMessage($root)
        );
    }

    public function test_chain_cap_lets_a_run_under_it_continue(): void
    {
        $project = WorkflowProject::create(['name' => 'Chain under cap']);
        $this->makeStep($project, 'test_ai', 'only', 1, ['cost' => 0.01, 'limits' => ['usd_per_call' => 0.10]]);
        $root = \Cms\Core\Tests\Support\WorkflowTestVersions::instance(['project_id' => $project->id, 'status' => 'pending', 'chain_budget_usd' => 1.00]);
        WorkflowInstance::query()->forceCreate(['project_id' => $project->id, 'root_instance_id' => $root->id, 'status' => 'completed', 'usage_cost_usd' => 0.50]);

        app(WorkflowGraphExecutor::class)->execute($root->id);

        $this->assertSame('completed', $root->fresh()->status);
    }

    public function test_unknown_cost_in_a_child_stops_the_chain(): void
    {
        $project = WorkflowProject::create(['name' => 'Chain unknown']);
        $only = $this->makeStep($project, 'test_ai', 'only', 1, ['cost' => 0.01, 'limits' => ['usd_per_call' => 0.10]]);
        $root = \Cms\Core\Tests\Support\WorkflowTestVersions::instance(['project_id' => $project->id, 'status' => 'pending', 'chain_budget_usd' => 1.00]);
        WorkflowInstance::query()->forceCreate(['project_id' => $project->id, 'root_instance_id' => $root->id, 'status' => 'failed', 'usage_unknown_calls' => 1]);

        app(WorkflowGraphExecutor::class)->execute($root->id);
        $root = $root->fresh();

        $this->assertSame('budget_exceeded', $root->status);
        $this->assertSame(0, WorkflowInstanceStep::where('instance_id', $root->id)->where('step_id', $only->id)->count());
        $this->assertStringContainsString(
            'budget_exceeded: a run in this chain reported no cost, so spend against the chain cap of 1 USD is unknown',
            $this->stopMessage($root)
        );
    }

    /** The reason the executor wrote when it stopped the run. */
    protected function stopMessage(WorkflowInstance $instance): string
    {
        return (string) WorkflowInstanceStep::where('instance_id', $instance->id)->whereNull('step_id')->value('error_message');
    }

    protected function runProject(WorkflowProject $project): WorkflowInstance
    {
        $instance = \Cms\Core\Tests\Support\WorkflowTestVersions::instance(['project_id' => $project->id, 'status' => 'pending']);
        app(WorkflowGraphExecutor::class)->execute($instance->id);

        return $instance->fresh();
    }
}

/** Fails after a paid call each attempt; succeeds on attempt `succeed_on` when set. Retry-safe like an AI call. */
class PaidFlakyAiRunner implements \Cms\Core\Workflows\Runtime\Contracts\IdempotentStepRunner
{
    public static int $attempts = 0;

    public function run(StepDefinition $step, WorkflowContext $context): StepRunResult
    {
        $cfg = $step->stepConfig;
        self::$attempts++;
        $succeeds = isset($cfg['succeed_on']) && self::$attempts >= (int) $cfg['succeed_on'];
        $result = $succeeds ? StepRunResult::success(['text' => 'ok']) : StepRunResult::failed('provider error');

        return $result->withUsage([
            'task_key' => 'test',
            'provider' => 'fake',
            'model' => 'fake-1',
            'cost_usd' => $succeeds ? ($cfg['success_cost'] ?? 0) : $cfg['cost'],
        ]);
    }
}

class BudgetAiRunner implements StepRunner
{
    public function run(StepDefinition $step, WorkflowContext $context): StepRunResult
    {
        $cfg = $step->stepConfig;
        $result = StepRunResult::success(['text' => 'ok']);

        if (($cfg['report'] ?? true) === false) {
            return $result;
        }

        return $result->withUsage([
            'task_key' => 'test',
            'provider' => 'fake',
            'model' => 'fake-1',
            'tokens_in' => $cfg['tokens_in'] ?? 0,
            'tokens_out' => $cfg['tokens_out'] ?? 0,
            'cost_usd' => $cfg['cost'] ?? 0,
        ]);
    }
}
