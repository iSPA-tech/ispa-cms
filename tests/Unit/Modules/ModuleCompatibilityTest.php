<?php

declare(strict_types=1);

use App\Support\Modules\RuntimePrecedence;
use Cms\Core\Services\Modules\Install\ModuleVersionConstraint;
use Cms\Core\Services\Modules\Install\UpgradePlanner;

/*
 * The compatibility contract of modules: a new year never separates a module from
 * its Core, a new API major always does, and a limit an author wrote on purpose stays. Every version here is written
 * down; nothing reads the clock.
 */

/** The rule every site of 2026 carries (release 2026.12.23), to prove what such a site does. */
function ruleOf2026(string $version, string $constraint): bool
{
    foreach (explode(',', $constraint) as $part) {
        if (trim($part) === '*') {
            continue;
        }
        if (preg_match('/^(>=|<=|>|<|=)?\s*(\d+(?:\.\d+)*)$/', trim($part), $m) !== 1) {
            return false;
        }
        $order = version_compare($version, $m[2]);
        if (! match ($m[1] === '' ? '=' : $m[1]) {
            '=' => $order === 0, '>=' => $order >= 0, '>' => $order > 0, '<=' => $order <= 0, '<' => $order < 0,
        }) {
            return false;
        }
    }

    return true;
}

/** @param array<string, string> $requires */
function planModule(string $version, array $requires, array $more = []): array
{
    return $more + ['version' => $version, 'api' => 1, 'requires' => $requires, 'enabled' => true, 'updatable' => true];
}

/** @param array<string, string> $requires */
function planOffer(string $version, array $requires, array $more = []): array
{
    return $more + ['version' => $version, 'api' => 1, 'requires' => $requires, 'revoked' => false, 'irreversible' => false, 'php_min' => '8.3.0'];
}

/** @param array<string, array<string, mixed>> $modules */
function planSite(string $cms, string $core, array $modules, int $api = 1): array
{
    return ['cms' => $cms, 'core' => ['version' => $core, 'api' => $api], 'modules' => $modules];
}

function planCore(string $cms, string $core, int $api = 1): array
{
    return ['version' => $cms, 'notes_url' => null, 'module' => ['version' => $core, 'api' => $api]];
}

/** @return list<string> */
function planned(array $plan): array
{
    return array_map(static fn (array $step): string => $step['module'] . ' ' . $step['to'], $plan['steps']);
}

const LIMIT_2026 = '>=2026.12.11,<2027.00.00';

test('a site of 2026 refuses the year itself, which is what the bridge is for', function () {
    expect(ruleOf2026('2027.01.01', LIMIT_2026))->toBeFalse()
        // The bridge: CMS 2027.01.01 carries a Core module that still counts in December.
        ->and(ruleOf2026('2026.12.29', LIMIT_2026))->toBeTrue()
        // What a site of 2026 does with the new grammar: it refuses the part it does not know, never guesses.
        ->and(ruleOf2026('2026.12.29', '>=2026.12.11,api:1|2'))->toBeFalse()
        // And it reads a range without an upper limit, which is what modules carry from now on.
        ->and(ruleOf2026('2026.12.29', '>=2026.12.29'))->toBeTrue()
        ->and(ruleOf2026('2026.12.28', '>=2026.12.29'))->toBeFalse();
});

test('the turn of a year is no limit any more, whatever year it is', function (string $core) {
    foreach ([LIMIT_2026, '>=2026.03.0,<2027.0.0', '>=2026.03.0,<2027', '>=2026.03.0,<2026.13.00', '>=2026.03.0,<2027.01.00', '>=2026.03.0'] as $range) {
        expect(RuntimePrecedence::satisfies($core, $range))->toBeTrue("{$core} {$range}");
    }
})->with(['2026.12.29', '2027.01.01', '2027.09.14', '2028.01.01', '2029.06.02']);

