<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

namespace Cms\Core\Models\Workflows;

use App\Models\User;
use App\Support\TokenGate;
use Cms\Core\Constants\CoreTableConstant as Tables;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Cms\Core\Services\Agentic\HeldWorkflowRuns;
use Cms\Core\Workflows\Runtime\WorkflowGraphExecutor;
use Illuminate\Support\Facades\Schema;

/**
 * Running instance of a workflow project execution.
 *
 * Represents a single execution of a workflow project against a specific
 * target entity. Tracks overall execution status, context snapshot, timing,
 * and the resume point for paused workflows. Contains the collection of
 * individual step executions.
 *
 * ==== Properties - Fields
 * @property int         $id
 * @property int         $project_id         Foreign key to the workflow project definition
 * @property string|null $target_type        Polymorphic target model type
 * @property int|null    $target_id          Polymorphic target model ID
 * @property string      $status             Execution status (pending, running, paused, completed, failed)
 * @property array|null  $context_snapshot   Contextual data snapshot at execution start
 * @property int|null    $resume_step_id     Step to resume from when unpausing
 * @property \Carbon\Carbon|null $started_at  When execution began
 * @property \Carbon\Carbon|null $finished_at When execution ended
 * @property \Carbon\Carbon|null $created_at
 * @property \Carbon\Carbon|null $updated_at
 * @property \Carbon\Carbon|null $deleted_at
 * @property int|null    $delegated_by_user_id User the instance acts for (null when nobody delegated it)
 * @property int|null    $error_workflow_project_id Project's error workflow, recorded when this run failed
 * @property int         $usage_tokens_in     Tokens sent, summed from steps' meta.usage (executor-written)
 * @property int         $usage_tokens_out    Tokens received, summed from steps' meta.usage (executor-written)
 * @property float       $usage_cost_usd      USD spent, summed from steps' meta.usage (executor-written)
 * @property int         $usage_unknown_calls ai_spend steps that reported no cost
 * @property int|null    $version_id          Workflow version this run executes (set when it is created; null = refused)
 * @property int|null    $root_instance_id    First run of the sub-workflow chain (null = this run is its own root)
 * @property int|null    $parent_instance_id  Run that started this one with execute_workflow (null = no parent)
 * @property string|null $subject_resource    Resource of the record the run (or its parent) was started on
 * @property string|null $subject_uuid        UUID of that record
 * @property float|null  $chain_budget_usd    Chain cost cap this run works under (root: its version's, child: its parent's; null = none)
 * @property \Carbon\Carbon|null $resume_at   When a run waiting for its queued job is due (null = unknown)
 * @property string|null $start_key           The one event that started the run (unique; null = the start has no key)
 *
 * ==== Relationships
 * @property-read \Cms\Core\Models\Workflows\WorkflowProject $project The workflow project definition
 * @property-read \Illuminate\Database\Eloquent\Collection|WorkflowInstanceStep[] $steps Individual step executions
 * @property-read \App\Models\User|null $delegatedBy User the instance acts for
 *
 * @mixin \Eloquent
 * @package Cms\Core\Models\Workflows
 * @author  iSPA Team
 * @since   8.0.0 (2026-03-17)
 */
