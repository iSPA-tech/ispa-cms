<?php

declare(strict_types=1);

uses(\Cms\Core\Tests\TestCase::class);

use Cms\Core\Services\CoreUpgrade\CoreFileSwapper;
use Cms\Core\Services\Modules\Install\ModuleVersionConstraint;

// A module the release ships and the hub updates (Content, Widget) hands over from the release copy to the hub copy
// only when its package declares a Core range (`requires.core` ">=A,<B"); with "*" every release install refuses the
// hub update with MODULE_HANDOVER_NEEDS_CORE_RANGE (Widget 2026.11.02 to 2026.12.02, found on demo.ispa.tech
// 2026-12-08). The range must also accept the Core this tree ships, or the site keeps running the release copy.

it('gives every module the release ships and the hub updates a Core range that accepts the shipped Core', function (): void {
    $core = json_decode((string) file_get_contents(base_path('cms/Core/module.json')), true)['version'];
    $wrong = [];
    foreach (CoreFileSwapper::HUB_MODULE_PREFIXES as $prefix) {
        $manifest = base_path($prefix.'/module.json');
        if (! is_file($manifest)) {
            continue;
        }
        $requires = json_decode((string) file_get_contents($manifest), true)['requires'] ?? [];
        $range = ModuleVersionConstraint::constraintFor(is_array($requires) ? $requires : [], 'Core');
        if ($range === null || trim($range) === '' || trim($range) === '*' || ! ModuleVersionConstraint::satisfies($core, $range)) {
            $wrong[basename($prefix)] = $range;
        }
    }

    expect($wrong)->toBe([]);
});