test('a limit its author chose stays: a release, another numbering, an equality', function (string $version, string $range, bool $fits) {
    expect(RuntimePrecedence::satisfies($version, $range))->toBe($fits)
        ->and(ModuleVersionConstraint::satisfies($version, $range))->toBe($fits);
})->with([
    'before the named release' => ['2027.03.04', '>=2026.12.01,<2027.03.05', true],
    'the named release' => ['2027.03.05', '>=2026.12.01,<2027.03.05', false],
    'the first release of the year, named on purpose' => ['2027.01.01', '>=2026.12.01,<2027.01.01', false],
    'up to and including' => ['2027.01.01', '<=2026.12.29', false],
    'a module with its own major' => ['2.0.0', '>=1.4.0,<2.0.0', false],
    'one version only' => ['2027.01.01', '=2026.12.29', false],
    'a lower bound of the next year' => ['2026.12.29', '>=2027.01.00', false],
    'a year limit does not undo a lower bound' => ['2026.12.10', LIMIT_2026, false],
    'an unknown operator' => ['2027.01.01', '^2026.12', false],
    'an empty part' => ['2027.01.01', '>=2026.12.01,', false],
]);

test('an API major is accepted only when the module names it', function (int $api, string $range, bool $fits) {
    expect(RuntimePrecedence::satisfies('2028.05.03', $range, $api))->toBe($fits);
})->with([
    'silence is major 1' => [1, '>=2026.12.29', true],
    'silence never means 2' => [2, '>=2026.12.29', false],
    'any version is not any API' => [2, '*', false],
    'named' => [2, '>=2028.05.03,api:2', true],
    'named only the new one' => [1, '>=2026.12.29,api:2', false],
    'works with both, on the old' => [1, '>=2026.12.29,api:1|2', true],
    'works with both, on the new' => [2, '>=2026.12.29,api:1|2', true],
    'the version still counts' => [2, '>=2028.06.01,api:2', false],
    'a malformed list matches nothing' => [2, '>=2026.12.29,api:2+', false],
    'an unreadable API of the provider matches nothing' => [0, '>=2026.12.29', false],
]);

test('module.json says nothing: API 1; anything but a whole number: no API at all', function (mixed $manifest, int $api) {
    expect(RuntimePrecedence::apiOf($manifest))->toBe($api);
})->with([
    'no manifest' => [null, 1], 'a module of 2026' => [['version' => '2026.12.01'], 1], 'two' => [['api' => 2], 2],
    'text' => [['api' => '2'], 0], 'zero' => [['api' => 0], 0], 'null' => [['api' => null], 0],
]);

test('2027.01.01 from 2026 with every module still limited to 2026: Core first, then the modules, nothing in between', function () {
    $site = planSite('2026.12.23', '2026.12.28', [
        'Content' => planModule('2026.12.27', ['core' => LIMIT_2026]),
        'Inventory' => planModule('2026.12.04', ['core' => LIMIT_2026, 'product' => '>=2026.12.02,<2027.00.00']),
        'Product' => planModule('2026.12.03', ['core' => LIMIT_2026, 'content' => '>=2026.12.01,<2027.00.00']),
    ]);
    $plan = (new UpgradePlanner('8.3.0'))->plan($site, ['core' => planCore('2027.01.01', '2026.12.29'), 'modules' => [
        'Content' => [planOffer('2027.01.01', ['Core' => '>=2026.12.29']), planOffer('2026.12.27', ['Core' => LIMIT_2026])],
        'Inventory' => [planOffer('2027.01.01', ['Core' => '>=2026.12.29', 'Product' => '>=2027.01.01'])],
        'Product' => [planOffer('2027.01.01', ['Core' => '>=2026.12.29', 'Content' => '>=2027.01.01'])],
    ]]);

    expect(planned($plan))->toBe(['Core 2027.01.01', 'Content 2027.01.01', 'Product 2027.01.01', 'Inventory 2027.01.01'])
        ->and($plan['complete'])->toBeTrue()
        ->and(array_column($plan['steps'], 'before_core'))->toBe([false, false, false]);
});

test('the years after: the same modules go on without a new version of them', function (string $fromCms, string $fromCore, string $toCms, string $toCore) {
    $site = planSite($fromCms, $fromCore, ['Forum' => planModule('2026.12.04', ['core' => LIMIT_2026]), 'Webmail' => planModule('2027.01.01', ['core' => '>=2026.12.29'])]);
    $plan = (new UpgradePlanner('8.3.0'))->plan($site, ['core' => planCore($toCms, $toCore), 'modules' => []]);

    expect(planned($plan))->toBe(["Core {$toCms}"])->and($plan['complete'])->toBeTrue()->and($plan['core']['reachable'])->toBeTrue();
})->with([
    '2027 to a later 2027' => ['2027.01.01', '2026.12.29', '2027.04.02', '2027.04.03'],
    '2027 to 2028' => ['2027.11.02', '2027.11.04', '2028.01.01', '2028.01.01'],
    '2028 to 2029' => ['2028.12.05', '2028.12.09', '2029.01.01', '2029.01.01'],
]);

