<?php

declare(strict_types=1);

namespace Cms\Core\Services\Workflow\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A workflow that checks an action before it is saved (`trigger_pre_action`) refused the action.
 *
 * Thrown from the model's creating / updating / deleting event, before the write, so an open transaction rolls back
 * and nothing of the refused action is stored. The admin API answers 422 with the message the workflow's author wrote
 * (`error_code` = {@see self::CODE}); a caller that catches every exception must let this one through or the staff
 * member sees a generic error instead of the reason.
 *
 * `reason` is `refused` (a "Refuse with a message" step was reached) or `check_unavailable` (the check could not run
 * and the trigger is set to refuse in that case).
 *
 * @package Cms\Core\Services\Workflow\Exceptions
 * @author  iSPA Team
 * @since   2026.12 (2026-12-07)
 */
class WorkflowActionRefused extends RuntimeException
{
    /** Machine-readable code of the 422 answer. */
    public const CODE = 'WORKFLOW_ACTION_REFUSED';

    public const REASON_REFUSED = 'refused';
    public const REASON_CHECK_UNAVAILABLE = 'check_unavailable';

    public function __construct(
        string $message,
        public readonly string $workflowUuid,
        public readonly string $workflowName,
        public readonly string $operation,
        public readonly string $reason = self::REASON_REFUSED,
    ) {
        parent::__construct($message);
    }

    /**
     * The refusal is an expected answer to the staff member, not an application error: nothing goes to the error log
     * (the refusal itself is recorded in the audit log by PreActionGate).
     */
    public function report(): bool
    {
        return true;
    }

    /**
     * 422 in the admin API's usual shape, plus who refused: `{status, message, error_code, data: {workflow: {uuid,
     * name}, operation, reason}}`.
     */
    public function render(): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'message' => $this->getMessage(),
            'error_code' => self::CODE,
            'data' => [
                'workflow' => ['uuid' => $this->workflowUuid, 'name' => $this->workflowName],
                'operation' => $this->operation,
                'reason' => $this->reason,
            ],
        ], 422);
    }
}
