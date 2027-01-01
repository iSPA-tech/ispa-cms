<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */
namespace Cms\Core\Services\Agentic;

use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Cms\Core\Models\Agents\AgentApproval;
use Cms\Core\Services\Agentic\Exceptions\ApprovalConflict;
use Cms\Core\Services\Agentic\Exceptions\ApprovalStaleException;
use Cms\Core\Services\ConfigPackage\SecretGuard;

/**
 * The only way an approved proposal writes a record: lock the record, compare it with the values the proposal was made
 * for, write. All three happen in one transaction, so nobody can save in between (audit 02: CONC-19).
 *
 * Rules for the closures of an applier:
 * - Everything that is compared or written back is read under a lock (`lockForUpdate`), related rows as well. The
 *   transaction of the approval has read other tables before; on MySQL a plain read then still shows the old values.
 * - Lock order: approval row (held by AgentApprovalService), then the record, then its related rows.
 * - Caches, mails and jobs go into `DB::afterCommit()`.
 */
final class ApprovedChange
{
    /** Characters of a long text that a person compares, from the first difference on. */
    private const SHOWN_LENGTH = 2000;

    /** @var array{approval_id: int, version: string, user_id: int}|null The conflict a person decided to overwrite. */
    private static ?array $accepted = null;

    /**
     * Run an apply in which a person overwrites the conflict `$version` of this approval. Any other state of the record
     * is a conflict again.
     *
     * @template T
     * @param Closure(): T $apply
     * @return T
     */
    public static function accepting(AgentApproval $approval, string $version, int $userId, Closure $apply): mixed
    {
        $before = self::$accepted;
        self::$accepted = ['approval_id' => (int) $approval->getKey(), 'version' => $version, 'user_id' => $userId];
        try {
            return $apply();
        } finally {
            self::$accepted = $before;
        }
    }

    /**
     * Write a change of a record.
     *
     * @param \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model>|\Illuminate\Database\Query\Builder $record Query of the one record.
     * @param Closure(object): array<string, mixed> $current The current values, by the field names used in `$proposed`.
     * @param array<string, mixed>|Closure(array<string, mixed>): array<string, mixed> $base Values at the time of the
     *        proposal; a closure gets the current ones. A field that is left out has no known base: it is a conflict.
     * @param array<string, mixed> $proposed Every field the write changes, with its new value.
     * @param Closure(object): array<string, mixed> $write Writes the locked record and returns the apply result.
     * @param list<string> $conditions Fields that are not written but must be unchanged too, when their base is known.
     *        They are checked whenever `$write` runs, also when every proposed value is there already.
     * @param bool $skipWhenSame Write nothing when the record already holds every proposed value.
     * @return array<string, mixed>
     *
     * @throws ApprovalConflict When a field changed since the proposal.
     */
    public static function write(
        AgentApproval $approval,
        object $record,
        Closure $current,
        array|Closure $base,
        array $proposed,
        Closure $write,
        array $conditions = [],
        bool $skipWhenSame = true,
    ): array {
        if ($proposed === []) {
            throw new InvalidArgumentException('The approved proposal changes no field.');
        }

        return DB::transaction(static function () use ($approval, $record, $current, $base, $proposed, $write, $conditions, $skipWhenSame): array {
            $locked = $record->lockForUpdate()->first();
            if ($locked === null) {
                throw new InvalidArgumentException('The record of this change no longer exists.');
            }

            $values = $current($locked);
            $base = $base instanceof Closure ? $base($values) : $base;
            $isSame = static fn (string $field): bool => self::normalized($values[$field] ?? null) === self::normalized($proposed[$field]);
            $allSame = array_filter(array_keys($proposed), static fn (string|int $field): bool => !$isSame((string) $field)) === [];
            $skip = $allSame && $skipWhenSame;
            if (!$skip) {
                $changed = [
                    ...array_filter(array_map('strval', array_keys($proposed)), static fn (string $field): bool => !$isSame($field) && self::differs($field, $values, $base)),
                    ...array_filter($conditions, static fn (string $field): bool => array_key_exists($field, $base) && self::differs($field, $values, $base)),
                ];
                if ($changed !== []) {
                    $version = self::version($approval, $values, $proposed);
                    if (!self::isAccepted($approval, $version)) {
                        throw self::conflict('changed since the proposal', array_values($changed), $values, $base, $proposed, $version, true);
                    }
                }
            }

            $result = $skip ? ['already_applied' => true, 'approval_id' => $approval->id] : $write($locked);
            self::resolve($approval);

            return $result;
        });
    }

    /**
     * Confirm that a record is still in the state that was reviewed, for proposals that write nothing themselves or
     * whose module writes by its own rules. A person cannot overrule this conflict, only close it: the module would
     * refuse the old state in the next step.
     *
     * @param \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model>|\Illuminate\Database\Query\Builder $record
     * @param Closure(object|null): array<string, mixed> $current Null when the record is gone.
     * @param array<string, mixed> $expected The reviewed state, by field.
     * @param Closure(object): array<string, mixed> $then Runs while the record is locked; returns the apply result.
     * @return array<string, mixed>
     *
     * @throws ApprovalConflict When the state is another one.
     */
    public static function confirm(AgentApproval $approval, object $record, Closure $current, array $expected, string $message, Closure $then): array
    {
        return DB::transaction(static function () use ($approval, $record, $current, $expected, $message, $then): array {
            $locked = $record->lockForUpdate()->first();
            $values = $current($locked);
            $changed = array_values(array_filter(array_keys($expected), static fn (string $field): bool => self::differs($field, $values, $expected)));
            if ($locked === null || $changed !== []) {
                throw self::conflict($message, $changed, $values, $expected, [], self::version($approval, $values, []), false);
            }

            $result = $then($locked);
            self::resolve($approval);

            return $result;
        });
    }

