<?php

declare(strict_types=1);

use Cms\Core\Constants\CoreTableConstant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When a website template run that waits continues on a site without a queue worker: the scheduled
     * `cms:site-template-resume` command picks up runs whose `next_attempt_at` has passed. `resume_hop` counts the
     * fresh-process continuations that waited for content importers.
     */
    public function up(): void
    {
        if (! Schema::hasTable(CoreTableConstant::SITE_TEMPLATE_RUNS)) {
            return;
        }

        Schema::table(CoreTableConstant::SITE_TEMPLATE_RUNS, static function (Blueprint $table): void {
            if (! Schema::hasColumn(CoreTableConstant::SITE_TEMPLATE_RUNS, 'next_attempt_at')) {
                $table->timestamp('next_attempt_at')->nullable()->index();
            }
            if (! Schema::hasColumn(CoreTableConstant::SITE_TEMPLATE_RUNS, 'resume_hop')) {
                $table->unsignedSmallInteger('resume_hop')->default(0);
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable(CoreTableConstant::SITE_TEMPLATE_RUNS)) {
            return;
        }

        Schema::table(CoreTableConstant::SITE_TEMPLATE_RUNS, static function (Blueprint $table): void {
            if (Schema::hasColumn(CoreTableConstant::SITE_TEMPLATE_RUNS, 'next_attempt_at')) {
                $table->dropIndex(['next_attempt_at']);
                $table->dropColumn('next_attempt_at');
            }
            if (Schema::hasColumn(CoreTableConstant::SITE_TEMPLATE_RUNS, 'resume_hop')) {
                $table->dropColumn('resume_hop');
            }
        });
    }
};