class WorkflowInstance extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = Tables::WORKFLOW_INSTANCE;

    protected $fillable = [
        'project_id',
        'target_type',
        'target_id',
        'status',
        'context_snapshot',
        'resume_step_id',
        'started_at',
        'finished_at',
        'delegated_by_user_id',
        'error_workflow_project_id',
        'version_id',
        'root_instance_id',
        'parent_instance_id',
        'subject_resource',
        'subject_uuid',
        'chain_budget_usd',
        'start_key',
        'resume_at',
    ];

    protected $casts = [
        'project_id' => 'integer',
        'target_id' => 'integer',
        'context_snapshot' => 'array',
        'resume_step_id' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'resume_at' => 'datetime',
        'delegated_by_user_id' => 'integer',
        'error_workflow_project_id' => 'integer',
        'root_instance_id' => 'integer',
        'parent_instance_id' => 'integer',
        'usage_tokens_in' => 'integer',
        'usage_tokens_out' => 'integer',
        'usage_cost_usd' => 'float',
        'usage_unknown_calls' => 'integer',
        'chain_budget_usd' => 'float',
        'version_id' => 'integer',
    ];

    /**
     * When a run fails, start its project's error workflow; when a sub-workflow run in `wait` or `join` mode ends,
     * continue or wake its parent (lane N3, orchestration O-2b). Both are queued jobs, so the status change commits first.
     *
     * When a run is cancelled or fails, its open wait-mode and join children are cancelled (SubWorkflowService::
     * cancelOpenChildren). A stop request (`cancelling`) on a parent waiting for its child has no executor or queued
     * job to acknowledge it, so it is acknowledged here after the commit (the run becomes `cancelled`, which cancels
     * its children in turn). These hooks see Eloquent saves only; conditional query-builder updates cascade explicitly.
     */
    protected static function booted(): void
    {
        // A run that becomes ready for its queued job is due now, unless a later time was set. The sweep that queues
        // lost runs again reads it (WorkflowProjectRunService::requeueOverdue()). A run the emergency stop holds has no
        // due time. A database without the column yet is left as it is.
        static::saving(static function (self $instance): void {
            if ($instance->isDirty('status') && in_array($instance->status, WorkflowGraphExecutor::CLAIMABLE_STATUSES, true)
                && $instance->resume_at?->isFuture() !== true
                && !HeldWorkflowRuns::isHeld($instance)
                && Schema::hasColumn($instance->getTable(), 'resume_at')) {
                $instance->resume_at = now();
            }
        });

        static::updated(static function (self $instance): void {
            if (! $instance->wasChanged('status')) {
                return;
            }

            if ($instance->status === 'failed' && ($instance->error_workflow_project_id
                || WorkflowProject::query()->whereKey($instance->project_id)->value('error_workflow_project_id'))) {
                \Cms\Core\Services\Workflow\Triggers\WorkflowFailedMessages::put((int) $instance->id);
            }

            // A `wait` child continues its execute_workflow parent; a `join` child wakes a parent waiting for its group.
            if (in_array(data_get($instance->context_snapshot, 'trigger.meta.mode'), ['wait', 'join'], true)
                && data_get($instance->context_snapshot, 'trigger.meta.parent_instance_id')
                && \Cms\Core\Services\Workflow\Triggers\SubWorkflowService::isFinished($instance)) {
                \Cms\Core\Services\Workflow\Triggers\ResumeParentWorkflowJob::dispatch($instance->id);
            }

            $instance->endedWithOpenChildren = in_array($instance->status, ['cancelled', 'failed'], true);

            // A stop on a parent waiting for its child: no executor or queued job will acknowledge it (a pending, queued
            // or waiting run is acknowledged by RunWorkflowInstanceJob). Acknowledge it once the stop request commits,
            // so its agent run closes too and the `cancelled` save cascades to the children. getOriginal() still holds
            // the status before this save while `updated` fires.
            if ($instance->status === 'cancelling'
                && $instance->getOriginal('status') === \Cms\Core\Services\Workflow\Triggers\SubWorkflowService::AWAITING_STATUS) {
                $instanceId = (int) $instance->id;
                \Illuminate\Support\Facades\DB::afterCommit(static fn () => app(\Cms\Core\Services\Agentic\AgentRunControlService::class)
                    ->acknowledgeRequestedStopForInstance($instanceId, 'Stop acknowledged while the run waited for its child.'));
            }
        });
    }

    /** Set by the `updated` event for {@see save()}. */
    private bool $endedWithOpenChildren = false;

    /** A change of the status and the message that announces a failure are stored together. */
    public function save(array $options = []): bool
    {
        if (! $this->exists || ! $this->isDirty('status')) {
            return parent::save($options);
        }
        $this->endedWithOpenChildren = false;
        $saved = $this->getConnection()->transaction(fn (): bool => parent::save($options));

        // The children are ended after the outermost commit: their approvals and agent runs are locked before a workflow
        // run (RunOwnership), and a deadlock swallowed in here would leave the caller without its transaction. A process
        // that dies before this, or a failure, leaves them to WorkflowProjectRunService::endChildrenOfEndedRuns().
        if ($this->endedWithOpenChildren) {
            $this->endedWithOpenChildren = false;
            $ended = clone $this;
            \Illuminate\Support\Facades\DB::afterCommit(static function () use ($ended): void {
                try {
                    app(\Cms\Core\Services\Workflow\Triggers\SubWorkflowService::class)->cancelChildrenOfEnded($ended);
                } catch (\Throwable $e) {
                    report($e);
                }
            });
        }

        return $saved;
    }

    /**
     * Get the workflow project definition this instance is based on.
     * @return BelongsTo
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(WorkflowProject::class, 'project_id');
    }

    /**
     * The workflow version this run executes.
     * @return BelongsTo
     */
    public function version(): BelongsTo
    {
        return $this->belongsTo(WorkflowVersion::class, 'version_id');
    }

    /**
     * Get all individual step executions within this instance.
     * @return HasMany
     */
    public function steps(): HasMany
    {
        return $this->hasMany(WorkflowInstanceStep::class, 'instance_id');
    }

    /**
     * Get the user this instance acts for (set when the instance is created, never from workflow context).
     * @return BelongsTo
     */
    public function delegatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delegated_by_user_id');
    }

    /**
     * The user whose rights a step of this run may use: null when nobody delegated it, or when that account was deleted,
     * locked or set inactive since. `delegatedBy` still names the person.
     */
    public function activeDelegate(): ?User
    {
        $user = $this->delegatedBy()->first();

        return $user instanceof User && TokenGate::ownerIsActive($user) ? $user : null;
    }
}
