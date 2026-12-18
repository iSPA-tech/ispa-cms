<?php

declare(strict_types=1);

namespace Cms\Core\Workflows\Nodes;

use Cms\Core\Models\Workflows\WorkflowProject;
use Cms\Core\Services\Workflow\Triggers\SubWorkflowService;
use Cms\Core\Services\Workflow\Triggers\WorkflowTriggers;

/**
 * Outcome completeness rule: a node that declares outcomes must have every outcome wired, and no edge may leave by a
 * handle the node does not declare. `error` is always allowed and never required.
 *
 * Declared handles (a plain edge, or the `main`/`output` handle, is reported as `main`):
 * - `switch`: `case:<key>` per case plus `default`;
 * - `execute_workflow`: `outcome:<key>` per outcome the child's PUBLISHED start declares (no plain edge), else `main`;
 *   in `fire` mode only `main` (the step never routes by outcome). A plain-only `main` is optional, so the step may
 *   end the graph; an edge by any other handle is still reported.
 *   A child that cannot be resolved or is unpublished skips the row (the run-time guard covers it);
 * - `check_children`: `failed`, `pending`, `done` plus `outcome:<key>` per rule;
 * - `wait_for_children`: `main`, plus `timed_out` when a timeout is set;
 * - `end_with_outcome`: no edges; its `outcome` must be declared by the graph's `trigger_sub_workflow` start;
 * - `trigger_sub_workflow`: its declared outcome keys must be valid, unique and not reserved.
 *
 * Problem codes: `outcome_not_wired`, `outcome_unknown`, `outcome_reserved`, `outcome_invalid`.
 *
 * @package Cms\Core\Workflows\Nodes
 * @since   2026-12-18
 */
final class OutcomeWiringValidator
{
    public const RESERVED_CHECK_KEYS = ['failed', 'pending', 'done', 'error'];

    /**
     * @param list<array<string, mixed>> $steps {step_code, step_type, step_config}
     * @param list<array{from: string, to: string, handle: string|null}> $edges
     * @return list<array{step_code: string, code: string, message: string}>
     */
    public static function problems(array $steps, array $edges): array
    {
        $handlesByStep = [];
        foreach ($edges as $edge) {
            $handlesByStep[$edge['from']][] = $edge['handle'] ?? null;
        }

        $declaredByStart = [];
        foreach ($steps as $step) {
            if (($step['step_type'] ?? null) === WorkflowTriggers::SUB_WORKFLOW) {
                $declaredByStart = array_merge($declaredByStart, self::outcomeKeys($step['step_config'] ?? []));
            }
        }

        $problems = [];
        foreach ($steps as $step) {
            $code = (string) $step['step_code'];
            $config = is_array($step['step_config'] ?? null) ? $step['step_config'] : [];
            $type = (string) ($step['step_type'] ?? '');
            $used = $handlesByStep[$code] ?? [];

            switch ($type) {
                case WorkflowTriggers::SUB_WORKFLOW:
                    array_push($problems, ...self::declaredOutcomeProblems($code, $config));
                    break;
                case 'switch':
                    $handles = ['default'];
                    foreach ((array) ($config['cases'] ?? []) as $case) {
                        $key = is_array($case) ? trim((string) ($case['key'] ?? '')) : '';
                        if ($key !== '') {
                            $handles[] = 'case:' . $key;
                        }
                    }
                    array_push($problems, ...self::compare($code, $handles, $used));
                    break;
                case 'execute_workflow':
                    $declared = self::childOutcomes($config);
                    if ($declared !== null) {
                        // Fire mode never routes by outcome: the step only has its plain output.
                        // A plain-only step may end the graph, so its `main` is allowed but not required.
                        if ($declared === [] || ($config['mode'] ?? 'wait') === 'fire') {
                            array_push($problems, ...self::compare($code, [], $used, ['main']));
                        } else {
                            array_push($problems, ...self::compare($code, array_map(static fn (string $k): string => SubWorkflowService::OUTCOME_HANDLE_PREFIX . $k, $declared), $used));
                        }
                    }
                    break;
                case 'check_children':
                    $handles = ['failed', 'pending', 'done'];
                    foreach ((array) ($config['rules'] ?? []) as $rule) {
                        $key = is_array($rule) ? data_get($rule, 'outcome.key') : null;
                        if (! is_string($key) || $key === '') {
                            continue;
                        }
                        if (in_array($key, self::RESERVED_CHECK_KEYS, true)) {
                            $problems[] = self::problem($code, 'outcome_reserved', "{$code}: {$key} is a reserved outcome name.");
                        } elseif (preg_match(SubWorkflowService::OUTCOME_KEY_PATTERN, $key) !== 1) {
                            $problems[] = self::problem($code, 'outcome_invalid', "{$code}: {$key} is not a valid outcome name.");
                        } else {
                            $handles[] = SubWorkflowService::OUTCOME_HANDLE_PREFIX . $key;
                        }
                    }
                    array_push($problems, ...self::compare($code, $handles, $used));
                    break;
                case 'wait_for_children':
                    $timeout = $config['timeout'] ?? null;
                    $hasTimeout = $timeout !== null && $timeout !== '' && $timeout !== 0 && $timeout !== '0';
                    array_push($problems, ...self::compare($code, $hasTimeout ? ['main', 'timed_out'] : ['main'], $used));
                    break;
                case 'end_with_outcome':
                    $outcome = trim((string) ($config['outcome'] ?? ''));
                    if ($outcome === '') {
                        $problems[] = self::problem($code, 'outcome_unknown', "{$code}: no outcome is chosen.");
                    } elseif (! in_array($outcome, $declaredByStart, true)) {
                        $problems[] = self::problem($code, 'outcome_unknown', "{$code}: {$outcome} is not an outcome of this step.");
                    }
                    foreach (self::distinctHandles($used) as $handle) {
                        $problems[] = self::problem($code, 'outcome_unknown', "{$code}: {$handle} is not an outcome of this step.");
                    }
                    break;
            }
        }

        return $problems;
    }

