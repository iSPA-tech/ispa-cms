<?php

declare(strict_types=1);

use Cms\Core\Constants\CoreTableConstant as Tables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Daily and run-chain cost caps for workflows (P0-5).
 *
 * - workflow_projects: budget_max_cost_per_day (USD a project may spend per day, null = config default) and
 *   budget_max_cost_per_chain (USD a run and all its sub-workflow runs may spend, null = no cap). Both are frozen
 *   into the published version's run settings; runs never read them from this row.
 * - workflow_instances: chain_budget_usd, the chain cap a run works under (a root run copies its version's
 *   budget_max_cost_per_chain, a child copies its parent's; null = no chain cap).
 *
 * All columns are nullable: existing projects and runs keep behaving as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable(Tables::WORKFLOW_PROJECT) && ! Schema::hasColumn(Tables::WORKFLOW_PROJECT, 'budget_max_cost_per_day')) {
            Schema::table(Tables::WORKFLOW_PROJECT, function (Blueprint $table): void {
                $table->decimal('budget_max_cost_per_day', 12, 4)->nullable();
                $table->decimal('budget_max_cost_per_chain', 12, 4)->nullable();
            });
        }

        if (Schema::hasTable(Tables::WORKFLOW_INSTANCE) && ! Schema::hasColumn(Tables::WORKFLOW_INSTANCE, 'chain_budget_usd')) {
            Schema::table(Tables::WORKFLOW_INSTANCE, function (Blueprint $table): void {
                $table->decimal('chain_budget_usd', 12, 4)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable(Tables::WORKFLOW_PROJECT) && Schema::hasColumn(Tables::WORKFLOW_PROJECT, 'budget_max_cost_per_day')) {
            Schema::table(Tables::WORKFLOW_PROJECT, function (Blueprint $table): void {
                $table->dropColumn(['budget_max_cost_per_day', 'budget_max_cost_per_chain']);
            });
        }

        if (Schema::hasTable(Tables::WORKFLOW_INSTANCE) && Schema::hasColumn(Tables::WORKFLOW_INSTANCE, 'chain_budget_usd')) {
            Schema::table(Tables::WORKFLOW_INSTANCE, function (Blueprint $table): void {
                $table->dropColumn('chain_budget_usd');
            });
        }
    }
};
