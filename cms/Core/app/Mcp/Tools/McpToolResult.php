<?php

declare(strict_types=1);

namespace Cms\Core\Mcp\Tools;

/**
 * Outcome of one tool call: structured data, or a message the model can act on (`isError`).
 */
final class McpToolResult
{
    /**
     * @param  array<string, mixed>|null  $data  structured result; null for an error
     * @param  string|null  $message  error text shown to the model; null for a success
     * @param  string  $outcome  short word for the audit trail
     */
    private function __construct(
        public readonly ?array $data,
        public readonly ?string $message,
        public readonly string $outcome,
    ) {}

    /**
     * A successful call.
     *
     * @param  array<string, mixed>  $data
     */
    public static function ok(array $data): self
    {
        return new self($data, null, 'ok');
    }

    /** A failed call the model may correct (wrong argument, record not found, not allowed, too large). */
    public static function error(string $message, string $outcome = 'error'): self
    {
        return new self(null, $message, $outcome);
    }

    /** Whether the call failed. */
    public function isError(): bool
    {
        return $this->data === null;
    }
}
