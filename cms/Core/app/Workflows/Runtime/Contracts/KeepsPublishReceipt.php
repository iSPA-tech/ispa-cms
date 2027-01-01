<?php

declare(strict_types=1);

namespace Cms\Core\Workflows\Runtime\Contracts;

/**
 * An outside step that records its own request before it leaves (e.g. `workflow_publish_receipts`). The executor then
 * keeps no second record in `core_effects`; when the worker of such a step is lost, it asks the runner what is known.
 */
interface KeepsPublishReceipt extends StepRunner
{
    /** @param array<string, mixed> $config Whether a step with this config keeps a receipt. */
    public function keepsReceipt(array $config): bool;

    /**
     * What the receipt says about a step of this run that was interrupted.
     *
     * @return array{state: string, reference: ?string, receipt_id: int}|null state as in EffectLedger; null = no request left
     */
    public function interruptedReceipt(int $instanceId, \DateTimeInterface $since): ?array;
}
