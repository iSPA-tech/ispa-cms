<?php

declare(strict_types=1);

namespace Cms\Core\Workflows\Runtime\Runners\Trigger;

use Cms\Core\Workflows\Runtime\Contracts\StepRunner;
use Cms\Core\Workflows\Runtime\StepDefinition;
use Cms\Core\Workflows\Runtime\StepRunResult;
use Cms\Core\Workflows\Runtime\WorkflowContext;

/**
 * "Refuse with a message": the end step of a check before an action (`trigger_pre_action`).
 *
 * The refusal itself is made by PreActionChecker, which stops its in-memory walk at this step and never calls this
 * runner. The runner exists so the step type is a known node; inside a run (which a check never becomes) it only ends
 * the run and refuses nothing.
 *
 * @package Cms\Core\Workflows\Runtime\Runners\Trigger
 * @since   2026.12 (2026-12-07)
 */
class RefuseActionRunner implements StepRunner
{
    public function run(StepDefinition $step, WorkflowContext $context): StepRunResult
    {
        return StepRunResult::success(
            ['terminated' => true, 'status' => 'success', 'refused' => false],
            [['level' => 'info', 'message' => 'Refuse step reached inside a run: nothing was refused.']],
            'terminate',
        );
    }
}
