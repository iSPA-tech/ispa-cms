<?php

declare(strict_types=1);

use Cms\Core\Constants\CoreTableConstant as Tables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * workflow_instances.start_key: names the one event that started a run (a queued agent schedule run, a webhook event),
 * so a second delivery of that event finds the run instead of starting another. Null = the start has no such key.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable(Tables::WORKFLOW_INSTANCE) || Schema::hasColumn(Tables::WORKFLOW_INSTANCE, 'start_key')) {
            return;
        }

        Schema::table(Tables::WORKFLOW_INSTANCE, function (Blueprint $table): void {
            $table->string('start_key', 191)->nullable()->unique();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable(Tables::WORKFLOW_INSTANCE) && Schema::hasColumn(Tables::WORKFLOW_INSTANCE, 'start_key')) {
            Schema::table(Tables::WORKFLOW_INSTANCE, function (Blueprint $table): void {
                $table->dropUnique(['start_key']);
                $table->dropColumn('start_key');
            });
        }
    }
};
