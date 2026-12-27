<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * workflow_publish_receipts.state: `processing` while a post is on its way, `uncertain` when the provider may have
 * taken it, `posted` when it has. Null = posted (rows older than this column were written only after a success).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('workflow_publish_receipts') || Schema::hasColumn('workflow_publish_receipts', 'state')) {
            return;
        }

        Schema::table('workflow_publish_receipts', function (Blueprint $table): void {
            $table->string('state', 20)->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('workflow_publish_receipts') && Schema::hasColumn('workflow_publish_receipts', 'state')) {
            Schema::table('workflow_publish_receipts', function (Blueprint $table): void {
                $table->dropColumn('state');
            });
        }
    }
};
