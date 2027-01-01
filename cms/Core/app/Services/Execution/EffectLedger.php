<?php

declare(strict_types=1);

namespace Cms\Core\Services\Execution;

use Cms\Core\Constants\CoreTableConstant as Tables;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Record of effects outside our database: a mail, a post, a paid call (Core execution standard, section 6).
 *
 * One row in `core_effects` per intention, one row in `core_effect_attempts` per request that may have left the server.
 * Order of one effect: {@see open()} commits, the caller renews its claim ({@see WorkClaim::ensure()}), the request goes
 * out, and the answer is written to its own attempt with {@see confirm()}, {@see refuse()} or {@see uncertain()}. An
 * answer is a fact about the outside world, so it is recorded even when the claim is lost by then.
 *
 * The state of the effect is always computed from all attempts, so it does not depend on the order of the answers, and
 * a confirmed attempt is never overwritten. This does not make an outside effect happen exactly once: a worker that is
 * paused between open() and its request can still send late. It keeps the next owner from sending a second time.
 */
class EffectLedger
{
    public const SENDING = 'sending';
    public const SENT = 'sent';
    public const FAILED = 'failed';
    public const UNKNOWN = 'unknown';
    /** Source of a refusal after which nobody tries again: a person has to know that it did not happen. */
    public const FINAL = 'final';

    private const KEEP_DAYS = 400;
    private const OPEN = 'open';
    private const UNCERTAIN = 'uncertain';
    private const REFUSED = 'refused';
    private const CONFIRMED = 'confirmed';
    /** An attempt only becomes more certain. */
    private const LESS_CERTAIN_THAN = [
        self::UNCERTAIN => [self::OPEN],
        self::REFUSED => [self::OPEN, self::UNCERTAIN],
        self::CONFIRMED => [self::OPEN, self::UNCERTAIN, self::REFUSED],
    ];

    /**
     * Ask for permission to send, and record the attempt when it is given. Refused inside an open transaction: the record
     * has to be stored before the request leaves.
     *
     * @param string $key names the intention and is the same for every worker and attempt, e.g. `run:{uuid}:step:{code}:3`;
     *                    never a claim number
     * @param int $claimNo claim of the work that sends; an attempt that an older claim left open becomes uncertain
     * @param string $request the content that is sent; the same key with other content is refused
     * @param bool $repeatable the receiver removes duplicates by the same key, or a second time does no harm
     */
    public function open(string $key, string $kind, string $provider, string $ownerType, string|int $ownerId, int $claimNo, string $request, bool $repeatable = false): EffectPermit
    {
        if (app('db.transactions')->callbackApplicableTransactions()->contains(static fn (object $open): bool => $open->connection === DB::getDefaultConnection())) {
            throw new \LogicException("Effect {$key} was started inside an open transaction, whose rollback would erase its record.");
        }
        $hash = hash('sha256', $request);
        // Outside of the transaction: under a second insert of the same key MySQL would keep a gap lock until its end.
        DB::table(Tables::EFFECTS)->insertOrIgnore(['effect_key' => $key, 'kind' => $kind, 'provider' => $provider, 'owner_type' => $ownerType,
            'owner_id' => (string) $ownerId, 'request_hash' => $hash, 'state' => self::SENDING, 'created_at' => now(), 'updated_at' => now()]);

        return DB::transaction(function () use ($key, $claimNo, $hash, $repeatable): EffectPermit {
            $effect = DB::table(Tables::EFFECTS)->where('effect_key', $key)->lockForUpdate()->first();
            if ($effect->request_hash !== $hash) {
                throw new \LogicException("Effect {$key} was already started with other content.");
            }
            $this->attempts($effect->id)->where('outcome', self::OPEN)->where('claim_no', '<', $claimNo)->update(['outcome' => self::UNCERTAIN, 'updated_at' => now()]);
            $outcomes = $this->attempts($effect->id)->lockForUpdate()->pluck('outcome');
            $settled = ! $outcomes->contains(self::CONFIRMED) && $outcomes->every(static fn (string $outcome): bool => $outcome === self::REFUSED);
            // A repeatable effect may be sent again after an unclear answer, but not beside a request that is still running.
            if (! $settled && ! ($repeatable && ! $outcomes->contains(self::CONFIRMED) && ! $outcomes->contains(self::OPEN))) {
                return new EffectPermit((int) $effect->id, null, $this->compute((int) $effect->id), $effect->provider_ref);
            }
            $number = $outcomes->count() + 1;
            $attempt = DB::table(Tables::EFFECT_ATTEMPTS)->insertGetId(['effect_id' => $effect->id, 'attempt_no' => $number, 'claim_no' => $claimNo, 'outcome' => self::OPEN, 'created_at' => now(), 'updated_at' => now()]);

            return new EffectPermit((int) $effect->id, (int) $attempt, $this->compute((int) $effect->id), null);
        }, 3);
    }

    /** The provider did it. Final. */
    public function confirm(EffectPermit $permit, ?string $reference = null, ?int $httpStatus = null, string $source = 'answer'): string
    {
        return $this->record($permit, self::CONFIRMED, $reference, $httpStatus, $source);
    }

    /** The provider surely did nothing. Only for answers that the policy of the provider names; a timeout is never one. For the last try see {@see FINAL}. */
    public function refuse(EffectPermit $permit, ?int $httpStatus = null, string $source = 'answer'): string
    {
        return $this->record($permit, self::REFUSED, null, $httpStatus, $source);
    }

