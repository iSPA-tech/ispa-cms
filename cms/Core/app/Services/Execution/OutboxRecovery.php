<?php

declare(strict_types=1);

namespace Cms\Core\Services\Execution;

use Cms\Core\Constants\CoreTableConstant;
use Cms\Core\Contracts\Recovery\RecoveryAction;
use Cms\Core\Contracts\Recovery\RecoveryEntry;
use Cms\Core\Contracts\Recovery\RecoveryOutcome;
use Cms\Core\Jobs\DeliverOutboxMessageJob;
use Cms\Core\Models\OutboxMessage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Relay of the outbox: messages whose job never arrived, whose next attempt is due, or whose worker died (`cms:recover`). */
final class OutboxRecovery implements RecoveryEntry
{
    public const KEY = 'core.outbox';
    private const LONGEST_WAIT_SECONDS = 21600;

    public function key(): string
    {
        return self::KEY;
    }

    public function states(): array
    {
        return [OutboxMessage::PENDING => RecoveryAction::DispatchAgain, OutboxMessage::CLAIMED => RecoveryAction::Resume];
    }

    public function hasWork(): bool
    {
        return Schema::hasTable(CoreTableConstant::OUTBOX) && ($this->waiting()->exists() || $this->abandoned()->exists());
    }

    public function overdue(int $limit): iterable
    {
        if (! Schema::hasTable(CoreTableConstant::OUTBOX)) {
            return [];
        }
        $ids = $this->abandoned()->orderBy('lease_until')->limit($limit)->pluck('id');

        return $ids->concat($this->waiting()->orderBy('overdue_at')->limit($limit)->pluck('id'))->take($limit)->all();
    }

    public function recover(int|string $id): RecoveryOutcome
    {
        $message = OutboxMessage::query()->find($id);
        if ($message === null) {
            return RecoveryOutcome::Skipped;
        }
        if ($message->state === OutboxMessage::CLAIMED) {
            // Every handler recognises a message id it has handled, so a delivery that may have been half done is repeated.
            $claim = WorkClaim::takeOver($message, OutboxMessage::CLAIMED, 60, [], 'state');
            if ($claim === null) {
                return RecoveryOutcome::Skipped;
            }

            // Its job is sent by a later run of this relay, when the wait is over.
            return Outbox::postpone($claim, $message->attempts, 'The worker ended during the delivery.') ? RecoveryOutcome::Recovered : RecoveryOutcome::GaveUp;
        }
        // The wait doubles with every job, so a stopped queue is not filled with copies.
        $wait = min(self::LONGEST_WAIT_SECONDS, Outbox::GRACE_SECONDS * 2 ** min(10, (int) $message->relays));
        if ($this->waiting()->whereKey($id)->toBase()->update(['overdue_at' => DatabaseClock::in(DB::connection(), $wait), 'relays' => DB::raw('relays + 1')]) === 0) {
            return RecoveryOutcome::Skipped;
        }
        DeliverOutboxMessageJob::dispatch($message->message_id);

        return RecoveryOutcome::Recovered;
    }

    public function report(): array
    {
        return ['overdue' => $this->waiting()->count(), 'worker_lost' => $this->abandoned()->count(), 'given_up' => $this->failed()->count()];
    }

    /** Every message has had its times from the first one on. */
    public function adoptOld(int $limit): int
    {
        return 0;
    }

    public function retryGivenUp(int $limit): int
    {
        $now = DatabaseClock::in(DB::connection());
        $ids = $this->failed()->orderBy('id')->limit($limit)->pluck('id')->all();

        return $ids === [] ? 0 : $this->failed()->whereKey($ids)->update(['state' => OutboxMessage::PENDING, 'attempts' => 0, 'available_at' => $now, 'overdue_at' => $now]);
    }

    private function waiting(): Builder
    {
        return OutboxMessage::query()->where('state', OutboxMessage::PENDING)->where('overdue_at', '<=', DatabaseClock::in(DB::connection()));
    }

    private function abandoned(): Builder
    {
        return WorkClaim::expired(OutboxMessage::query(), OutboxMessage::CLAIMED, 'state');
    }

    private function failed(): Builder
    {
        return OutboxMessage::query()->where('state', OutboxMessage::FAILED);
    }
}
