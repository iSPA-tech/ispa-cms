<?php

declare(strict_types=1);

namespace Cms\Core\Models\Workflows;

use Illuminate\Database\Eloquent\Model;

/**
 * The inputs one AI step execution sent (see WorkflowStepInputStore). Never served by an API.
 */
final class WorkflowStepInput extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'workflow_step_inputs';

    protected $fillable = ['instance_step_id', 'instance_id', 'step_code', 'inputs', 'prompt_sha256', 'bytes', 'truncated'];

    protected $casts = [
        'instance_step_id' => 'integer',
        'instance_id' => 'integer',
        'inputs' => 'array',
        'bytes' => 'integer',
        'truncated' => 'boolean',
    ];
}