    /** Nobody knows whether it happened: a timeout, a cut connection, a 5xx, a killed worker. */
    public function uncertain(EffectPermit $permit, ?int $httpStatus = null, string $source = 'answer'): string
    {
        return $this->record($permit, self::UNCERTAIN, null, $httpStatus, $source);
    }

    /**
     * The worker of this owner is gone: what it left open is uncertain now. The new owner calls it before it decides
     * whether the work goes on (decision D4).
     *
     * @param int $claimNo the new claim; attempts of older claims are meant
     * @return Collection<int, object{effect_key: string, kind: string, state: string, provider_ref: ?string}>
     */
    public function abandon(string $ownerType, string|int $ownerId, int $claimNo): Collection
    {
        foreach ($this->ofOwner($ownerType, $ownerId)->pluck('id') as $id) {
            DB::transaction(function () use ($id, $claimNo): void {
                DB::table(Tables::EFFECTS)->where('id', $id)->lockForUpdate()->first();
                $this->attempts($id)->where('outcome', self::OPEN)->where('claim_no', '<', $claimNo)->update(['outcome' => self::UNCERTAIN, 'updated_at' => now()]);
                $this->compute((int) $id);
            }, 3);
        }

        return $this->ofOwner($ownerType, $ownerId)->orderBy('id')->get(['id', 'effect_key', 'kind', 'state', 'provider_ref']);
    }

    /**
     * A person, or a query at the provider, answers what no request could: did it happen? Uncertain attempts only.
     *
     * @param bool|null $happened null: the person ($userId) has dealt with it, and what is known about the attempts stays as it is
     */
    public function settle(int $effectId, ?bool $happened, string $source, ?int $userId = null, ?string $reference = null): bool
    {
        if ($happened === null && $userId === null) {
            throw new \LogicException('Only a person can close an effect without an answer.');
        }

        return DB::transaction(function () use ($effectId, $happened, $source, $userId, $reference): bool {
            DB::table(Tables::EFFECTS)->where('id', $effectId)->lockForUpdate()->first();
            $changed = $happened === null
                ? $this->attempts($effectId)->whereIn('outcome', [self::UNCERTAIN, self::REFUSED])->whereNull('settled_by')->update(['settled_by' => $userId, 'updated_at' => now()])
                : $this->attempts($effectId)->where('outcome', self::UNCERTAIN)->update(['outcome' => $happened ? self::CONFIRMED : self::REFUSED,
                    'provider_ref' => $reference, 'source' => $source, 'settled_by' => $userId, 'updated_at' => now()]);
            $this->compute($effectId);

            return $changed > 0;
        }, 3);
    }

    /** Delete old records whose outcome is known or that a person has dealt with. After that their key no longer keeps anybody from sending again, hence the long time. */
    public function prune(): int
    {
        return DB::table(Tables::EFFECTS)->whereIn('state', [self::SENT, self::FAILED, self::UNKNOWN])->where('needs_person', false)
            ->where('updated_at', '<', now()->subDays(self::KEEP_DAYS))->limit(5000)->delete();
    }

    public function ofOwner(string $ownerType, string|int $ownerId): Builder
    {
        return DB::table(Tables::EFFECTS)->where('owner_type', $ownerType)->where('owner_id', (string) $ownerId);
    }

    private function record(EffectPermit $permit, string $outcome, ?string $reference, ?int $httpStatus, string $source): string
    {
        $attempt = $permit->attemptId ?? throw new \LogicException('No request was allowed for this effect.');

        return DB::transaction(function () use ($permit, $attempt, $outcome, $reference, $httpStatus, $source): string {
            DB::table(Tables::EFFECTS)->where('id', $permit->effectId)->lockForUpdate()->first();
            DB::table(Tables::EFFECT_ATTEMPTS)->where('id', $attempt)->whereIn('outcome', self::LESS_CERTAIN_THAN[$outcome])
                ->update(['outcome' => $outcome, 'provider_ref' => $reference, 'http_status' => $httpStatus, 'source' => $source, 'updated_at' => now()]);

            return $this->compute($permit->effectId);
        }, 3);
    }

    /** Under the lock of the effect row. */
    private function compute(int $effectId): string
    {
        $attempts = $this->attempts($effectId)->orderBy('attempt_no')->lockForUpdate()->get(['outcome', 'provider_ref', 'source', 'settled_by']);
        $confirmed = $attempts->where('outcome', self::CONFIRMED);
        $state = match (true) {
            $confirmed->isNotEmpty() => self::SENT,
            $attempts->contains('outcome', self::UNCERTAIN) => self::UNKNOWN,
            $attempts->contains('outcome', self::OPEN) => self::SENDING,
            default => self::FAILED, // also without any attempt: nothing left the server
        };
        $open = $attempts->whereNull('settled_by');
        DB::table(Tables::EFFECTS)->where('id', $effectId)->update([
            'state' => $state,
            'provider_ref' => $confirmed->first()?->provider_ref,
            // Two confirmed requests with different references: it happened twice, and only a person can undo one.
            'needs_person' => ($state === self::UNKNOWN && $open->contains('outcome', self::UNCERTAIN))
                || ($state === self::FAILED && $open->last()?->source === self::FINAL)
                || $confirmed->pluck('provider_ref')->unique()->count() > 1,
            'updated_at' => now(),
        ]);

        return $state;
    }

    private function attempts(int|string $effectId): Builder
    {
        return DB::table(Tables::EFFECT_ATTEMPTS)->where('effect_id', $effectId);
    }
}
