<?php

declare(strict_types=1);

namespace Cms\Core\Services\Ai\Usage;

/** One counter of `core_ai_budget_counters` that a call is reserved against. */
final readonly class AiBudgetScope
{
    /**
     * @param string $cap Name of the cap (the enforcement setting is per cap).
     * @param string $key Counter key, e.g. `month:2026-12`.
     * @param float|null $capUsd Null counts the call without a limit.
     * @param float $floorUsd What the ledger already knows as spent. A new counter starts there, and one that missed a cost is raised to it.
     */
    public function __construct(
        public string $cap,
        public string $key,
        public ?float $capUsd,
        public float $floorUsd = 0.0,
    ) {
    }
}
