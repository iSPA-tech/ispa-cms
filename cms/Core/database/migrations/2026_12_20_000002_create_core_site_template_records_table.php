<?php

declare(strict_types=1);

use Cms\Core\Constants\CoreTableConstant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every record a website template created. `imported_hash` is the hash of the record's content at import time, so
     * going back to the previous template can tell whether the customer edited it.
     */
    public function up(): void
    {
        if (Schema::hasTable(CoreTableConstant::SITE_TEMPLATE_RECORDS)) {
            return;
        }

        Schema::create(CoreTableConstant::SITE_TEMPLATE_RECORDS, static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('run_id')->index();
            $table->string('template', 64);
            $table->string('version', 32);
            $table->string('record_type', 64);
            $table->unsignedBigInteger('record_id');
            $table->uuid('record_uuid')->nullable();
            $table->string('imported_hash', 64);
            $table->timestamp('created_at')->nullable();

            $table->index(['template', 'record_type', 'record_id']);
            $table->index(['record_type', 'record_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(CoreTableConstant::SITE_TEMPLATE_RECORDS);
    }
};
