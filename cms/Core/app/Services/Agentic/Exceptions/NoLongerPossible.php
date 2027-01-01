<?php

declare(strict_types=1);

namespace Cms\Core\Services\Agentic\Exceptions;

use InvalidArgumentException;

/**
 * A decision or an operator action came too late: somebody or something else was first, and nothing was changed. The
 * message is for logs and developers, {@see userMessage()} for the person who pressed the button.
 */
final class NoLongerPossible extends InvalidArgumentException
{
    private function __construct(string $message, private readonly string $textKey)
    {
        parent::__construct($message);
    }

    public static function approval(int $id, string $status): self
    {
        return new self("Approval [{$id}] is not pending: it is [{$status}].", match ($status) {
            'approved' => 'mgs.agentic.approval-already-approved',
            'rejected' => 'mgs.agentic.approval-already-rejected',
            'changes_requested' => 'mgs.agentic.approval-already-sent-back',
            'expired' => 'mgs.agentic.approval-already-expired',
            default => 'mgs.agentic.approval-already-withdrawn',
        });
    }

    public static function run(int $id, string $action, string $status): self
    {
        return new self("Agent run [{$id}] cannot be {$action} from status [{$status}].", match ($status) {
            'completed', 'applied' => 'mgs.agentic.run-already-completed',
            'failed' => 'mgs.agentic.run-already-failed',
            'cancelled' => 'mgs.agentic.run-already-cancelled',
            default => 'mgs.agentic.run-already-ended',
        });
    }

    public static function rerunInProgress(int $id): self
    {
        return new self("Agent run [{$id}] is being run again already.", 'mgs.agentic.run-rerun-in-progress');
    }

    public function userMessage(): string
    {
        return __($this->textKey);
    }

    /** What a controller answers for any refusal of these services. */
    public static function textFor(\Throwable $e): string
    {
        return $e instanceof self ? $e->userMessage() : $e->getMessage();
    }
}
