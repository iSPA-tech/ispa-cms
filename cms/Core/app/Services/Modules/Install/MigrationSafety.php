<?php

declare(strict_types=1);

namespace Cms\Core\Services\Modules\Install;

use Closure;

/**
 * Reads the source of a migration and says whether running code of the version before it can possibly notice it.
 *
 * It proves, it does not guess: only an `up()` made entirely of the forms below is accepted, and one unknown call is
 * enough to refuse the whole file.
 *  - creating a table, and anything done to a table an earlier or the same pending migration creates;
 *  - on a table that exists: new columns that are nullable or have a default, and plain indexes. Code that does not know
 *    such a column reads and writes its rows as before;
 *  - questions (`Schema::hasTable()`, `Schema::hasColumn()`, the driver name) and control flow around those.
 * Not accepted, for instance: a required column, a changed, renamed or dropped one, a unique index on existing data, a
 * foreign key on a table that exists (MySQL copies the whole table and makes writers wait for it, SQLite rebuilds it and
 * can lose a row written meanwhile), raw SQL, a model, a write to a table that exists, and a call whose name is computed.
 */
final class MigrationSafety
{
    private const QUESTIONS = ['hastable', 'hascolumn', 'hascolumns', 'hasindex', 'getdrivername'];

    /** Blueprint methods that add one column. */
    private const COLUMN_TYPES = [
        'biginteger', 'binary', 'boolean', 'char', 'date', 'datetime', 'datetimetz', 'decimal', 'double', 'enum', 'float',
        'foreignid', 'foreignulid', 'foreignuuid', 'integer', 'ipaddress', 'json', 'jsonb', 'longtext', 'mediuminteger',
        'mediumtext', 'smallinteger', 'string', 'text', 'time', 'timestamp', 'timestamptz', 'tinyinteger', 'tinytext', 'ulid',
        'unsignedbiginteger', 'unsigneddecimal', 'unsignedinteger', 'unsignedmediuminteger', 'unsignedsmallinteger',
        'unsignedtinyinteger', 'uuid', 'year',
    ];

    /** Blueprint methods whose columns are nullable by themselves. */
    private const NULLABLE_COLUMNS = ['timestamps', 'timestampstz', 'nullabletimestamps', 'softdeletes', 'softdeletestz', 'softdeletesdatetime', 'nullablemorphs', 'nullableuuidmorphs', 'nullableulidmorphs'];

    /** What may follow a new column. `nullable`, `default`, `useCurrent` and `unique` have conditions of their own. */
    private const COLUMN_MODIFIERS = ['nullable', 'default', 'usecurrent', 'comment', 'after', 'first', 'index', 'unsigned', 'charset', 'collation', 'unique'];

    /** What else may be said about the columns and keys of a table nobody knows yet. */
    private const NEW_TABLE_MODIFIERS = [
        'id', 'increments', 'bigincrements', 'mediumincrements', 'smallincrements', 'tinyincrements', 'morphs', 'uuidmorphs', 'ulidmorphs',
        'numericmorphs', 'foreignidfor', 'remembertoken', 'geometry', 'point', 'set', 'vector', 'primary', 'foreign', 'references', 'on', 'constrained',
        'ondelete', 'onupdate', 'cascadeondelete', 'cascadeonupdate', 'restrictondelete', 'restrictonupdate', 'nullondelete', 'nullonupdate',
        'noactionondelete', 'noactiononupdate', 'fulltext', 'autoincrement', 'usecurrentonupdate', 'storedas', 'virtualas', 'invisible',
        'engine', 'algorithm', 'language', 'change', 'dropcolumn', 'renamecolumn', 'dropindex', 'dropunique', 'dropforeign', 'dropprimary',
        'renameindex', 'droptimestamps', 'dropsoftdeletes',
    ];

