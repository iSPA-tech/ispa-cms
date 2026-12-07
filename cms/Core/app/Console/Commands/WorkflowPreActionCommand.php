<?php

declare(strict_types=1);

namespace Cms\Core\Console\Commands;

use Cms\Core\Services\Workflow\PreAction\PreActionSwitch;
use Illuminate\Console\Command;

/**
 * Way out of a workflow rule that refuses actions it should not, for someone with shell access to the server:
 * `cms:workflow-pre-action off` turns every check that runs before a record is saved or deleted off at once (every
 * action goes through, no rule is evaluated); `on` turns them back on; without an argument it prints the state.
 * The rules themselves are left as they are. While `WORKFLOW_PRE_ACTION_OFF=true` is set in the environment, `on`
 * only clears the setting: the server switch keeps the checks off.
 *
 * @package Cms\Core\Console\Commands
 * @since   2026.12 (2026-12-07)
 */
class WorkflowPreActionCommand extends Command
{
    protected $signature = 'cms:workflow-pre-action {state? : off (stop every check) or on (check again)}';

    protected $description = 'Turn the workflow checks that run before a record is saved or deleted off or on for the whole site.';

    public function handle(PreActionSwitch $switch): int
    {
        $state = strtolower((string) $this->argument('state'));

        if ($state === '') {
            $this->line('Checks before an action are ' . ($switch->off() ? 'OFF' : 'on')
                . ($switch->forcedOff() ? ' (WORKFLOW_PRE_ACTION_OFF or WORKFLOW_PAUSED_ALL is set).' : '.'));

            return self::SUCCESS;
        }
        if (! in_array($state, ['on', 'off'], true)) {
            $this->error('Use off or on.');

            return self::INVALID;
        }

        $changed = $switch->set($state === 'off', null, 'command');
        $this->info($changed ? "Checks before an action: {$state}." : "Checks before an action were already {$state}.");
        $this->line('Web servers that share the workflow cache store follow at once; a server with its own cache stops refusing on its next request and drops its listeners within five minutes.');
        if ($state === 'on' && $switch->forcedOff()) {
            $this->warn('The server switch (WORKFLOW_PRE_ACTION_OFF or WORKFLOW_PAUSED_ALL) is set: the checks stay off until it is removed.');
        }

        return self::SUCCESS;
    }
}
