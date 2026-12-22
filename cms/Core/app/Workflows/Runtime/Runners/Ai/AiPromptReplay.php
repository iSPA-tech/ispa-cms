<?php

declare(strict_types=1);

namespace Cms\Core\Workflows\Runtime\Runners\Ai;

use Cms\Core\Workflows\Runtime\StepDefinition;
use Cms\Core\Workflows\Runtime\WorkflowContext;
use RuntimeException;

/**
 * Sends one `ai_prompt` step again from the inputs it recorded (`record_inputs`, WorkflowStepInputStore), with the
 * step config given (today's instructions, or the ones it ran with). The instructions are rendered with `$context`
 * (the run's context); the inputs come from the record, never from the context, so a later round's values cannot
 * leak in. render() calls no model; send() makes one metered call through AiTaskRuntime.
 */
final class AiPromptReplay
{
    /**
     * The system and user messages the step would send.
     *
     * @param array<string, mixed> $stepConfig
     * @param array<string, mixed> $record
     * @return array{system: string, user: string}
     */
    public function render(array $stepConfig, array $record, WorkflowContext $context): array
    {
        $runner = $this->runner($record, true);
        try {
            $runner->replay($stepConfig, $context);
        } catch (AiPromptReplayCaptured $captured) {
            return ['system' => $captured->system, 'user' => $captured->user];
        }

        throw new RuntimeException('The step made no AI call.');
    }

    /**
     * One real, metered call of the step; returns its result (`{data}` or `{text}`).
     *
     * @param array<string, mixed> $stepConfig
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    public function send(array $stepConfig, array $record, WorkflowContext $context): array
    {
        $result = $this->runner($record, false)->run(new StepDefinition(null, 0, 'ai_prompt', 'replay', 'replay', 'Replay', ['storeAs' => null] + $stepConfig), $context);
        if ($result->status !== 'success' && $result->status !== 'completed') {
            throw new RuntimeException((string) ($result->error['message'] ?? 'The replayed step failed.'));
        }

        return (array) $result->resultData;
    }

    /** @param array<string, mixed> $record */
    private function runner(array $record, bool $dry): AiPromptRunner
    {
        if (($record['truncated'] ?? false) === true) {
            throw new RuntimeException('The recorded inputs were over the size cap and were not kept.');
        }

        return new class ($record, $dry) extends AiPromptRunner {
            /** @param array<string, mixed> $record */
            public function __construct(private readonly array $record, private readonly bool $dry)
            {
                parent::__construct();
            }

            /** @param array<string, mixed> $config */
            public function replay(array $config, WorkflowContext $context): void
            {
                $this->meter = new AiUsageMeter($this->taskKey($config) ?? $this->defaultTaskKey());
                $this->execute($config, $context, new StepDefinition(null, 0, 'ai_prompt', 'replay', 'replay', 'Replay', $config));
            }

            protected function inputs(array $config, WorkflowContext $context): array
            {
                return [(array) ($this->record['trusted'] ?? []), (array) ($this->record['untrusted'] ?? [])];
            }

            protected function revisionBlock(array $config, WorkflowContext $context): array
            {
                return [(string) ($this->record['revision_text'] ?? ''), []];
            }

            protected function send(array $payload, array $config, WorkflowContext $context): array
            {
                if ($this->dry) {
                    throw new AiPromptReplayCaptured((string) $payload['messages'][0]['content'], (string) $payload['messages'][1]['content']);
                }

                return parent::send($payload, $config, $context);
            }
        };
    }
}
