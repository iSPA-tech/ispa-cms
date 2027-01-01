<?php

declare(strict_types=1);

namespace Cms\Core\Services\Ai\Usage;

use Cms\Core\Agents\Contracts\AgenticAiProviderInterface;
use Cms\Core\Agents\Contracts\LimitsOutputTokens;
use Cms\Core\Services\Agentic\AnthropicAgenticAiProvider;
use Cms\Core\Services\Agentic\NullAgenticAiProvider;
use Cms\Core\Services\Agentic\OpenAiAgenticAiProvider;
use Cms\Core\Services\Agentic\OpenAiCompatibleHttpAgenticAiProvider;
use Throwable;

/**
 * Metered completion entry point: budget check, reservation, usage ledger and opt-in model fallback.
 *
 * Every attempt reserves its largest possible cost before it is sent ({@see AiBudgetReservations}) and closes the reservation
 * once: usage in the answer settles it, a call that surely cost nothing releases it, anything else stays uncertain.
 *
 * A provider failure is an empty response; the next fallback model is then tried on the
 * same provider. An Anthropic response that was refused, truncated (`max_tokens`) or carries no
 * text counts as a failure too (the last such response is still returned to the caller, so it
 * can report the stop reason). Provider exceptions are recorded as failed and rethrown unchanged.
 */
final class AiGateway
{
    public function __construct(
        private readonly AiUsageLedger $ledger,
        private readonly AiBudgetGuard $guard,
        private readonly AiCallLog $callLog,
        private readonly AiBudgetReservations $reservations,
    ) {
    }

