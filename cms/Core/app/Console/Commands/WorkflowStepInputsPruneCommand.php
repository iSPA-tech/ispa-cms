<?php

declare(strict_types=1);

namespace Cms\Core\Console\Commands;

use Cms\Core\Services\Workflow\StepInputs\WorkflowStepInputStore;
use Illuminate\Console\Command;

/**
 * Deletes recorded AI step inputs older than `core.workflow_nodes.ai.settings.record_inputs_keep_days`.
 */
class WorkflowStepInputsPruneCommand extends Command
{
    protected $signature = 'cms:workflow-step-inputs-prune';

    protected $description = 'Delete recorded AI step inputs older than record_inputs_keep_days.';

    public function handle(WorkflowStepInputStore $store): int
    {
        $this->info(sprintf('Deleted %d recorded step input(s).', $store->prune()));

        return self::SUCCESS;
    }
}
