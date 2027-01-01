<?php

declare(strict_types=1);

use Cms\Core\Constants\CoreTableConstant as Tables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Messages stored in the transaction of the change they belong to ({@see \Cms\Core\Services\Execution\Outbox}). */
return new class extends Migration
{
    /** MySQL makes the table first and then every key on its own: each is checked, so that an interrupted run can be repeated. */
    public function up(): void
    {
        Schema::hasTable(Tables::OUTBOX) || Schema::create(Tables::OUTBOX, static function (Blueprint $table): void {
            $table->id();
            $table->string('message_id', 191);
            $table->string('topic', 100);
            $table->json('payload');
            $table->string('state', 12);
            $table->unsignedBigInteger('claim_no')->default(0);
            $table->string('claimed_by', 120)->nullable();
            $table->dateTime('lease_until')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            // Jobs that the relay sent while the message was waiting; not attempts to deliver it.
            $table->unsignedInteger('relays')->default(0);
            // Not before this time; and the time after which the relay takes the message up itself.
            $table->dateTime('available_at');
            $table->dateTime('overdue_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamps();
        });
        $unique = Schema::hasIndex(Tables::OUTBOX, ['message_id']);
        $missing = array_filter(['overdue_at', 'lease_until', 'updated_at'], static fn (string $time): bool => ! Schema::hasIndex(Tables::OUTBOX, ['state', $time]));
        Schema::table(Tables::OUTBOX, static function (Blueprint $table) use ($unique, $missing): void {
            $unique || $table->unique('message_id');
            foreach ($missing as $time) {
                $table->index(['state', $time]);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Tables::OUTBOX);
    }
};