    /**
     * Run a completion through the budget guard, ledger and fallback chain.
     *
     * @param AgenticAiProviderInterface $provider Provider to call.
     * @param string $providerName Provider name for the ledger.
     * @param string $taskKey Task key for the ledger.
     * @param array<string, mixed> $payload Completion payload.
     * @param list<string> $fallbackModels Models tried in order after the payload model fails.
     */
    public function complete(
        AgenticAiProviderInterface $provider,
        string $providerName,
        string $taskKey,
        array $payload,
        array $fallbackModels = [],
    ): AiGatewayResult {
        try {
            return $this->completeInOrder($provider, $providerName, $taskKey, $payload, $fallbackModels);
        } finally {
            $this->reservations->letSettingsGo();
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<string> $fallbackModels
     */
    private function completeInOrder(AgenticAiProviderInterface $provider, string $providerName, string $taskKey, array $payload, array $fallbackModels): AiGatewayResult
    {
        $primary = isset($payload['model']) && is_string($payload['model']) && $payload['model'] !== '' ? $payload['model'] : null;
        $models = [$primary];
        if ($primary !== null) {
            foreach ($fallbackModels as $model) {
                if (! in_array($model, $models, true)) {
                    $models[] = $model;
                }
            }
        }

        $response = [];
        $attempts = 0;
        $last = $primary;
        $tried = [];
        foreach ($models as $index => $model) {
            // A fallback that resolves to the Claude model already tried would only repeat the same call.
            $resolved = $this->actualModel($provider, $model, []);
            if ($index > 0 && in_array($resolved, $tried, true)) {
                continue;
            }
            $tried[] = $resolved;

            $last = $model;
            $this->reservations->holdSettings($resolved);
            $decision = $this->guard->check();
            if (! $decision->allowed) {
                $this->ledger->recordRefused($providerName, (string) $model, $taskKey);
                $this->callLog->recordRefused($providerName, (string) $model, $taskKey, AiUsageLedger::VIA_RUNTIME, $attempts + 1, $index > 0, (string) $decision->reason);

                return new AiGatewayResult([], $model, $providerName, false, $decision->reason, $attempts);
            }

            if ($model !== null) {
                $payload['model'] = $model;
            }
            $kind = self::providerNameOf($provider);
            $limit = $provider instanceof LimitsOutputTokens ? $provider->outputLimit($payload) : null;
            // The null provider sends nothing.
            $reservation = $provider instanceof NullAgenticAiProvider
                ? new AiReservation(null)
                : $this->reservations->reserve($providerName, $resolved, $taskKey, AiUsageLedger::VIA_RUNTIME, $attempts + 1, $index > 0, AiCallBound::fromPayload($payload, $kind, $limit), $payload);
            if ($reservation->refusedReason !== null) {
                $this->ledger->recordRefused($providerName, $resolved, $taskKey);
                $this->callLog->recordRefused($providerName, $resolved, $taskKey, AiUsageLedger::VIA_RUNTIME, $attempts + 1, $index > 0, $reservation->refusedReason);

                return new AiGatewayResult([], $model, $providerName, false, $reservation->refusedReason, $attempts);
            }
            $started = hrtime(true);
            $attempts++;
            AiCallOutcome::clear();
            try {
                $response = $provider->createCompletion($payload);
            } catch (Throwable $e) {
                $this->close($reservation, $kind, $providerName, $resolved, $taskKey, AiUsageLedger::VIA_RUNTIME, $attempts, $index > 0, true, $this->elapsedMs($started), [], $payload, $e);
                throw $e;
            }

            $failed = $response === [] || AnthropicAgenticAiProvider::failureReason($response) !== null;
            $resolved = $this->actualModel($provider, $model, $response);
            $this->close($reservation, $kind, $providerName, $resolved, $taskKey, AiUsageLedger::VIA_RUNTIME, $attempts, $index > 0, $failed, $this->elapsedMs($started), $response, $payload);
            $this->guard->alertIfThresholdCrossed();

            if (! $failed) {
                return new AiGatewayResult($response, $provider instanceof AnthropicAgenticAiProvider ? $resolved : $model, $providerName, $index > 0, null, $attempts);
            }
        }

        return new AiGatewayResult($response, $last, $providerName, false, null, $attempts);
    }

    /**
     * Meter a call that does its own HTTP/SDK request outside AgenticAiProviderInterface.
     *
     * Budget check first (refused: closure not called). The closure returns the decoded
     * response array (`[]` = failure). A throwing closure is recorded as failed and rethrown.
     * No model fallback is applied.
     *
     * @param string $providerName Provider name for the ledger.
     * @param string $model Model sent by the call site.
     * @param string $taskKey Task key for the ledger.
     * @param \Closure():array<string, mixed> $send Performs the request and returns the decoded response.
     * @param array<string, mixed>|null $hashPayload Optional request payload whose prompt parts feed the call log's prompt hash.
     * @param AiCallBound|null $bound The most the request can use; derived from `$hashPayload` when null, else a default estimate.
     */
    public function meter(string $providerName, string $model, string $taskKey, \Closure $send, ?array $hashPayload = null, ?AiCallBound $bound = null): AiGatewayResult
    {
        $this->reservations->holdSettings($model);
        try {
            return $this->meterHeld($providerName, $model, $taskKey, $send, $hashPayload, $bound);
        } finally {
            $this->reservations->letSettingsGo();
        }
    }

    private function meterHeld(string $providerName, string $model, string $taskKey, \Closure $send, ?array $hashPayload, ?AiCallBound $bound): AiGatewayResult
    {
        $decision = $this->guard->check();
        if (! $decision->allowed) {
            $this->ledger->recordRefused($providerName, $model, $taskKey, AiUsageLedger::VIA_DIRECT);
            $this->callLog->recordRefused($providerName, $model, $taskKey, AiUsageLedger::VIA_DIRECT, 1, false, (string) $decision->reason);

            return new AiGatewayResult([], $model, $providerName, false, $decision->reason, 0);
        }

        $bound ??= $hashPayload !== null ? AiCallBound::fromPayload($hashPayload, $providerName) : AiCallBound::unknown();
        $reservation = $this->reservations->reserve($providerName, $model, $taskKey, AiUsageLedger::VIA_DIRECT, 1, false, $bound, $hashPayload);
        if ($reservation->refusedReason !== null) {
            $this->ledger->recordRefused($providerName, $model, $taskKey, AiUsageLedger::VIA_DIRECT);
            $this->callLog->recordRefused($providerName, $model, $taskKey, AiUsageLedger::VIA_DIRECT, 1, false, $reservation->refusedReason);

            return new AiGatewayResult([], $model, $providerName, false, $reservation->refusedReason, 0);
        }

        $started = hrtime(true);
        AiCallOutcome::clear();
        try {
            $response = $send();
        } catch (Throwable $e) {
            $this->close($reservation, $providerName, $providerName, $model, $taskKey, AiUsageLedger::VIA_DIRECT, 1, false, true, $this->elapsedMs($started), [], $hashPayload, $e);
            throw $e;
        }

        $this->close($reservation, $providerName, $providerName, $model, $taskKey, AiUsageLedger::VIA_DIRECT, 1, false, $response === [], $this->elapsedMs($started), $response, $hashPayload);
        $this->guard->alertIfThresholdCrossed();

        return new AiGatewayResult($response, $model, $providerName, false, null, 1);
    }

    /**
     * Ledger provider name of a provider instance.
     *
     * @param AgenticAiProviderInterface $provider Provider instance.
     */
    public static function providerNameOf(AgenticAiProviderInterface $provider): string
    {
        return match (true) {
            $provider instanceof OpenAiCompatibleHttpAgenticAiProvider => $provider->providerName(),
            $provider instanceof AnthropicAgenticAiProvider => 'anthropic',
            $provider instanceof OpenAiAgenticAiProvider => 'openai',
            $provider instanceof NullAgenticAiProvider => 'null',
            default => strtolower(class_basename($provider)),
        };
    }

    /**
     * Model that actually answers: the Claude model an Anthropic provider maps the requested one to
     * (the response's own `model` once known), the requested model for every other provider.
     *
     * @param array<string, mixed> $response Provider response, `[]` before the call.
     */
    private function actualModel(AgenticAiProviderInterface $provider, ?string $model, array $response): string
    {
        if (! $provider instanceof AnthropicAgenticAiProvider) {
            return (string) $model;
        }

        $answered = $response['model'] ?? null;

        return is_string($answered) && $answered !== '' ? $answered : AnthropicAgenticAiProvider::resolveModel((string) $model);
    }

    /**
     * Close the reservation of an attempt, then record the attempt.
     *
     * @param string $kind Provider name for the cost policy.
     * @param array<string, mixed> $response Raw provider response (`[]` on failure).
     * @param array<string, mixed>|null $payload
     */
    private function close(AiReservation $reservation, string $kind, string $provider, string $model, string $taskKey, string $via, int $attempt, bool $fallback, bool $failed, int $latency, array $response, ?array $payload, ?Throwable $error = null): void
    {
        $outcome = AiCallOutcome::take($error);
        if ($reservation->id === null) {
            $this->ledger->record($provider, $model, $taskKey, $response, $failed, $fallback, $latency, $via);
            $this->callLog->record($provider, $model, $taskKey, $via, $attempt, $fallback, $failed, $latency, $response, $payload);

            return;
        }

        $tokens = AiUsageTokens::fromResponse($response);
        $values = ['model' => mb_substr($model !== '' ? $model : 'unknown', 0, 120), 'failed' => $failed, 'latency_ms' => max(0, $latency)];
        if ($tokens->input + $tokens->cached + $tokens->output > 0 || is_numeric($response['usage']['cost_usd'] ?? null)) {
            $cost = $this->ledger->responseCostUsd($model, $response, $tokens);
            $booked = $this->reservations->settle($reservation, $cost, $values + [
                'input_tokens' => $tokens->input, 'cached_input_tokens' => $tokens->cached, 'output_tokens' => $tokens->output, 'cost_usd' => $cost,
            ], $failed || $this->callLog->sampled());
            // Not booked: a person settled the call before, or will settle its reservation. Recording the cost here too would count it twice.
            $this->ledger->record($provider, $model, $taskKey, $booked ? $response : [], $failed, $fallback, $latency, $via);

            return;
        }

        if ($outcome->notSent || ($outcome->status !== null && AiProviderPolicy::isFree($kind, $outcome->status))) {
            $this->reservations->release($reservation, $outcome->reason(), $values);
        } else {
            $this->reservations->uncertain($reservation, $response !== [] ? 'no_usage' : $outcome->reason(), $values);
        }
        $this->ledger->record($provider, $model, $taskKey, $response, $failed, $fallback, $latency, $via);
    }

    private function elapsedMs(int|float $startedNs): int
    {
        return (int) round((hrtime(true) - $startedNs) / 1_000_000);
    }
}
