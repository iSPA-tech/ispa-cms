<?php

declare(strict_types=1);

namespace Cms\Core\Console\Commands;

use Cms\Core\Services\Updates\SiteUpdateRecovery;
use Illuminate\Console\Command;

/**
 * Shows where the update of this site stands and carries on one that stopped.
 *
 * Works while the site is closed and the admin is out of reach: the update gate always lets it through. Without an
 * option it only reports, so it is safe to run first.
 */
class UpdateRecoverCommand extends Command
{
    public const NAME = 'cms:update-recover';

    protected $signature = 'cms:update-recover
        {--auto : Carry on an update whose process died; never touches one that waits for a decision (the scheduler runs this)}
        {--retry : Try a held update again from the step it stopped at}
        {--reopen : Open the site with the version before, although migrations of the new one ran}';

    protected $description = 'Show an unfinished update of this site, and carry it on or go back.';

    public function handle(SiteUpdateRecovery $recovery): int
    {
        if ($this->option('retry') && $this->option('reopen')) {
            $this->components->error('Choose either --retry or --reopen.');

            return self::INVALID;
        }
        $state = match (true) {
            (bool) $this->option('retry') => $recovery->retry(),
            (bool) $this->option('reopen') => $recovery->reopen(),
            (bool) $this->option('auto') => $recovery->auto(),
            default => null,
        };
        $facts = $recovery->state();
        if ($facts['state'] === SiteUpdateRecovery::NONE) {
            $this->components->info($state === null ? 'No update of this site is unfinished.' : 'The update is finished; the site is open.');

            return self::SUCCESS;
        }

        $this->components->twoColumnDetail('Update', trim($facts['kind'] . ' ' . $facts['name'] . ' ' . ($facts['from'] ?? '?') . ' → ' . ($facts['to'] ?? '?')));
        $this->components->twoColumnDetail('State', $facts['state']);
        $this->components->twoColumnDetail('Step', (string) $facts['phase']);
        $this->components->twoColumnDetail('Site', $facts['closed'] ? 'closed' : 'open');
        $this->components->twoColumnDetail('Attempts', (string) $facts['attempts']);
        foreach (['code' => 'Reason', 'migration' => 'Migration', 'error' => 'Error'] as $key => $label) {
            if ($facts[$key] !== null && $facts[$key] !== '') {
                $this->components->twoColumnDetail($label, (string) $facts[$key]);
            }
        }
        match ($facts['state']) {
            SiteUpdateRecovery::HELD => $this->components->warn("The site stays closed until you decide:\n  php artisan cms:update-recover --retry    try again from this step\n  php artisan cms:update-recover --reopen   open the site with the version before"),
            SiteUpdateRecovery::INTERRUPTED => $this->components->warn('Its process is gone. The scheduler carries it on within a minute, or run: php artisan cms:update-recover --auto'),
            default => $this->components->info('An updater is at work; wait for it.'),
        };

        return $state !== null && $facts['state'] === SiteUpdateRecovery::HELD ? self::FAILURE : self::SUCCESS;
    }
}
