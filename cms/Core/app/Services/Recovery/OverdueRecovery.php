<?php

declare(strict_types=1);

namespace Cms\Core\Services\Recovery;

use App\Services\Dashboard\AttentionRegistry;
use Closure;
use Cms\Core\Contracts\Recovery\RecoveryEntry;
use Cms\Core\Contracts\Recovery\RecoveryOutcome;
use Cms\Core\Facades\CMSLogger;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Queue\InvalidPayloadException;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Recovery entry for a table whose rows carry `overdue_at` and `recover_attempts` ({@see stamp()}).
 *
 * A row is overdue when it is still open after its time. Each recovery first moves that time (20 minutes, doubled with every
 * attempt), with a write that only one of several sweeps can win, and acts afterwards. After {@see MAX_ATTEMPTS} the row waits
 * for a person. Open rows without a time are from before the recovery: they are only counted until an operator adopts them.
 */
abstract class OverdueRecovery implements RecoveryEntry
{
    public const GRACE_MINUTES = 20;
    /** 20 min grace, then waits of 40, 80, 160, 320 and 640 min: about 21 hours until a person is asked. */
    public const MAX_ATTEMPTS = 5;
    private const RETRY_AFTER_ERROR_MINUTES = 5;

    /** Rows whose work is not finished. The first condition should be the state column of the index. */
    abstract protected function open(): Builder;

    /** Carry out the declared action for a row this sweep has reserved. Jobs are sent with {@see dispatch()}. */
    abstract protected function act(Model $row): RecoveryOutcome;

    /**
     * Values for the statement that makes a row wait for its job. Empty before the migration has run.
     *
     * @return array<string, mixed>
     */
    public static function stamp(string $table): array
    {
        return Schema::hasColumn($table, 'overdue_at') ? ['overdue_at' => now()->addMinutes(static::GRACE_MINUTES), 'recover_attempts' => 0] : [];
    }

    public function hasWork(): bool
    {
        return $this->whenMigrated(fn (): bool => $this->due()->exists(), false);
    }

    public function overdue(int $limit): iterable
    {
        return $this->whenMigrated(fn (): array => $this->due()->orderBy('overdue_at')->limit($limit)->pluck($this->primaryKey())->all(), []);
    }

    public function recover(int|string $id): RecoveryOutcome
    {
        $row = $this->due()->whereKey($id)->first();
        if ($row === null) {
            return RecoveryOutcome::Skipped;
        }
        $before = (int) $row->getAttribute('recover_attempts');
        $attempts = $before + 1;
        $gaveUp = $attempts > static::MAX_ATTEMPTS;
        // The number and the time are conditions of the write: of several sweeps one gets the row.
        $reserved = $this->due()->whereKey($id)->where('recover_attempts', $before)->toBase()
            ->update(['recover_attempts' => $attempts] + ($gaveUp ? [] : ['overdue_at' => now()->addMinutes(static::GRACE_MINUTES * 2 ** $attempts)]));
        if ($reserved !== 1) {
            return RecoveryOutcome::Skipped;
        }
        if ($gaveUp) {
            CMSLogger::warning(['message' => "Recovery {$this->key()}: a row could not be finished after " . static::MAX_ATTEMPTS . ' attempts; a person has to look at it.', 'id' => $id]);

            return RecoveryOutcome::GaveUp;
        }

        // An error in here is an attempt, for example a row that cannot be read any more: it runs out of attempts, too.
        return $this->act($row->refresh());
    }

    public function report(): array
    {
        return $this->whenMigrated(fn (): array => ['overdue' => $this->due()->count(), 'given_up' => $this->givenUp()->count(), 'old' => $this->old()->count()], ['overdue' => 0, 'given_up' => 0, 'old' => 0]);
    }

    public function adoptOld(int $limit): int
    {
        return $this->makeDue(fn (): Builder => $this->old(), $limit);
    }

    public function retryGivenUp(int $limit): int
    {
        return $this->makeDue(fn (): Builder => $this->givenUp(), $limit);
    }

    /** Rows that ran out of attempts and wait for a person. */
    public function givenUp(): Builder
    {
        return $this->open()->where('overdue_at', '<=', now())->where('recover_attempts', '>', static::MAX_ATTEMPTS);
    }

    /**
     * Show the rows of {@see givenUp()} under "My tasks" (texts `text.dashboard.attention.<key>` and `text.my_tasks.hint.<key>`).
     *
     * @param string|Closure $ability see {@see AttentionRegistry::register()}
     * @param Closure(Model): array<string, mixed> $item title, subtitle, params
     */
    public static function showGivenUp(AttentionRegistry $registry, string $key, string|Closure $ability, string $route, Closure $item): void
    {
        $registry->register(
            $key,
            $ability,
            static fn (): int => app(static::class)->report()['given_up'],
            static fn (Authenticatable $user): array => app(static::class)->givenUp()->orderBy('overdue_at')->limit(10)->get()
                ->map(static fn (Model $row): array => $item($row) + ['route' => $route, 'params' => [], 'at' => $row->getAttribute('created_at')?->toIso8601String(), 'at_label' => 'text.my_tasks.at.created'])->all(),
            ['route' => $route, 'tone' => 'danger'],
        );
    }

    /** Send a job for the row. A queue that is down is no attempt of this row; on a sync queue the error comes from the work itself. */
    protected function dispatch(Model $row, object $job): RecoveryOutcome
    {
        try {
            app(Dispatcher::class)->dispatch($job);
        } catch (Throwable $e) {
            if (config('queue.default') !== 'sync' && ! $e instanceof InvalidPayloadException) {
                $this->postpone($row, self::RETRY_AFTER_ERROR_MINUTES);
            }
            throw $e;
        }

        return RecoveryOutcome::Recovered;
    }

    /** Look at the row again later; this look was no attempt. */
    protected function postpone(Model $row, int $minutes): RecoveryOutcome
    {
        $attempts = (int) $row->getAttribute('recover_attempts');
        $this->open()->whereKey($row->getKey())->where('recover_attempts', $attempts)->toBase()
            ->update(['recover_attempts' => max(0, $attempts - 1), 'overdue_at' => now()->addMinutes($minutes)]);

        return RecoveryOutcome::Skipped;
    }

    protected function due(): Builder
    {
        return $this->open()->where('overdue_at', '<=', now())->where('recover_attempts', '<=', static::MAX_ATTEMPTS);
    }

    protected function old(): Builder
    {
        return $this->open()->whereNull('overdue_at');
    }

    /** @param Closure(): Builder $rows */
    private function makeDue(Closure $rows, int $limit): int
    {
        $ids = $rows()->orderBy($this->primaryKey())->limit($limit)->pluck($this->primaryKey())->all();

        return $ids === [] ? 0 : $rows()->whereKey($ids)->toBase()->update(['recover_attempts' => 0, 'overdue_at' => now()]);
    }

    private function primaryKey(): string
    {
        return $this->open()->getModel()->getKeyName();
    }

    /** Code that is live before its migration has run: nothing can be overdue yet. Every other error stays an error. */
    private function whenMigrated(Closure $read, mixed $otherwise): mixed
    {
        try {
            return $read();
        } catch (QueryException $e) {
            if (Schema::hasColumn($this->open()->getModel()->getTable(), 'overdue_at')) {
                throw $e;
            }

            return $otherwise;
        }
    }
}
