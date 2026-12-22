<?php

declare(strict_types=1);

/**
 * Recorded AI step inputs: a step that sets `record_inputs` keeps the inputs it sent (secrets removed, size capped,
 * pruned after keep_days), and AiPromptReplay renders the same prompt again from them, without an AI call unless
 * asked.
 */

use Cms\Core\Agents\Contracts\AgenticAiProviderInterface;
use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Models\Workflows\WorkflowInstanceStep;
use Cms\Core\Models\Workflows\WorkflowProject;
use Cms\Core\Models\Workflows\WorkflowStepInput;
use Cms\Core\Services\Agentic\AgenticAiProviderFactory;
use Cms\Core\Services\Ai\AiRuntimeConfigResolver;
use Cms\Core\Services\Ai\AiTaskRuntime;
use Cms\Core\Services\Ai\Usage\AiGateway;
use Cms\Core\Services\Workflow\StepInputs\WorkflowStepInputStore;
use Cms\Core\Workflows\Runtime\Runners\Ai\AiPromptReplay;
use Cms\Core\Workflows\Runtime\Runners\Ai\AiPromptRunner;
use Cms\Core\Workflows\Runtime\StepDefinition;
use Cms\Core\Workflows\Runtime\WorkflowContext;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

final class StepInputsFakeProvider implements AgenticAiProviderInterface
{
    /** @var list<array<string, mixed>> */
    public array $payloads = [];

    /** @param list<string> $answers */
    public function __construct(public array $answers)
    {
    }

    public function createCompletion(array $payload = []): array
    {
        $this->payloads[] = $payload;

        return ['choices' => [['message' => ['content' => array_shift($this->answers) ?? ''], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5]];
    }

    public function getContent(array $response = []): string
    {
        return (string) ($response['choices'][0]['message']['content'] ?? '');
    }
}

function stepInputsFake(array $answers): StepInputsFakeProvider
{
    $fake = new StepInputsFakeProvider($answers);
    app()->instance(AiTaskRuntime::class, new AiTaskRuntime(app(AiRuntimeConfigResolver::class), app(AgenticAiProviderFactory::class), $fake, app(AiGateway::class)));

    return $fake;
}

function stepInputsContext(array $vars): WorkflowContext
{
    $root = new WorkflowProject();
    $root->id = 1;

    return new WorkflowContext($root, [], $vars);
}

function stepInputsConfig(bool $record): array
{
    return [
        'instructions' => 'Edit the draft about {{ vars.start.subject }}.',
        'inputs' => ['draft' => '{{ vars.draft }}', 'review_issues' => '{{ vars.issues }}'],
        'output' => 'json',
        'record_inputs' => $record,
    ];
}

it('records the inputs a step sent when its config asks, and nothing otherwise', function (): void {
    $vars = ['start' => ['subject' => 'Item X'], 'draft' => ['title' => 'T'], 'issues' => [['where' => 'meta_description']]];
    $fake = stepInputsFake(['{"title":"T2"}', '{"title":"T3"}']);

    $recorded = (new AiPromptRunner())->run(new StepDefinition(null, 1, 'ai_prompt', 'edit', 'edit', 'Edit', stepInputsConfig(true)), stepInputsContext($vars));
    $plain = (new AiPromptRunner())->run(new StepDefinition(null, 1, 'ai_prompt', 'edit', 'edit', 'Edit', stepInputsConfig(false)), stepInputsContext($vars));

    $record = $recorded->recordedInputs();
    $sent = $fake->payloads[0]['messages'];
    expect(json_decode($record['untrusted']['draft'], true))->toBe(['title' => 'T'])
        ->and(json_decode($record['untrusted']['review_issues'], true))->toBe([['where' => 'meta_description']])
        ->and($record['prompt_sha256'])->toBe(hash('sha256', $sent[0]['content'] . "\n\n" . $sent[1]['content']))
        ->and($plain->recordedInputs())->toBeNull();
});

it('renders the same prompt again from the recorded inputs and calls no model unless asked', function (): void {
    $vars = ['start' => ['subject' => 'Item X'], 'draft' => ['title' => 'T'], 'issues' => []];
    stepInputsFake(['{"title":"T2"}']);
    $record = (new AiPromptRunner())->run(new StepDefinition(null, 1, 'ai_prompt', 'edit', 'edit', 'Edit', stepInputsConfig(true)), stepInputsContext($vars))->recordedInputs();

    // Later rounds changed vars.draft: the replay uses the recorded inputs, not the context's.
    $later = stepInputsContext(['start' => ['subject' => 'Item X'], 'draft' => ['title' => 'Later'], 'issues' => []]);
    $fake = stepInputsFake(['{"title":"Replayed"}']);
    $rendered = app(AiPromptReplay::class)->render(stepInputsConfig(true), $record, $later);

    expect(hash('sha256', $rendered['system'] . "\n\n" . $rendered['user']))->toBe($record['prompt_sha256'])
        ->and($fake->payloads)->toBe([]);

    $sent = app(AiPromptReplay::class)->send(stepInputsConfig(true), $record, $later);

    expect($sent['data'])->toBe(['title' => 'Replayed'])
        ->and($fake->payloads)->toHaveCount(1);
});

it('removes secret-looking values and keeps no inputs over the size cap', function (): void {
    config()->set('core.workflow_nodes.ai.settings.record_inputs_max_bytes', 2000);
    $store = app(WorkflowStepInputStore::class);

    $kept = $store->prepare(['untrusted' => ['draft' => ['title' => 'T'], 'api_key' => 'sk-live-1', 'headers' => ['Authorization' => 'Bearer x']], 'prompt_sha256' => 'h']);
    $big = $store->prepare(['untrusted' => ['draft' => str_repeat('x', 3000)], 'prompt_sha256' => 'h']);

    expect($kept['untrusted']['api_key'])->toBe('[removed]')
        ->and($kept['untrusted']['headers']['Authorization'])->toBe('[removed]')
        ->and($kept['untrusted']['draft'])->toBe(['title' => 'T'])
        ->and($big)->toBe(['truncated' => true, 'bytes' => $big['bytes'], 'prompt_sha256' => 'h'])
        ->and($big['bytes'])->toBeGreaterThan(2000);
});

it('stores the inputs with the step execution and prunes them after keep_days', function (): void {
    config()->set('core.workflow_nodes.ai.settings.record_inputs_keep_days', 30);
    $instance = WorkflowInstance::query()->create(['target_type' => 'test', 'status' => 'completed']);
    $row = WorkflowInstanceStep::query()->create(['instance_id' => $instance->id, 'status' => 'completed']);
    $store = app(WorkflowStepInputStore::class);

    $store->store($row, 'edit', ['untrusted' => ['draft' => ['title' => 'T']], 'prompt_sha256' => 'h']);
    $old = WorkflowStepInput::query()->firstOrFail();
    $store->store($row, 'edit', ['untrusted' => ['draft' => ['title' => 'T2']], 'prompt_sha256' => 'h2']);
    $old->forceFill(['created_at' => now()->subDays(31)])->save();

    $this->artisan('cms:workflow-step-inputs-prune')->assertSuccessful();

    expect(WorkflowStepInput::query()->pluck('prompt_sha256')->all())->toBe(['h2'])
        ->and(WorkflowStepInput::query()->first()->instance_id)->toBe($instance->id);
});
