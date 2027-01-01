<?php

declare(strict_types=1);

namespace Cms\Core\Services\Ai\Usage;

use Cms\Core\Facades\CMSLogger;
use Cms\Core\Services\Ai\AiRuntimeConfigResolver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Monthly budget guard over the LLM usage ledger.
 *
 * The first, cheap check, active in watch mode too: it refuses once the confirmed spending plus the uncertain calls reached
 * the cap ({@see AiBudgetReservations::counted()} says which uncertain calls). It does not see parallel calls; {@see AiBudgetReservations} holds the cap for those, once the owner enforces it.
 * This check fails open: metering problems must not take AI features down unless a cap is enforced.
 */
final class AiBudgetGuard
{
    public function __construct(
        private readonly AiUsageLedger $ledger,
        private readonly AiRuntimeConfigResolver $resolver,
        private readonly AiBudgetReservations $reservations,
    ) {
    }

    /**
     * Decide whether an AI call may proceed.
     *
     * @return AiBudgetDecision Refused on kill switch or exhausted cap; allowed otherwise (and on any error).
     */
    public function check(): AiBudgetDecision
    {
        $month = $this->ledger->currentMonth();
        try {
            $budget = $this->resolver->budget();
            $cap = $budget['monthly_usd'];
            if ($budget['kill_switch']) {
                return new AiBudgetDecision(false, AiBudgetDecision::REASON_KILL_SWITCH, $month, 0.0, $cap);
            }
            if ($cap > 0) {
                [$spent, $uncertain] = $this->used($month);
                if (round($spent + $uncertain, 6) >= $cap) {
                    return new AiBudgetDecision(false, AiBudgetDecision::REASON_BUDGET_EXCEEDED, $month, $spent, $cap);
                }

                return new AiBudgetDecision(true, null, $month, $spent, $cap);
            }
        } catch (Throwable $e) {
            Log::warning('AI budget check failed, allowing the call', ['error' => $e::class]);
        }

        return new AiBudgetDecision(true, null, $month, 0.0, 0.0);
    }

    /**
     * Raise the once-per-month warning and exceeded alerts after a recorded call.
     */
    public function alertIfThresholdCrossed(): void
    {
        try {
            $budget = $this->resolver->budget();
            $cap = $budget['monthly_usd'];
            if ($cap <= 0) {
                return;
            }

            $month = $this->ledger->currentMonth();
            [$spent, $uncertain, $refused] = $this->used($month);
            $used = round($spent + $uncertain, 6);
            $percent = round($used / $cap * 100, 1);
            $message = sprintf('AI monthly budget %s: spent %.2f USD of %.2f USD cap (%.1f%%)', $month, $spent, $cap, $percent)
                . ($uncertain > 0 ? sprintf(', plus %.2f USD of calls whose cost is not known (cms:ai-reservations)', $uncertain) : '')
                . ($refused > 0 ? sprintf(', and %.2f USD of calls that the provider refused, which do not count here', $refused) : '');

            if ($used >= $cap && Cache::add("core:ai_budget_alert:{$month}:exceeded", true, now()->addDays(40))) {
                CMSLogger::error(['message' => $message . ' - cap reached, AI calls are refused']);
            }
            if ($used >= $cap * $budget['warning_percent'] / 100
                && Cache::add("core:ai_budget_alert:{$month}:warning", true, now()->addDays(40))) {
                CMSLogger::warning(['message' => $message . ' - warning threshold crossed']);
            }
        } catch (Throwable $e) {
            Log::warning('AI budget alert failed', ['error' => $e::class]);
        }
    }

    /**
     * @return array{0: float, 1: float, 2: float} Confirmed spending, uncertain spending that counts, and refused calls that do not.
     */
    private function used(string $month): array
    {
        $spent = $this->ledger->monthSpentUsd($month);
        try {
            $counted = $this->reservations->counted(AiBudgetScopes::MONTH, AiBudgetScopes::monthKey($month));

            return [max($spent, $counted['spent']), $counted['uncertain'], $counted['refused']];
        } catch (Throwable $e) {
            Log::warning('AI budget counter could not be read, using the ledger alone', ['error' => $e::class]);

            return [$spent, 0.0, 0.0];
        }
    }
}