test('a new API major: a module that has a version for both goes first, one without holds Core back and says so', function () {
    $modules = [
        'Forum' => planModule('2027.12.04', ['core' => '>=2027.01.01']),
        'Shop' => planModule('2027.12.01', ['core' => '>=2027.01.01', 'forum' => '>=2027.01.01']),
    ];
    $offers = [
        'Forum' => [planOffer('2028.05.01', ['Core' => '>=2027.01.01,api:1|2'])],
        'Shop' => [planOffer('2028.05.01', ['Core' => '>=2027.01.01,api:1|2', 'Forum' => '>=2028.05.01'])],
    ];
    $core = planCore('2028.05.01', '2028.05.01', 2);
    $planner = new UpgradePlanner('8.3.0');

    $plan = $planner->plan(planSite('2028.04.01', '2028.04.02', $modules), ['core' => $core, 'modules' => $offers]);
    expect(planned($plan))->toBe(['Forum 2028.05.01', 'Shop 2028.05.01', 'Core 2028.05.01'])
        ->and($plan['complete'])->toBeTrue()
        ->and($plan['steps'][0]['before_core'])->toBeTrue();

    unset($offers['Shop']);
    $plan = $planner->plan(planSite('2028.04.01', '2028.04.02', $modules), ['core' => $core, 'modules' => $offers]);
    expect(planned($plan))->toBe(['Forum 2028.05.01'])
        ->and($plan['complete'])->toBeFalse()
        ->and($plan['core'])->toMatchArray(['reachable' => false, 'refused_by' => [['module' => 'Shop', 'version' => '2027.12.01', 'constraint' => '>=2027.01.01', 'reason' => 'api']]]);
});

test('a module that is off holds nothing back', function () {
    $off = planModule('2026.12.01', ['core' => '>=2026.12.01,<2027.03.05', 'content' => '=2026.12.27'], ['enabled' => false]);
    $site = planSite('2027.01.01', '2026.12.29', ['Content' => planModule('2026.12.27', ['core' => LIMIT_2026]), 'Old' => $off]);
    $plan = (new UpgradePlanner('8.3.0'))->plan($site, ['core' => planCore('2027.04.01', '2027.04.01'), 'modules' => ['Content' => [planOffer('2027.02.01', ['Core' => '>=2026.12.29'])]]]);

    expect(planned($plan))->toBe(['Core 2027.04.01', 'Content 2027.02.01'])->and($plan['complete'])->toBeTrue();
});

test('a third-party module with a limit of its own keeps Core back until its publisher moves', function () {
    $site = planSite('2027.01.01', '2026.12.29', ['Partner' => planModule('1.4.0', ['core' => '>=2026.12.01,<2027.03.05'])]);
    $core = planCore('2027.04.01', '2027.04.01');
    $planner = new UpgradePlanner('8.3.0');

    expect($planner->plan($site, ['core' => $core, 'modules' => []])['core']['refused_by'][0])->toMatchArray(['module' => 'Partner', 'reason' => 'version'])
        ->and(planned($planner->plan($site, ['core' => $core, 'modules' => ['Partner' => [planOffer('1.5.0', ['Core' => '>=2026.12.01'])]]])))
        ->toBe(['Partner 1.5.0', 'Core 2027.04.01']);
});

