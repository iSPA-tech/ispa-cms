<?php

declare(strict_types=1);

namespace Cms\Core\Workflows\Runtime\Contracts;

use Cms\Core\Models\Agents\AgentApproval;
use Cms\Core\Workflows\Runtime\StepDefinition;
use Cms\Core\Workflows\Runtime\StepRunResult;
use Cms\Core\Workflows\Runtime\WorkflowContext;

/**
 * A step whose last act is to ask a person, and that does not run again after the answer. When its worker is lost after
 * the request was stored, its successor pauses the run with this result instead of running the step a second time.
 */
interface FollowsOpenRequest
{
    /** The result of the step that opened $request. It calls no tool and no model. */
    public function pausedFor(StepDefinition $step, WorkflowContext $context, AgentApproval $request): StepRunResult;
}
