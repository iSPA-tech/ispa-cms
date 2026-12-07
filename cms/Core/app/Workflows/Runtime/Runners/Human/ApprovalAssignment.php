<?php

declare(strict_types=1);

namespace Cms\Core\Workflows\Runtime\Runners\Human;

use App\Models\User;
use Cms\Core\Models\Agents\AgentApproval;
use Cms\Core\Services\Agentic\AgentApprovalService;
use InvalidArgumentException;
use Throwable;

/**
 * Assignee and SLA of a human-reviewed approval, shared by the `approval` node and the
 * `ai_action` proposal step: both read `assignees` (user uuids, at most 10) and `sla` (seconds or `30m`, `4h`, `2d`;
 * 5 minutes..30 days) from their step config.
 *
 * Assignees are a preference, not a lock: they are notified instead of every permission holder, and anyone holding the
 * reviewer permission may still decide. AgentApprovalService::openAssignment() writes the rows and the due time; an
 * assignee without the permission is skipped, and when none is left the approval falls back to the permission holders.
 *
 * CC (2026-12-06, approval node only): `cc` names up to 10 users who are informed and never decide. They get
 * `workflow.approval.cc` when the approval starts waiting for a person and `workflow.approval.cc_decided` once when it
 * is decided; both carry the title only (what a reviewer's notice shows), never the approval id or its content. With
 * `notify: false` nothing is sent, but the people are still recorded, so they still cannot decide. A person who is
 * also a recorded assignee is an assignee, not a CC.
 *
 * @package Cms\Core\Workflows\Runtime\Runners\Human
 * @since   2026-11-24
 */
class ApprovalAssignment
{
    public const MAX_ASSIGNEES = 10;

    public const MIN_SLA_SECONDS = 300;

    public const MAX_SLA_SECONDS = 30 * 86400;

    public const OVERDUE_TYPE = 'workflow.approval.overdue';

    public const MAX_CC = 10;

    public const CC_OPENED_TYPE = 'workflow.approval.cc';

    public const CC_DECIDED_TYPE = 'workflow.approval.cc_decided';

    public function __construct(
        protected AgentApprovalService $approvals,
        protected HumanNotifier $notifier,
    ) {
    }

    /**
     * Distinct non-empty uuid strings of an `assignees` value (anything that is not a list gives none).
     *
     * @return list<string>
     */
    public static function assigneeUuids(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $uuids = [];
        foreach ($value as $uuid) {
            if (is_string($uuid) && trim($uuid) !== '') {
                $uuids[trim($uuid)] = true;
            }
        }

        return array_keys($uuids);
    }

    /**
     * Distinct non-empty uuid strings of a `cc` value, at most MAX_CC (anything that is not a list gives none).
     *
     * @return list<string>
     */
    public static function ccUuids(mixed $value): array
    {
        return array_slice(self::assigneeUuids($value), 0, self::MAX_CC);
    }

    /**
     * Seconds of an `sla` value (null = not measured), clamped to 5 minutes..30 days.
     *
     * @throws InvalidArgumentException When the value is not a duration.
     */
    public static function slaSeconds(mixed $value): ?int
    {
        return WorkflowApprovalGate::parseDuration($value, self::MIN_SLA_SECONDS, self::MAX_SLA_SECONDS, 'sla');
    }

    /**
     * Problems of a step's `assignees` / `cc` / `sla` when the workflow is saved: unknown uuids, an unreadable duration
     * (the node schema already caps the lists at 10). Same shape as NodeConfigValidator problems.
     *
     * @param array<string, mixed> $config
     * @return list<array{step_code: string, code: string, message: string}>
     */
    public static function configProblems(string $stepCode, array $config): array
    {
        $problems = [];
        $uuids = self::assigneeUuids($config['assignees'] ?? null);
        if ($uuids !== []) {
            $known = User::query()->whereIn('uuid', $uuids)->pluck('uuid')->map(static fn ($uuid): string => (string) $uuid)->all();
            $unknown = array_values(array_diff($uuids, $known));
            if ($unknown !== []) {
                $problems[] = ['step_code' => $stepCode, 'code' => 'assignee_unknown',
                    'message' => "{$stepCode}: unknown assignee " . implode(', ', $unknown) . '.'];
            }
        }

        $cc = self::assigneeUuids($config['cc'] ?? null);
        if ($cc !== []) {
            $known = User::query()->whereIn('uuid', $cc)->pluck('uuid')->map(static fn ($uuid): string => (string) $uuid)->all();
            $unknown = array_values(array_diff($cc, $known));
            if ($unknown !== []) {
                $problems[] = ['step_code' => $stepCode, 'code' => 'cc_unknown',
                    'message' => "{$stepCode}: unknown CC " . implode(', ', $unknown) . '.'];
            }
        }

        try {
            self::slaSeconds($config['sla'] ?? null);
        } catch (InvalidArgumentException $e) {
            $problems[] = ['step_code' => $stepCode, 'code' => 'config_invalid', 'message' => "{$stepCode}: " . $e->getMessage()];
        }

        return $problems;
    }

