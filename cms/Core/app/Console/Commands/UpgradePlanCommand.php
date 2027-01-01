<?php

declare(strict_types=1);

namespace Cms\Core\Console\Commands;

use Cms\Core\Services\Modules\Install\UpgradePlanInput;
use Cms\Core\Services\Modules\Install\UpgradePlanner;
use Cms\Core\Services\Platform\PlatformHubException;
use Illuminate\Console\Command;

/**
 * Show how this site gets to the newest Core and modules, in order, and what stands in the way of the rest.
 *
 * Reads only: it starts no update. The updates themselves are pressed in the admin (or `./ispa upgrade`), and each of
 * them checks the site again when it runs. `--check` answers whether a plan made earlier is still about this site.
 *
 * Exit 0: everything can be updated (or already is). Exit 1: something can not; the reasons are printed. Exit 2: the
 * hub did not answer, or the plan given to `--check` is out of date.
 */
final class UpgradePlanCommand extends Command
{
    protected $signature = 'cms:upgrade-plan
        {--json : Print the plan as JSON}
        {--refresh : Ask the hub now instead of using its answer of the last minutes}
        {--check= : Only tell whether the plan with this fingerprint is still about this site}';

    protected $description = 'Show which updates bring this site to the newest versions, in which order, and what blocks the rest. Changes nothing.';

    public function handle(UpgradePlanInput $input, UpgradePlanner $planner): int
    {
        $installed = $input->installed();
        if (is_string($this->option('check'))) {
            $current = UpgradePlanner::fingerprint($installed);
            $same = hash_equals($current, trim($this->option('check')));
            $this->line($same ? "The plan {$current} is still about this site." : "This site changed since that plan (now {$current}). Plan again.");

            return $same ? self::SUCCESS : 2;
        }

        try {
            $plan = $planner->plan($installed, $input->offered((bool) $this->option('refresh')));
        } catch (PlatformHubException $e) {
            $this->error('The platform hub can not be read, so there is nothing to plan with: ' . $e->getMessage());

            return 2;
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($plan + ['notes' => self::notes($plan)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $plan['complete'] ? self::SUCCESS : self::FAILURE;
        }

        $this->line("iSPA CMS {$plan['core']['from']}, plan {$plan['fingerprint']}");
        if ($plan['steps'] === []) {
            $this->line($plan['complete'] ? 'Everything is up to date.' : 'No update can be installed now.');
        }
        foreach ($plan['steps'] as $i => $step) {
            $what = $step['module'] === 'Core' ? 'iSPA CMS' : $step['module'];
            $this->line(sprintf('%2d. %s %s -> %s', $i + 1, $what, $step['from'] ?? '?', $step['to'])
                . (($step['before_core'] ?? false) ? '  (before iSPA CMS: the version here does not work with the new one)' : '')
                . (($step['irreversible'] ?? false) ? '  (its database change can not be undone; keep the backup)' : '')
                . (($step['unchecked'] ?? false) ? '  (the hub does not say which Core it carries; it is checked after the download)' : ''));
        }
        foreach (self::sentences($plan) as $sentence) {
            $this->warn($sentence);
        }
        foreach (self::notes($plan) as $note) {
            $this->line('- ' . $note);
        }

        return $plan['complete'] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * What can not be updated, and why, one sentence each.
     *
     * @param array<string, mixed> $plan
     *
     * @return list<string>
     */
    public static function sentences(array $plan): array
    {
        $out = [];
        foreach ($plan['core']['refused_by'] as $row) {
            $out[] = "iSPA CMS {$plan['core']['to']} can not be installed yet: {$row['module']} {$row['version']} does not work with it, and no version that does can be installed now.";
        }
        foreach ($plan['cycles'] as $group) {
            $out[] = implode(' and ', $group) . ' wait for each other. Only their publisher can solve this.';
        }
        $cyclic = array_merge([], ...$plan['cycles']);
        foreach ($plan['blocked'] as $row) {
            if (in_array($row['module'], $cyclic, true)) {
                continue;
            }
            foreach ($row['reasons'] as $reason) {
                $found = trim($reason['module'] . ' ' . $reason['found']);
                $out[] = "{$row['module']} {$row['to']} can not be installed yet: " . match ($reason['reason']) {
                    UpgradePlanner::MISSING => "it needs {$reason['module']}, which is not on this site.",
                    UpgradePlanner::DISABLED => "it needs {$reason['module']}, which is turned off.",
                    UpgradePlanner::VERSION => "it needs {$reason['module']} {$reason['constraint']} and this site has " . ($reason['found'] ?? 'an unknown version') . '.',
                    UpgradePlanner::API => "it was written for another generation of {$reason['module']} than {$found}.",
                    UpgradePlanner::DEPENDENT => "{$found} uses it and does not work with this version. Update {$reason['module']} first.",
                    UpgradePlanner::PHP => "it needs PHP {$reason['constraint']} and this site runs {$reason['found']}.",
                    UpgradePlanner::CORE_RANGE => 'its package does not say which Core it needs, so this site would keep running the copy it came with. Only its publisher can solve this.',
                    default => 'it comes with the deploy of this site, not from the hub.',
                };
            }
        }

        return $out;
    }

    /**
     * What to know before the first step.
     *
     * @param array<string, mixed> $plan
     *
     * @return list<string>
     */
    public static function notes(array $plan): array
    {
        if ($plan['steps'] === []) {
            return [];
        }
        $core = in_array('Core', array_column($plan['steps'], 'module'), true);

        return array_values(array_filter([
            'Each update takes a database backup first and checks this site again; run them in this order, one at a time.',
            $core ? 'The site shows its maintenance page while the files of iSPA CMS are replaced and the database is updated. A module closes it only when its migration needs that.' : 'The site stays open, except while a migration needs it closed.',
            'Queue workers restart by themselves after an update; a worker that no supervisor starts again has to be started by hand.',
            in_array(true, array_column($plan['steps'], 'irreversible'), true) ? 'At least one step can not be undone with the old files alone: going back needs the backup taken before it.' : null,
            $core ? 'After iSPA CMS is updated, plan again: the hub may offer more to the new version.' : null,
        ]));
    }
}
