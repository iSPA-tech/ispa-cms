<?php

declare(strict_types=1);

use Cms\Core\Constants\CoreTableConstant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each "use" of a website template and each switch back to the previous one. The newest row is the state the
     * site is meant to be in; it is written in the same transaction as the content changes, before active.json, so a
     * process that stops between the two leaves a mismatch that can be found and repaired.
     */
    public function up(): void
    {
        if (Schema::hasTable(CoreTableConstant::SITE_TEMPLATE_SWITCHES)) {
            return;
        }

        Schema::create(CoreTableConstant::SITE_TEMPLATE_SWITCHES, static function (Blueprint $table): void {
            $table->id();
            $table->string('action', 16);
            $table->string('template', 64);
            $table->string('version', 32);
            $table->string('previous_template', 64)->nullable();
            $table->string('previous_version', 32)->nullable();
            $table->unsignedBigInteger('run_id')->nullable();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->longText('state');
            $table->char('state_hash', 64);
            $table->timestamp('created_at')->nullable();

            $table->index('template');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(CoreTableConstant::SITE_TEMPLATE_SWITCHES);
    }
};
