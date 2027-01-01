<?php

declare(strict_types=1);

use Cms\Core\Constants\CoreTableConstant as Tables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Outside effects and the requests made for them ({@see \Cms\Core\Services\Execution\EffectLedger}). Metadata only, no content. */
return new class extends Migration
{
    /** MySQL makes the table first and then every key on its own: each is checked, so that an interrupted run can be repeated. */
    public function up(): void
    {
        if (! Schema::hasTable(Tables::EFFECTS)) {
            Schema::create(Tables::EFFECTS, static function (Blueprint $table): void {
                $table->id();
                $table->string('effect_key', 191);
                $table->string('kind', 60);
                $table->string('provider', 60);
                $table->string('owner_type', 60);
                $table->string('owner_id', 64);
                $table->char('request_hash', 64);
                $table->string('state', 12);
                $table->string('provider_ref', 191)->nullable();
                $table->boolean('needs_person')->default(false);
                $table->timestamps();
            });
        }
        $key = Schema::hasIndex(Tables::EFFECTS, ['effect_key']);
        $owner = Schema::hasIndex(Tables::EFFECTS, ['owner_type', 'owner_id']);
        $person = Schema::hasIndex(Tables::EFFECTS, ['needs_person', 'updated_at']);
        Schema::table(Tables::EFFECTS, static function (Blueprint $table) use ($key, $owner, $person): void {
            $key || $table->unique('effect_key');
            $owner || $table->index(['owner_type', 'owner_id']);
            $person || $table->index(['needs_person', 'updated_at']);
        });
        if (! Schema::hasTable(Tables::EFFECT_ATTEMPTS)) {
            Schema::create(Tables::EFFECT_ATTEMPTS, static function (Blueprint $table): void {
                $table->id();
                $table->foreignId('effect_id');
                $table->unsignedInteger('attempt_no');
                $table->unsignedBigInteger('claim_no');
                $table->string('outcome', 12);
                $table->string('provider_ref', 191)->nullable();
                $table->unsignedSmallInteger('http_status')->nullable();
                $table->string('source', 60)->nullable();
                $table->unsignedBigInteger('settled_by')->nullable();
                $table->timestamps();
            });
        }
        $unique = Schema::hasIndex(Tables::EFFECT_ATTEMPTS, ['effect_id', 'attempt_no']);
        $linked = Schema::getForeignKeys(Tables::EFFECT_ATTEMPTS) !== [];
        Schema::table(Tables::EFFECT_ATTEMPTS, static function (Blueprint $table) use ($unique, $linked): void {
            $unique || $table->unique(['effect_id', 'attempt_no']);
            $linked || $table->foreign('effect_id')->references('id')->on(Tables::EFFECTS)->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Tables::EFFECT_ATTEMPTS);
        Schema::dropIfExists(Tables::EFFECTS);
    }
};
