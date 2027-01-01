<?php

declare(strict_types=1);

uses(\Cms\Core\Tests\TestCase::class, \Cms\Core\Tests\Support\MigratesProbeModule::class);

use App\Support\Updates\UpdateGate;
use Cms\Core\Services\Modules\Install\InterruptedMigration;
use Cms\Core\Services\Modules\Install\UpdateMigrationLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M7.7: the process that runs the migrations of an update. SQLite here; what needs a server is in
 * cms/Core/tests/Concurrency/UpdateMigrateTest.php.
 */
beforeEach(function () {
    config(['database.connections.probe' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true], 'database.default' => 'probe']);
    app('migration.repository')->createRepository();
    Schema::create('items', function ($table): void {
        $table->id();
        $table->string('name');
    });
    $this->setUpProbe();
});

afterEach(fn () => $this->tearDownProbe());

const UM_BUILD = "Schema::table('items', function (Blueprint \$table): void { \$table->string('code')->nullable(); }); Schema::table('items', function (Blueprint \$table): void { \$table->string('note')->nullable()->index(); });";

test('it runs the migrations and says which ones it started', function () {
    $this->probeMigration('2026_01_01_000001_build', UM_BUILD);

    [$exit, $result] = $this->migrateProbe();

    expect($exit)->toBe(0)
        ->and($result)->toMatchArray(['state' => 'done', 'touched' => ['2026_01_01_000001_build'], 'running' => null, 'error' => null])
        ->and(Schema::hasColumns('items', ['code', 'note']))->toBeTrue();
});

test('a migration that died between two of its statements is completed, not started again', function () {
    $this->probeMigration('2026_01_01_000001_build', UM_BUILD);
    Schema::table('items', fn ($table) => $table->string('code')->nullable());
    $this->probeDiedIn('2026_01_01_000001_build');

    [$exit, $result] = $this->migrateProbe();

    expect($exit)->toBe(0, (string) ($result['error'] ?? ''))
        ->and($result['touched'])->toBe(['2026_01_01_000001_build'])
        ->and(Schema::hasColumns('items', ['code', 'note']))->toBeTrue()
        ->and(Schema::hasIndex('items', ['note']))->toBeTrue()
        ->and(DB::table('migrations')->pluck('migration')->all())->toBe(['2026_01_01_000001_build'])
        ->and(is_file($this->probeDir.'/state/ispa-update-migration'))->toBeFalse();
});

test('a migration that nobody saw die gets no such help: what is there already may belong to something else', function () {
    $this->probeMigration('2026_01_01_000001_build', UM_BUILD);
    Schema::table('items', fn ($table) => $table->string('code')->nullable());

    [$exit, $result] = $this->migrateProbe();

    expect($exit)->toBe(1)->and($result['error'])->toContain('duplicate column')
        // This one is known now, so the next attempt finishes it.
        ->and($this->migrateProbe()[0])->toBe(0);
});

test('a migration that does more than build is run again as it is', function (string $up) {
    $this->probeMigration('2026_01_01_000001_more', $up);
    $this->probeDiedIn('2026_01_01_000001_more');

    expect(InterruptedMigration::complete(\Cms\Core\Services\Modules\Install\MigrationPlan::files($this->probeDir.'/Probe')))->toBeNull()
        ->and(DB::table('migrations')->count())->toBe(0);
})->with([
    'rows' => [UM_BUILD." DB::table('items')->insert(['name' => 'x']);"],
    'a question' => ["if (! Schema::hasColumn('items', 'code')) { ".UM_BUILD.' }'],
    'raw SQL' => ["DB::statement('alter table items add code text');"],
    'a dropped column' => ["Schema::table('items', function (Blueprint \$table): void { \$table->dropColumn('name'); });"],
]);

test('an error that is not "this exists already" stops the completion', function () {
    $this->probeMigration('2026_01_01_000001_build', "Schema::table('nowhere', function (Blueprint \$table): void { \$table->string('code')->nullable(); });");
    $this->probeDiedIn('2026_01_01_000001_build');

    [$exit, $result] = $this->migrateProbe();

    expect($exit)->toBe(1)->and($result['error'])->toContain('nowhere')->and(DB::table('migrations')->count())->toBe(0);
});

test('it never migrates a version it was not started for', function () {
    $this->probeMigration('2026_01_01_000001_build', UM_BUILD);

    expect($this->migrateProbe(['--expect' => '1.2.0'])[0])->toBe(1)
        ->and(Schema::hasColumn('items', 'code'))->toBeFalse();
});

test('it does not start beside another migration run', function () {
    $this->probeMigration('2026_01_01_000001_build', UM_BUILD);
    $other = new UpdateMigrationLock();
    expect($other->acquire(0))->toBeTrue();

    expect($this->migrateProbe()[0])->toBe(UpdateGate::EXIT_REFUSED)
        ->and(Schema::hasColumn('items', 'code'))->toBeFalse();
    $other->release();

    expect($this->migrateProbe()[0])->toBe(0);
});

test('it does not report success while a migration of the version is still to run', function () {
    // Something else recorded nothing: the runner is told that everything is done, but the table says otherwise.
    $this->probeMigration('2026_01_01_000001_build', "DB::table('migrations')->where('migration', '2026_01_01_000000_first')->delete();");
    $this->probeMigration('2026_01_01_000000_first', '');

    [$exit, $result] = $this->migrateProbe();

    expect($exit)->toBe(1)->and($result['error'])->toContain('still to run: 2026_01_01_000000_first');
});
