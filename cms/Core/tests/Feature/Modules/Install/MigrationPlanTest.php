<?php

declare(strict_types=1);

uses(\Cms\Core\Tests\TestCase::class, \Cms\Core\Tests\Support\MigratesProbeModule::class);

use Cms\Core\Services\Modules\Install\MigrationPlan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** M7.7: what an update may do with the site while it migrates, from the files and what their author declares. */
beforeEach(function () {
    config(['database.connections.probe' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'database.default' => 'probe']);
    app('migration.repository')->createRepository();
    Schema::create('items', fn ($table) => $table->id());
    $this->setUpProbe();
    $this->dir = $this->probeDir.'/Probe';
    $this->declare = fn (array $migrations) => file_put_contents($this->dir.'/module.json', json_encode(['name' => 'Probe', 'version' => '1.1.0', 'migrations' => $migrations]));
});

afterEach(fn () => $this->tearDownProbe());

const MP_UNKNOWN = "DB::table('items')->update(['id' => 1]);";
const MP_ADD = "Schema::table('items', function (Blueprint \$table): void { \$table->string('note')->nullable(); });";
const MP_DROP = "Schema::table('items', function (Blueprint \$table): void { \$table->dropColumn('name'); });";

test('a declaration of iSPA counts for what the source does not prove', function () {
    foreach (['m1', 'm2', 'm3'] as $name) {
        $this->probeMigration($name, MP_UNKNOWN);
    }
    $this->probeMigration('m4', MP_ADD);
    ($this->declare)(['online' => ['m1.php'], 'compatible' => ['m2']]);

    expect(MigrationPlan::of($this->dir)->pending)->toBe(['m1' => 'online', 'm2' => 'compatible', 'm3' => 'closed', 'm4' => 'online']);
});

test('nobody can declare a migration harmless that drops something', function () {
    $this->probeMigration('m1', MP_DROP);
    $this->probeMigration('m2', MP_DROP);
    ($this->declare)(['online' => ['m1'], 'compatible' => ['m2']]);

    expect(MigrationPlan::of($this->dir)->pending)->toBe(['m1' => 'closed', 'm2' => 'closed']);
});

test('what a partner declares does not count, what the source proves does', function () {
    $this->probeMigration('m1', MP_UNKNOWN);
    $this->probeMigration('m2', MP_UNKNOWN);
    $this->probeMigration('m3', MP_ADD);
    ($this->declare)(['online' => ['m1'], 'compatible' => ['m2']]);

    expect(MigrationPlan::of($this->dir, false)->pending)->toBe(['m1' => 'closed', 'm2' => 'closed', 'm3' => 'online']);
});

test('a migration that ran is no longer pending', function () {
    $this->probeMigration('m1', MP_UNKNOWN);
    DB::table('migrations')->insert(['migration' => 'm1', 'batch' => 1]);

    expect(MigrationPlan::of($this->dir)->pending)->toBe([])->and(MigrationPlan::of($this->dir)->needsClosedSite())->toBeFalse();
});

test('a Core update counts the migrations of every module in the release and of every module this site runs from elsewhere', function () {
    // The probe stands in the new release here, and as an enabled module of the site below.
    $this->probeMigration('m1', MP_UNKNOWN);
    ($this->declare)(['online' => ['m1']]);
    $tree = $this->probeDir.'/tree';
    mkdir($tree.'/cms', 0755, true);
    mkdir($tree.'/database/migrations', 0755, true);
    copy($this->dir.'/database/migrations/m1.php', $tree.'/database/migrations/m0.php');
    $this->app['modules']->shouldReceive('allEnabled')->andReturn(['probe' => $this->app['modules']->find('Probe')]);

    // From elsewhere: its declaration does not count.
    expect(MigrationPlan::ofSite($tree)->pending)->toBe(['m0' => 'closed', 'm1' => 'closed']);

    rename($this->dir, $tree.'/cms/Probe');
    expect(MigrationPlan::ofSite($tree)->pending)->toBe(['m0' => 'closed', 'm1' => 'online']);
});

test('the version before fits only when nothing unknown was started', function () {
    $pending = ['a' => 'online', 'b' => 'compatible', 'c' => 'closed'];

    expect(MigrationPlan::oldVersionFits(['a', 'b'], $pending))->toBeTrue()
        ->and(MigrationPlan::oldVersionFits(['a', 'c'], $pending))->toBeFalse()
        ->and(MigrationPlan::oldVersionFits(['x'], $pending))->toBeFalse();
});
