<?php

declare(strict_types=1);

namespace Cms\Core\Services\Modules\Install;

use App\Support\Updates\UpdateRecord;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * One migration run per database, held by the database session that migrates.
 *
 * MySQL, MariaDB and PostgreSQL keep the lock until that session ends, which is not before the statement it is running
 * ends: a killed process whose `ALTER TABLE` still runs keeps it. SQLite has no such lock, and no server that goes on
 * after the process, so a file lock is enough there.
 */
final class UpdateMigrationLock
{
    private ?ConnectionInterface $connection = null;

    /** @var resource|null */
    private $file = null;

    /**
     * False when another run holds the lock.
     *
     * @throws RuntimeException when there is no lock to be had, whoever holds it
     */
    public function acquire(int $seconds): bool
    {
        $connection = DB::connection();
        $driver = $connection->getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $got = $connection->selectOne('SELECT GET_LOCK(?, ?) AS got', [self::name($connection), $seconds], false);
            if ((int) ($got->got ?? 0) !== 1) {
                return false;
            }
            $this->connection = $connection;

            return true;
        }
        if ($driver === 'pgsql') {
            $until = microtime(true) + $seconds;
            do {
                $got = $connection->selectOne('SELECT pg_try_advisory_lock(hashtext(?)) AS got', [self::name($connection)], false);
                if (filter_var($got->got ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    $this->connection = $connection;

                    return true;
                }
                usleep(200_000);
            } while (microtime(true) < $until);

            return false;
        }

        $path = UpdateRecord::dir() . '/ispa-update-migrate.lock';
        // The web user and the command-line user can differ: a file the other one made is only read, a lock needs no more.
        $handle = is_file($path) ? @fopen($path, 're') : @fopen($path, 'ce');
        if ($handle === false) {
            throw new RuntimeException('The migration lock cannot be opened: ' . $path);
        }
        $until = microtime(true) + $seconds;
        do {
            if (flock($handle, LOCK_EX | LOCK_NB)) {
                $this->file = $handle;

                return true;
            }
            usleep(200_000);
        } while (microtime(true) < $until);
        fclose($handle);

        return false;
    }

    public function release(): void
    {
        if ($this->file !== null) {
            fclose($this->file);
            $this->file = null;
        }
        if ($this->connection !== null) {
            $sql = $this->connection->getDriverName() === 'pgsql' ? 'SELECT pg_advisory_unlock(hashtext(?))' : 'SELECT RELEASE_LOCK(?)';
            try {
                $this->connection->select($sql, [self::name($this->connection)], false);
            } finally {
                $this->connection = null;
            }
        }
    }

    /** MySQL locks are per server and at most 64 characters, so the name carries the database. */
    private static function name(ConnectionInterface $connection): string
    {
        return 'ispa-update-migrate:' . substr(sha1((string) $connection->getDatabaseName()), 0, 32);
    }
}
