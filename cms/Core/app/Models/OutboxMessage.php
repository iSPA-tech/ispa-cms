<?php

declare(strict_types=1);

namespace Cms\Core\Models;

use Cms\Core\Constants\CoreTableConstant;
use Illuminate\Database\Eloquent\Model;

/** One message of the outbox. The payload holds ids, never personal data. */
class OutboxMessage extends Model
{
    public const PENDING = 'pending';
    public const CLAIMED = 'claimed';
    public const DONE = 'done';
    /** Out of attempts: a person decides. */
    public const FAILED = 'failed';
    /** Failed, and nobody decided in time: only the proof is left, without the payload. */
    public const EXPIRED = 'expired';

    protected $table = CoreTableConstant::OUTBOX;

    protected $guarded = [];

    protected $casts = ['payload' => 'array', 'attempts' => 'integer'];
}
