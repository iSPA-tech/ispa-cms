<?php

declare(strict_types=1);

use Cms\Core\Constants\CoreTableConstant as Tables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * workflow_instances.resume_at: when a run that waits for its queued job is due, so `cms:workflow-run-scheduled` can
 * queue it again after the queue lost the job. Null = unknown (rows older than this column): such a run is never
 * woken by the scheduler.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable(Tables::WORKFLOW_INSTANCE) || Schema::hasColumn(Tables::WORKFLOW_INSTANCE, 'resume_at')) {
            return;
        }

        Schema::table(Tables::WORKFLOW_INSTANCE, function (Blueprint $table): void {
            $table->timestamp('resume_at')->nullable();
            $table->index(['status', 'resume_at']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable(Tables::WORKFLOW_INSTANCE) && Schema::hasColumn(Tables::WORKFLOW_INSTANCE, 'resume_at')) {
            Schema::table(Tables::WORKFLOW_INSTANCE, function (Blueprint $table): void {
                $table->dropIndex(['status', 'resume_at']);
                $table->dropColumn('resume_at');
            });
        }
    }
};
