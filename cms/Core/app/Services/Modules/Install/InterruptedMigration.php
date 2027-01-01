<?php

declare(strict_types=1);

namespace Cms\Core\Services\Modules\Install;

use App\Support\Updates\UpdateRecord;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The migration that was at work when an update stopped, and how it is brought to its end.
 *
 * MySQL, MariaDB and SQLite do not undo a change of a table when the process dies or a later statement fails. The
 * migration is then done in part but not recorded, and running it again fails at its first statement ("duplicate
 * column"), at every attempt and also in the next update of the same module. So the name of the migration being run is
 * kept in a file that outlives the update, until the run it belongs to is complete.
 *
 * Only a migration that does nothing but build ({@see MigrationSafety::onlyBuilds()}) can be continued: its statements
 * are listed without running them, then run one by one, and one that says "this exists already" was done before. A
 * statement that changes a table is done as a whole or not at all, so nothing is left half-way between two of them.
 * Every other migration is run again as it is, as before.
 */
final class InterruptedMigration
{
    private const FILE = 'ispa-update-migration';

    /** The only statements that may be told "done already". */
    private const BUILDS = '/^\s*(create\s+table\s|create\s+(unique\s+)?index\s|alter\s+table\s+\S+\s+(add|modify)\s)/i';

    /** MySQL and MariaDB: table, column, index and foreign key exist. */
    private const EXISTS_CODES = [1050, 1060, 1061, 1826];

    public static function remember(string $migration): void
    {
        if (@file_put_contents(self::path(), $migration) === false) {
            throw new \RuntimeException('The migration at work cannot be written down.');
        }
    }

    public static function forget(): void
    {
        @unlink(self::path());
    }

    /**
     * Complete the interrupted migration when it is one of $files, still not recorded, and can be continued.
     *
     * @param array<string, string> $files migration name => path
     *
     * @return string|null its name when it was completed
     */
    public static function complete(array $files): ?string
    {
        $name = is_file(self::path()) ? trim((string) @file_get_contents(self::path())) : '';
        $connection = DB::connection();
        if ($name === '' || ! isset(MigrationPlan::notRun($files)[$name]) || ! in_array($connection->getDriverName(), ['mysql', 'mariadb', 'sqlite'], true)
            || ! (new MigrationSafety(static fn (): bool => true))->onlyBuilds($files[$name])) {
            return null;
        }
        $migration = require $files[$name];
        if (! $migration instanceof Migration || $migration->getConnection() !== null) {
            return null;
        }
        $statements = array_column($connection->pretend(static fn () => $migration->up()), 'query');
        foreach ($statements as $statement) {
            if (preg_match(self::BUILDS, $statement) !== 1) {
                return null;
            }
        }
        foreach ($statements as $statement) {
            self::run($connection, $statement);
        }
        $repository = app('migration.repository');
        $repository->log($name, $repository->getNextBatchNumber());

        return $name;
    }

    private static function run(ConnectionInterface $connection, string $statement): void
    {
        try {
            $connection->statement($statement);
        } catch (QueryException $e) {
            $code = (int) ($e->errorInfo[1] ?? 0);
            $message = (string) ($e->errorInfo[2] ?? '');
            $exists = $connection->getDriverName() === 'sqlite'
                ? preg_match('/\balready exists\b|^duplicate column name\b/', $message) === 1
                // MariaDB reports a foreign key that exists as "cannot create table, errno 121".
                : in_array($code, self::EXISTS_CODES, true) || ($code === 1005 && str_contains($message, 'errno: 121'));
            if (! $exists) {
                throw $e;
            }
        }
    }

    private static function path(): string
    {
        return UpdateRecord::dir() . '/' . self::FILE;
    }
}
