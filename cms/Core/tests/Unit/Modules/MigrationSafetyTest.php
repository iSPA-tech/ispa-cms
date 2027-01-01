<?php

declare(strict_types=1);

use Cms\Core\Services\Modules\Install\MigrationSafety;

/**
 * M7.7: an upgrade leaves the site open only for a migration the running version cannot notice. A wrong "harmless" lets
 * old code work on a changed table, so everything that is not known has to be refused.
 */
beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/migration-safety-'.bin2hex(random_bytes(6)).'/Demo/database/migrations';
    mkdir($this->dir, 0755, true);
});

afterEach(function () {
    array_map('unlink', glob($this->dir.'/*.php') ?: []);
    for ($dir = $this->dir, $i = 0; $i < 4; $i++, $dir = dirname($dir)) {
        rmdir($dir);
    }
});

/** Whether each `up()` body is accepted, read in order by one reader on a database that has only `items` and `users`. */
function msAnswers(string $dir, string ...$bodies): array
{
    $safety = new MigrationSafety(static fn (string $table): bool => in_array($table, ['items', 'users'], true));
    $answers = [];
    foreach ($bodies as $i => $body) {
        file_put_contents($file = $dir.'/'.$i.'.php', "<?php\nuse Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Database\\Schema\\Blueprint;\nuse Illuminate\\Support\\Facades\\DB;\nuse Illuminate\\Support\\Facades\\Schema;\n\nreturn new class extends Migration {\n    public function up(): void\n    {\n        {$body}\n    }\n\n    public function down(): void\n    {\n        Schema::dropIfExists('items');\n    }\n};\n");
        $answers[] = $safety->unnoticed($file);
    }

    return $answers;
}

function msTable(string $lines, string $table = 'items'): string
{
    return "Schema::table('{$table}', function (Blueprint \$table): void { {$lines} });";
}

it('accepts what the running version cannot notice', function (string $body) {
    expect(msAnswers($this->dir, $body))->toBe([true]);
})->with([
    'a new table' => ["Schema::create('notes', function (Blueprint \$table): void { \$table->id(); \$table->string('text'); \$table->unique('text'); });"],
    'a new table with rows' => ["Schema::create('notes', function (Blueprint \$table): void { \$table->id(); }); DB::table('notes')->insert(['id' => 1]);"],
    'an optional column' => [msTable("\$table->string('note')->nullable()->after('id');")],
    'a column with a default' => [msTable("\$table->boolean('hidden')->default(false);")],
    'a plain index' => [msTable("\$table->index(['id', 'name']);")],
    'a question first' => ["if (! Schema::hasColumn('items', 'note')) { ".msTable("\$table->text('note')->nullable();")." }"],
    'a unique column that starts empty' => [msTable("\$table->uuid('uuid')->nullable()->unique();")],
]);

it('refuses everything else', function (string $body) {
    expect(msAnswers($this->dir, $body))->toBe([false]);
})->with([
    'a required column' => [msTable("\$table->string('note');")],
    'a changed column' => [msTable("\$table->string('name', 40)->nullable()->change();")],
    'a dropped column' => [msTable("\$table->dropColumn('name');")],
    'a renamed column' => [msTable("\$table->renameColumn('name', 'title');")],
    'a dropped index' => [msTable("\$table->dropIndex(['name']);")],
    'a unique index on rows that exist' => [msTable("\$table->unique('name');")],
    'a unique column with one default for all' => [msTable("\$table->string('code')->nullable()->default('x')->unique();")],
    // MySQL copies the table to add the key and makes writers wait; SQLite rebuilds it and can lose a row written meanwhile.
    'a link that is emptied when the other row goes' => [msTable("\$table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();")],
    'a link that forbids a delete' => [msTable("\$table->foreignId('owner_id')->nullable()->constrained('users');")],
    'one bad column among good ones' => [msTable("\$table->string('a')->nullable(); \$table->string('b');")],
    'a change of rows' => ["DB::table('items')->update(['name' => 'x']);"],
    'raw SQL' => ["DB::statement('alter table items drop column name');"],
    'a dropped table' => ["Schema::dropIfExists('items');"],
    'a renamed table' => ["Schema::rename('items', 'things');"],
    'a model' => ["\\App\\Models\\User::query()->update(['name' => 'x']);"],
    'a method of its own' => ['$this->fill();'],
    'a function that is not known' => ['some_helper();'],
    'code from elsewhere' => ["require __DIR__.'/other.php';"],
    'a table named by a variable' => ["\$name = 'items'; Schema::table(\$name, function (Blueprint \$table): void { \$table->string('note'); });"],
    'another connection' => ["Schema::connection('second')->table('items', function (Blueprint \$table): void { \$table->string('note')->nullable(); });"],
    'nullable(false) is a required column' => [msTable("\$table->string('code')->nullable(false);")],
    'a nullable whose answer cannot be read' => [msTable("\$table->string('code')->nullable(\$this->optional);")],
    'default(null) is no default' => [msTable("\$table->string('code')->default(null);")],
    'useCurrent(false) is no default' => [msTable("\$table->timestamp('seen_at')->useCurrent(false);")],
    'rows in a new table that forbid deleting a user' => ["Schema::create('notes', function (Blueprint \$table): void { \$table->id(); \$table->foreignId('user_id')->constrained('users'); }); DB::table('notes')->insert(['user_id' => 1]);"],
    'another table reached through the connection of a new one' => ["Schema::create('notes', function (Blueprint \$table): void { \$table->id(); }); DB::table('notes')->getConnection()->table('items')->delete();"],
    'another table reached through a join' => ["Schema::create('notes', function (Blueprint \$table): void { \$table->id(); }); DB::table('notes')->crossJoin('items')->update(['items.name' => 'x']);"],
    'a function called by its name in a string' => ["('unlink')('/tmp/x');"],
    'a method called through an array' => ["[\$this, 'fill']();"],
    'a chain that goes on with a computed name' => [msTable("\$table->string('name')->nullable()->{'change'}();")],
    'nothing to read' => [''],
]);

it('knows a table that an earlier migration of the same update creates, but not one that was there', function () {
    $create = static fn (string $table): string => "if (! Schema::hasTable('{$table}')) { Schema::create('{$table}', function (Blueprint \$table): void { \$table->id(); \$table->string('text'); }); }";
    $change = static fn (string $table): string => msTable("\$table->dropColumn('text');", $table);

    expect(msAnswers($this->dir, $create('notes'), $change('notes'), $create('items'), $change('items')))->toBe([true, true, true, false]);
});

it('refuses a file it cannot read', function () {
    expect((new MigrationSafety(static fn (): bool => false))->unnoticed($this->dir.'/none.php'))->toBeFalse();
});
