<?php

declare(strict_types=1);

use Cms\Core\Constants\CoreTableConstant as Tables;
use Cms\Core\Services\Workflow\WorkflowProjectRunService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * workflow_instances.parent_instance_id: the run that started this one with `execute_workflow` (null = no parent).
 *
 * Runs still in progress get it from `context_snapshot.trigger.meta.parent_instance_id`, read in PHP chunks so the
 * backfill needs no JSON SQL (SQLite and MariaDB alike). Finished runs stay null. The column is nullable, so MariaDB
 * 10.6 needs no new default.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable(Tables::WORKFLOW_INSTANCE) || Schema::hasColumn(Tables::WORKFLOW_INSTANCE, 'parent_instance_id')) {
            return;
        }

        Schema::table(Tables::WORKFLOW_INSTANCE, function (Blueprint $table): void {
            $table->unsignedBigInteger('parent_instance_id')->nullable()->index();
        });

        $statuses = array_merge(WorkflowProjectRunService::IN_PROGRESS_STATUSES, ['awaiting_approval']);
        DB::table(Tables::WORKFLOW_INSTANCE)
            ->whereIn('status', $statuses)
            ->select(['id', 'context_snapshot'])
            ->orderBy('id')
            ->chunkById(200, function ($rows): void {
                foreach ($rows as $row) {
                    $snapshot = is_string($row->context_snapshot) ? json_decode($row->context_snapshot, true) : null;
                    $parentId = (int) data_get($snapshot, 'trigger.meta.parent_instance_id', 0);
                    if ($parentId > 0) {
                        DB::table(Tables::WORKFLOW_INSTANCE)->where('id', $row->id)->update(['parent_instance_id' => $parentId]);
                    }
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasTable(Tables::WORKFLOW_INSTANCE) && Schema::hasColumn(Tables::WORKFLOW_INSTANCE, 'parent_instance_id')) {
            Schema::table(Tables::WORKFLOW_INSTANCE, function (Blueprint $table): void {
                $table->dropIndex(['parent_instance_id']);
                $table->dropColumn('parent_instance_id');
            });
        }
    }
};
