<?php

declare(strict_types=1);

use Cms\Core\Constants\CoreTableConstant as Tables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Run attribution for workflow cost (P0-4).
 *
 * - workflow_instances: root_instance_id (first run of a sub-workflow chain; null = the run is its own root),
 *   subject_resource / subject_uuid (the record the run, or its parent, was started on).
 * - core_ai_call_logs: workflow_instance_id / workflow_step_code of the step that made the call.
 *
 * All columns are nullable: existing rows stay unattributed and MariaDB 10.6 needs no new defaults.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable(Tables::WORKFLOW_INSTANCE) && ! Schema::hasColumn(Tables::WORKFLOW_INSTANCE, 'root_instance_id')) {
            Schema::table(Tables::WORKFLOW_INSTANCE, function (Blueprint $table): void {
                $table->unsignedBigInteger('root_instance_id')->nullable()->index();
                $table->string('subject_resource', 100)->nullable();
                $table->string('subject_uuid', 64)->nullable();
                $table->index(['subject_resource', 'subject_uuid'], 'workflow_instances_subject_index');
            });
        }

        if (Schema::hasTable(Tables::AI_CALL_LOGS) && ! Schema::hasColumn(Tables::AI_CALL_LOGS, 'workflow_instance_id')) {
            Schema::table(Tables::AI_CALL_LOGS, function (Blueprint $table): void {
                $table->unsignedBigInteger('workflow_instance_id')->nullable()->index();
                $table->string('workflow_step_code', 100)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable(Tables::WORKFLOW_INSTANCE) && Schema::hasColumn(Tables::WORKFLOW_INSTANCE, 'root_instance_id')) {
            Schema::table(Tables::WORKFLOW_INSTANCE, function (Blueprint $table): void {
                $table->dropIndex('workflow_instances_subject_index');
                $table->dropIndex(['root_instance_id']);
                $table->dropColumn(['root_instance_id', 'subject_resource', 'subject_uuid']);
            });
        }

        if (Schema::hasTable(Tables::AI_CALL_LOGS) && Schema::hasColumn(Tables::AI_CALL_LOGS, 'workflow_instance_id')) {
            Schema::table(Tables::AI_CALL_LOGS, function (Blueprint $table): void {
                $table->dropIndex(['workflow_instance_id']);
                $table->dropColumn(['workflow_instance_id', 'workflow_step_code']);
            });
        }
    }
};
