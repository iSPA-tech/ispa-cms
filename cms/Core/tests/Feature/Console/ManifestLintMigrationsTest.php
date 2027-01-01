<?php

declare(strict_types=1);

uses(\Cms\Core\Tests\TestCase::class);

use Illuminate\Support\Facades\File;

/** M7.7: what module.json says about its migrations decides whether an upgrade closes the site, so it is checked. */
beforeEach(function () {
    $this->root = sys_get_temp_dir().'/manifest-lint-migrations-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->root.'/Sample/database/migrations');
    foreach (['2026_01_01_000001_change_note' => "\$table->string('note', 40)->change();", '2026_01_01_000002_drop_note' => "\$table->dropColumn('note');"] as $name => $line) {
        File::put($this->root.'/Sample/database/migrations/'.$name.'.php', "<?php\nuse Illuminate\\Support\\Facades\\Schema;\nreturn new class extends Illuminate\\Database\\Migrations\\Migration {\n    public function up(): void\n    {\n        Schema::table('samples', function (\$table): void { {$line} });\n    }\n};\n");
    }
});

afterEach(fn () => File::deleteDirectory($this->root));

function mlmLint(string $root, array $migrations): \Illuminate\Testing\PendingCommand
{
    File::put($root.'/Sample/module.json', json_encode(['name' => 'Sample', 'version' => '1.0.0', 'migrations' => $migrations]));

    return test()->artisan('cms:manifest-lint', ['--path' => $root]);
}

test('a declared migration has to exist', function (string $list) {
    mlmLint($this->root, [$list => ['2026_01_01_000009_missing']])->expectsOutputToContain("migrations.{$list} names a missing file")->assertFailed();
})->with(['online', 'compatible']);

test('a migration that drops something cannot be declared harmless', function (string $list) {
    mlmLint($this->root, [$list => ['2026_01_01_000002_drop_note.php']])->expectsOutputToContain("migrations.{$list} names a migration that drops or renames something")->assertFailed();
})->with(['online', 'compatible']);

test('a declaration of a migration that changes nothing the old version needs passes', function () {
    mlmLint($this->root, ['online' => ['2026_01_01_000001_change_note'], 'compatible' => ['2026_01_01_000001_change_note.php'], 'irreversible' => ['2026_01_01_000002_drop_note']])->assertSuccessful();
});