    /**
     * Outcome keys a `trigger_sub_workflow` config lists (raw, unfiltered).
     *
     * @return list<string>
     */
    protected static function outcomeKeys(mixed $config): array
    {
        $keys = [];
        foreach ((array) data_get($config, 'outcomes', []) as $row) {
            $key = is_array($row) ? ($row['key'] ?? null) : null;
            if (is_string($key)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * @param array<string, mixed> $config
     * @return list<array{step_code: string, code: string, message: string}>
     */
    protected static function declaredOutcomeProblems(string $code, array $config): array
    {
        $problems = [];
        $seen = [];
        foreach (self::outcomeKeys($config) as $key) {
            if ($key === 'error') {
                $problems[] = self::problem($code, 'outcome_reserved', "{$code}: {$key} is a reserved outcome name.");
            } elseif (preg_match(SubWorkflowService::OUTCOME_KEY_PATTERN, $key) !== 1) {
                $problems[] = self::problem($code, 'outcome_invalid', "{$code}: {$key} is not a valid outcome name.");
            } elseif (isset($seen[$key])) {
                $problems[] = self::problem($code, 'outcome_invalid', "{$code}: outcome {$key} is declared twice.");
            }
            $seen[$key] = true;
        }

        return $problems;
    }

    /**
     * Outcome keys the child of an execute_workflow step declares in its published version; null when the child can
     * not be resolved or is unpublished.
     *
     * @param array<string, mixed> $config
     * @return list<string>|null
     */
    protected static function childOutcomes(array $config): ?array
    {
        $reference = $config['project'] ?? null;
        if (! is_string($reference) && ! is_int($reference)) {
            return null;
        }

        try {
            $child = app(SubWorkflowService::class)->resolveChild($reference);
            $start = WorkflowTriggers::publishedStartStep($child);
        } catch (\Throwable) {
            return null;
        }
        if (! $child instanceof WorkflowProject || ! $start) {
            return null;
        }

        return array_values(array_unique(array_filter(self::outcomeKeys($start->step_config), static fn (string $k): bool => preg_match(SubWorkflowService::OUTCOME_KEY_PATTERN, $k) === 1)));
    }

    /**
     * @param list<string> $declared Handles that must each have an edge.
     * @param list<string|null> $used
     * @param list<string> $optional Handles that may have an edge but need not.
     * @return list<array{step_code: string, code: string, message: string}>
     */
    protected static function compare(string $code, array $declared, array $used, array $optional = []): array
    {
        $problems = [];
        $handles = self::distinctHandles($used);
        foreach ($declared as $handle) {
            if (! in_array($handle, $handles, true)) {
                $problems[] = self::problem($code, 'outcome_not_wired', "{$code}: outcome {$handle} is not connected.");
            }
        }
        foreach ($handles as $handle) {
            if (! in_array($handle, $declared, true) && ! in_array($handle, $optional, true)) {
                $problems[] = self::problem($code, 'outcome_unknown', "{$code}: {$handle} is not an outcome of this step.");
            }
        }

        return $problems;
    }

    /**
     * The handles the edges leave by, a plain edge as `main`; `error` edges are always allowed and left out.
     *
     * @param list<string|null> $used
     * @return list<string>
     */
    protected static function distinctHandles(array $used): array
    {
        $handles = [];
        foreach ($used as $handle) {
            $handle = $handle ?? 'main';
            if ($handle !== 'error' && ! in_array($handle, $handles, true)) {
                $handles[] = $handle;
            }
        }

        return $handles;
    }

    /**
     * @return array{step_code: string, code: string, message: string}
     */
    protected static function problem(string $stepCode, string $code, string $message): array
    {
        return ['step_code' => $stepCode, 'code' => $code, 'message' => $message];
    }
}
