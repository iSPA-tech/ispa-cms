<?php

declare(strict_types=1);

namespace Cms\Core\Tests\Feature;

use Cms\Core\Constants\CoreTableConstant as Tables;
use Cms\Core\Contracts\Recovery\RecoveryAction;
use Cms\Core\Services\Execution\OutboxRecovery;
use Cms\Core\Services\Recovery\RecoveryRegistry;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The migrations of the execution contracts run twice, on tables with old rows, and can be taken back. */
final class ExecutionMigrationsTest extends TestCase
{
    private const FILES = ['200100_add_claim_to_workflow_instances', '200200_create_core_effects_tables', '200300_create_core_outbox_table', '200400_add_ai_budget_reservations'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->down();
        foreach ([Tables::AI_CALL_LOGS, Tables::WORKFLOW_INSTANCE_STEP, Tables::WORKFLOW_INSTANCE] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create(Tables::WORKFLOW_INSTANCE, static function (Blueprint $table): void {
            $table->id();
            $table->string('status');
        });
        Schema::create(Tables::WORKFLOW_INSTANCE_STEP, static fn (Blueprint $table) => $table->id());
        Schema::create(Tables::AI_CALL_LOGS, static function (Blueprint $table): void {
            $table->id();
            $table->decimal('cost_usd', 12, 6)->default(0);
        });
        DB::table(Tables::WORKFLOW_INSTANCE)->insert(['status' => 'running']);
        DB::table(Tables::AI_CALL_LOGS)->insert(['cost_usd' => 1.5]);
    }

    public function test_they_run_twice_keep_old_rows_and_can_be_taken_back(): void
    {
        $this->up();
        $this->up();

        $run = DB::table(Tables::WORKFLOW_INSTANCE)->first();
        $this->assertSame(['running', 0, null], [$run->status, (int) $run->claim_no, $run->lease_until], 'An old running row has no lease, so nobody takes it over.');
        $call = DB::table(Tables::AI_CALL_LOGS)->first();
        $this->assertEqualsWithDelta(1.5, (float) $call->cost_usd, 0.0001);
        $this->assertNull($call->state);
        foreach ([Tables::EFFECTS, Tables::EFFECT_ATTEMPTS, Tables::OUTBOX, Tables::AI_BUDGET_COUNTERS] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }

        $this->down();
        $this->assertFalse(Schema::hasColumn(Tables::WORKFLOW_INSTANCE, 'claim_no'));
        $this->assertFalse(Schema::hasColumn(Tables::AI_CALL_LOGS, 'state'));
        $this->assertFalse(Schema::hasTable(Tables::OUTBOX));
        $this->assertSame([1, 1], [DB::table(Tables::WORKFLOW_INSTANCE)->count(), DB::table(Tables::AI_CALL_LOGS)->count()]);
        $this->up();
    }

    /** MySQL commits every ALTER on its own, so a run that ends in the middle leaves some of the columns. */
    public function test_an_interrupted_run_can_be_repeated(): void
    {
        Schema::table(Tables::WORKFLOW_INSTANCE, static fn (Blueprint $table) => $table->unsignedBigInteger('claim_no')->default(0));
        Schema::table(Tables::AI_CALL_LOGS, static fn (Blueprint $table) => $table->string('state', 12)->nullable());

        $this->up();

        $this->assertTrue(Schema::hasColumns(Tables::WORKFLOW_INSTANCE, ['claimed_by', 'lease_until']));
        $this->assertTrue(Schema::hasColumns(Tables::AI_CALL_LOGS, ['reserved_usd', 'expires_at', 'reconciled_at', 'reconciled_by', 'reconcile_source', 'scopes']));
        $this->assertTrue(Schema::hasIndex(Tables::WORKFLOW_INSTANCE, 'workflow_instances_status_lease_index'));
        $this->assertTrue(Schema::hasIndex(Tables::AI_CALL_LOGS, ['state', 'expires_at']));
    }

    /** Code that is live before its migration has run must not fail every minute. */
    public function test_the_relay_is_registered_and_quiet_before_its_table_exists(): void
    {
        $entry = app(RecoveryRegistry::class)->all()[OutboxRecovery::KEY] ?? null;

        $this->assertInstanceOf(OutboxRecovery::class, $entry);
        $this->assertSame(['pending' => RecoveryAction::DispatchAgain, 'claimed' => RecoveryAction::Resume], $entry->states());
        $this->assertFalse($entry->hasWork());
        $this->assertSame([], $entry->overdue(5));
    }

    private function up(): void
    {
        foreach (self::FILES as $file) {
            $this->migration($file)->up();
        }
    }

    private function down(): void
    {
        foreach (array_reverse(self::FILES) as $file) {
            $this->migration($file)->down();
        }
    }

    private function migration(string $file): object
    {
        return require base_path("cms/Core/database/migrations/2026_12_28_{$file}.php");
    }
}