    /** Store a refused apply on the approval (not saved here). Only a conflict has something to store. */
    public static function remember(AgentApproval $approval, ApprovalStaleException $refused): void
    {
        $diff = (array) $approval->diff_data;
        unset($diff['conflict']);
        $approval->diff_data = $refused instanceof ApprovalConflict ? $diff + ['conflict' => $refused->toArray()] : $diff;
    }

    /**
     * The conflict that waits for a decision, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function openConflict(AgentApproval $approval): ?array
    {
        $conflict = data_get($approval->diff_data, 'conflict');
        $waits = $approval->status === 'pending' || ($approval->status === 'approved' && $approval->apply_outcome === 'approval_stale');

        return $waits && is_array($conflict) && !isset($conflict['resolved_at']) ? $conflict : null;
    }

    /** Two values as they are compared: an enum is its value, a number its text, and the order of JSON keys is nothing. */
    public static function normalized(mixed $value): mixed
    {
        $value = json_decode((string) json_encode($value instanceof \BackedEnum ? $value->value : $value), true);
        if (is_array($value)) {
            $value = array_map(self::normalized(...), $value);
            array_is_list($value) || ksort($value);

            return $value;
        }

        return is_bool($value) ? (string) (int) $value : (is_int($value) || is_float($value) ? (string) $value : $value);
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $base
     */
    private static function differs(string $field, array $values, array $base): bool
    {
        return !array_key_exists($field, $base) || self::normalized($values[$field] ?? null) !== self::normalized($base[$field]);
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $proposed
     */
    private static function version(AgentApproval $approval, array $values, array $proposed): string
    {
        return hash('sha256', (string) json_encode([(int) $approval->getKey(), self::normalized($values), self::normalized($proposed)], JSON_THROW_ON_ERROR));
    }

    private static function isAccepted(AgentApproval $approval, string $version): bool
    {
        return self::$accepted !== null
            && self::$accepted['approval_id'] === (int) $approval->getKey()
            && hash_equals($version, self::$accepted['version']);
    }

    /** Keep the conflict as history once the change is written; the caller saves the approval. */
    private static function resolve(AgentApproval $approval): void
    {
        $diff = (array) $approval->diff_data;
        if (!is_array($diff['conflict'] ?? null)) {
            return;
        }
        $accepted = self::isAccepted($approval, (string) ($diff['conflict']['version'] ?? ''));
        $diff['conflict'] += ['resolved_at' => now()->toIso8601String(), 'overwritten_by_user_id' => $accepted ? self::$accepted['user_id'] : null];
        $approval->diff_data = $diff;
    }

    /**
     * @param list<string> $changed
     * @param array<string, mixed> $values
     * @param array<string, mixed> $base
     * @param array<string, mixed> $proposed
     */
    private static function conflict(string $message, array $changed, array $values, array $base, array $proposed, string $version, bool $canApply): ApprovalConflict
    {
        return new ApprovalConflict(
            $canApply ? 'Field ' . implode(', ', $changed) . ' ' . $message . '.' : $message,
            array_map(static function (string $field) use ($values, $base, $proposed): array {
                $from = self::firstDifference($base[$field] ?? null, $values[$field] ?? null);

                return [
                    'field' => $field,
                    'base' => self::shown($field, $base[$field] ?? null, $from),
                    'base_known' => array_key_exists($field, $base),
                    'current' => self::shown($field, $values[$field] ?? null, $from),
                    // A condition is compared but not written: it has no proposed value.
                    'proposed' => self::shown($field, $proposed[$field] ?? null),
                ];
            }, $changed),
            $version,
            $canApply,
        );
    }

    /** Where two long texts begin to differ, less some words to find the place; 0 when the start shows it. */
    private static function firstDifference(mixed $base, mixed $current): int
    {
        if (!is_string($base) || !is_string($current)) {
            return 0;
        }
        // XOR leaves a zero byte wherever both are equal; `mb_strcut` never cuts a character in half.
        $same = mb_strlen(mb_strcut($base, 0, strspn($base ^ $current, "\0")));

        return $same > 400 ? $same - 100 : 0;
    }

    /**
     * A value for a person to read: long text is cut, the value of a secret field never leaves the record.
     *
     * @param int $from First character to show.
     */
    private static function shown(string $field, mixed $value, int $from = 0): mixed
    {
        if ($value === null || $value === '') {
            return $value;
        }
        if (app(SecretGuard::class)->isSecretKey($field)) {
            return '[hidden]';
        }
        $value = json_decode((string) json_encode($value instanceof \BackedEnum ? $value->value : $value), true);
        if (is_array($value)) {
            $value = (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        if ($from > 0 && is_string($value)) {
            $value = '…' . mb_substr($value, $from);
        }

        return is_string($value) && mb_strlen($value) > self::SHOWN_LENGTH ? mb_substr($value, 0, self::SHOWN_LENGTH) . '…' : $value;
    }
}