    /** Calls on the rows of a new table that stay with them. */
    private const NEW_TABLE_ROWS = [
        'insert', 'insertorignore', 'insertgetid', 'updateorinsert', 'upsert', 'update', 'delete', 'where', 'orwhere', 'wherein', 'wherenotin',
        'wherenull', 'wherenotnull', 'exists', 'doesntexist', 'count', 'value', 'max', 'min',
    ];

    /** Functions and classes that only make a value. */
    private const VALUES = ['now', 'json_encode', 'str', 'carbon', 'blueprint'];

    /** Methods of those values: `now()->toDateTimeString()`. */
    private const VALUE_METHODS = ['todatetimestring', 'todatestring', 'tostring', 'format', 'uuid', 'subday', 'addday'];

    /** @var array<string, true> tables that are new to the running code */
    private array $new = [];

    /** @var array<string, true> new tables with a foreign key: a row in one can refuse what the running code deletes */
    private array $linked = [];

    /** @var array<string, string> imported classes of the file being read: short name => full name */
    private array $imports = [];

    private string $moduleDir = '';

    /**
     * @param Closure(string): bool $tableExists whether the database has this table now
     */
    public function __construct(private readonly Closure $tableExists)
    {
    }

    /** Files have to be given in the order they run: what one creates, a later one may change. */
    public function unnoticed(string $file): bool
    {
        $source = @file_get_contents($file);
        if (! is_string($source)) {
            return false;
        }
        $this->moduleDir = dirname($file, 3);
        preg_match_all('/^use\s+([\w\\\\]+?)(?:\s+as\s+(\w+))?;/m', $source, $uses, PREG_SET_ORDER);
        $this->imports = [];
        foreach ($uses as $use) {
            $this->imports[$use[2] ?? substr((string) strrchr('\\' . $use[1], '\\'), 1)] = $use[1];
        }
        $body = self::upBody(token_get_all($source));

        return $body !== [] && ! self::callsUnnamed($body) && $this->statementsAreSafe($body);
    }

