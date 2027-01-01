<?php

declare(strict_types=1);

namespace Cms\Core\Jobs;

use Cms\Core\Services\Execution\Outbox;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Fast path of the outbox. Losing or doubling this job changes nothing: the claim on the message decides, and the relay finds what is left. */
final class DeliverOutboxMessageJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    /** Shorter than {@see Outbox::LEASE_SECONDS}. */
    public int $timeout = 240;

    public function __construct(public readonly string $messageId)
    {
    }

    public function handle(Outbox $outbox): void
    {
        $outbox->deliver($this->messageId);
    }
}
