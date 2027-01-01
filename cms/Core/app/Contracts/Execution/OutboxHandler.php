<?php

declare(strict_types=1);

namespace Cms\Core\Contracts\Execution;

/**
 * Receiver of one topic of the outbox ({@see \Cms\Core\Services\Execution\Outbox}). Register it in the service provider of
 * the module with `$this->app->tag([MyHandler::class], \Cms\Core\Services\Execution\Outbox::HANDLERS)`.
 *
 * Delivery is at least once: a worker can die after `handle()` and before the message is marked. The handler therefore has to
 * recognise a message id it has already handled, by a unique key in the table it writes. It is short; long work gets its own
 * job, and a request to another service goes through {@see \Cms\Core\Services\Execution\EffectLedger}.
 */
interface OutboxHandler
{
    /** Stable name of the kind of message, e.g. `core.workflow-event`. */
    public function topic(): string;

    /**
     * @param array<string, mixed> $payload
     * @throws \Throwable the message is delivered again later, a limited number of times
     */
    public function handle(string $messageId, array $payload): void;
}
