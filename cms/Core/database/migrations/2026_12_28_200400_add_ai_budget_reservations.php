<?php

declare(strict_types=1);

use Cms\Core\Constants\CoreTableConstant as Tables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reservation of AI cost before a call ({@see \Cms\Core\Services\Ai\Usage\AiBudgetReservations}): one counter row per scope,
 * and the state of the reservation on the row of the call. A call without a state is from before the reservations.
 */
return new class extends Migration
{
    private const COLUMNS = ['state', 'reserved_usd', 'expires_at', 'reconciled_at', 'reconciled_by', 'reconcile_source', 'scopes'];

    public function up(): void
    {
        if (! Schema::hasTable(Tables::AI_BUDGET_COUNTERS)) {
            Schema::create(Tables::AI_BUDGET_COUNTERS, static function (Blueprint $table): void {
                $table->id();
                $table->string('scope_key', 120);
                $table->decimal('spent_usd', 14, 6)->default(0);
                $table->decimal('reserved_usd', 14, 6)->default(0);
                $table->decimal('uncertain_usd', 14, 6)->default(0);
                $table->timestamps();
            });
        }
        if (! Schema::hasIndex(Tables::AI_BUDGET_COUNTERS, ['scope_key'])) {
            Schema::table(Tables::AI_BUDGET_COUNTERS, static fn (Blueprint $table) => $table->unique('scope_key'));
        }
        if (Schema::hasTable(Tables::AI_CALL_LOGS)) {
            // MySQL adds the columns one by one: each is checked, so that an interrupted run can be repeated.
            $has = array_flip(Schema::getColumnListing(Tables::AI_CALL_LOGS));
            $indexed = Schema::hasIndex(Tables::AI_CALL_LOGS, ['state', 'expires_at']);
            Schema::table(Tables::AI_CALL_LOGS, static function (Blueprint $table) use ($has, $indexed): void {
                isset($has['state']) || $table->string('state', 12)->nullable();
                isset($has['reserved_usd']) || $table->decimal('reserved_usd', 14, 6)->nullable();
                isset($has['expires_at']) || $table->dateTime('expires_at')->nullable();
                isset($has['reconciled_at']) || $table->dateTime('reconciled_at')->nullable();
                isset($has['reconciled_by']) || $table->unsignedBigInteger('reconciled_by')->nullable();
                isset($has['reconcile_source']) || $table->string('reconcile_source', 60)->nullable();
                isset($has['scopes']) || $table->json('scopes')->nullable();
                $indexed || $table->index(['state', 'expires_at']);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable(Tables::AI_CALL_LOGS)) {
            if (Schema::hasIndex(Tables::AI_CALL_LOGS, ['state', 'expires_at'])) {
                Schema::table(Tables::AI_CALL_LOGS, static fn (Blueprint $table) => $table->dropIndex(['state', 'expires_at']));
            }
            $present = array_values(array_intersect(self::COLUMNS, Schema::getColumnListing(Tables::AI_CALL_LOGS)));
            $present === [] || Schema::dropColumns(Tables::AI_CALL_LOGS, $present);
        }
        Schema::dropIfExists(Tables::AI_BUDGET_COUNTERS);
    }
};
