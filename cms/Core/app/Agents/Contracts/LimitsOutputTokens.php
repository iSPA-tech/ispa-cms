<?php

declare(strict_types=1);

namespace Cms\Core\Agents\Contracts;

/** A completion provider that sends an output limit which can differ from the one in the caller's payload. */
interface LimitsOutputTokens
{
    /**
     * Output limit the request will carry, or null when it carries none.
     *
     * @param array<string, mixed> $payload Completion payload as given to `createCompletion()`.
     */
    public function outputLimit(array $payload): ?int;
}
