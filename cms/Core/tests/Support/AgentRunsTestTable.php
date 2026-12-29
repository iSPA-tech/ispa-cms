<?php

declare(strict_types=1);

namespace Cms\Core\Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The `agent_runs` columns a workflow run reads before each step, for tests that build only the tables they need: did
 * somebody ask to stop an agent of this run? Without the table the answer is unknown and the run ends.
 */
final class AgentRunsTestTable
{
    public static function create(): void
    {
        if (Schema::hasTable('agent_runs')) {
            return;
        }

        Schema::create('agent_runs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workflow_instance_id')->nullable();
            $table->string('operator_request_state')->nullable();
            $table->timestamps();
        });
    }
}
