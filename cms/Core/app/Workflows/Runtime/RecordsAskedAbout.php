<?php

declare(strict_types=1);

namespace Cms\Core\Workflows\Runtime;

use Cms\Core\Models\Agents\AgentApproval;
use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Workflows\Security\WorkflowModelRefs;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Keeps the general steps `change` and `delete_object` from carrying out a decision that is older than the record: it knows
 * which of the fields they write somebody else changed while the run waited, for the decision or after it.
 *
 * When a run stops to ask a person, the fields that these steps of its version write are noted (as a hash) for the records
 * the run knows: the one that started it, its target, the subject of the request and every record it has loaded. They are
 * compared when the run goes on. What the run or the approval writes itself is not a change by somebody else. A run without
 * such a step, or that asks nobody, notes nothing. Steps of modules check their records themselves.
 *
 * Kept in `vars.__runtime.asked`: {approval_id, fields, rows: {class: [id]}, values: {class#id: {field: hash}}, changed:
 * {class#id: [field]}}. `values` exists only while the run waits.
 *
 * @package Cms\Core\Workflows\Runtime
 * @since   2026-12-31
 */
final class RecordsAskedAbout
{
    public const KEY = 'asked';

    /** What says about any record that it is not the same any more; a delete writes no field. */
    public const STATE_FIELDS = ['status', 'published_at'];

    /**
     * The run stops here.
     *
     * @param iterable<StepDefinition> $steps the steps of the version
     * @param int|null $approvalId the request, when it stops to ask a person
     */
    public static function hold(WorkflowContext $context, iterable $steps, ?int $approvalId): void
    {
        $asked = (array) $context->getVarPath(WorkflowContext::RUNTIME_KEY . '.' . self::KEY, []);
        // The same request again: the run was woken before anybody had decided.
        if ($approvalId !== null && ($asked['approval_id'] ?? null) !== $approvalId) {
            $fields = self::writtenFields($steps);
            if ($fields === [] && $asked === []) {
                return;
            }
            $asked = ['approval_id' => $approvalId, 'fields' => $fields, 'rows' => $fields === [] ? [] : self::rows($context, $approvalId), 'changed' => []];
        }
        if ($asked === []) {
            return;
        }
        $asked['values'] = self::read($asked);
        $context->setRuntime(self::KEY, $asked);
    }

    /** The run goes on. True when the context changed and has to be stored before the first step. */
    public static function resume(WorkflowContext $context): bool
    {
        $asked = (array) $context->getVarPath(WorkflowContext::RUNTIME_KEY . '.' . self::KEY, []);
        if (!isset($asked['values'])) {
            return false;
        }
        $asked = self::compared($asked, self::read($asked));
        // From here on the run writes itself.
        unset($asked['values']);
        $context->setRuntime(self::KEY, $asked);

        return true;
    }

    /**
     * Apply an approved change in the middle of the wait: what it writes is the decision itself. The caller has locked
     * the run and saves nothing else of its context.
     *
     * @template T
     * @param \Closure(): T $apply
     * @return T
     */
    public static function whileApplying(?WorkflowInstance $run, \Closure $apply): mixed
    {
        $path = 'vars.' . WorkflowContext::RUNTIME_KEY . '.' . self::KEY;
        $asked = $run === null || $run->status === 'running' ? [] : (array) data_get($run->context_snapshot, $path, []);
        if (!isset($asked['values'])) {
            return $apply();
        }
        $asked = self::compared($asked, self::read($asked, true));
        $result = $apply();
        $snapshot = (array) $run->context_snapshot;
        data_set($snapshot, $path, ['values' => self::read($asked, true)] + $asked);
        $run->context_snapshot = $snapshot;
        $run->save();

        return $result;
    }

    /**
     * Fields of the record that somebody else changed since the decision was asked for.
     *
     * @return list<string>
     */
    public static function changedFields(WorkflowContext $context, Model $record): array
    {
        $changed = (array) $context->getVarPath(WorkflowContext::RUNTIME_KEY . '.' . self::KEY, []);

        return $record->exists ? array_values((array) ($changed['changed'][self::key($record::class, $record->getKey())] ?? [])) : [];
    }

    /** @param list<string> $fields */
    public static function message(Model $record, array $fields): string
    {
        return class_basename($record) . ' ' . $record->getKey() . ': ' . implode(', ', $fields)
            . ' was changed after the decision was asked for; nothing was written. Ask again about the record as it is now.';
    }

    /**
     * @param iterable<StepDefinition> $steps
     * @return list<string>
     */
    private static function writtenFields(iterable $steps): array
    {
        $fields = [];
        foreach ($steps as $step) {
            if ($step->stepType === 'change') {
                array_push($fields, ...array_column(array_filter((array) ($step->stepConfig['changes'] ?? []), 'is_array'), 'field'));
            } elseif ($step->stepType === 'delete_object') {
                array_push($fields, ...self::STATE_FIELDS);
            }
        }

        return array_values(array_unique(array_filter($fields, 'is_string')));
    }

    /** @return array<class-string<Model>, list<int|string>> */
    private static function rows(WorkflowContext $context, int $approvalId): array
    {
        $rows = [];
        $add = static function (mixed $class, mixed $id) use (&$rows): void {
            $class = is_string($class) ? ltrim(Relation::getMorphedModel($class) ?? $class, '\\') : '';
            if ((is_int($id) || (is_string($id) && $id !== '')) && is_subclass_of($class, Model::class)) {
                $rows[$class][(string) $id] = $id;
            }
        };
        // `record`: an event of the record started the run; `subject`: a person started it on the record.
        foreach (['record', 'subject'] as $started) {
            $record = $context->getTrigger()->getMeta()[$started] ?? null;
            is_array($record) && $add($record['model'] ?? null, $record['id'] ?? null);
        }
        $root = $context->getRoot();
        $root->exists && $add($root::class, $root->getKey());
        $subject = AgentApproval::query()->with('artifact')->find($approvalId)?->artifact;
        $subject === null || $add($subject->subject_type, $subject->subject_id);
        $results = array_map(static fn (StepState $step): mixed => $step->getResult(), $context->getSteps());
        foreach (WorkflowModelRefs::savedIn([$context->getVars(), $results], $context) as [$class, $id]) {
            $add($class, $id);
        }

        return array_map('array_values', $rows);
    }

    /**
     * @param array<string, mixed> $asked
     * @return array<string, array<string, string>>
     */
    private static function read(array $asked, bool $lock = false): array
    {
        $values = [];
        $fields = (array) ($asked['fields'] ?? []);
        foreach ($fields === [] ? [] : (array) ($asked['rows'] ?? []) as $class => $ids) {
            if (!is_subclass_of($class, Model::class)) {
                continue; // Its module was removed while the run waited.
            }
            $model = new $class();
            foreach (array_chunk((array) $ids, 500) as $some) {
                $query = $model->newQueryWithoutScopes()->whereKey($some);
                foreach (($lock ? $query->lockForUpdate() : $query)->toBase()->get() as $row) {
                    $row = (array) $row;
                    $values[self::key($class, $row[$model->getKeyName()])] = array_map(
                        static fn (string $field): string => substr(hash_hmac('sha256', (string) json_encode($row[$field] ?? null), (string) config('app.key')), 0, 16),
                        array_combine($fields, $fields),
                    );
                }
            }
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $asked
     * @param array<string, array<string, string>> $now
     * @return array<string, mixed>
     */
    private static function compared(array $asked, array $now): array
    {
        foreach ((array) $asked['values'] as $key => $then) {
            // A record that is gone cannot be written any more.
            $changed = array_keys(array_diff_assoc($now[$key] ?? $then, $then));
            if ($changed !== []) {
                $asked['changed'][$key] = array_values(array_unique([...(array) ($asked['changed'][$key] ?? []), ...$changed]));
            }
        }

        return $asked;
    }

    private static function key(string $class, int|string $id): string
    {
        return strtolower(ltrim($class, '\\')) . '#' . $id;
    }
}
