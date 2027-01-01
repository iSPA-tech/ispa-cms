<?php

declare(strict_types=1);

namespace Cms\Core\Services\Execution;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Connection;

/**
 * Lease times come from the database clock, so that two hosts with different clocks cannot disagree about the end of a
 * lease. SQLite has one host and no session time zone, so there it is the clock of the application.
 */
final class DatabaseClock
{
    public static function in(Connection $connection, int $seconds = 0): Expression|string
    {
        return match ($connection->getDriverName()) {
            'mysql', 'mariadb' => $connection->raw("CURRENT_TIMESTAMP + INTERVAL {$seconds} SECOND"),
            'pgsql' => $connection->raw("CURRENT_TIMESTAMP + INTERVAL '{$seconds} seconds'"),
            'sqlsrv' => $connection->raw("DATEADD(second, {$seconds}, CURRENT_TIMESTAMP)"),
            default => now()->addSeconds($seconds)->format($connection->getQueryGrammar()->getDateFormat()),
        };
    }
}
