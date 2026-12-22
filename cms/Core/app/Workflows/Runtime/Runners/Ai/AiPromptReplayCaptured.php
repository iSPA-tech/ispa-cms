<?php

declare(strict_types=1);

namespace Cms\Core\Workflows\Runtime\Runners\Ai;

use RuntimeException;

/**
 * Thrown by a dry AiPromptReplay in place of the AI call: carries the messages the step would send.
 */
final class AiPromptReplayCaptured extends RuntimeException
{
    public function __construct(public readonly string $system, public readonly string $user)
    {
        parent::__construct('Captured the prompt of a dry replay.');
    }
}
