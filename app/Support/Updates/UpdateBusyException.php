<?php

declare(strict_types=1);

namespace App\Support\Updates;

use RuntimeException;

/** An update may not start or go on now; nothing was changed by the refusal. */
final class UpdateBusyException extends RuntimeException
{
    /** Another update is at work, or one that stopped halfway has to be finished first. */
    public const ANOTHER_UPDATE = 'SITE_UPDATE_BUSY';

    /** Work of the site did not end in time, so the old code could not be stopped safely. */
    public const STILL_WORKING = 'SITE_UPDATE_NOT_QUIET';

    /** This site cannot be closed or watched (lock files cannot be made). */
    public const NOT_POSSIBLE = 'SITE_UPDATE_LOCKS_UNAVAILABLE';

    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