    /**
     * Assign a pending approval that waits for a person and tell the reviewers.
     *
     * With assignees left after the permission check only they are notified; with the fallback the permission holders
     * are; with no assignees configured the permission holders are notified only when $holdersWithoutAssignees (the
     * approval node's behaviour before assignees; an ai_action proposal notified nobody).
     *
     * $ccUuids are recorded on the approval as informed-only people (minus the recorded assignees), left out of the
     * reviewers' notice and told with their own notice (title only).
     *
     * @param list<string>               $assigneeUuids
     * @param array<string, scalar|null> $payload Notification payload.
     * @param list<string>               $ccUuids
     * @return list<int> ids of the reviewers notified (people on CC are not counted)
     */
    public function open(
        AgentApproval $approval,
        array $assigneeUuids,
        ?int $slaSeconds,
        string $permission,
        string $type,
        array $payload,
        bool $notify,
        bool $holdersWithoutAssignees,
        array $ccUuids = [],
    ): array {
        try {
            $assignment = $this->approvals->openAssignment(
                $approval,
                array_slice($assigneeUuids, 0, self::MAX_ASSIGNEES),
                $slaSeconds,
                $permission,
            );
        } catch (Throwable $e) {
            // The approval is already open: a failed assignment must not fail the step; the holders are told instead.
            report($e);
            $assignment = ['assignee_uuids' => [], 'fallback' => $assigneeUuids !== []];
        }

        $cc = $this->recordCc($approval, $ccUuids, $assignment['assignee_uuids'], $notify);

        if (!$notify) {
            return [];
        }

        $notified = [];
        if ($assignment['assignee_uuids'] !== []) {
            $notified = $this->notifier->send($type, $payload, null, $assignment['assignee_uuids']);
        } elseif ($assignment['fallback'] || $holdersWithoutAssignees) {
            $notified = $this->notifier->send($type, $payload, $permission, [], array_keys($cc));
        }

        if ($cc !== []) {
            // Title only: a person on CC may not be allowed to open the approval.
            $this->notifier->send(self::CC_OPENED_TYPE, ['title' => $payload['title'] ?? null], null, array_values($cc));
        }

        return $notified;
    }

    /**
     * Tell the people on CC that the approval was decided, once (AgentApprovalService::claimCcDecisionNotice()).
     *
     * @param string $decision approved | rejected | expired | changes_requested
     * @return list<int> ids of the users notified
     */
    public function informCcDecided(AgentApproval $approval, string $decision): array
    {
        try {
            $ids = $this->approvals->claimCcDecisionNotice($approval);
            if ($ids === []) {
                return [];
            }
            $uuids = User::query()->whereIn('id', $ids)->pluck('uuid')->map(static fn ($uuid): string => (string) $uuid)->all();
            $title = data_get($approval->diff_data, 'workflow_node.title');

            return $this->notifier->send(self::CC_DECIDED_TYPE, [
                'title' => is_string($title) ? mb_substr($title, 0, 200) : null,
                'decision' => $decision,
            ], null, $uuids);
        } catch (Throwable $e) {
            // Telling the people on CC must never stop the run from routing the decision.
            report($e);

            return [];
        }
    }

    /**
     * Record the people on CC on the approval and return them as [user id => uuid].
     *
     * @param list<string> $ccUuids
     * @param list<string> $assigneeUuids uuids recorded as assignees (they are not CC)
     * @return array<int, string>
     */
    protected function recordCc(AgentApproval $approval, array $ccUuids, array $assigneeUuids, bool $notify): array
    {
        $uuids = array_values(array_diff(self::ccUuids($ccUuids), $assigneeUuids));
        if ($uuids === []) {
            return [];
        }

        try {
            $cc = User::query()->whereIn('uuid', $uuids)->limit(self::MAX_CC)->pluck('uuid', 'id')
                ->map(static fn ($uuid): string => (string) $uuid)->all();
            if ($cc !== []) {
                $this->approvals->recordCc($approval, array_keys($cc), $notify);
            }

            return $cc;
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }
}
