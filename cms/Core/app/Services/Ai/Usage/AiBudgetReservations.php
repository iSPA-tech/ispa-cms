<?php

declare(strict_types=1);

namespace Cms\Core\Services\Ai\Usage;

use Cms\Core\Constants\CoreTableConstant as Tables;
use Cms\Core\Events\AuditLogEvent;
use Cms\Core\Facades\CMSLogger;
use Cms\Core\Services\Ai\AiRuntimeConfigResolver;
use Cms\Core\Services\Execution\DatabaseClock;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Reserves the largest possible cost of an AI call before it is sent and replaces it afterwards (core execution standard,
 * section 8; ADR-0007).
 *
 *     new → reserved → settled | released | uncertain        uncertain → settled | released
 *
 * Every step is one conditional statement on the row of the call, and the counters change in the same short transaction, so a
 * step counts once however often and in whatever order the answers arrive. No transaction is open during the call.
 *
 * A caller with an open transaction could roll the reservation back although the call was paid; then a second connection to the
 * same database is used. SQLite has one writer and an in-memory database one connection, so there the reservation shares the
 * caller's transaction: a rollback before the answer is repaired by {@see self::settle()} and its siblings, a rollback after
 * the answer loses the cost, as it always did.
 *
 * Watch mode (default, per cap): everything is counted, a call the cap would refuse is logged, nothing is refused here.
 */
final class AiBudgetReservations
{
    public const RESERVED = 'reserved';

    public const SETTLED = 'settled';

    public const RELEASED = 'released';

    public const UNCERTAIN = 'uncertain';

    private const CONNECTION_SUFFIX = '__ai_budget';

    /** The connection of our own open transaction; every statement inside it has to stay there. */
    private ?Connection $working = null;

    public function __construct(
        private readonly AiUsageLedger $ledger,
        private readonly AiRuntimeConfigResolver $resolver,
        private readonly AiBudgetScopes $scopes,
        private readonly AiCallLog $callLog,
    ) {
    }

    /**
     * Reserve the cost of one call in every scope it belongs to, or in none.
     *
     * @param array<string, mixed>|null $payload Only its prompt hash is stored.
     */
    public function reserve(string $provider, string $model, string $taskKey, string $via, int $attempt, bool $fallback, AiCallBound $bound, ?array $payload = null): AiReservation
    {
        $scopes = null;
        try {
            $scopes = $this->scopes->forCall($taskKey);
            $price = $this->ledger->price($model);
            if ($price === null && ($unpriced = $this->firstEnforced($scopes)) !== null) {
                Log::warning('AI call refused: the model has no price while a cap is enforced', ['model' => $model, 'task' => $taskKey, 'cap' => $unpriced->cap]);

                return new AiReservation(null, AiReservation::REASON_UNPRICED);
            }

            return $this->write($scopes, $price === null ? 0.0 : $this->largestCost($price, $bound), $price === null, $bound,
                $this->callLog->pendingRow($provider, $model, $taskKey, $via, $attempt, $fallback, $payload));
        } catch (Throwable $e) {
            Log::warning('AI budget reservation failed', ['error' => $e::class, 'task' => $taskKey]);
            $enforced = $scopes !== null
                ? $this->firstEnforced($scopes) !== null
                : array_filter($this->scopes->caps(), $this->resolver->budgetEnforced(...)) !== [];

            return new AiReservation(null, $enforced ? AiReservation::REASON_UNREADABLE : null);
        }
    }

    /**
     * Replace the reservation by the real cost. Also books a late answer of a call that was already uncertain.
     *
     * @param array<string, mixed> $values Columns of the call log row that are known now (tokens, latency, model).
     * @param bool $keepRow False removes the row afterwards (a successful call that is not sampled).
     * @return bool Whether the cost was booked. False when the call was already closed, or when the counters could not be written
     *              (the sweep will then find the reservation).
     */
    public function settle(AiReservation $reservation, float $cost, array $values = [], bool $keepRow = true): bool
    {
        return $this->finish($reservation, self::SETTLED, $cost, $values, $keepRow);
    }

