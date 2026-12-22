<?php

declare(strict_types=1);

namespace Cms\Core\Services\Workflow\StepInputs;

use Cms\Core\Models\Workflows\WorkflowInstanceStep;
use Cms\Core\Models\Workflows\WorkflowStepInput;
use Cms\Core\Services\Security\LogRedactor;

/**
 * Keeps the inputs of AI steps that set `record_inputs`, so one step can be sent again on its own (AiPromptReplay).
 * Values under secret-looking keys are removed and secrets or personal data inside string values (rendered prompt text)
 * are masked (LogRedactor::redactSecretText; digests such as `prompt_sha256` are kept); a record over `record_inputs_max_bytes` keeps only its size and prompt
 * hash; records older than `record_inputs_keep_days` are pruned. The table is read by CLI replay only.
 */
final class WorkflowStepInputStore
{
    /** Keys whose values are never kept, at any depth. */
    private const SECRET_KEY = '/(pass(word)?|secret|token|api[_-]?key|authori[sz]ation|cookie|credential|private[_-]?key)/i';

    /** Keys whose string values are digests or ids, not text: kept as they are, so replay can compare them. */
    private const DIGEST_KEY = '/(sha256|sha1|md5|hash|digest|checksum|uuid)$/i';

    /**
     * @param array<string, mixed> $inputs
     * @return array<string, mixed> The record as it will be kept.
     */
    public function prepare(array $inputs): array
    {
        $clean = self::redact($inputs);
        $json = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '';
        $max = max(1024, (int) config('core.workflow_nodes.ai.settings.record_inputs_max_bytes', 262144));
        if (strlen($json) > $max) {
            return ['truncated' => true, 'bytes' => strlen($json), 'prompt_sha256' => $inputs['prompt_sha256'] ?? null];
        }

        return $clean;
    }

    /**
     * @param array<string, mixed> $inputs
     */
    public function store(WorkflowInstanceStep $execution, string $stepCode, array $inputs): WorkflowStepInput
    {
        $record = $this->prepare($inputs);
        $truncated = ($record['truncated'] ?? false) === true;

        return WorkflowStepInput::query()->create([
            'instance_step_id' => $execution->id,
            'instance_id' => $execution->instance_id,
            'step_code' => mb_substr($stepCode, 0, 191),
            'inputs' => $truncated ? null : $record,
            'prompt_sha256' => is_string($inputs['prompt_sha256'] ?? null) ? $inputs['prompt_sha256'] : null,
            'bytes' => $truncated ? (int) $record['bytes'] : strlen((string) json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            'truncated' => $truncated,
        ]);
    }

    /** Deletes records older than `record_inputs_keep_days`; returns how many. */
    public function prune(): int
    {
        $days = max(1, (int) config('core.workflow_nodes.ai.settings.record_inputs_keep_days', 30));

        return WorkflowStepInput::query()->where('created_at', '<', now()->subDays($days))->delete();
    }

    private static function redact(mixed $value, string|int|null $key = null): mixed
    {
        if (is_string($key) && preg_match(self::SECRET_KEY, $key) === 1) {
            return '[removed]';
        }
        if (is_string($value)) {
            return is_string($key) && preg_match(self::DIGEST_KEY, $key) === 1 ? $value : app(LogRedactor::class)->redactSecretText($value);
        }
        if (! is_array($value)) {
            return $value;
        }
        foreach ($value as $name => $item) {
            $value[$name] = self::redact($item, $name);
        }

        return $value;
    }
}
