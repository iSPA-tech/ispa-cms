<?php

use Cms\Content\Constants\ContentTableConstant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasColumn(ContentTableConstant::POSTS, 'workflow_origin_key')) {
            return;
        }

        Schema::table(ContentTableConstant::POSTS, static function (Blueprint $table) {
            $table->string('workflow_origin_key', 191)->nullable()->unique();
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn(ContentTableConstant::POSTS, 'workflow_origin_key')) {
            return;
        }

        Schema::table(ContentTableConstant::POSTS, static function (Blueprint $table) {
            $table->dropUnique(['workflow_origin_key']);
            $table->dropColumn('workflow_origin_key');
        });
    }
};