    /** Give the reservation back: the provider surely did no paid work. */
    public function release(AiReservation $reservation, string $reason, array $values = []): bool
    {
        return $this->finish($reservation, self::RELEASED, 0.0, ['reconcile_source' => $reason] + $values);
    }

    /** Keep the whole reservation: nobody knows what the call cost. */
    public function uncertain(AiReservation $reservation, string $reason, array $values = []): bool
    {
        return $this->finish($reservation, self::UNCERTAIN, null, ['reconcile_source' => $reason] + $values);
    }

    /** A reservation whose worker disappeared becomes uncertain. */
    public function expire(int $id): bool
    {
        return $this->transition($id, self::RESERVED, self::UNCERTAIN, null, ['failed' => true, 'reconcile_source' => 'worker_lost'], true) !== null;
    }

    /**
     * A person (or a usage report) settles or releases an uncertain call, exactly once.
     *
     * @param float|null $cost Real cost in USD, or null to release.
     * @param string $source Evidence, e.g. `invoice 2026-12`.
     * @return bool False when the call is not uncertain (any more).
     */
    public function reconcile(int $id, ?float $cost, string $source, int $userId): bool
    {
        $to = $cost === null ? self::RELEASED : self::SETTLED;
        $before = $this->calls()->useWritePdo()->where('id', $id)->where('state', self::UNCERTAIN)->first();
        if ($before === null) {
            return false;
        }
        $closed = false;
        try {
            $this->transaction(function () use ($id, $cost, $source, $userId, $to, $before, &$closed): void {
                // The ledger row first, before any lock of ours: a caller with an open transaction can hold it and wait for a
                // counter on the second connection, and the database would not see that circle.
                if ($cost > 0) {
                    $this->ledger->addReconciledCost($this->connection(), $before->provider, $before->model, $before->task_key, $before->via, $cost, Carbon::parse((string) $before->called_at, 'UTC'));
                }
                $closed = $this->transition($id, self::UNCERTAIN, $to, $cost, [
                    'reconciled_at' => DatabaseClock::in($this->connection()),
                    'reconciled_by' => $userId,
                    'reconcile_source' => mb_substr($source, 0, 60),
                ] + ($cost === null ? [] : ['cost_usd' => $cost])) === null;
                if ($closed) {
                    throw new RuntimeException('closed');
                }
            }, 3);
        } catch (RuntimeException $e) {
            if (! $closed) {
                throw $e;
            }

            return false;
        }
        try {
            event(new AuditLogEvent('ai.reservation_' . $to, [
                'provider' => $before->provider, 'model' => $before->model, 'task' => $before->task_key, 'reason' => $before->reconcile_source,
                'reserved_usd' => (float) $before->reserved_usd, 'cost_usd' => $cost, 'source' => $source,
            ], Tables::AI_CALL_LOGS, $id, 'fa fa-coins', 'warning', $userId));
        } catch (Throwable $e) {
            // The row itself holds who, when and why.
            report($e);
        }

        return true;
    }

    /**
     * The numbers of one counter, never added up: confirmed spent, reserved by running calls, uncertain.
     *
     * @return array{spent: float, reserved: float, uncertain: float} Zeros while the counter (or its table) does not exist.
     */
    public function numbers(string $key): array
    {
        try {
            $row = $this->counters()->useWritePdo()->where('scope_key', $key)->first();
        } catch (Throwable $e) {
            if (Schema::hasTable(Tables::AI_BUDGET_COUNTERS)) {
                throw $e;
            }
            $row = null;
        }

        return ['spent' => (float) ($row->spent_usd ?? 0), 'reserved' => (float) ($row->reserved_usd ?? 0), 'uncertain' => (float) ($row->uncertain_usd ?? 0)];
    }

