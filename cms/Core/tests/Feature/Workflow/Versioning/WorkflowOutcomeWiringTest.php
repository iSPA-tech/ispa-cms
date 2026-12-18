<?php

use Cms\Core\Models\Workflows\WorkflowConnection;
use Cms\Core\Models\Workflows\WorkflowProject;
use Cms\Core\Models\Workflows\WorkflowStep;
use Cms\Core\Services\Workflow\Versioning\WorkflowPublishPolicy;
use Cms\Core\Tests\Support\WorkflowTestVersions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

/*
 * Outcome completeness (orchestration Task 6): a node that declares outcomes has every one of them wired, and no
 * edge leaves by an undeclared handle. The rule runs inside WorkflowPublishPolicy::draftProblems().
 */

uses(Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

/** @param list<array{0: string, 1: string, 2?: array<string, mixed>}> $steps [code, type, config] */
function owGraph(array $steps, array $edges): array
{
    $out = [];
    foreach ($steps as $i => $s) {
        $out[] = ['step_code' => $s[0], 'step_type' => $s[1], 'step_config' => $s[2] ?? [], 'is_start' => $i === 0];
    }
    $conns = [];
    foreach ($edges as $e) {
        $conns[] = ['from' => $e[0], 'to' => $e[1], 'condition' => isset($e[2]) ? ['condition_type' => 'equals', 'condition_value' => $e[2]] : null];
    }

    return ['steps' => $out, 'connections' => $conns];
}

/** @return list<string> "step:code" pairs of the draft problems that concern outcomes. */
function owProblems(array $graph): array
{
    $found = [];
    foreach (app(WorkflowPublishPolicy::class)->draftProblems($graph, null) as $p) {
        if (str_starts_with($p['code'], 'outcome_')) {
            $found[] = $p['step_code'] . ':' . $p['code'] . ':' . $p['message'];
        }
    }

    return $found;
}

function owCodes(array $graph): array
{
    return array_map(static fn (string $p): string => explode(':', $p, 3)[1], owProblems($graph));
}

function owChild(?array $outcomes): WorkflowProject
{
    $project = WorkflowProject::query()->forceCreate([
        'name' => 'OW ' . Str::random(4), 'slug' => 'ow-' . Str::lower(Str::random(6)),
        'trigger_event' => 'manual', 'target_entity_type' => 'none', 'is_active' => true,
    ]);
    WorkflowStep::query()->create([
        'project_id' => $project->id, 'step_code' => 's0', 'name' => 's0', 'step_type' => 'trigger_sub_workflow',
        'step_config' => $outcomes === null ? [] : ['outcomes' => $outcomes], 'position_x' => 0, 'position_y' => 0, 'is_start' => true,
    ]);
    WorkflowTestVersions::publish($project);

    return $project->fresh();
}

it('refuses a switch whose case or default is not connected', function () {
    $steps = [['sw', 'switch', ['valueExpr' => 'x', 'cases' => [['key' => 'a'], ['key' => 'b']]]], ['n1', 'set_variable'], ['n2', 'set_variable']];

    // The graph of WorkflowNamedHandlesTest "unmatched case without default": case b and default missing.
    $problems = owProblems(owGraph($steps, [['sw', 'n1', 'case:a']]));
    expect(owCodes(owGraph($steps, [['sw', 'n1', 'case:a']])))->toBe(['outcome_not_wired', 'outcome_not_wired']);
    expect(implode('|', $problems))->toContain('sw: outcome case:b is not connected.')->toContain('sw: outcome default is not connected.');
});

it('refuses a switch edge by an unknown handle and accepts a fully wired switch', function () {
    $steps = [['sw', 'switch', ['valueExpr' => 'x', 'cases' => [['key' => 'a']]]], ['n1', 'set_variable'], ['n2', 'set_variable'], ['n3', 'set_variable']];

    $unknown = owProblems(owGraph($steps, [['sw', 'n1', 'case:a'], ['sw', 'n2', 'default'], ['sw', 'n3', 'case:zz']]));
    expect($unknown)->toBe(['sw:outcome_unknown:sw: case:zz is not an outcome of this step.']);

    expect(owProblems(owGraph($steps, [['sw', 'n1', 'case:a'], ['sw', 'n2', 'default'], ['sw', 'n3', 'error']])))->toBe([]);
});

it('requires one edge per outcome the child declares and no plain edge', function () {
    $child = owChild([['key' => 'approved', 'label' => 'Approved'], ['key' => 'rejected', 'label' => 'Rejected']]);
    $steps = [['go', 'execute_workflow', ['project' => $child->slug]], ['n1', 'set_variable'], ['n2', 'set_variable']];

    expect(owProblems(owGraph($steps, [['go', 'n1', 'outcome:approved']])))
        ->toBe(['go:outcome_not_wired:go: outcome outcome:rejected is not connected.']);
    expect(owProblems(owGraph($steps, [['go', 'n1', 'outcome:approved'], ['go', 'n2', 'outcome:rejected'], ['go', 'n2', 'outcome:other']])))
        ->toBe(['go:outcome_unknown:go: outcome:other is not an outcome of this step.']);
    expect(owCodes(owGraph($steps, [['go', 'n1', 'outcome:approved'], ['go', 'n2', 'outcome:rejected'], ['go', 'n2']])))->toBe(['outcome_unknown']);
    expect(owProblems(owGraph($steps, [['go', 'n1', 'outcome:approved'], ['go', 'n2', 'outcome:rejected'], ['go', 'n2', 'error']])))->toBe([]);
});

it('keeps the plain edge optional when the child declares no outcomes', function () {
    $child = owChild(null);
    $steps = [['go', 'execute_workflow', ['project' => $child->slug]], ['n1', 'set_variable']];

    // The step may end the graph: a missing plain edge is not a problem, an unknown handle still is.
    expect(owProblems(owGraph($steps, [])))->toBe([]);
    expect(owProblems(owGraph($steps, [['go', 'n1']])))->toBe([]);
    expect(owProblems(owGraph($steps, [['go', 'n1', 'outcome:x']])))->toBe(['go:outcome_unknown:go: outcome:x is not an outcome of this step.']);
});

it('saves a graph whose last step is a fire-mode execute_workflow', function () {
    $child = owChild([['key' => 'approved', 'label' => 'Approved'], ['key' => 'rejected', 'label' => 'Rejected']]);
    $steps = [['start', 'trigger_manual'], ['go', 'execute_workflow', ['project' => $child->slug, 'mode' => 'fire']]];

    expect(owProblems(owGraph($steps, [['start', 'go']])))->toBe([]);
    expect(owCodes(owGraph($steps, [['start', 'go'], ['go', 'start', 'outcome:approved']])))->toBe(['outcome_unknown']);
});

it('skips execute_workflow when the child cannot be resolved or is unpublished', function () {
    $steps = [['go', 'execute_workflow', ['project' => 'no-such-child']], ['n1', 'set_variable']];
    expect(owProblems(owGraph($steps, [])))->toBe([]);

    $draftOnly = WorkflowProject::query()->forceCreate([
        'name' => 'OW draft', 'slug' => 'ow-draft', 'trigger_event' => 'manual', 'target_entity_type' => 'none', 'is_active' => true,
    ]);
    expect(owProblems(owGraph([['go', 'execute_workflow', ['project' => $draftOnly->slug]], ['n1', 'set_variable']], [])))->toBe([]);
});

it('requires failed, pending, done and one edge per check_children rule', function () {
    $config = ['rules' => [['outcome' => ['key' => 'all_ok', 'label' => 'All ok'], 'when' => 'all', 'child_outcome' => 'approved']]];
    $steps = [['chk', 'check_children', $config], ['a', 'set_variable'], ['b', 'set_variable'], ['c', 'set_variable'], ['d', 'set_variable']];

    expect(owProblems(owGraph($steps, [['chk', 'a', 'failed'], ['chk', 'b', 'pending'], ['chk', 'c', 'done']])))
        ->toBe(['chk:outcome_not_wired:chk: outcome outcome:all_ok is not connected.']);
    expect(owProblems(owGraph($steps, [['chk', 'a', 'failed'], ['chk', 'b', 'pending'], ['chk', 'c', 'done'], ['chk', 'd', 'outcome:all_ok']])))->toBe([]);
    expect(owCodes(owGraph($steps, [['chk', 'a', 'failed'], ['chk', 'b', 'pending'], ['chk', 'c', 'done'], ['chk', 'd', 'outcome:all_ok'], ['chk', 'd', 'timed_out']])))
        ->toBe(['outcome_unknown']);
});

it('refuses reserved and invalid check_children rule keys', function () {
    $rule = static fn (string $key): array => ['rules' => [['outcome' => ['key' => $key, 'label' => 'x'], 'when' => 'any', 'child_outcome' => 'a']]];
    foreach (['failed', 'pending', 'done', 'error'] as $key) {
        expect(owProblems(owGraph([['chk', 'check_children', $rule($key)]], [])))->toContain("chk:outcome_reserved:chk: {$key} is a reserved outcome name.");
    }
    expect(owProblems(owGraph([['chk', 'check_children', $rule('Bad Key')]], [])))->toContain('chk:outcome_invalid:chk: Bad Key is not a valid outcome name.');
});

it('requires main on wait_for_children and timed_out only when a timeout is set', function () {
    $steps = [['w', 'wait_for_children', []], ['a', 'set_variable'], ['b', 'set_variable']];
    expect(owCodes(owGraph($steps, [])))->toBe(['outcome_not_wired']);
    expect(owProblems(owGraph($steps, [['w', 'a']])))->toBe([]);
    expect(owProblems(owGraph($steps, [['w', 'a', 'main']])))->toBe([]);
    expect(owProblems(owGraph($steps, [['w', 'a'], ['w', 'b', 'timed_out']])))->toBe(['w:outcome_unknown:w: timed_out is not an outcome of this step.']);

    $timed = [['w', 'wait_for_children', ['timeout' => '1h']], ['a', 'set_variable'], ['b', 'set_variable']];
    expect(owProblems(owGraph($timed, [['w', 'a']])))->toBe(['w:outcome_not_wired:w: outcome timed_out is not connected.']);
    expect(owProblems(owGraph($timed, [['w', 'a'], ['w', 'b', 'timed_out']])))->toBe([]);
});

it('requires end_with_outcome to name a declared outcome and to have no edges', function () {
    $start = ['trigger_sub_workflow', 'trigger_sub_workflow', ['outcomes' => [['key' => 'approved', 'label' => 'Approved']]]];

    expect(owProblems(owGraph([['t', ...array_slice($start, 1)], ['end', 'end_with_outcome', ['outcome' => 'approved']]], [['t', 'end']])))->toBe([]);
    expect(owProblems(owGraph([['t', ...array_slice($start, 1)], ['end', 'end_with_outcome', ['outcome' => 'nope']]], [['t', 'end']])))
        ->toBe(['end:outcome_unknown:end: nope is not an outcome of this step.']);
    expect(owProblems(owGraph([['t', ...array_slice($start, 1)], ['end', 'end_with_outcome', ['outcome' => '']]], [['t', 'end']])))
        ->toBe(['end:outcome_unknown:end: no outcome is chosen.']);
    expect(owCodes(owGraph([['t', ...array_slice($start, 1)], ['end', 'end_with_outcome', ['outcome' => 'approved']], ['x', 'set_variable']], [['t', 'end'], ['end', 'x']])))
        ->toBe(['outcome_unknown']);
});

it('validates the outcome keys a start node declares', function () {
    $declare = static fn (array $keys): array => owGraph([['t', 'trigger_sub_workflow', ['outcomes' => array_map(static fn ($k) => ['key' => $k, 'label' => $k], $keys)]]], []);

    expect(owProblems($declare(['ok_1', 'fine'])))->toBe([]);
    expect(owProblems($declare(['Bad Key'])))->toBe(['t:outcome_invalid:t: Bad Key is not a valid outcome name.']);
    expect(owProblems($declare(['a', 'a'])))->toBe(['t:outcome_invalid:t: outcome a is declared twice.']);
    expect(owProblems($declare(['error'])))->toBe(['t:outcome_reserved:t: error is a reserved outcome name.']);
});

it('never requires outcome edges for a fire-mode execute_workflow', function () {
    $child = owChild([['key' => 'approved', 'label' => 'Approved']]);
    $steps = [['go', 'execute_workflow', ['project' => $child->slug, 'mode' => 'fire']], ['n1', 'set_variable']];

    expect(owProblems(owGraph($steps, [['go', 'n1']])))->toBe([]);
    expect(owCodes(owGraph($steps, [['go', 'n1'], ['go', 'n1', 'outcome:approved']])))->toBe(['outcome_unknown']);
    expect(owCodes(owGraph($steps, [['go', 'n1', 'outcome:approved']])))->toBe(['outcome_unknown']);
});
