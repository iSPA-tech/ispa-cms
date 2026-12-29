<?php

declare(strict_types=1);

use Cms\Core\Agents\Attributes\AgentTool;

/*
 * The contract every agent tool declares, in Core and in every module of this source tree. A tool that breaks it, or a
 * new tool that says nothing about who may use it, fails here and not on a site.
 */

uses(Cms\Core\Tests\TestCase::class);

/** @return array<string, array{AgentTool, string}> Tool name => attribute and comment, from the source of every module. */
function declaredAgentTools(): array
{
    $tools = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('cms'), FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $path = $file->getPathname();
        if (! str_ends_with($path, '.php') || ! str_contains($path, '/app/') || ! str_contains((string) file_get_contents($path), '#[AgentTool(')) {
            continue;
        }
        $class = 'Cms\\' . str_replace(['/app/', '/', '.php'], ['\\', '\\', ''], substr($path, strlen(base_path('cms')) + 1));
        foreach ((new ReflectionClass($class))->getMethods() as $method) {
            foreach ($method->getAttributes(AgentTool::class) as $attribute) {
                $tool = $attribute->newInstance();
                $tools[(string) $tool->name] = [$tool, (string) $method->getDocComment()];
            }
        }
    }
    ksort($tools);

    return $tools;
}

it('finds the tools and gives each its own name', function (): void {
    $tools = declaredAgentTools();

    expect($tools)->not->toBeEmpty()->not->toHaveKey('')
        ->and($tools)->toHaveKeys(['core.inspect_workflow_context', 'core.agentic_health_overview']);
});

it('declares a capability class that exists and allows what the tool does', function (): void {
    $classes = (array) config('core.agentic.capability_classes');

    foreach (declaredAgentTools() as $name => [$tool]) {
        expect($classes)->toHaveKey((string) $tool->capabilityClass, message: "{$name} names an unknown capability class")
            ->and($classes[$tool->capabilityClass]['allowed_side_effect_classes'])->toContain($tool->sideEffectClass);
    }
});

it('puts every tool that writes behind the approval of a person', function (): void {
    foreach (declaredAgentTools() as $name => [$tool]) {
        expect($tool->sideEffectClass === 'read_only' || $tool->approvalRequired)->toBeTrue("{$name} writes without an approval");
    }
});

it('names the ability the person behind the run must have, or says beside the tool why there is none', function (): void {
    foreach (declaredAgentTools() as $name => [$tool, $comment]) {
        $ability = trim((string) $tool->ability);
        $reason = preg_match('/@no-ability\s+(\S.{10,})/', $comment);

        expect(($ability !== '') !== ($reason === 1))->toBeTrue("{$name} needs an `ability`, or `@no-ability <reason>` in its comment, not both");
    }
});