    /**
     * What the checks before a call compare with the cap. While the cap is only watched, calls that the provider refused with an
     * HTTP 4xx are left out: a wrong key must not stop AI with nothing spent. An enforced cap counts every uncertain call.
     *
     * @return array{spent: float, uncertain: float, refused: float} `refused` is what was left out of `uncertain`.
     */
    public function counted(string $cap, string $key): array
    {
        $numbers = $this->numbers($key);
        $refused = $numbers['uncertain'] <= 0 || $this->resolver->budgetEnforced($cap) ? 0.0 : min($numbers['uncertain'], round((float) $this->calls()->useWritePdo()
            ->where('state', self::UNCERTAIN)->where('reconcile_source', 'like', 'http_4__')->where('scopes', 'like', '%"' . $key . '"%')->sum('reserved_usd'), 6));

        return ['spent' => $numbers['spent'], 'uncertain' => round($numbers['uncertain'] - $refused, 6), 'refused' => $refused];
    }

    /** One read of the settings and the price for the whole call; {@see self::letSettingsGo()} must follow. */
    public function holdSettings(string $model): void
    {
        $this->resolver->hold($this->scopes->caps(), $model);
    }

    public function letSettingsGo(): void
    {
        $this->resolver->letGo();
    }

    /**
     * What an enforced cap has to count before the next call, given what the caller's own ledger says; `$spent` in watch mode.
     * An unreadable counter changes nothing here, because the reservation of the call itself then refuses.
     */
    public function used(string $cap, string $key, float $spent): float
    {
        if (! $this->resolver->budgetEnforced($cap)) {
            return $spent;
        }
        try {
            $numbers = $this->numbers($key);
        } catch (Throwable $e) {
            Log::warning('AI budget counter could not be read', ['error' => $e::class]);

            return $spent;
        }

        return round(max($spent, $numbers['spent']) + $numbers['reserved'] + $numbers['uncertain'], 6);
    }

    /**
     * For the person who reconciles: the numbers of this month and the uncertain calls, oldest first. Never prompt content.
     *
     * @return array<string, mixed>
     */
    public function overview(int $limit = 50): array
    {
        $month = $this->ledger->currentMonth();
        $numbers = $this->numbers(AiBudgetScopes::monthKey($month));
        $spent = max($numbers['spent'], $this->ledger->monthSpentUsd($month));
        $cap = $this->resolver->budget()['monthly_usd'];

        return [
            'month' => $month,
            'spent_usd' => $spent,
            'reserved_usd' => $numbers['reserved'],
            'uncertain_usd' => $numbers['uncertain'],
            'available_usd' => $cap > 0 ? round(max(0.0, $cap - $spent - $numbers['reserved'] - $numbers['uncertain']), 6) : null,
            'uncertain_calls' => $this->open()->count(),
            'calls' => $this->open()->orderBy('called_at')->orderBy('id')->limit(max(1, min(200, $limit)))->get()
                ->map(static function (object $row): array {
                    $calledAt = Carbon::parse((string) $row->called_at, 'UTC');

                    return [
                        'id' => (int) $row->id,
                        'called_at' => $calledAt->toIso8601String(),
                        'age_hours' => (int) $calledAt->diffInHours(now('UTC'), true),
                        'provider' => $row->provider,
                        'model' => $row->model,
                        'task' => $row->task_key,
                        'reserved_usd' => (float) $row->reserved_usd,
                        'reason' => $row->reconcile_source,
                        'request_id' => $row->request_id,
                        'workflow_instance_id' => $row->workflow_instance_id,
                    ];
                })->all(),
        ];
    }

