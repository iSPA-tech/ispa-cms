<?php

use Symfony\Component\Finder\Finder;

// A tab with -mb-px directly inside a sideways scroll box makes the content 1px taller than the box,
// and the browser then shows a small vertical scrollbar. The bar border needs no overlap there.
const TAB_BAR_OVERFLOW = '/<(?:->|=>|[^<>])*\boverflow-x-(?:auto|scroll)\b(?:->|=>|[^<>])*>[^<]*<(?:->|=>|[^<>])*-mb-px\b/';

it('catches a negative bottom margin on the first child of a sideways scroll box', function (string $markup, int $hit) {
    expect(preg_match(TAB_BAR_OVERFLOW, $markup))->toBe($hit);
})->with([
    'nav inside a wrapper' => ['<div class="overflow-x-auto"><nav class="-mb-px flex">', 1],
    'tabs in a loop' => ['<div class="dl:overflow-x-auto" role="tablist">@foreach ($tabs as $tab)<button aria-selected="{{ $loop->first ? 1 : 0 }}" class="dl:-mb-px">', 1],
    'no scroll box' => ['<div class="border-b"><nav class="-mb-px flex">', 0],
    'no negative margin' => ['<div class="overflow-x-auto"><nav class="flex">', 0],
]);

it('has no tab bar that scrolls vertically by one pixel', function () {
    $dirs = array_filter([dirname(__DIR__, 2) . '/cms', dirname(__DIR__, 2) . '/projects'], 'is_dir');
    $bad = [];
    foreach (Finder::create()->files()->in($dirs)->exclude(['node_modules', 'vendor'])->name(['*.vue', '*.blade.php'])->contains('mb-px') as $file) {
        if (preg_match(TAB_BAR_OVERFLOW, $file->getContents())) {
            $bad[] = $file->getRelativePathname();
        }
    }
    expect($bad)->toBe([]);
});
