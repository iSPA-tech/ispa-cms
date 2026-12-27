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
     * @param  string|null  $reference  public id of the record the call touched, for the audit trail
     */
    private function __construct(
        public readonly ?array $data,
        public readonly ?string $message,
        public readonly string $outcome,
        public readonly ?string $reference = null,
    ) {}

    /**
     * A successful call.
     *
     * @param  array<string, mixed>  $data
     */
    public static function ok(array $data, ?string $reference = null): self
    {
        return new self($data, null, 'ok', $reference);
    }

    /**
     * Nothing done yet: the review of an action that needs the user's approval ({@see McpApproval}).
     *
     * @param  array<string, mixed>  $data
     */
    public static function waiting(array $data, ?string $reference = null): self
    {
        return new self($data, null, 'waiting_for_approval', $reference);
    }

    /** The same success, marked in the audit trail as carried out after the agent stated the user's approval. */
    public function approved(?string $reference = null): self
    {
        return new self($this->data, $this->message, 'done_after_approval', $this->reference ?? $reference);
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
