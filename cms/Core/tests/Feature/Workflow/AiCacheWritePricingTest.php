<?php

namespace Cms\Core\Tests\Feature\Workflow;

use Cms\Core\Models\Workflows\WorkflowInstanceStep;
use Cms\Core\Models\Workflows\WorkflowProject;
use Cms\Core\Services\Ai\Usage\AiUsageLedger;
use Cms\Core\Services\Ai\Usage\AiUsageTokens;
use Cms\Core\Tests\Feature\Workflow\Concerns\BuildsWorkflowRuntimeTables;
use Cms\Core\Tests\TestCase;
use Cms\Core\Workflows\Runtime\Contracts\StepRunner;
use Cms\Core\Workflows\Runtime\Runners\Ai\AiUsageMeter;
use Cms\Core\Workflows\Runtime\StepDefinition;
use Cms\Core\Workflows\Runtime\StepRunnerRegistry;
use Cms\Core\Workflows\Runtime\StepRunResult;
use Cms\Core\Workflows\Runtime\WorkflowContext;
use Cms\Core\Workflows\Runtime\WorkflowGraphExecutor;
use Illuminate\Support\Facades\Http;

/**
 * Anthropic prompt-cache writes (`usage.cache_creation_input_tokens`) are billed at 1.25x the base input price and
 * cache reads at the cached rate. The whole chain is checked on one fixture response, with no AI call:
 * provider usage JSON -> AiUsageTokens::fromResponse -> AiUsageLedger cost -> AiUsageMeter step usage -> run budget cap.
 *
 * Fixture: input 1,000, cache_creation 10,000, cache_read 50,000, output 500 on claude-sonnet-5-5
 * (configured price: input 2.00, cached 0.10, output 10.00 USD per 1M tokens):
 *   cost = (1000 x 2.00 + 10000 x 2.00 x 1.25 + 50000 x 0.10 + 500 x 10.00) / 1,000,000
 *        = (2000 + 25000 + 5000 + 5000) / 1,000,000 = 0.037 USD
 * (pricing the cache writes at 1.0x input gave 0.032 USD).
 */
class AiCacheWritePricingTest extends TestCase
{
    use BuildsWorkflowRuntimeTables;

    public const MODEL = 'claude-sonnet-5-5';

    public const EXPECTED_USD = 0.037;

