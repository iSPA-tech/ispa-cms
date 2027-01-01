<?php

declare(strict_types=1);

namespace Cms\Core\Services\Execution;

use Cms\Core\Contracts\Execution\OutboxHandler;
use Cms\Core\Jobs\DeliverOutboxMessageJob;
use Cms\Core\Models\OutboxMessage;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Transactional outbox of Core, for messages of code that has no state or table of its own to find lost work by
 * (Core execution standard, section 7). The message is stored in the transaction of the change; a job delivers it right after
 * the commit, and {@see OutboxRecovery} delivers what that job did not. Delivery is at least once, never exactly once.
 */
final class Outbox
{
    /** Container tag of the {@see OutboxHandler}s. */
    public const HANDLERS = 'cms.outbox.handlers';
    /** Attempts before a person is asked; the waits of 2, 4, 8 … minutes between them add up to about four hours. */
    public const MAX_ATTEMPTS = 8;
    /** Longer than the timeout of the job (240 s), so a living worker is not taken over. */
    public const LEASE_SECONDS = 300;
    /** How long the job of the fast path may take to arrive before the relay sends another one. */
    public const GRACE_SECONDS = 600;
    private const KEEP_DAYS = 30;

    public function __construct(private readonly Container $container)
    {
    }

    /**
     * Store a message. Call it inside the transaction of the change that it announces.
     *
     * @param string $messageId names the event; storing the same id again changes nothing
     * @param array<string, mixed> $payload ids only, no personal data
     * @param int $delaySeconds deliver it not before this time
     */
    public function put(string $topic, string $messageId, array $payload, int $delaySeconds = 0): void
    {
        $connection = DB::connection();
        $now = DatabaseClock::in($connection);
        OutboxMessage::query()->toBase()->insertOrIgnore([
            'message_id' => $messageId, 'topic' => $topic, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'state' => OutboxMessage::PENDING,
            'available_at' => DatabaseClock::in($connection, $delaySeconds), 'overdue_at' => DatabaseClock::in($connection, $delaySeconds + self::GRACE_SECONDS), 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::afterCommit(static fn () => self::sendJob($messageId, $delaySeconds));
    }

    /** Deliver one message unless it is not due, finished, or in the hands of another worker. */
    public function deliver(string $messageId): void
    {
        $message = OutboxMessage::query()->where('message_id', $messageId)->where('available_at', '<=', DatabaseClock::in(DB::connection()))->first();
        $claim = $message === null ? null
            // The attempt is counted with the claim: a message that kills its worker runs out of attempts too.
            : WorkClaim::take($message, [OutboxMessage::PENDING], OutboxMessage::CLAIMED, self::LEASE_SECONDS, ['attempts' => DB::raw('attempts + 1')], 'state');
        if ($claim === null) {
            return;
        }
        $error = null;
        try {
            $this->handler($message->topic)->handle($message->message_id, $message->payload);
        } catch (DeliverLater $later) {
            self::later($claim, $message->refresh(), $later);

            return;
        } catch (Throwable $e) {
            report($error = $e);
        }
        try {
            $error === null
                ? $claim->finish(OutboxMessage::DONE, ['overdue_at' => null, 'last_error' => null])
                : self::postpone($claim, $message->refresh()->attempts, $error::class . ' in ' . basename($error->getFile()) . ':' . $error->getLine());
        } catch (ClaimLost) {
            // The relay took the message over while this worker was stopped: its state belongs to the new owner.
        }
    }

    /**
     * Give a claimed message back for a later attempt, or to a person when it has no attempts left.
     *
     * @param string $reason without data of the message
     * @return bool false when it was the last attempt
     */
    public static function postpone(WorkClaim $claim, int $attempts, string $reason): bool
    {
        $again = $attempts < self::MAX_ATTEMPTS;
        $due = DatabaseClock::in(DB::connection(), 60 * 2 ** min($attempts, self::MAX_ATTEMPTS));
        $claim->finish($again ? OutboxMessage::PENDING : OutboxMessage::FAILED, ['last_error' => mb_substr($reason, 0, 500)]
            + ($again ? ['available_at' => $due, 'overdue_at' => $due] : ['overdue_at' => null]));

        return $again;
    }

    /** Delete delivered messages after a while. Failed ones wait for a person, but their payload only for a limited time. */
    public function prune(): int
    {
        $old = OutboxMessage::query()->where('state', OutboxMessage::FAILED)->where('updated_at', '<', now()->subDays((int) config('core.execution.failed_message_days', 90)))->limit(5000)->pluck('id')->all();
        $expired = $old === [] ? 0 : OutboxMessage::query()->whereKey($old)->where('state', OutboxMessage::FAILED)->update(['state' => OutboxMessage::EXPIRED, 'payload' => '[]']);

        return $expired + OutboxMessage::query()->where('state', OutboxMessage::DONE)->where('updated_at', '<', now()->subDays(self::KEEP_DAYS))->limit(5000)->delete();
    }

    /** The same row waits again, so the messages keep the order in which they were stored. */
    private static function later(WorkClaim $claim, OutboxMessage $message, DeliverLater $later): void
    {
        $connection = DB::connection();
        $values = ['payload' => json_encode($later->payload + $message->payload, JSON_THROW_ON_ERROR), 'last_error' => mb_substr($later->getMessage(), 0, 500)];
        try {
            $later->seconds === null
                ? $claim->finish(OutboxMessage::FAILED, $values + ['overdue_at' => null])
                : $claim->finish(OutboxMessage::PENDING, $values + ['attempts' => max(0, $message->attempts - 1), 'relays' => 0,
                    'available_at' => DatabaseClock::in($connection, $later->seconds), 'overdue_at' => DatabaseClock::in($connection, $later->seconds + self::GRACE_SECONDS)]);
        } catch (ClaimLost) {
            return; // as in deliver()
        }
        if ($later->seconds !== null) {
            self::sendJob($message->message_id, $later->seconds);
        }
    }

    private static function sendJob(string $messageId, int $delaySeconds): void
    {
        try {
            // The margin: a job that arrives a moment before `available_at` would leave the message to the relay.
            DeliverOutboxMessageJob::dispatch($messageId)->delay($delaySeconds > 0 ? $delaySeconds + 2 : null);
        } catch (Throwable $e) {
            report($e); // The message is stored: the relay delivers it.
        }
    }

    private function handler(string $topic): OutboxHandler
    {
        foreach ($this->container->tagged(self::HANDLERS) as $handler) {
            if ($handler instanceof OutboxHandler && $handler->topic() === $topic) {
                return $handler;
            }
        }

        throw new RuntimeException("No handler for outbox topic {$topic}.");
    }
}
