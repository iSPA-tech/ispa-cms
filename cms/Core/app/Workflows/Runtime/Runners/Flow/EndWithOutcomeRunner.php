<?php

declare(strict_types=1);

namespace Cms\Core\Workflows\Runtime\Runners\Flow;

use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Services\Workflow\Triggers\SubWorkflowService;
use Cms\Core\Services\Workflow\Triggers\WorkflowTriggers;
use Cms\Core\Workflows\Expression\TemplateRenderer;
use Cms\Core\Workflows\Runtime\Contracts\StepRunner;
use Cms\Core\Workflows\Runtime\Runners\Util\NodeHelpers;
use Cms\Core\Workflows\Runtime\StepDefinition;
use Cms\Core\Workflows\Runtime\StepRunResult;
use Cms\Core\Workflows\Runtime\WorkflowContext;

/**
 * `end_with_outcome`: the end step of a child run. It records which of the declared outcomes the run ended with.
 *
 * Config: `outcome` (a key from the `outcomes` its `trigger_sub_workflow` start node declares in the run's version)
 * and `output` (name => value, as the editor's name/value rows store it). Each value is a template: text with
 * `{{ expression }}` placeholders is rendered as text, a value that is one placeholder alone keeps the type of what it
 * evaluates to, and plain text stays as typed. It writes `__runtime.outcome` and
 * `__runtime.output` (capped by WorkflowTriggers::capPayload) and has no outputs, so the run ends `completed`; the
 * parent's execute_workflow step then routes by `outcome:<key>`. A key the start node does not declare fails the step
 * with `outcome_unknown: <key>`. Safety class `internal_write`: never retried.
 *
 * @package Cms\Core\Workflows\Runtime\Runners\Flow
 * @since   2026.12 (2026-12-18)
 */
class EndWithOutcomeRunner implements StepRunner
{
    use NodeHelpers;

    public function run(StepDefinition $step, WorkflowContext $context): StepRunResult
    {
        $config = $step->stepConfig;
        $outcome = trim((string) ($config['outcome'] ?? ''));

        $run = WorkflowInstance::query()->find((int) $this->instanceId($context));
        $declared = $run ? SubWorkflowService::declaredOutcomes($run) : [];
        if ($outcome === '' || ! in_array($outcome, $declared, true)) {
            return StepRunResult::failed('outcome_unknown: ' . $outcome);
        }

        $output = [];
        try {
            foreach ((array) ($config['output'] ?? []) as $key => $value) {
                if (! is_string($key) || $key === '') {
                    continue;
                }
                $output[$key] = is_string($value) ? $this->outputValue($value, $context) : $value;
            }
        } catch (\Throwable $e) {
            return StepRunResult::failed('end_with_outcome: ' . $e->getMessage());
        }
        $output = WorkflowTriggers::capPayload($output);

        $context->setRuntime('outcome', $outcome);
        $context->setRuntime('output', $output);

        return StepRunResult::success(['outcome' => $outcome, 'output' => $output], [
            ['level' => 'info', 'message' => "Ended with outcome {$outcome}"],
        ]);
    }

    /**
     * One `output` value: a lone `{{ expression }}` keeps the evaluated value's type, other text is rendered.
     */
    protected function outputValue(string $value, WorkflowContext $context): mixed
    {
        if (preg_match('/^\s*\{\{\s*(.+?)\s*\}\}\s*$/s', $value, $match) === 1 && ! str_contains($match[1], '}}')) {
            return $this->engine()->evaluate($match[1], $context, true);
        }

        return str_contains($value, '{{') ? (new TemplateRenderer($this->engine()))->renderString($value, $context) : $value;
    }
}
