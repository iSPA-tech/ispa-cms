<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(\Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

/*
 * On a new SQLite site every workflow failed at its first step: the column of the step had to be the number of a run as well.
 * No test saw it, because tests of workflows ask SQLite to look at foreign keys at the end of a transaction that never ends.
 */
it('knows one key for the step of a run, and it is the step', function (): void {
    $keys = array_filter(Schema::getForeignKeys('workflow_instance_steps'), static fn (array $key): bool => $key['columns'] === ['step_id']);

    expect(array_column($keys, 'foreign_table'))->toBe(['workflow_steps']);
});

it('repairs a site that has rows without losing one', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'keys');
    config(['database.connections.old_site' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => true]]);
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('old_site');
    try {
        DB::unprepared('create table workflow_steps (id integer primary key);
            create table workflow_instances (id integer primary key);
            create table workflow_instance_steps (id integer primary key autoincrement not null, instance_id integer, step_id integer, status varchar not null default \'pending\',
                foreign key(step_id) references workflow_instances(id) on delete cascade, foreign key(instance_id) references workflow_instances(id) on delete cascade,
                foreign key(step_id) references workflow_steps(id) on delete cascade);
            create table agent_runs (id integer primary key, parent_workflow_step_id integer references workflow_instance_steps(id) on delete set null);
            insert into workflow_steps values (1), (7); insert into workflow_instances values (1);
            insert into workflow_instance_steps values (5, 1, 1, \'success\'); insert into agent_runs values (3, 5);');
        $migration = require base_path('cms/Core/database/migrations/2026_12_31_100001_point_steps_of_workflow_runs_at_their_step.php');

        $migration->up();
        $migration->up();

        expect(DB::table('workflow_instance_steps')->get()->map(fn ($row) => (array) $row)->all())->toBe([['id' => 5, 'instance_id' => 1, 'step_id' => 1, 'status' => 'success']])
            ->and(DB::table('agent_runs')->value('parent_workflow_step_id'))->toBe(5)
            ->and((int) DB::scalar('pragma foreign_keys'))->toBe(1);
        // Step 7 is no run, and that is fine now; a step that does not exist is still refused.
        DB::table('workflow_instance_steps')->insert(['instance_id' => 1, 'step_id' => 7]);
        expect(fn () => DB::table('workflow_instance_steps')->insert(['instance_id' => 1, 'step_id' => 9]))->toThrow(\Illuminate\Database\QueryException::class);
    } finally {
        DB::setDefaultConnection($default);
        DB::purge('old_site');
        unlink($file);
    }
});
