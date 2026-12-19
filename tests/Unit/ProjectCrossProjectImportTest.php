<?php

uses(Tests\TestCase::class);

/*
 * A deploy ships only the site's own projects/<Folder>, so code in one project that names a class of another project
 * fails on every site without that project: an AuthController that imported another project's register request made
 * POST /auth/register return 500 on the sites that lacked it (2026-12-19).
 */
test('project code names no class of another project', function (): void {
    $offenders = [];

    foreach (glob(base_path('projects/*'), GLOB_ONLYDIR) as $projectDir) {
        $project = basename($projectDir);
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($projectDir, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if (!str_ends_with($file->getFilename(), '.php')) {
                continue;
            }

            preg_match_all('/(?<![A-Za-z0-9_])PJ\\\\([A-Za-z0-9_]+)\\\\/', (string) file_get_contents($file->getPathname()), $matches);

            foreach (array_unique($matches[1]) as $named) {
                if ($named !== $project) {
                    $offenders[] = str_replace(base_path() . '/', '', $file->getPathname()) . ' names PJ\\' . $named;
                }
            }
        }
    }

    expect($offenders)->toBe([]);
});
