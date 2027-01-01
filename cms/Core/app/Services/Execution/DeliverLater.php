<?php

declare(strict_types=1);

namespace Cms\Core\Services\Execution;

use RuntimeException;

/**
 * Thrown by an {@see \Cms\Core\Contracts\Execution\OutboxHandler} that could not do its work yet although nothing is wrong,
 * for example because the target is busy. The same message is delivered again after the time, and no attempt is used up.
 */
final class DeliverLater extends RuntimeException
{
    /**
     * @param string $reason without data of the message
     * @param int|null $seconds null: the handler has waited long enough, and a person decides
     * @param array<string, mixed> $payload values to change in the payload, for example the handler's own counter
     */
    public function __construct(string $reason, public readonly ?int $seconds, public readonly array $payload = [])
    {
        parent::__construct($reason);
    }
}
