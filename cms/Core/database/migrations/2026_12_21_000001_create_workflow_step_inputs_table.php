<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Inputs an AI step sent, kept only for steps that set `record_inputs` (WorkflowStepInputStore): secrets removed,
     * size capped, deleted by `cms:workflow-step-inputs-prune` after `record_inputs_keep_days`. Read by CLI replay only;
     * no API serves this table.
     */
    public function up(): void
    {
        if (! Schema::hasTable('workflow_step_inputs')) {
            Schema::create('workflow_step_inputs', static function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('instance_step_id')->index();
                $table->unsignedBigInteger('instance_id')->index();
                $table->string('step_code', 191);
                $table->json('inputs')->nullable();
                $table->string('prompt_sha256', 64)->nullable();
                $table->unsignedInteger('bytes')->default(0);
                $table->boolean('truncated')->default(false);
                $table->timestamp('created_at')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_step_inputs');
    }
};
