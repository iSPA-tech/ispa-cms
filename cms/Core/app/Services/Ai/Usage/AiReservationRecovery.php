<?php

declare(strict_types=1);

namespace Cms\Core\Services\Ai\Usage;

use Cms\Core\Constants\CoreTableConstant;
use Cms\Core\Contracts\Recovery\RecoveryAction;
use Cms\Core\Contracts\Recovery\RecoveryEntry;
use Cms\Core\Contracts\Recovery\RecoveryOutcome;
use Cms\Core\Facades\CMSLogger;
use Cms\Core\Services\Execution\DatabaseClock;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AI calls without a known cost (`cms:recover`). A reservation whose worker is gone becomes uncertain. An uncertain call past its
 * deadline is reported to a person again: no provider can be asked, so nothing here gives money back or books it.
 */
final class AiReservationRecovery implements RecoveryEntry
{
    public const KEY = 'core.ai_reservations';

    public function __construct(private readonly AiBudgetReservations $reservations)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function states(): array
    {
        return [AiBudgetReservations::RESERVED => RecoveryAction::Unknown, AiBudgetReservations::UNCERTAIN => RecoveryAction::Unknown];
    }

    public function hasWork(): bool
    {
        return $this->migrated() && $this->expired()->exists();
    }

    public function overdue(int $limit): iterable
    {
        return $this->migrated() ? $this->expired()->orderBy('expires_at')->limit($limit)->pluck('id')->all() : [];
    }

    public function recover(int|string $id): RecoveryOutcome
    {
        if ($this->reservations->expire((int) $id)) {
            return RecoveryOutcome::Recovered;
        }
        $next = DatabaseClock::in(DB::connection(), AiBudgetReservations::deadlineDays() * 86400);
        if ($this->expired()->where('id', $id)->where('state', AiBudgetReservations::UNCERTAIN)->update(['expires_at' => $next]) === 0) {
            return RecoveryOutcome::Skipped;
        }
        if (Cache::add('core:ai_reservations:reported', true, now()->addDay())) {
            $open = $this->uncertain();
            CMSLogger::warning(['message' => sprintf(
                '%d AI calls worth up to %.2f USD still have no known cost. They count against the budget until a person settles or releases them (php artisan cms:ai-reservations list).',
                (clone $open)->count(),
                (float) $open->sum('reserved_usd'),
            )]);
        }

        return RecoveryOutcome::GaveUp;
    }

    public function report(): array
    {
        if (! $this->migrated()) {
            return ['worker_lost' => 0, 'uncertain' => 0];
        }

        return [
            'worker_lost' => $this->expired()->where('state', AiBudgetReservations::RESERVED)->count(),
            'uncertain' => $this->uncertain()->count(),
        ];
    }

    /** Calls from before the reservations have no state and were never counted as uncertain. */
    public function adoptOld(int $limit): int
    {
        return 0;
    }

    public function retryGivenUp(int $limit): int
    {
        return 0;
    }

    private function expired(): Builder
    {
        return DB::table(CoreTableConstant::AI_CALL_LOGS)
            ->where(static fn ($q) => $q->where('state', AiBudgetReservations::RESERVED)
                ->orWhere(static fn ($q) => $q->where('state', AiBudgetReservations::UNCERTAIN)->where('reserved_usd', '>', 0)))
            ->where('expires_at', '<=', DatabaseClock::in(DB::connection()));
    }

    /** A failed call of a model without a price holds no amount: there is nothing to decide about it. */
    private function uncertain(): Builder
    {
        return DB::table(CoreTableConstant::AI_CALL_LOGS)->where('state', AiBudgetReservations::UNCERTAIN)->where('reserved_usd', '>', 0);
    }

    private function migrated(): bool
    {
        return Schema::hasColumn(CoreTableConstant::AI_CALL_LOGS, 'state');
    }
}
