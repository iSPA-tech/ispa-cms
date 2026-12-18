<?php

declare(strict_types=1);

/**
 * Fresh installs on MariaDB/MySQL with explicit_defaults_for_timestamp=OFF (the MariaDB 10.6 default).
 *
 * There the server gives the first TIMESTAMP column of a table an implicit DEFAULT CURRENT_TIMESTAMP ON UPDATE
 * CURRENT_TIMESTAMP, and every later NOT NULL TIMESTAMP column without a default an implicit '0000-00-00 00:00:00'
 * default, which Laravel's strict sql_mode (NO_ZERO_DATE) rejects: "Invalid default value". Existing databases never
 * notice, because the migration already ran; a new site fails its first deploy.
 *
 * The lint rejects, in Schema::create, a NOT NULL timestamp()/timestampTz() column that is not the first TIMESTAMP
 * column of the table, and, in Schema::table, any NOT NULL timestamp column added without a default. A column is
 * safe with ->nullable(), ->useCurrent() or ->default(...). Use dateTime() for a required instant without a default.
 */
final class MigrationTimestampDefaultsLint
{
    /**
     * @return list<string>
     */
    public static function migrationFiles(): array
    {
        $base = dirname(__DIR__, 2);
        $files = array_merge(
            glob($base.'/database/migrations/*.php') ?: [],
            glob($base.'/cms/*/database/migrations/*.php') ?: [],
        );
        sort($files);

        return $files;
    }

    /**
     * @return list<string> "table.column" entries that break a fresh install
     */
    public static function violations(string $source): array
    {
        $violations = [];
        preg_match_all(
            "/Schema::(create|table)\\(\\s*'([^']+)'\\s*,\\s*function\\s*\\([^)]*\\)\\s*(?:use\\s*\\([^)]*\\)\\s*)?\\{(.*?)\\n\\s*\\}\\);/s",
            $source,
            $blocks,
            PREG_SET_ORDER,
        );

        foreach ($blocks as [, $kind, $table, $body]) {
            $timestampColumnsSeen = 0;
            preg_match_all(
                '/\$table->(timestamps|timestampsTz|softDeletes|softDeletesTz|nullableTimestamps|timestamp|timestampTz)\(([^;]*);/s',
                $body,
                $calls,
                PREG_SET_ORDER,
            );

            foreach ($calls as [, $method, $rest]) {
                if ($method !== 'timestamp' && $method !== 'timestampTz') {
                    // Helpers that add nullable TIMESTAMP columns: they still count as earlier TIMESTAMP columns.
                    $timestampColumnsSeen++;

                    continue;
                }

                $safe = preg_match('/->(nullable|useCurrent|default)\(/', $rest) === 1;
                if (! $safe && ($kind === 'table' || $timestampColumnsSeen > 0)) {
                    $column = preg_match("/^\\s*'([^']+)'/", $rest, $name) === 1 ? $name[1] : '?';
                    $violations[] = $table.'.'.$column;
                }
                $timestampColumnsSeen++;
            }
        }

        return $violations;
    }
}

test('no migration adds a NOT NULL timestamp that a fresh MariaDB install rejects', function () {
    $found = [];
    foreach (MigrationTimestampDefaultsLint::migrationFiles() as $path) {
        foreach (MigrationTimestampDefaultsLint::violations((string) file_get_contents($path)) as $column) {
            $found[] = basename(dirname($path, 3)).'/'.basename($path).': '.$column;
        }
    }

    expect($found)->toBe([]);
});

test('the lint flags a later required timestamp and accepts safe forms', function () {
    $bad = "<?php\nSchema::create('t', function (Blueprint \$table) {\n    \$table->timestamp('a');\n    \$table->timestamp('b')->index();\n});";
    $alter = "<?php\nSchema::table('t', function (Blueprint \$table) {\n    \$table->timestamp('c');\n});";
    $good = "<?php\nSchema::create('t', function (Blueprint \$table) {\n    \$table->timestamp('a');\n    \$table->timestamp('b')->nullable();\n    \$table->timestamp('c')->useCurrent();\n    \$table->dateTime('d');\n    \$table->timestamps();\n});";

    expect(MigrationTimestampDefaultsLint::violations($bad))->toBe(['t.b'])
        ->and(MigrationTimestampDefaultsLint::violations($alter))->toBe(['t.c'])
        ->and(MigrationTimestampDefaultsLint::violations($good))->toBe([]);
});
