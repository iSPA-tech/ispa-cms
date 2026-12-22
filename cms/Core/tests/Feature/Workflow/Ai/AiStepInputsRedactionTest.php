<?php

declare(strict_types=1);

/**
 * Recorded AI step inputs carry rendered prompt text: secrets and personal data inside the VALUES are masked (not only
 * values under secret-looking keys), ordinary text stays unchanged, and `record_inputs` stays off unless a step sets it.
 */

use Cms\Core\Services\Security\LogRedactor;
use Cms\Core\Services\Workflow\StepInputs\WorkflowStepInputStore;
use Cms\Core\Workflows\Runtime\Runners\Ai\AiPromptRunner;
use Cms\Core\Workflows\Runtime\StepDefinition;
use Cms\Core\Workflows\Runtime\WorkflowContext;
use Cms\Core\Models\Workflows\WorkflowProject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

beforeEach(fn () => Http::preventStrayRequests());

it('masks secrets and personal data inside rendered input values', function (): void {
    $hex = str_repeat('a1b2c3d4', 5);
    $b64 = 'Zm9vYmFyQmF6UXV4MTIzNDU2Nzg5MEFCQ0RFRkdISUpL';
    $text = implode("\n", [
        'Contact: nguyen.van.a@example.com',
        'Phone VN 0912 345 678, phone intl +84 912 345 678, +1 415 555 0123',
        'OpenAI sk-proj-AbCdEfGhIjKlMnOpQrStUvWx1234',
        'Anthropic sk-ant-api03-AbCdEfGhIjKlMnOpQrStUvWx-1234',
        'Header Bearer abcDEF123456ghiJKL',
        'GitHub ghp_' . str_repeat('A1b2', 9),
        'AWS AKIAIOSFODNN7EXAMPLE secret wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
        "Hex {$hex} and base64 {$b64}",
        'Link https://api.example.com/v1/feed?token=abc123&page=2&api_key=XYZ987&signature=s1g&secret=shh&password=pw',
    ]);

    $kept = app(WorkflowStepInputStore::class)->prepare(['untrusted' => ['draft' => $text], 'prompt_sha256' => hash('sha256', 'p')]);
    $out = $kept['untrusted']['draft'];

    foreach ([
        'nguyen.van.a@example.com', '0912 345 678', '+84 912 345 678', '+1 415 555 0123',
        'sk-proj-AbCdEfGhIjKlMnOpQrStUvWx1234', 'sk-ant-api03-AbCdEfGhIjKlMnOpQrStUvWx-1234', 'abcDEF123456ghiJKL',
        'ghp_' . str_repeat('A1b2', 9), 'AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', $hex, $b64,
        'token=abc123', 'api_key=XYZ987', 'signature=s1g', 'secret=shh', 'password=pw',
    ] as $secret) {
        expect($out)->not->toContain($secret);
    }
    expect($out)->toContain('https://api.example.com/v1/feed?')
        ->and($out)->toContain('page=2')
        // The prompt hash is a digest, not a secret: kept for replay.
        ->and($kept['prompt_sha256'])->toBe(hash('sha256', 'p'));
});

it('leaves ordinary text unchanged', function (): void {
    $text = implode("\n", [
        'Giá niêm yết 1.039.000.000 đồng, lăn bánh 1,105 tỷ; giá 1.089.000.000 VND.',
        'Ngày ra mắt 2026-12-21, cập nhật 21/12/2026 lúc 10:15:30.',
        'Mẫu xe Tucson 1.6T-GDi HEV, mã MY2026, động cơ G4FT, Kodiaq PHEV 200 kW (272 PS).',
        'Nguồn https://www.skoda-storyboard.com/en/press-releases/kodiaq-200-kw-plug-in-hybrid/ và https://vnexpress.net/oto-xe-may?page=2&sort=new',
        'Basic authentication is required. Token budget 4000. The key point is price.',
    ]);

    $kept = app(WorkflowStepInputStore::class)->prepare(['untrusted' => ['draft' => $text, 'facts' => ['F001' => '200 kW']]]);

    expect($kept['untrusted']['draft'])->toBe($text)
        ->and($kept['untrusted']['facts'])->toBe(['F001' => '200 kW'])
        ->and(app(LogRedactor::class)->redactSecretText($text))->toBe($text);
});

it('records no inputs when a step does not set record_inputs', function (): void {
    $root = new WorkflowProject();
    $root->id = 1;
    $context = new WorkflowContext($root, [], ['start' => ['subject' => 'X']]);
    // No provider factory and a fake default provider: no AI call can leave the test.
    $fake = new class implements \Cms\Core\Agents\Contracts\AgenticAiProviderInterface {
        public function createCompletion(array $payload = []): array
        {
            return ['choices' => [['message' => ['content' => '{"ok":true}'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5]];
        }

        public function getContent(array $response = []): string
        {
            return (string) ($response['choices'][0]['message']['content'] ?? '');
        }
    };
    app()->instance(\Cms\Core\Services\Ai\AiTaskRuntime::class, new \Cms\Core\Services\Ai\AiTaskRuntime(
        app(\Cms\Core\Services\Ai\AiRuntimeConfigResolver::class), null, $fake, app(\Cms\Core\Services\Ai\Usage\AiGateway::class),
    ));

    // No `record_inputs` key at all: the default is off.
    $config = ['instructions' => 'Say ok about {{ vars.start.subject }}.', 'output' => 'json'];
    $result = (new AiPromptRunner())->run(new StepDefinition(null, 1, 'ai_prompt', 'ok', 'ok', 'Ok', $config), $context);

    expect($result->recordedInputs())->toBeNull();
});
