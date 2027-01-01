<?php

declare(strict_types=1);

namespace Cms\Core\Services\Ai\Usage;

use Cms\Core\Contracts\Ai\AiBudgetScopeSource;
use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Services\Ai\AiRuntimeConfigResolver;
use Cms\Core\Services\Workflow\Versioning\RunGraph;
use Illuminate\Support\Facades\Context;

/**
 * Which spending caps a call counts against: the month, the caps of the workflow run that makes the call (the attribution the
 * call log also stores) and the caps of the modules. There is no cap per module in the system, so there is no such scope.
 */
final class AiBudgetScopes
{
    /** Container tag of the {@see AiBudgetScopeSource} implementations. */
    public const TAG = 'cms.ai.budget-scopes';

    public const MONTH = 'month';

    public const WORKFLOW_DAY = 'workflow_day';

    public const WORKFLOW_CHAIN = 'workflow_chain';

    public const WORKFLOW_RUN = 'workflow_run';

    public function __construct(
        private readonly AiUsageLedger $ledger,
        private readonly AiRuntimeConfigResolver $resolver,
    ) {
    }

    /** @return list<string> Every cap that can be enforced. */
    public function caps(): array
    {
        $names = [self::MONTH, self::WORKFLOW_DAY, self::WORKFLOW_CHAIN, self::WORKFLOW_RUN];
        foreach (app()->tagged(self::TAG) as $source) {
            $names[] = $source->cap();
        }

        return $names;
    }

    /** @return list<AiBudgetScope> In the one order in which every process locks them. */
    public function forCall(string $taskKey): array
    {
        $month = $this->ledger->currentMonth();
        $cap = $this->resolver->budget()['monthly_usd'];
        $scopes = [new AiBudgetScope(self::MONTH, self::monthKey($month), $cap > 0 ? $cap : null, $this->ledger->monthSpentUsd($month)), ...$this->workflow()];
        foreach (app()->tagged(self::TAG) as $source) {
            $scopes[] = $source->scopeFor($taskKey);
        }
        $scopes = array_values(array_filter($scopes));
        usort($scopes, static fn (AiBudgetScope $a, AiBudgetScope $b): int => strcmp($a->key, $b->key));

        return $scopes;
    }

    public static function monthKey(string $month): string
    {
        return 'month:' . $month;
    }

    /** The day is the one of the application time zone, as in the workflow's own check. */
    public static function dayKey(int $projectId): string
    {
        return 'wf-day:' . $projectId . ':' . now()->toDateString();
    }

    public static function chainKey(int $rootId): string
    {
        return 'wf-chain:' . $rootId;
    }

    public static function runKey(int $instanceId): string
    {
        return 'wf-run:' . $instanceId;
    }

    /** @return list<AiBudgetScope> */
    private function workflow(): array
    {
        $id = Context::getHidden('workflow_instance_id');
        $run = is_numeric($id) && (int) $id > 0
            ? WorkflowInstance::query()->withTrashed()->find((int) $id, ['id', 'project_id', 'version_id', 'root_instance_id', 'chain_budget_usd', 'usage_cost_usd'])
            : null;
        if ($run === null) {
            return [];
        }

        // The same sources as WorkflowGraphExecutor::budgetStopReason(): the version's setting, else the config default.
        $settings = RunGraph::settingsOf($run->version_id !== null ? (int) $run->version_id : null);
        $perDay = $settings['budget_max_cost_per_day'] ?? config('core.workflow_budget.default_max_cost_per_day');
        $perRun = $settings['budget_max_cost_per_run'] ?? config('core.workflow_budget.default_max_cost_per_run');
        $spent = static fn (\Closure $which): float => (float) WorkflowInstance::query()->withTrashed()->where($which)->sum('usage_cost_usd');

        $scopes = [];
        if (is_numeric($perDay)) {
            $scopes[] = new AiBudgetScope(self::WORKFLOW_DAY, self::dayKey((int) $run->project_id), (float) $perDay,
                $spent(static fn ($q) => $q->where('project_id', $run->project_id)->where('started_at', '>=', now()->startOfDay())));
        }
        if ($run->chain_budget_usd !== null) {
            $root = (int) ($run->root_instance_id ?? $run->id);
            $scopes[] = new AiBudgetScope(self::WORKFLOW_CHAIN, self::chainKey($root), (float) $run->chain_budget_usd,
                $spent(static fn ($q) => $q->whereKey($root)->orWhere('root_instance_id', $root)));
        }
        if (is_numeric($perRun)) {
            $scopes[] = new AiBudgetScope(self::WORKFLOW_RUN, self::runKey((int) $run->id), (float) $perRun, (float) $run->usage_cost_usd);
        }

        return $scopes;
    }
}