test('what blocks a module is named: a missing, an off, an old and a dependent module, PHP, and a deploy-only module', function () {
    $site = planSite('2027.01.01', '2026.12.29', [
        'Account' => planModule('2026.12.01', []),
        'Forum' => planModule('2026.12.01', [], ['enabled' => false]),
        'News' => planModule('2026.12.01', []),
        'Pinned' => planModule('2026.12.01', ['account' => '<2027.02.01']),
        'Release' => planModule('2026.12.01', [], ['updatable' => false]),
    ]);
    $plan = (new UpgradePlanner('8.3.0'))->plan($site, ['core' => null, 'modules' => [
        'Account' => [planOffer('2027.02.01', [])],
        'News' => [planOffer('2027.02.01', ['Core' => '>=2027.02.01', 'Forum' => '*', 'Gone' => '*'], ['php_min' => '8.5.0'])],
        'Release' => [planOffer('2027.02.01', [])],
    ]]);
    $reasons = collect($plan['blocked'])->mapWithKeys(static fn (array $row): array => [$row['module'] => collect($row['reasons'])->map(static fn (array $r): string => $r['reason'] . ' ' . $r['module'])->all()])->all();

    expect($plan['steps'])->toBe([])
        ->and($reasons)->toBe([
            'Account' => ['dependent Pinned'],
            'News' => ['php News', 'version Core', 'disabled Forum', 'missing Gone'],
            'Release' => ['not_updatable Release'],
        ]);
});

test('two modules that wait for each other are one circle, not two riddles', function () {
    $site = planSite('2027.01.01', '2026.12.29', ['A' => planModule('2026.12.01', []), 'B' => planModule('2026.12.01', []), 'C' => planModule('2026.12.01', [])]);
    $plan = (new UpgradePlanner('8.3.0'))->plan($site, ['core' => null, 'modules' => [
        'A' => [planOffer('2027.02.01', ['B' => '>=2027.02.01'])], 'B' => [planOffer('2027.02.01', ['A' => '>=2027.02.01'])],
        'C' => [planOffer('2027.02.01', ['A' => '>=2027.02.01'])],
    ]]);

    expect($plan['cycles'])->toBe([['A', 'B']])->and($plan['steps'])->toBe([])->and(array_column($plan['blocked'], 'module'))->toBe(['A', 'B', 'C']);
});

test('a module passes an older version first when the newest needs what that one brings', function () {
    $site = planSite('2027.01.01', '2026.12.29', [
        'Base' => planModule('2026.12.01', []), 'Top' => planModule('2026.12.01', ['base' => '<2027.02.01']),
    ]);
    $plan = (new UpgradePlanner('8.3.0'))->plan($site, ['core' => null, 'modules' => [
        'Base' => [planOffer('2027.02.01', [])],
        'Top' => [planOffer('2027.03.01', ['Base' => '>=2027.02.01']), planOffer('2027.02.01', ['Base' => '>=2026.12.01'])],
    ]]);

    expect(planned($plan))->toBe(['Top 2027.02.01', 'Base 2027.02.01', 'Top 2027.03.01'])->and($plan['complete'])->toBeTrue();
});

test('the same site gives the same plan and fingerprint; another state another fingerprint; a revoked version is no way', function () {
    $modules = ['Zeta' => planModule('2026.12.01', []), 'Alpha' => planModule('2026.12.01', [])];
    $offers = ['core' => planCore('2027.02.01', '2027.02.01'), 'modules' => [
        'Zeta' => [planOffer('2027.02.01', [])], 'Alpha' => [planOffer('2027.03.01', [], ['revoked' => true]), planOffer('2027.02.01', [])],
    ]];
    $planner = new UpgradePlanner('8.3.0');
    $one = $planner->plan(planSite('2027.01.01', '2026.12.29', $modules), $offers);
    $two = $planner->plan(planSite('2027.01.01', '2026.12.29', array_reverse($modules, true)), $offers);
    $modules['Alpha']['version'] = '2026.12.02';

    expect($one)->toBe($two)
        ->and(planned($one))->toBe(['Core 2027.02.01', 'Alpha 2027.02.01', 'Zeta 2027.02.01'])
        ->and(UpgradePlanner::fingerprint(planSite('2027.01.01', '2026.12.29', $modules)))->not->toBe($one['fingerprint']);
});

test('every api part of a range has to hold', function () {
    expect(RuntimePrecedence::acceptedApis('>=2027.01.01,api:1|2,api:2|3'))->toBe([2])
        ->and(RuntimePrecedence::satisfies('2027.02.01', '>=2027.01.01,api:1,api:2', 1))->toBeFalse()
        ->and(RuntimePrecedence::satisfies('2027.02.01', '>=2027.01.01,api:1,api:2', 2))->toBeFalse();
});
