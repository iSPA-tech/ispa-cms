<?php

declare(strict_types=1);

use App\Models\User;
use Cms\Content\Constants\ContentTableConstant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The author list credited on posts (plan 2026-11-09-communication-authors-ratings, section 4.2 and 9.1): people an
 * admin maintains once and picks on each post as author or translator, in order. Authors belong to the active project
 * (`project_key`, as `config('ispa-cms.folder_name')`); posts have no scope column, so a credit row inherits the
 * author's scope. An author linked to a site account (`user_id`) is shown publicly only after `public_consent_at`.
 * Additive only.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable(ContentTableConstant::AUTHORS)) {
            Schema::create(ContentTableConstant::AUTHORS, static function (Blueprint $table): void {
                $table->id();
                $table->uuid()->unique();
                $table->string('project_key', 100)->default('global')->index();
                $table->string('name', 255);
                $table->string('slug', 255);
                $table->text('bio')->nullable();
                $table->unsignedBigInteger('avatar_upload_id')->nullable();
                $table->foreignIdFor(User::class)->nullable()->constrained()->nullOnDelete();
                $table->timestamp('public_consent_at')->nullable();
                $table->string('status', 20)->default('active');
                $table->timestamps();
                $table->softDeletes();

                $table->unique(['project_key', 'slug'], 'content_authors_project_slug_unique');
                $table->index(['project_key', 'status', 'name'], 'content_authors_project_status_name_index');
            });
        }

        if (!Schema::hasTable(ContentTableConstant::POST_AUTHORS)) {
            Schema::create(ContentTableConstant::POST_AUTHORS, static function (Blueprint $table): void {
                $table->id();
                $table->foreignId('post_id')->constrained(ContentTableConstant::POSTS)->cascadeOnDelete();
                $table->foreignId('author_id')->constrained(ContentTableConstant::AUTHORS)->cascadeOnDelete();
                $table->string('role', 20)->default('author');
                $table->unsignedInteger('position')->default(0);
                $table->timestamps();

                $table->unique(['post_id', 'author_id', 'role'], 'content_post_authors_post_author_role_unique');
                $table->index(['author_id', 'role'], 'content_post_authors_author_role_index');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists(ContentTableConstant::POST_AUTHORS);
        Schema::dropIfExists(ContentTableConstant::AUTHORS);
    }
};
