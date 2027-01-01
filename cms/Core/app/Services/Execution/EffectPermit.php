<?php

declare(strict_types=1);

namespace Cms\Core\Services\Execution;

/** Answer of {@see EffectLedger::open()}: send now, or the reason why not. */
final readonly class EffectPermit
{
    public function __construct(
        public int $effectId,
        public ?int $attemptId,
        public string $state,
        public ?string $reference,
    ) {
    }

    public function allowed(): bool
    {
        return $this->attemptId !== null;
    }

    /** It already happened: use {@see $reference} and go on. */
    public function alreadySent(): bool
    {
        return $this->state === EffectLedger::SENT;
    }
}
