<?php

declare(strict_types=1);

namespace Cms\Core\Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Lets SQLite refuse a run or step status that MySQL, MariaDB and PostgreSQL refuse. There the two `status` columns are
 * an ENUM or a CHECK; SQLite has a plain text column, so a wrong status passes every test and stops a real site.
 */
final class WorkflowStatusLists
{
    private const TABLES = ['workflow_instances' => 'INSTANCE_STATUSES', 'workflow_instance_steps' => 'STEP_STATUSES'];

    /** Call it after the tables have their final form: a rebuilt table loses its triggers. */
    public static function enforce(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }
        $lists = self::latest();
        foreach (self::TABLES as $table => $constant) {
            $allowed = implode(',', array_map(static fn (string $status): string => "'{$status}'", $lists[$constant]));
            foreach (['INSERT', 'UPDATE'] as $event) {
                DB::unprepared("CREATE TRIGGER IF NOT EXISTS {$table}_status_{$event} BEFORE {$event} ON {$table} "
                    . "WHEN NEW.status NOT IN ({$allowed}) BEGIN SELECT RAISE(ABORT, 'status not in the list of {$table}'); END");
            }
        }
    }

    /**
     * The lists of the latest migration that sets them.
     *
     * @return array{INSTANCE_STATUSES: list<string>, STEP_STATUSES: list<string>}
     */
    public static function latest(): array
    {
        $files = array_filter(
            glob(dirname(__DIR__, 2) . '/database/migrations/*.php') ?: [],
            static fn (string $file): bool => str_contains((string) file_get_contents($file), 'INSTANCE_STATUSES'),
        );
        sort($files);
        $migration = new \ReflectionClass(require end($files));

        return [
            'INSTANCE_STATUSES' => (array) $migration->getConstant('INSTANCE_STATUSES'),
            'STEP_STATUSES' => (array) $migration->getConstant('STEP_STATUSES'),
        ];
    }
}