    /** @return array<string, mixed> */
    public static function fixtureResponse(): array
    {
        return [
            'model' => self::MODEL,
            'content' => [['type' => 'text', 'text' => 'ok']],
            'usage' => [
                'input_tokens' => 1000,
                'cache_creation_input_tokens' => 10000,
                'cache_read_input_tokens' => 50000,
                'output_tokens' => 500,
            ],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        // The configured list price of the model, stated here so the expected USD does not drift with the config file.
        config()->set('core.ai_usage.pricing', [
            self::MODEL => ['input_per_1m_usd' => 2.00, 'cached_input_per_1m_usd' => 0.10, 'output_per_1m_usd' => 10.00],
        ]);
    }

    public function test_from_response_carries_cache_writes_separately(): void
    {
        $tokens = AiUsageTokens::fromResponse(self::fixtureResponse());

        // `input` keeps its meaning (every non-cache-read input token); `cacheWrite` is the share of it written to the cache.
        $this->assertSame(11000, $tokens->input);
        $this->assertSame(10000, $tokens->cacheWrite);
        $this->assertSame(50000, $tokens->cached);
        $this->assertSame(500, $tokens->output);
    }

    public function test_ledger_prices_cache_writes_at_125_percent_of_input(): void
    {
        $ledger = app(AiUsageLedger::class);
        $response = self::fixtureResponse();

        $this->assertEqualsWithDelta(self::EXPECTED_USD, $ledger->responseCostUsd(self::MODEL, $response, AiUsageTokens::fromResponse($response)), 0.0000001);
    }

    public function test_a_price_config_multiplier_overrides_the_default(): void
    {
        config()->set('core.ai_usage.pricing', [
            self::MODEL => ['input_per_1m_usd' => 2.00, 'cached_input_per_1m_usd' => 0.10, 'output_per_1m_usd' => 10.00, 'cache_write_multiplier' => 2.0],
        ]);
        $response = self::fixtureResponse();

        // 2000 + 10000 x 2.00 x 2.0 + 5000 + 5000 = 52000 -> 0.052 USD.
        $this->assertEqualsWithDelta(0.052, app(AiUsageLedger::class)->responseCostUsd(self::MODEL, $response, AiUsageTokens::fromResponse($response)), 0.0000001);
    }

    public function test_meter_reports_the_corrected_step_cost_and_keeps_tokens_in(): void
    {
        $meter = new AiUsageMeter('workflow_ai_prompt');
        $meter->addResponse('anthropic', self::MODEL, self::fixtureResponse());
        $usage = $meter->usage();

        $this->assertEqualsWithDelta(self::EXPECTED_USD, $usage['cost_usd'], 0.0000001);
        // tokens_in unchanged: input + cache writes + cache reads.
        $this->assertSame(61000, $usage['tokens_in']);
        $this->assertSame(500, $usage['tokens_out']);
    }

    public function test_the_run_cost_cap_sees_the_corrected_cache_write_cost(): void
    {
        $this->createWorkflowRuntimeTables();
        (require base_path('cms/Core/database/migrations/2026_11_24_000011_add_budget_and_usage_to_workflows.php'))->up();
        (require base_path('cms/Core/database/migrations/2026_12_18_000100_add_run_attribution_to_workflow_instances_and_ai_call_logs.php'))->up();
        (require base_path('cms/Core/database/migrations/2026_12_18_000200_add_day_and_chain_budgets_to_workflows.php'))->up();
        config()->set('core.workflow_budget.default_max_cost_per_run', null);
        config()->set('core.workflow_budget.default_max_runs_per_day', null);
        config()->set('core.workflow_budget.default_max_cost_per_day', null);
        config()->set('core.workflow_budget.ai_spend_step_types', ['test_ai_metered']);
        app(StepRunnerRegistry::class)->register('test_ai_metered', new MeteredFixtureAiRunner());

        // Cap 0.040: after the first step (0.037) the next step's 0.005 estimate passes the cap.
        // At the old 1.0x price (0.032 + 0.005 = 0.037) the run would have gone on.
        $project = WorkflowProject::create(['name' => 'Cache write cost']);
        $project->budget_max_cost_per_run = 0.04;
        $project->save();
        $first = $this->makeStep($project, 'test_ai_metered', 'first', 1);
        $second = $this->makeStep($project, 'test_ai_metered', 'second', 2, ['limits' => ['usd_per_call' => 0.005]]);
        $this->connect($project, $first, $second);

        $instance = \Cms\Core\Tests\Support\WorkflowTestVersions::instance(['project_id' => $project->id, 'status' => 'pending']);
        app(WorkflowGraphExecutor::class)->execute($instance->id);
        $instance = $instance->fresh();

        $this->assertEqualsWithDelta(self::EXPECTED_USD, (float) $instance->usage_cost_usd, 0.000001);
        $this->assertSame('budget_exceeded', $instance->status);
        $this->assertStringContainsString(
            'budget_exceeded: run spent 0.037000 USD, next AI step may add 0.005000, cap is 0.040000',
            (string) WorkflowInstanceStep::where('instance_id', $instance->id)->whereNull('step_id')->value('error_message')
        );
    }
}

/** An AI step that meters the fixture Anthropic response through AiUsageMeter, as AI nodes do. */
class MeteredFixtureAiRunner implements StepRunner
{
    public function run(StepDefinition $step, WorkflowContext $context): StepRunResult
    {
        $meter = new AiUsageMeter('test');
        $meter->addResponse('anthropic', AiCacheWritePricingTest::MODEL, AiCacheWritePricingTest::fixtureResponse());

        return StepRunResult::success(['text' => 'ok'])->withUsage($meter->usage());
    }
}
