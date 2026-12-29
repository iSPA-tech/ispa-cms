<?php

declare(strict_types=1);

namespace Cms\Core\Console\Commands;

use Cms\Core\Models\Agents\AgentApproval;
use Cms\Core\Services\Agentic\EmergencyStop;
use Cms\Core\Services\Agentic\HeldWorkflowRuns;
use Illuminate\Console\Command;

/**
 * Stop everything that acts without a person, look at what is waiting, and let it go on one by one.
 *
 * Usage:
 *   php artisan cms:emergency-stop on|off
 *   php artisan cms:emergency-stop                      state, waiting proposals and held runs
 *   php artisan cms:emergency-stop --continue=12        continue a held run (repeat the option, or `all`)
 *   php artisan cms:emergency-stop --cancel=12          cancel a held run (repeat the option, or `all`)
 *
 * Switching it off starts nothing: see {@see EmergencyStop} and {@see HeldWorkflowRuns}.
 */
class EmergencyStopCommand extends Command
{
    /** Held runs listed by the state output. */
    private const LISTED = 50;

    protected $signature = 'cms:emergency-stop
        {state? : on or off}
        {--continue=* : Id of a held workflow run to continue, or all}
        {--cancel=* : Id of a held workflow run to cancel, or all}';

    protected $description = 'Stop agents, automatic approvals and workflows at once, and release what was held.';

    public function handle(EmergencyStop $stop, HeldWorkflowRuns $held): int
    {
        $state = strtolower((string) $this->argument('state'));
        if (! in_array($state, ['', 'on', 'off'], true)) {
            $this->error('Use on or off.');

            return self::INVALID;
        }

        $continue = (array) $this->option('continue');
        $cancel = (array) $this->option('cancel');
        if ($continue !== [] || $cancel !== []) {
            if ($state !== '') {
                $this->error('Switch the stop and release runs in two commands.');

                return self::INVALID;
            }
            if ($continue !== [] && $stop->active()) {
                $this->error('The emergency stop is on. Switch it off before you continue a run.');

                return self::FAILURE;
            }

            $cancelled = $this->each($held, $cancel, 'cancelled', $held->cancel(...));
            $continued = $this->each($held, $continue, 'continued', $held->continue(...));

            return $cancelled && $continued ? self::SUCCESS : self::FAILURE;
        }

        if ($state !== '') {
            $changed = $stop->set($state === 'on', null, 'command');
            $this->info($changed ? "Emergency stop: {$state}." : "The emergency stop was already {$state}.");
            if ($state === 'off' && $stop->forcedByServer()) {
                $this->warn('AGENTIC_KILL_SWITCH is set on the server: the stop stays on until it is removed.');
            }
        }

        $this->report($stop, $held);

        return self::SUCCESS;
    }

    /**
     * @param list<string>         $ids
     * @param callable(int): bool  $act
     */
    private function each(HeldWorkflowRuns $held, array $ids, string $done, callable $act): bool
    {
        if (in_array('all', $ids, true)) {
            $ids = $held->query()->orderBy('id')->pluck('id')->all();
        }

        $ok = true;
        foreach ($ids as $id) {
            if ($act((int) $id)) {
                $this->line("Run #{$id} {$done}.");
                continue;
            }
            $ok = false;
            $this->error("Run #{$id} is not held by the emergency stop.");
        }

        return $ok;
    }

    private function report(EmergencyStop $stop, HeldWorkflowRuns $held): void
    {
        $this->line('Emergency stop is ' . ($stop->active() ? 'ON' : 'off') . ($stop->forcedByServer() ? ' (AGENTIC_KILL_SWITCH is set).' : '.'));

        $pending = AgentApproval::query()->where('status', 'pending')->count();
        $approved = AgentApproval::query()->where('status', 'approved')->where('apply_outcome', 'awaiting_apply')->count();
        $this->line("Proposals waiting for a person: {$pending} to decide, {$approved} approved and not applied.");

        $count = $held->query()->count();
        $this->line("Workflow runs held: {$count}.");
        foreach ($held->query()->with('project')->orderBy('id')->limit(self::LISTED)->get() as $run) {
            $this->line("  #{$run->id} {$run->project?->name}");
        }
        if ($count > 0) {
            $this->line('Continue one with --continue=ID, cancel one with --cancel=ID. Nothing continues by itself.');
        }
    }
}
