<?php

declare(strict_types=1);

namespace Cms\Core\Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The `settings` table for tests that build only the tables they need.
 *
 * Every agent run, approval and workflow run asks the emergency stop first, and the stop is read from this table. A
 * test without the table has a switch that cannot be read, which counts as on.
 */
final class SettingsTestTable
{
    public static function create(): void
    {
        if (Schema::hasTable('settings')) {
            return;
        }

        Schema::create('settings', function (Blueprint $table): void {
            $table->id();
            $table->string('setting_key');
            $table->text('value')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }
}
