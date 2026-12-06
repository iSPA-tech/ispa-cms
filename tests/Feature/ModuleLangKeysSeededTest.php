<?php

use Tests\TestCase;

uses(TestCase::class);

/*
 * Every key in a module's lang files (`cms/<Module>/lang/<locale>/<group>.php`) must come from a translation seeder:
 * `cms/<Module>/database/seeders/sql/translate*.php` or `cms/<Module>/database/seeders/exported/translates*.php`.
 *
 * The deploy and the core update rebuild the lang files from the `translates` table (`cms:translation-sync`, then
 * `cms:translation-generate`), and that table is filled only from those seeders. A key written straight into a lang
 * file works locally and disappears on the next deploy (the hub lost the 52 MailHub forwarding keys on 2026-12-06).
 *
 * Keys that were already unseeded when this test arrived are listed, one per line, in
 * `cms/<Module>/tests/lang-keys-without-seed.txt`. That list only shrinks: a new unseeded key fails, and a listed key
 * that is now seeded (or gone) must leave the list. The test only reads files.
 */

/** Loads a file inside its own closure scope, so a seeder's variables never leak into the caller. */
function langSeedLoad(string $file): mixed
{
    return (static fn (): mixed => require $file)();
}

/**
 * Key names the seeders of every module present carry, as `<group>.<key>`, normalised as cms:translation-generate does.
 *
 * @return array<string, true>
 */
function langSeedNames(): array
{
    static $names = null;
    if ($names !== null) {
        return $names;
    }

    $names = [];
    $files = array_merge(
        glob(base_path('cms/*/database/seeders/sql/translate*.php')) ?: [],
        glob(base_path('cms/*/database/seeders/exported/translates*.php')) ?: [],
    );
    foreach ($files as $file) {
        $rows = langSeedLoad($file);
        if (! is_array($rows)) {
            continue;
        }
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_string($row['name'] ?? null) || $row['name'] === '') {
                continue;
            }
            $group = (string) ($row['group_name'] ?? explode('.', $row['name'])[0]);
            $name = str_replace($group . '.', '', $row['name']);
            if ($group === 'validation') {
                $name = match (true) {
                    str_starts_with($name, 'a.') => 'attributes.' . substr($name, 2),
                    str_starts_with($name, 'v.a.') => 'attributes.' . substr($name, 4),
                    default => $name,
                };
            }
            $names[$group . '.' . $name] = true;
        }
    }

    return $names;
}

/**
 * Unseeded keys of one module's lang files, every locale together.
 *
 * @return list<string>
 */
function langSeedMissing(string $moduleDir): array
{
    $seeded = langSeedNames();
    $missing = [];
    foreach (glob($moduleDir . '/lang/*/*.php') ?: [] as $file) {
        $tree = langSeedLoad($file);
        if (! is_array($tree)) {
            continue;
        }
        $group = basename($file, '.php');
        $leaves = new RecursiveIteratorIterator(new RecursiveArrayIterator($tree));
        foreach ($leaves as $_) {
            $path = [];
            for ($depth = 0; $depth <= $leaves->getDepth(); $depth++) {
                $path[] = $leaves->getSubIterator($depth)->key();
            }
            $key = $group . '.' . implode('.', $path);
            if (! isset($seeded[$key])) {
                $missing[$key] = true;
            }
        }
    }
    $missing = array_keys($missing);
    sort($missing);

    return $missing;
}

/** @return list<string> */
function langSeedBaseline(string $moduleDir): array
{
    $file = $moduleDir . '/tests/lang-keys-without-seed.txt';
    if (! is_file($file)) {
        return [];
    }
    $lines = array_map('trim', file($file) ?: []);

    return array_values(array_filter($lines, static fn (string $line): bool => $line !== '' && ! str_starts_with($line, '#')));
}

test('every key in a module lang file comes from a translation seeder', function () {
    $problems = [];
    foreach (glob(base_path('cms/*'), GLOB_ONLYDIR) ?: [] as $moduleDir) {
        $module = basename($moduleDir);
        $missing = langSeedMissing($moduleDir);
        $baseline = langSeedBaseline($moduleDir);

        $new = array_diff($missing, $baseline);
        if ($new !== []) {
            $problems[] = "{$module}: lang keys missing from every translation seeder (add them to "
                . "cms/{$module}/database/seeders/sql/translate-admin-authored.php): " . implode(', ', array_slice($new, 0, 20))
                . (count($new) > 20 ? ' … (+' . (count($new) - 20) . ')' : '');
        }

        $stale = array_diff($baseline, $missing);
        if ($stale !== []) {
            $problems[] = "{$module}: seeded or removed now, take them out of cms/{$module}/tests/lang-keys-without-seed.txt: "
                . implode(', ', array_slice($stale, 0, 20));
        }
    }

    expect($problems)->toBe([]);
});
