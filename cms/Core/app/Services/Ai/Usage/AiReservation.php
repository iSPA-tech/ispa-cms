<?php

declare(strict_types=1);

namespace Cms\Core\Services\Ai\Usage;

/** Answer of {@see AiBudgetReservations::reserve()}. A call may go ahead without an id: nothing could be counted and no cap is enforced. */
final readonly class AiReservation
{
    public const REASON_UNPRICED = 'unpriced_model';

    public const REASON_UNREADABLE = 'budget_unreadable';

    /**
     * @param int|null $id Row of `core_ai_call_logs`.
     * @param string|null $refusedReason Set when an enforced cap refuses the call; then nothing is reserved.
     * @param array<string, mixed> $row The stored row, only when the caller's open transaction could roll it back (SQLite).
     */
    public function __construct(
        public ?int $id,
        public ?string $refusedReason = null,
        public array $row = [],
    ) {
    }

    /** Refusal reason of a cap; the monthly one keeps the name it always had. */
    public static function reasonOf(string $cap): string
    {
        return $cap === AiBudgetScopes::MONTH ? AiBudgetDecision::REASON_BUDGET_EXCEEDED : $cap . '_budget_exceeded';
    }
}
