<?php

declare(strict_types=1);

namespace Cms\Core\Tests\Feature\Workflow\Nodes;

use Cms\Core\Workflows\Nodes\NodeDefinition;
use Cms\Core\Workflows\Nodes\NodeRegistry;
use InvalidArgumentException;

uses(\Cms\Core\Tests\TestCase::class);

/*
 * Result contract: the designer's "insert data" picker lists the parts of an earlier step's result from the catalog's
 * `result`, so every node type declares it (an empty list when the value has no named parts) or is listed below as a
 * type that stores nothing, or stores a value whose shape only the input decides.
 */

/** Types that declare no result, with the reason. A new node either declares `result` or joins this list. */
const NODE_TYPES_WITHOUT_RESULT = [
    // Store nothing under a variable.
    'decision' => 'routes only',
    'condition' => 'routes only',
    'break_loop' => 'routes only',
    'assert_condition' => 'routes only',
    'delay' => 'pauses only',
    'wait' => 'pauses only',
    'switch' => 'routes only',
    'rate_limit' => 'routes only',
    'lock' => 'routes only (acquired / busy)',
    'terminate_workflow' => 'ends the run',
    'end_with_outcome' => 'ends the child run with a declared outcome, stores nothing',
    'throw_exception' => 'ends the run',
    'refuse_action' => 'ends the check before an action with a refusal',
    'clear_variable' => 'removes variables',
    'log_message' => 'writes the run log',
    'change' => 'changes the record in place, stores nothing',
    'delete_object' => 'stores nothing',
    'commit_objects' => 'stores nothing',
    'webhook_respond' => 'sets the webhook answer, not a variable',
    'ai_reasoning' => 'stores nothing',
    // Store a value whose shape only the input decides.
    'copy_variable' => 'copies any value',
    'aggregate_list' => 'value depends on the chosen operation and list',
    'list_operation' => 'value depends on the chosen operation and list',
    'clone_object' => 'copy of a record of any type',
    'ai_action' => 'output of the chosen agent tool',
    'blueprint_callable' => 'return value of any allowlisted method',
];

/**
 * Module node services (#[WorkflowNode]) found in the code, whatever modules this test site enables.
 *
 * @return list<class-string>
 */
function moduleNodeServices(): array
{
    $services = [];
    foreach (glob(base_path('cms/*/app/Services/Workflow/*.php')) as $file) {
        if (str_contains((string) file_get_contents($file), '#[WorkflowNode(')) {
            $services[] = 'Cms\\' . basename(dirname($file, 4)) . '\\Services\\Workflow\\' . basename($file, '.php');
        }
    }

    return $services;
}

/** @return array<string, NodeDefinition> */
function resultContractDefinitions(): array
{
    $services = moduleNodeServices();
    config(['core.workflow_nodes.allowlisted_namespaces' => array_map(
        static fn (string $class): string => substr($class, 0, strrpos($class, '\\') + 1),
        $services,
    )]);

    $registry = NodeRegistry::current();
    $definitions = $registry->all();
    foreach ($services as $class) {
        foreach ($registry->discover($class) as $definition) {
            $definitions[$definition->type] = $definition;
        }
    }

    return $definitions;
}

/**
 * @param list<array<string, mixed>> $fields
 * @return list<string> label keys
 */
function resultLabelKeys(array $fields): array
{
    $keys = [];
    foreach ($fields as $field) {
        $keys[] = $field['label_key'];
        $keys = array_merge($keys, resultLabelKeys($field['item'] ?? []));
    }

    return $keys;
}

it('makes every node type declare its result or name why it has none', function (): void {
    $definitions = resultContractDefinitions();
    expect(count($definitions))->toBeGreaterThan(60);

    $missing = [];
    $needless = [];
    foreach ($definitions as $type => $definition) {
        $listed = array_key_exists($type, NODE_TYPES_WITHOUT_RESULT);
        if ($definition->result === null && !$listed) {
            $missing[] = $type;
        }
        if ($definition->result !== null && $listed) {
            $needless[] = $type;
        }
    }

    expect($missing)->toBe([])->and($needless)->toBe([]);
});

