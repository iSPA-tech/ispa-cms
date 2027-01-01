<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * On SQLite the column `step_id` of workflow_instance_steps still had to be the number of a run as well: the repair of
 * 2025_12_17_200000 left the wrong key in place there. A workflow then failed at its first step, unless a run happened to
 * have that number. Other databases have the right key and are not touched.
 */
return new class extends Migration {
    private const TABLE = 'workflow_instance_steps';

    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite' || ! Schema::hasTable(self::TABLE)) {
            return;
        }
        $wrong = array_filter(Schema::getForeignKeys(self::TABLE), static fn (array $key): bool => $key['columns'] === ['step_id'] && $key['foreign_table'] === 'workflow_instances');
        if ($wrong === []) {
            return;
        }
        // SQLite builds the table anew: in one transaction, so that nobody writes in between, and with the keys switched off before
        // it, because dropping the old table would otherwise take its rows out of the agent runs that name them.
        Schema::withoutForeignKeyConstraints(static fn () => DB::transaction(static function (): void {
            Schema::table(self::TABLE, static fn (Blueprint $table) => $table->dropForeign(['step_id']));
            Schema::table(self::TABLE, static fn (Blueprint $table) => $table->foreign('step_id')->references('id')->on('workflow_steps')->cascadeOnDelete());
        }));
    }

    public function down(): void
    {
        // The wrong key does not come back.
    }
};
