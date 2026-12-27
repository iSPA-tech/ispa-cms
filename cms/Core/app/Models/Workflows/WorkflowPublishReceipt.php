<?php

declare(strict_types=1);

namespace Cms\Core\Models\Workflows;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One outward post made by a workflow node, keyed by the node's `receipt_key`, so a retried step reuses the first
 * post instead of posting again.
 *
 * The receipt is written before the post leaves (`processing`) and ends as `posted`, or as `uncertain` when the
 * provider may have taken the post. A `processing` or `uncertain` receipt holds its key: only a person who looked at
 * the page releases it (WorkflowInstanceController::releaseReceipt).
 *
 * @package Cms\Core\Models\Workflows
 * @since   2026-11-24
 */
class WorkflowPublishReceipt extends Model
{
    public const PROCESSING = 'processing';
    public const UNCERTAIN = 'uncertain';
    /** A null state means the same: receipts older than the column were written only after a success. */
    public const POSTED = 'posted';

    /** A `processing` receipt older than this has lost its worker (an outside call ends within a minute). */
    protected const PROCESSING_MINUTES = 5;

    /** @var string */
    protected $table = 'workflow_publish_receipts';

    /** @var array<int, string> */
    protected $fillable = ['receipt_key', 'integration', 'credential_name', 'external_id', 'external_url', 'instance_id', 'state'];

    public function isPosted(): bool
    {
        return $this->state === null || $this->state === self::POSTED;
    }

    /**
     * Receipts a person may release: the outcome is unknown and no worker is still posting.
     *
     * @param Builder<self> $query
     */
    public function scopeReleasable(Builder $query): void
    {
        $query->where(fn (Builder $held) => $held
            ->where('state', self::UNCERTAIN)
            ->orWhere(fn (Builder $lost) => $lost
                ->where('state', self::PROCESSING)
                ->where('updated_at', '<', now()->subMinutes(self::PROCESSING_MINUTES))));
    }
}
