<?php

declare(strict_types=1);

namespace Cms\Core\Services\Execution;

use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Database\LostConnectionException;
use Illuminate\Support\Facades\DB;
use PDOException;
use Throwable;

/**
 * For side work that must never break the write it belongs to, and therefore swallows its own errors. One kind of error is
 * not its own: after a deadlock, a lock timeout or a lost connection the database may have dropped the whole transaction.
 */
final class TransactionError
{
    use DetectsConcurrencyErrors;
    use DetectsLostConnections;

    /** The open transaction of the caller may be gone: the caller has to know, or it goes on and stores half of its work. */
    public static function mustReachCaller(Throwable $e): bool
    {
        if (DB::transactionLevel() === 0 || ! ($e instanceof PDOException || $e instanceof LostConnectionException)) {
            return false; // for example the cache or the queue is away
        }
        $detector = new self();

        return $detector->causedByConcurrencyError($e) || $detector->causedByLostConnection($e);
    }
}
