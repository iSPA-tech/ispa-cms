<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Core sitemap: one group per child sitemap and the operator's
 * per-URL include / exclude overrides. Generated XML files live in storage, not in the database.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('core_sitemap_groups')) {
            Schema::create('core_sitemap_groups', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->string('slug', 64)->unique();
                $table->string('source_key', 64)->index();
                $table->string('label', 191)->nullable();
                $table->json('filters')->nullable();
                $table->string('changefreq', 16)->nullable();
                $table->decimal('priority', 2, 1)->nullable();
                $table->string('refresh', 16)->default('daily');
                $table->boolean('enabled')->default(true);
                $table->boolean('is_auto')->default(true);
                $table->boolean('dirty')->default(true);
                $table->timestamp('last_built_at')->nullable();
                $table->timestamp('last_lastmod')->nullable();
                $table->unsignedInteger('url_count')->default(0);
                $table->unsignedSmallInteger('file_count')->default(0);
                $table->string('last_error', 500)->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('core_sitemap_overrides')) {
            Schema::create('core_sitemap_overrides', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->string('url', 2000);
                $table->string('url_hash', 64)->unique();
                $table->string('action', 16)->index();
                $table->string('note', 255)->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('core_sitemap_overrides');
        Schema::dropIfExists('core_sitemap_groups');
    }
};
