<?php

declare(strict_types=1);

namespace Cms\Core\Services\Execution;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * One worker's claim on one row of durable work (Core execution standard, sections 4 and 5).
 *
 * The table has `claim_no` (grows with every claim), `claimed_by` and `lease_until` beside its state column. The lease
 * decides only when somebody else may take over and whether a new outside effect may start. What protects the data is
 * the number: it is compared by the statement that writes ({@see update()}) or under the row lock of the transaction that
 * writes ({@see locked()}). A worker whose lease ended may therefore still finish while nobody took the work over.
 *
 * The number is not an idempotency key, and it must never be part of one: the next owner would repeat the effect under a
 * new key. Outside effects go through {@see EffectLedger}.
 */
final class WorkClaim
{
    private function __construct(
        private readonly Model $work,
        public readonly int $number,
        private readonly string $running,
        private readonly int $leaseSeconds,
        private readonly string $stateColumn,
    ) {
    }

    /**
     * Claim free work. The row is locked, checked and written in one transaction, so of several workers exactly one gets it.
     *
     * @param list<string> $from states in which the work is free
     * @param array<string, mixed> $values more columns to write with the claim, as the database stores them (no casts)
     * @return self|null null when the work is not free; the caller ends without doing anything
     */
    public static function take(Model $work, array $from, string $running, int $leaseSeconds, array $values = [], string $stateColumn = 'status'): ?self
    {
        return self::claim($work, static fn (Builder $query): Builder => $query->whereIn($stateColumn, $from)->lockForUpdate(), $running, $leaseSeconds, $values, $stateColumn);
    }

    /**
     * Take running work over after its lease ended. A row that its worker is writing at this moment is passed over, and a
     * row without a lease (from before the claims) is never taken: a person decides about it.
     *
     * @param array<string, mixed> $values
     */
    public static function takeOver(Model $work, string $running, int $leaseSeconds, array $values = [], string $stateColumn = 'status'): ?self
    {
        $passOver = $work->getConnection()->getDriverName() === 'sqlite' ? false : 'for update skip locked';

        return self::claim($work, static fn (Builder $query): Builder => self::expired($query, $running, $stateColumn)->lock($passOver), $running, $leaseSeconds, $values, $stateColumn);
    }

    /** Running work whose lease has ended. */
    public static function expired(Builder $query, string $running, string $stateColumn = 'status'): Builder
    {
        return $query->where($stateColumn, $running)->whereNotNull('lease_until')
            ->where('lease_until', '<', DatabaseClock::in($query->getQuery()->getConnection()));
    }

    /** Heartbeat. Returns false when the claim is lost; the worker then stops before its next effect. */
    public function renew(): bool
    {
        return $this->mine()->toBase()->update(['lease_until' => $this->leaseEnd()]) > 0 || $this->stillMine();
    }

    /**
     * To be called directly before an outside effect: only a renewed lease keeps a takeover away while the call starts.
     *
     * @throws ClaimLost
     */
    public function ensure(): void
    {
        $this->renew() || throw new ClaimLost("Claim {$this->number} on {$this->name()} is lost.");
    }

    /**
     * Write columns of the work itself; the number is a condition of the write.
     *
     * @param array<string, mixed> $values as the database stores them (no casts)
     * @throws ClaimLost
     */
    public function update(array $values): void
    {
        if ($this->mine()->update($values) === 0 && ! $this->stillMine()) {
            throw new ClaimLost("Claim {$this->number} on {$this->name()} is lost.");
        }
    }

    /**
     * End the claim with a new state: the lease goes with it, so nobody takes finished or waiting work over.
     *
     * @param array<string, mixed> $values
     * @throws ClaimLost
     */
    public function finish(string $state, array $values = []): void
    {
        $this->update([$this->stateColumn => $state, 'lease_until' => null] + $values);
    }

    /**
     * Write several rows or tables that belong to the work, in one transaction that holds the row of the work and has
     * compared the number. No HTTP call, AI call or upload belongs in here.
     *
     * @template T
     * @param Closure(Model): T $write receives the current row
     * @param list<string> $alsoIn more states in which the owner may still record what it did, such as a requested stop;
     *                             the closure looks at the state of the row it receives
     * @return T
     * @throws ClaimLost
     */
    public function locked(Closure $write, array $alsoIn = []): mixed
    {
        return $this->work->getConnection()->transaction(function () use ($write, $alsoIn): mixed {
            $row = $this->mine($alsoIn)->lockForUpdate()->first() ?? throw new ClaimLost("Claim {$this->number} on {$this->name()} is lost.");

            return $write($row);
        }, 3);
    }

    /** The locked row answers it: MySQL reports changed rows, so an UPDATE of 0 rows proves nothing. */
    public function stillMine(): bool
    {
        return $this->work->getConnection()->transaction(fn (): bool => $this->mine()->lockForUpdate()->first([$this->work->getKeyName()]) !== null);
    }

    /** @param Closure(Builder): Builder $free the condition and the lock */
    private static function claim(Model $work, Closure $free, string $running, int $leaseSeconds, array $values, string $stateColumn): ?self
    {
        $connection = $work->getConnection();

        return $connection->transaction(static function () use ($work, $free, $running, $leaseSeconds, $values, $stateColumn, $connection): ?self {
            // Only the holder of the row lock changes the number, so the one read here is the one before this claim.
            $row = $free(self::row($work))->first([$work->getKeyName(), 'claim_no']);
            if ($row === null) {
                return null;
            }
            $number = (int) $row->getAttribute('claim_no') + 1;
            self::row($work)->update([$stateColumn => $running, 'claim_no' => $number, 'claimed_by' => self::worker(), 'lease_until' => DatabaseClock::in($connection, $leaseSeconds)] + $values);

            return new self($work, $number, $running, $leaseSeconds, $stateColumn);
        }, 3);
    }

    /** @param list<string> $alsoIn */
    private function mine(array $alsoIn = []): Builder
    {
        return self::row($this->work)->where('claim_no', $this->number)->whereIn($this->stateColumn, [$this->running, ...$alsoIn]);
    }

    /** Without global scopes: a trashed or hidden row keeps its owner. */
    private static function row(Model $work): Builder
    {
        return $work->newQueryWithoutScopes()->whereKey($work->getKey());
    }

    private function leaseEnd(): mixed
    {
        return DatabaseClock::in($this->work->getConnection(), $this->leaseSeconds);
    }

    private function name(): string
    {
        return $this->work->getTable() . ' ' . $this->work->getKey();
    }

    /** Only for people who look for the process; it decides nothing. */
    private static function worker(): string
    {
        return Str::limit((string) gethostname(), 100, '') . ':' . getmypid();
    }
}