    /**
     * Whether `up()` does nothing but create tables and change their structure, without asking anything first. Such a
     * migration can be taken apart into its statements ({@see InterruptedMigration}).
     */
    public function onlyBuilds(string $file): bool
    {
        $body = self::upBody(token_get_all((string) @file_get_contents($file)));
        if ($body === [] || self::callsUnnamed($body)) {
            return false;
        }
        foreach ($body as $i => $token) {
            if (self::isForbidden($token)) {
                return false;
            }
            if (self::text($body, $i + 1) !== '(' || ! self::isName($token)) {
                continue;
            }
            $name = strtolower(self::text($body, $i));
            $before = self::text($body, $i - 1);
            $known = match (true) {
                $before === '::' => strtolower(self::className(self::text($body, $i - 2))) === 'schema' && in_array($name, ['create', 'table'], true),
                in_array($before, ['->', '?->'], true) => strtolower(self::text($body, $i - 2)) !== '$this',
                default => false,
            };
            if (! $known) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether something is called without its name standing there: `$f()`, `('unlink')()`, `[$this, 'fill']()`,
     * `$table->{'change'}()`, `$class::make()`.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private static function callsUnnamed(array $tokens): bool
    {
        foreach ($tokens as $i => $token) {
            $next = $tokens[$i + 1] ?? '';
            if ($next === '(' && (in_array($token, [')', ']', '}', '"'], true) || is_array($token) && in_array($token[0], [T_VARIABLE, T_CONSTANT_ENCAPSED_STRING], true))) {
                return true;
            }
            if (is_array($token) && in_array($token[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true)
                && ($next === '{' || $next === '$' || is_array($next) && $next[0] === T_VARIABLE)) {
                return true;
            }
            if (is_array($token) && $token[0] === T_VARIABLE && is_array($next) && $next[0] === T_DOUBLE_COLON) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens significant tokens
     */
    private function statementsAreSafe(array $tokens): bool
    {
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            if (self::isForbidden($tokens[$i])) {
                return false;
            }
            if (self::text($tokens, $i + 1) !== '(' || ! self::isName($tokens[$i])) {
                continue;
            }
            $name = strtolower(self::text($tokens, $i));
            $before = self::text($tokens, $i - 1);
            $class = $before === '::' ? strtolower(self::className(self::text($tokens, $i - 2))) : '';
            $end = self::closing($tokens, $i + 1);
            $arguments = array_slice($tokens, $i + 2, $end - $i - 2);
            if ($class === 'schema' && in_array($name, ['create', 'table'], true)) {
                $table = $this->tableName($arguments);
                if ($name === 'create') {
                    if (! $this->isNewTableCode($arguments, self::structureCalls())) {
                        return false;
                    }
                    if ($table !== null && ! ($this->tableExists)($table)) {
                        $this->new[$table] = true;
                    }
                } elseif ($table !== null && isset($this->new[$table]) ? ! $this->isNewTableCode($arguments, self::structureCalls()) : ! $this->addsOnly($arguments)) {
                    return false;
                }
                foreach ($table === null ? [] : $arguments as $argument) {
                    if (is_array($argument) && in_array(strtolower($argument[1]), ['constrained', 'foreign'], true)) {
                        $this->linked[$table] = true;
                    }
                }
                $i = $end;
            } elseif ($class === 'db' && $name === 'table') {
                $table = $this->tableName($arguments);
                $stop = self::statementEnd($tokens, $i);
                if ($table === null || ! isset($this->new[$table]) || isset($this->linked[$table])
                    || ! $this->isNewTableCode(array_slice($tokens, $end + 1, $stop - $end - 1), self::NEW_TABLE_ROWS)) {
                    return false;
                }
                $i = $stop;
            } elseif (! in_array($class, ['schema', 'db'], true) && ! ($class === '' && in_array($before, ['->', '?->'], true) && $name === 'getdrivername')) {
                return false;
            } elseif (! in_array($name, self::QUESTIONS, true) && ! (in_array($name, ['getconnection', 'connection'], true) && $arguments === [])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private static function structureCalls(): array
    {
        return [...self::COLUMN_TYPES, ...self::NULLABLE_COLUMNS, ...self::COLUMN_MODIFIERS, ...self::NEW_TABLE_MODIFIERS];
    }

    /**
     * Whether code that works on a table nobody knows yet stays with that table.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     * @param list<string>                                  $calls  methods that do
     */
    private function isNewTableCode(array $tokens, array $calls): bool
    {
        foreach ($tokens as $i => $token) {
            if (self::isForbidden($token)) {
                return false;
            }
            if (self::text($tokens, $i + 1) !== '(') {
                continue;
            }
            $name = strtolower(self::text($tokens, $i));
            $before = self::text($tokens, $i - 1);
            if (in_array($before, ['->', '?->'], true)) {
                $chained = self::text($tokens, $i - 2) === ')';
                if (strtolower(self::text($tokens, $i - 2)) === '$this' || ! in_array($name, $calls, true) && ! ($chained && in_array($name, self::VALUE_METHODS, true))) {
                    return false;
                }
            } elseif ($before === '::') {
                $class = strtolower(self::className(self::text($tokens, $i - 2)));
                if (! in_array($class, self::VALUES, true) && ! ($class === 'schema' && in_array($name, self::QUESTIONS, true))) {
                    return false;
                }
            } elseif (self::isName($token) && ! in_array($name, self::VALUES, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a `Schema::table()` closure adds nothing but optional columns and plain indexes.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens arguments of the call
     */
    private function addsOnly(array $tokens): bool
    {
        $count = count($tokens);
        $chains = 0;
        for ($i = 0; $i < $count; $i++) {
            if (self::isForbidden($tokens[$i])) {
                return false;
            }
            if (self::text($tokens, $i + 1) !== '(' || ! self::isName($tokens[$i])) {
                continue;
            }
            $name = strtolower(self::text($tokens, $i));
            $before = self::text($tokens, $i - 1);
            if ($before === '::' && strtolower(self::className(self::text($tokens, $i - 2))) === 'schema' && in_array($name, self::QUESTIONS, true)) {
                $i = self::closing($tokens, $i + 1);

                continue;
            }
            // The start of `$table->type(...)->modifier(...);`
            if ($before !== '->' || ! is_array($tokens[$i - 2]) || $tokens[$i - 2][0] !== T_VARIABLE || $tokens[$i - 2][1] === '$this') {
                return false;
            }
            [$calls, $end] = self::chain($tokens, $i);
            if ($calls === null || ! $this->isOptional($calls)) {
                return false;
            }
            $chains++;
            $i = $end;
        }

        return $chains > 0;
    }

    /**
     * @param list<array{0: string, 1: list<array{0: int, 1: string, 2: int}|string>}> $calls the Blueprint method and the modifiers after it, each with its arguments
     */
    private function isOptional(array $calls): bool
    {
        $first = array_shift($calls)[0];
        if ($first === 'index' || in_array($first, self::NULLABLE_COLUMNS, true)) {
            return $calls === [];
        }
        $names = array_column($calls, 0);
        if (! in_array($first, self::COLUMN_TYPES, true) || array_diff($names, self::COLUMN_MODIFIERS) !== []) {
            return false;
        }
        $filled = false;
        foreach ($calls as [$name, $arguments]) {
            // `nullable(false)` and `useCurrent(false)` say the opposite, and `default(null)` says nothing.
            if (in_array($name, ['nullable', 'usecurrent'], true) && $arguments !== [] || $name === 'default' && ! $this->isValue($arguments)) {
                return false;
            }
            $filled = $filled || $name === 'default' || $name === 'usecurrent';
        }
        $nullable = in_array('nullable', $names, true);

        return ($nullable || $filled)
            // Rows of the running code carry no value: many empty ones are fine, the same default twice is not.
            && (! in_array('unique', $names, true) || ($nullable && ! $filled));
    }

    /**
     * A value that stands there and is not null: a string, a number, a boolean, or a class constant that is a string.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private function isValue(array $tokens): bool
    {
        if (($tokens[0] ?? '') === '-') {
            array_shift($tokens);
        }

        return match (count($tokens)) {
            1 => is_array($tokens[0]) && (in_array($tokens[0][0], [T_CONSTANT_ENCAPSED_STRING, T_LNUMBER, T_DNUMBER], true) || in_array(strtolower($tokens[0][1]), ['true', 'false'], true)),
            3 => self::text($tokens, 1) === '::' && $this->constantOf(self::text($tokens, 0), self::text($tokens, 2)) !== null,
            default => false,
        };
    }

    /**
     * Method names and arguments of the call chain that starts with the name at $i, and the index of its last token. Null names when an
     * argument calls something that is not known.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     *
     * @return array{0: list<array{0: string, 1: list<array{0: int, 1: string, 2: int}|string>}>|null, 1: int}
     */
    private static function chain(array $tokens, int $i): array
    {
        $calls = [];
        while (true) {
            $end = self::closing($tokens, $i + 1);
            $calls[] = [strtolower(self::text($tokens, $i)), array_slice($tokens, $i + 2, $end - $i - 2)];
            for ($j = $i + 2; $j < $end; $j++) {
                if (self::text($tokens, $j + 1) === '(' && $tokens[$j] !== '(' && self::text($tokens, $j) !== ',') {
                    return [null, $end];
                }
            }
            if (self::text($tokens, $end + 1) !== '->' || self::text($tokens, $end + 3) !== '(') {
                return [$calls, $end];
            }
            $i = $end + 2;
        }
    }

    /**
     * The table named by the first argument: written out, or a constant of a class. Null when it is anything else; such
     * a table counts as one that exists.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $arguments
     */
    private function tableName(array $arguments): ?string
    {
        if (count($arguments) === 1 || self::text($arguments, 1) === ',') {
            return preg_match('/^([\'"])([\w.]+)\1$/', self::text($arguments, 0), $match) === 1 ? $match[2] : null;
        }

        return self::text($arguments, 1) === '::' && (count($arguments) === 3 || self::text($arguments, 3) === ',')
            ? $this->constantOf(self::text($arguments, 0), self::text($arguments, 2)) : null;
    }

    /**
     * Value of a class constant. A class of the module itself is read from the new version's file, because this process
     * may have the version before it loaded.
     */
    private function constantOf(string $class, string $name): ?string
    {
        $class = $this->imports[$class] ?? ltrim($class, '\\');
        $own = 'Cms\\' . preg_replace('/-\d[\w.]*$/', '', basename($this->moduleDir)) . '\\';
        if (str_starts_with($class, $own)) {
            $source = (string) @file_get_contents($this->moduleDir . '/app/' . str_replace('\\', '/', substr($class, strlen($own))) . '.php');

            return preg_match('/\bconst\s+(?:string\s+)?' . preg_quote($name, '/') . '\s*=\s*([\'"])([\w.]+)\1\s*;/', $source, $match) === 1 ? $match[2] : null;
        }
        $value = str_starts_with($class, 'Cms\\') && class_exists($class) && defined($class . '::' . $name) ? constant($class . '::' . $name) : null;

        return is_string($value) ? $value : null;
    }

    /** `require`, `eval`, `new` and shell quotes: code or effects that are not visible here. */
    private static function isForbidden(array|string $token): bool
    {
        return $token === '`' || (is_array($token) && in_array($token[0], [T_NEW, T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE, T_EVAL, T_EXIT, T_THROW], true));
    }

    private static function isName(array|string $token): bool
    {
        return is_array($token) && in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE], true);
    }

    private static function className(string $name): string
    {
        return in_array(strtolower($name), ['schema', 'db', '\illuminate\support\facades\schema', '\illuminate\support\facades\db', '\illuminate\support\str', '\illuminate\support\carbon'], true)
            ? basename(str_replace('\\', '/', $name)) : (str_contains($name, '\\') ? $name : ucfirst($name));
    }

    /**
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private static function text(array $tokens, int $i): string
    {
        return isset($tokens[$i]) ? (is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i]) : '';
    }

    /**
     * Index of the parenthesis that closes the one at $open.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private static function closing(array $tokens, int $open): int
    {
        $depth = 0;
        for ($i = $open, $count = count($tokens); $i < $count; $i++) {
            if ($tokens[$i] === '(') {
                $depth++;
            } elseif ($tokens[$i] === ')' && --$depth === 0) {
                return $i;
            }
        }

        return count($tokens);
    }

    /**
     * Index of the `;` that ends the statement at $from.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private static function statementEnd(array $tokens, int $from): int
    {
        $depth = 0;
        for ($i = $from, $count = count($tokens); $i < $count; $i++) {
            $text = self::text($tokens, $i);
            if (in_array($text, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                if (--$depth < 0) {
                    return $i;
                }
            } elseif ($text === ';' && $depth === 0) {
                return $i;
            }
        }

        return count($tokens);
    }

    /**
     * Significant tokens between the braces of `up()`; empty when there is no such method.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $all
     *
     * @return list<array{0: int, 1: string, 2: int}|string>
     */
    private static function upBody(array $all): array
    {
        $tokens = array_values(array_filter($all, static fn (array|string $t): bool => ! is_array($t) || ! in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        $body = [];
        $depth = 0;
        $inside = false;
        foreach ($tokens as $i => $token) {
            if (! $inside) {
                $inside = is_array($token) && $token[0] === T_STRING && strtolower($token[1]) === 'up'
                    && is_array($tokens[$i - 1] ?? null) && $tokens[$i - 1][0] === T_FUNCTION;

                continue;
            }
            $opens = $token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true));
            if ($opens && $depth++ === 0) {
                continue;
            }
            if ($token === '}' && --$depth === 0) {
                break;
            }
            if ($depth > 0) {
                $body[] = $token;
            }
        }

        return $body;
    }
}
