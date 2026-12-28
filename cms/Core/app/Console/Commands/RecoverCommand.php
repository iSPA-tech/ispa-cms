<?php

declare(strict_types=1);

namespace Cms\Core\Console\Commands;

use Cms\Core\Contracts\Recovery\RecoveryEntry;
use Cms\Core\Contracts\Recovery\RecoveryOutcome;
use Cms\Core\Services\Recovery\RecoveryRegistry;
use Illuminate\Console\Command;
use Throwable;

/**
 * Carries on accepted work whose job or worker was lost. Scheduled every minute; the entries come from the modules
 * ({@see RecoveryEntry}). Rows from before an entry existed are only counted: a person decides about them with --include-old.
 */
class RecoverCommand extends Command
{
    public const NAME = 'cms:recover';

    protected $signature = 'cms:recover
        {--entry= : Only this entry}
        {--dry-run : Only show the counts, change nothing}
        {--limit=50 : Most rows per entry and run}
        {--include-old : Also take up rows from before the recovery existed (needs --entry)}
        {--retry-given-up : Also give rows that ran out of attempts a new round (needs --entry)}';

    protected $description = 'Continue accepted work whose queue job or worker was lost.';

    /** The scheduler starts no process on an idle site. A failed check counts as work. */
    public static function hasWork(): bool
    {
        try {
            return app(RecoveryRegistry::class)->hasWork();
        } catch (Throwable) {
            return true;
        }
    }

    public function handle(RecoveryRegistry $registry): int
    {
        $entries = $registry->all();
        $only = (string) $this->option('entry');
        $limit = max(1, (int) $this->option('limit'));
        if ($only !== '' && ! isset($entries[$only])) {
            $this->error("Unknown entry {$only}. Known: " . (implode(', ', array_keys($entries)) ?: 'none') . '.');

            return self::FAILURE;
        }
        if ($this->option('include-old') && $only === '') {
            $this->error('--include-old needs --entry, because it can deliver old work.');

            return self::FAILURE;
        }

        if ($this->option('retry-given-up') && $only === '') {
            $this->error('--retry-given-up needs --entry.');

            return self::FAILURE;
        }

        $failed = false;
        foreach ($only !== '' ? [$only => $entries[$only]] : $entries as $key => $entry) {
            try {
                $failed = ! ($this->option('dry-run') ? $this->show($key, $entry) : $this->sweep($key, $entry, $limit)) || $failed;
            } catch (Throwable $e) {
                $failed = true;
                report($e);
                $this->error("{$key}: {$e->getMessage()}");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function show(string $key, RecoveryEntry $entry): bool
    {
        $counts = $entry->report();
        $this->line($key . ': ' . implode(', ', array_map(static fn (string $name, int $count): string => "{$name}={$count}", array_keys($counts), $counts)));

        return true;
    }

    /** @return bool false when a row failed */
    private function sweep(string $key, RecoveryEntry $entry, int $limit): bool
    {
        $counts = array_fill_keys(array_column(RecoveryOutcome::cases(), 'value'), 0) + ['failed' => 0];
        if ($this->option('include-old')) {
            $counts = ['adopted' => $entry->adoptOld($limit)] + $counts;
        }
        if ($this->option('retry-given-up')) {
            $counts = ['retried' => $entry->retryGivenUp($limit)] + $counts;
        }
        foreach ($entry->overdue($limit) as $id) {
            try {
                $counts[$entry->recover($id)->value]++;
            } catch (Throwable $e) {
                $counts['failed']++;
                report($e);
            }
        }
        if (array_sum($counts) > 0) {
            $this->line($key . ': ' . implode(', ', array_map(static fn (string $name, int $count): string => "{$name}={$count}", array_keys($counts), $counts)));
        }

        return $counts['failed'] === 0;
    }
}