    /**
     * Uncertain calls of one provider and reason, called in the given time.
     *
     * @return array<int, float> Reserved USD by call id.
     */
    public function matching(string $provider, string $reason, Carbon $from, Carbon $to): array
    {
        return $this->open()->where('provider', $provider)->where('reconcile_source', $reason)
            ->whereBetween('called_at', [$from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s')])
            ->orderBy('id')->pluck('reserved_usd', 'id')->map(static fn (mixed $usd): float => (float) $usd)->all();
    }

    /** Delete counters of past days, months and runs that hold no open amount. */
    public function pruneCounters(): int
    {
        return $this->counters()->where('reserved_usd', 0)->where('uncertain_usd', 0)->where('updated_at', '<', now()->subDays(62))->delete();
    }

    /** The call log on the connection of the reservations. */
    private function calls(): Builder
    {
        return $this->connection()->table(Tables::AI_CALL_LOGS);
    }

    /** Uncertain calls a person has to decide about; a call of a model without a price holds no amount. */
    private function open(): Builder
    {
        return $this->calls()->where('state', self::UNCERTAIN)->where('reserved_usd', '>', 0);
    }

    /** Days after which an uncertain call is reported to a person again. */
    public static function deadlineDays(): int
    {
        return max(1, (int) config('core.ai_usage.budget.uncertain_report_days', 14));
    }

    /**
     * @param list<AiBudgetScope> $scopes
     * @param array<string, mixed> $row
     */
    private function write(array $scopes, float $amount, bool $unpriced, AiCallBound $bound, array $row): AiReservation
    {
        $connection = $this->connection();
        $shared = $connection->transactionLevel() > 0;
        // Outside the transaction: INSERT IGNORE takes a shared lock on an existing row, and two calls would then block each other.
        $this->prepare($scopes);

        $row += ['state' => self::RESERVED, 'reserved_usd' => $amount, 'expires_at' => DatabaseClock::in($connection, max(60, (int) config('core.ai_usage.budget.reservation_ttl_seconds', 3600)))];
        $over = [];
        $refused = null;
        try {
            $id = $this->transaction(function () use ($scopes, $amount, $unpriced, $bound, &$row, &$over, &$refused): int {
                $over = [];
                foreach ($scopes as $scope) {
                    if ($this->take($scope, $amount)) {
                        continue;
                    }
                    if ($this->resolver->budgetEnforced($scope->cap)) {
                        $refused = $scope;
                        throw new RuntimeException('refused');
                    }
                    $over[] = $scope->cap;
                    $this->take(new AiBudgetScope($scope->cap, $scope->key, null), $amount);
                }
                $row['scopes'] = json_encode(['keys' => array_map(static fn (AiBudgetScope $s): string => $s->key, $scopes), 'hard' => $bound->hard && ! $unpriced]
                    + ($unpriced ? ['unpriced' => true] : []) + ($over !== [] ? ['would_refuse' => $over] : []));

                return (int) $this->calls()->insertGetId($row);
            }, 3);
        } catch (RuntimeException $e) {
            if ($refused === null) {
                throw $e;
            }

            return new AiReservation(null, AiReservation::reasonOf($refused->cap));
        }
        if ($over !== [] || ($unpriced && $this->hasCap($scopes))) {
            Log::warning('AI budget watch: an enforced cap would refuse this call', ['call' => $id, 'task' => $row['task_key'], 'model' => $row['model'], 'reserve_usd' => $amount, 'caps' => $over, 'unpriced' => $unpriced]);
        }

        return new AiReservation($id, null, $shared ? $row : []);
    }

    /** One statement: the cap is compared by the UPDATE that takes the money. */
    private function take(AiBudgetScope $scope, float $amount): bool
    {
        if ($amount <= 0.0) {
            return true;
        }
        $query = $this->counters()->where('scope_key', $scope->key);
        if ($scope->capUsd !== null) {
            $query->whereRaw(sprintf('ROUND(spent_usd + reserved_usd + uncertain_usd + %s, 6) <= %s', self::usd($amount), self::usd($scope->capUsd)));
        }

        return $query->update(['reserved_usd' => $this->plus('reserved_usd', $amount), 'updated_at' => now()]) === 1;
    }

    /** @param list<AiBudgetScope> $scopes */
    private function prepare(array $scopes): void
    {
        $known = $this->counters()->useWritePdo()->whereIn('scope_key', array_map(static fn (AiBudgetScope $s): string => $s->key, $scopes))->pluck('spent_usd', 'scope_key');
        foreach ($scopes as $scope) {
            $floor = round($scope->floorUsd, 6);
            if (! isset($known[$scope->key])) {
                $this->counters()->insertOrIgnore(['scope_key' => $scope->key, 'spent_usd' => $floor, 'created_at' => now(), 'updated_at' => now()]);
            }
            // The ledger is written after the counter, so a larger ledger means a cost that never passed here: a worker that
            // still ran the old code, or a workflow step that reports a cost of its own.
            if ((float) ($known[$scope->key] ?? 0) < $floor) {
                $this->counters()->where('scope_key', $scope->key)->whereRaw('spent_usd < ' . self::usd($floor))->update(['spent_usd' => $floor, 'updated_at' => now()]);
            }
        }
    }

    /** @param array<string, mixed> $values */
    private function finish(AiReservation $reservation, string $to, ?float $cost, array $values, bool $keepRow = true): bool
    {
        if ($reservation->id === null) {
            return false;
        }
        try {
            $id = $reservation->id;
            if ($reservation->row !== [] && ! $this->calls()->where('id', $id)->exists()) {
                $id = $this->restore($reservation->row);
            }
            $row = $this->transition($id, self::RESERVED, $to, $cost, $values, $to === self::UNCERTAIN, $keepRow);
            if ($row === null && $to !== self::UNCERTAIN) {
                $row = $this->transition($id, self::UNCERTAIN, $to, $cost, ['reconciled_at' => DatabaseClock::in($this->connection()), 'reconcile_source' => 'late_answer'] + $values);
                if ($row === null) {
                    $this->reportLateAnswer($id, $cost ?? 0.0);

                    return false;
                }
            }
            if ($row !== null && $cost !== null && (float) $row->reserved_usd > 0 && round($cost - (float) $row->reserved_usd, 6) > 0) {
                Log::warning('AI budget: a call cost more than its reservation', ['call' => $id, 'model' => $row->model, 'task' => $row->task_key, 'reserved_usd' => (float) $row->reserved_usd, 'cost_usd' => $cost]);
            }

            return true;
        } catch (Throwable $e) {
            // The answer is already paid for and must reach the caller.
            Log::error('AI budget: the result of a call could not be booked; its reservation stays until the sweep', ['call' => $reservation->id, 'error' => $e::class]);

            return false;
        }
    }

    /** The booked number stays; a person sees the other one. */
    private function reportLateAnswer(int $id, float $cost): void
    {
        $booked = (float) $this->calls()->useWritePdo()->where('id', $id)->value('cost_usd');
        if (abs($booked - $cost) < 0.000001) {
            return;
        }
        CMSLogger::warning(['message' => sprintf('AI call %d was closed with %.6f USD, but its late answer reports %.6f USD. Nothing was booked for the late answer.', $id, $booked, $cost)]);
    }

    /**
     * One step of the life cycle. The counters change only when the conditional update found the row in `$from`.
     *
     * @param array<string, mixed> $values
     * @param bool $deadline Start the time after which the call is reported to a person.
     * @return object|null The row, or null when another process was first.
     */
    private function transition(int $id, string $from, string $to, ?float $cost, array $values, bool $deadline = false, bool $keepRow = true): ?object
    {
        $connection = $this->connection();
        $values = ['state' => $to, 'expires_at' => $deadline ? DatabaseClock::in($connection, self::deadlineDays() * 86400) : null] + $values;

        return $this->transaction(function () use ($id, $from, $to, $cost, $values, $keepRow): ?object {
            if ($this->calls()->where('id', $id)->where('state', $from)->update($values) === 0) {
                return null;
            }
            $row = $this->calls()->useWritePdo()->where('id', $id)->first();
            $reserved = (float) $row->reserved_usd;
            $keys = (array) (json_decode((string) $row->scopes, true)['keys'] ?? []);
            sort($keys, SORT_STRING);
            foreach ($keys as $key) {
                $changes = $reserved > 0 ? [$from . '_usd' => $this->plus($from . '_usd', -$reserved)] : [];
                if ($to === self::UNCERTAIN && $reserved > 0) {
                    $changes['uncertain_usd'] = $this->plus('uncertain_usd', $reserved);
                }
                if ($to === self::SETTLED && $cost > 0) {
                    $changes['spent_usd'] = $this->plus('spent_usd', $cost);
                }
                $changes === [] || $this->counters()->where('scope_key', $key)->update($changes + ['updated_at' => now()]);
            }
            $keepRow || $this->calls()->where('id', $id)->delete();

            return $row;
        }, 3);
    }

    /** SQLite only: the caller rolled its transaction back between the reservation and the answer. */
    private function restore(array $row): int
    {
        return $this->transaction(function () use ($row): int {
            foreach ((array) json_decode((string) $row['scopes'], true)['keys'] as $key) {
                $this->counters()->insertOrIgnore(['scope_key' => $key, 'created_at' => now(), 'updated_at' => now()]);
                $this->take(new AiBudgetScope('', $key, null), (float) $row['reserved_usd']);
            }

            return (int) $this->calls()->insertGetId($row);
        }, 1);
    }

    /** @param array{input_per_1m_usd: float, output_per_1m_usd: ?float, cached_input_per_1m_usd: ?float, cache_write_multiplier: ?float} $price */
    private function largestCost(array $price, AiCallBound $bound): float
    {
        $input = max($price['input_per_1m_usd'], (float) $price['cached_input_per_1m_usd']);
        if ($bound->cacheWrites) {
            $input *= max(1.0, $price['cache_write_multiplier'] ?? AiUsageLedger::DEFAULT_CACHE_WRITE_MULTIPLIER);
        }
        $cost = ($bound->inputTokens * $input + $bound->outputTokens * $price['output_per_1m_usd']) / 1_000_000
            + $bound->searches * max(0.0, (float) config('core.ai_usage.web_search_usd_per_request', 0.01));

        // Rounded up to the precision of the counters; the inner round removes binary noise such as 0.8000000000000001.
        return ceil(round($cost * 1_000_000, 3)) / 1_000_000;
    }

    /** @param list<AiBudgetScope> $scopes */
    private function firstEnforced(array $scopes): ?AiBudgetScope
    {
        foreach ($scopes as $scope) {
            if ($scope->capUsd !== null && $this->resolver->budgetEnforced($scope->cap)) {
                return $scope;
            }
        }

        return null;
    }

    /** @param list<AiBudgetScope> $scopes */
    private function hasCap(array $scopes): bool
    {
        return array_filter($scopes, static fn (AiBudgetScope $s): bool => $s->capUsd !== null) !== [];
    }

    private function counters(): Builder
    {
        return $this->connection()->table(Tables::AI_BUDGET_COUNTERS);
    }

    private function plus(string $column, float $amount): \Illuminate\Contracts\Database\Query\Expression
    {
        return $this->connection()->raw(sprintf('ROUND(%s + (%s), 6)', $column, self::usd($amount)));
    }

    /** Written into the statement: a bound float is sent as text, which SQLite does not compare as a number. */
    private static function usd(float $amount): string
    {
        return sprintf('%.6F', $amount);
    }

    /**
     * @template T
     *
     * @param Closure(): T $work
     * @return T
     */
    private function transaction(Closure $work, int $attempts): mixed
    {
        $before = $this->working;
        $connection = $this->working = $this->connection();
        try {
            return $connection->transaction($work, $attempts);
        } finally {
            $this->working = $before;
        }
    }

    private function connection(): Connection
    {
        if ($this->working !== null) {
            return $this->working;
        }
        $default = DB::connection();
        if ($default->transactionLevel() === 0 || $default->getDriverName() === 'sqlite') {
            return $default;
        }
        $name = DB::getDefaultConnection();
        config(['database.connections.' . $name . self::CONNECTION_SUFFIX => config('database.connections.' . $name)]);

        return DB::connection($name . self::CONNECTION_SUFFIX);
    }
}
