<?php

use Cms\Core\Constants\CoreTableConstant as Tables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recovery of a schedule whose job was lost ({@see \Cms\Core\Services\Agentic\AgentScheduleRecovery}): `run_key` names the
 * queued run, `run_steady_state` is the status after it, `overdue_at` says when it counts as lost. Null in rows from before.
 */
return new class extends Migration
{
    /** MySQL adds the columns one by one: each is checked, so that an interrupted run can be repeated. */
    public function up(): void
    {
        if (! Schema::hasTable(Tables::AGENT_SCHEDULE)) {
            return;
        }
        $has = array_flip(Schema::getColumnListing(Tables::AGENT_SCHEDULE));
        $indexed = Schema::hasIndex(Tables::AGENT_SCHEDULE, 'agent_schedules_status_overdue_index');
        Schema::table(Tables::AGENT_SCHEDULE, static function (Blueprint $table) use ($has, $indexed): void {
            isset($has['run_key']) || $table->uuid('run_key')->nullable();
            isset($has['run_steady_state']) || $table->string('run_steady_state', 20)->nullable();
            isset($has['overdue_at']) || $table->dateTime('overdue_at')->nullable();
            isset($has['recover_attempts']) || $table->unsignedInteger('recover_attempts')->default(0);
            $indexed || $table->index(['status', 'overdue_at'], 'agent_schedules_status_overdue_index');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable(Tables::AGENT_SCHEDULE) || ! Schema::hasColumn(Tables::AGENT_SCHEDULE, 'overdue_at')) {
            return;
        }
        Schema::table(Tables::AGENT_SCHEDULE, static function (Blueprint $table): void {
            $table->dropIndex('agent_schedules_status_overdue_index');
            $table->dropColumn(['run_key', 'run_steady_state', 'overdue_at', 'recover_attempts']);
        });
    }
};
