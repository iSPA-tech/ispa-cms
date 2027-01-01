<?php

declare(strict_types=1);

use Cms\Core\Constants\CoreTableConstant as Tables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Claim of the worker that executes a run ({@see \Cms\Core\Services\Execution\WorkClaim}): `claim_no` grows with every claim
 * and is compared by every write of the run; `lease_until` says when another worker may take it over. A running row without a
 * lease is from before this column and keeps the old rule (no change for 30 minutes). A step row carries the claim that wrote it.
 */
return new class extends Migration
{
    private const INDEX = 'workflow_instances_status_lease_index';

    /** MySQL adds the columns one by one: each is checked, so that an interrupted run can be repeated. */
    public function up(): void
    {
        if (Schema::hasTable(Tables::WORKFLOW_INSTANCE)) {
            $has = array_flip(Schema::getColumnListing(Tables::WORKFLOW_INSTANCE));
            $indexed = Schema::hasIndex(Tables::WORKFLOW_INSTANCE, self::INDEX);
            Schema::table(Tables::WORKFLOW_INSTANCE, static function (Blueprint $table) use ($has, $indexed): void {
                isset($has['claim_no']) || $table->unsignedBigInteger('claim_no')->default(0);
                isset($has['claimed_by']) || $table->string('claimed_by', 120)->nullable();
                isset($has['lease_until']) || $table->dateTime('lease_until')->nullable();
                $indexed || $table->index(['status', 'lease_until'], self::INDEX);
            });
        }
        if (Schema::hasTable(Tables::WORKFLOW_INSTANCE_STEP) && ! Schema::hasColumn(Tables::WORKFLOW_INSTANCE_STEP, 'claim_no')) {
            Schema::table(Tables::WORKFLOW_INSTANCE_STEP, static function (Blueprint $table): void {
                $table->unsignedBigInteger('claim_no')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable(Tables::WORKFLOW_INSTANCE) && Schema::hasIndex(Tables::WORKFLOW_INSTANCE, self::INDEX)) {
            Schema::table(Tables::WORKFLOW_INSTANCE, static fn (Blueprint $table) => $table->dropIndex(self::INDEX));
        }
        foreach ([Tables::WORKFLOW_INSTANCE => ['claim_no', 'claimed_by', 'lease_until'], Tables::WORKFLOW_INSTANCE_STEP => ['claim_no']] as $table => $columns) {
            $present = Schema::hasTable($table) ? array_values(array_intersect($columns, Schema::getColumnListing($table))) : [];
            $present === [] || Schema::dropColumns($table, $present);
        }
    }
};