it('gives every result field a known type, an English label and an authored en + vi translation', function (): void {
    $authored = [];
    // A module labels the results of its own nodes in its own sidecar.
    foreach (glob(base_path('cms/*/database/seeders/sql/translate-admin-authored.php')) as $sidecar) {
        foreach (require $sidecar as $row) {
            $authored[$row['name']] = $row['text'];
        }
    }

    $untranslated = [];
    foreach (resultContractDefinitions() as $type => $definition) {
        foreach (resultLabelKeys($definition->result ?? []) as $key) {
            if (trim((string) ($authored[$key]['en'] ?? '')) === '' || trim((string) ($authored[$key]['vi'] ?? '')) === '') {
                $untranslated[] = "{$type}: {$key}";
            }
        }
    }

    expect(array_values(array_unique($untranslated)))->toBe([]);
});

it('refuses a result field with an unknown type or no key', function (): void {
    expect(fn () => new NodeDefinition('sample_bad', result: [['key' => 'x', 'type' => 'blob', 'label' => 'X']]))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => new NodeDefinition('sample_bad', result: [['type' => 'string', 'label' => 'X']]))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => new NodeDefinition('sample_bad', dynamic: 'magic'))
        ->toThrow(InvalidArgumentException::class);
});

it('fills a missing label key from the field key and keeps list item shapes', function (): void {
    $definition = new NodeDefinition('sample_ok', result: [
        ['key' => 'items', 'type' => 'list', 'label' => 'Items', 'item' => [['key' => 'title', 'type' => 'string', 'label' => 'Title']]],
    ]);

    expect($definition->result[0]['label_key'])->toBe('text.workflow.result.items')
        ->and($definition->result[0]['item'][0])->toBe(['key' => 'title', 'type' => 'string', 'label_key' => 'text.workflow.result.title', 'label' => 'Title']);
});

it('describes fixed results from what the runners store', function (): void {
    $definitions = resultContractDefinitions();
    $keys = static fn (string $type): array => array_column($definitions[$type]->result, 'key');

    expect($keys('http_request'))->toContain('status', 'ok', 'body', 'headers')
        ->and($keys('rss_read'))->toContain('items', 'count', 'feed.title')
        ->and($keys('approval'))->toContain('decision', 'approval_id', 'note', 'payload')
        ->and($keys('trigger_webhook'))->toContain('body', 'query', 'headers', 'method')
        ->and($keys('trigger_model_event'))->toContain('record.id', 'record.attributes')
        ->and($keys('trigger_schedule'))->toContain('fired_at', 'cron')
        ->and($keys('content.save_post_draft'))->toContain('post_uuid', 'review')
        ->and($definitions['render_template']->result)->toBe([])
        ->and($definitions['render_template']->resultType)->toBe('string')
        ->and($definitions['dedupe']->resultType)->toBe('list');

    $items = collect($definitions['rss_read']->result)->firstWhere('key', 'items');
    expect(array_column($items['item'], 'key'))->toContain('title', 'link', 'published_at');
});

it('marks the schema kind: ai_extract expands at the root, ai_prompt under data', function (): void {
    $definitions = resultContractDefinitions();

    expect($definitions['ai_extract']->dynamic)->toBe('schema')
        ->and($definitions['ai_extract']->result)->toBe([])
        ->and($definitions['ai_prompt']->dynamic)->toBe('schema')
        ->and(collect($definitions['ai_prompt']->result)->firstWhere('key', 'data'))->toMatchArray(['type' => 'object', 'dynamic' => true])
        ->and(collect($definitions['ai_prompt']->result)->firstWhere('key', 'text'))->not->toHaveKey('dynamic');
});

it('marks the model kind on retrieve and create_object', function (): void {
    $definitions = resultContractDefinitions();

    expect($definitions['retrieve']->dynamic)->toBe('model')
        ->and($definitions['create_object']->dynamic)->toBe('model')
        ->and($definitions['retrieve']->result)->toBe([]);
});

it('marks the assignments kind on set_variable', function (): void {
    expect(resultContractDefinitions()['set_variable']->dynamic)->toBe('assignments');
});

it('marks the loop kind on loop_each', function (): void {
    expect(resultContractDefinitions()['loop_each']->dynamic)->toBe('loop');
});
