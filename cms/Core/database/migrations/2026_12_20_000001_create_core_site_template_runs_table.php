<?php

declare(strict_types=1);

use Cms\Core\Constants\CoreTableConstant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One website template download run: verify the signed package, place its files, then import its content.
     */
    public function up(): void
    {
        if (Schema::hasTable(CoreTableConstant::SITE_TEMPLATE_RUNS)) {
            return;
        }

        Schema::create(CoreTableConstant::SITE_TEMPLATE_RUNS, static function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('template', 64)->index();
            $table->string('version', 32);
            $table->string('status', 20)->default('queued')->index();
            $table->string('step', 32)->nullable();
            $table->string('error_code', 100)->nullable();
            $table->json('error_detail')->nullable();
            $table->json('items')->nullable();
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(CoreTableConstant::SITE_TEMPLATE_RUNS);
    }
};
