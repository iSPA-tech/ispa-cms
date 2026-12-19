<?php

declare(strict_types=1);

/*
 * The designer badge of the orchestration steps (run, start, wait for, check or end other workflows): they show
 * "Runs other workflows" instead of "Writes", while their safety class stays `internal_write`, so they are still never
 * retried and still count as writes for the publish review.
 */

use Cms\Core\Workflows\Nodes\NodeDefinition;
use Cms\Core\Workflows\Nodes\NodeRegistry;
use Cms\Core\Workflows\Runtime\RetryPolicy;

uses(\Cms\Core\Tests\TestCase::class);

it('labels the orchestration steps without changing their safety class', function (string $type): void {
    $definition = app(NodeRegistry::class)->get($type);

    expect($definition)->not->toBeNull()
        ->and($definition->badge)->toBe('orchestration')
        ->and($definition->safety)->toBe(['internal_write'])
        ->and($definition->toCatalogArray()['badge'])->toBe('orchestration')
        ->and($definition->toCatalogArray()['safety'])->toBe(['internal_write'])
        ->and(RetryPolicy::allows($definition, []))->toBeFalse();
})->with(['execute_workflow', 'start_children', 'wait_for_children', 'check_children', 'end_with_outcome']);

it('leaves other steps without a badge', function (): void {
    expect(app(NodeRegistry::class)->get('log_message')->toCatalogArray()['badge'])->toBeNull();
});

it('refuses a badge it does not know', function (): void {
    NodeDefinition::fromArray('fixture.badge', [
        'group' => 'utility', 'label_key' => 'x', 'safety' => ['read'], 'badge' => 'anything',
    ]);
})->throws(InvalidArgumentException::class, 'unknown badge');
