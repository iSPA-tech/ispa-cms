<?php

declare(strict_types=1);

use Cms\Core\Services\Toolchain\ProcessRunner;

test('a quiet command keeps the last lines of both streams for the caller', function () {
    $runner = new ProcessRunner();
    $code = 'for ($i = 1; $i <= 50; $i++) { echo "line $i\n"; } fwrite(STDERR, "last error\n"); exit(3);';

    expect($runner->run([PHP_BINARY, '-r', $code], null, [], true))->toBe(3);
    $lines = explode("\n", $runner->lastOutput());
    expect($lines)->toHaveCount(20)
        ->and($lines)->toContain('line 50', 'last error')
        ->and($lines)->not->toContain('line 5');

    // The next command starts empty.
    $runner->run([PHP_BINARY, '-r', ''], null, [], true);
    expect($runner->lastOutput())->toBe('');
});

test('a command that cannot start says why', function () {
    $runner = new ProcessRunner();

    expect($runner->run([PHP_BINARY, '-v'], '/no/such/folder', [], true))->toBe(ProcessRunner::NOT_FOUND)
        ->and($runner->lastOutput())->toContain('/no/such/folder');
});

test('credentials never stay in the kept output', function (string $line, string $secret) {
    $runner = new ProcessRunner();
    $runner->run([PHP_BINARY, '-r', 'echo base64_decode($argv[1]);', base64_encode($line)], null, [], true);

    expect($runner->lastOutput())->not->toContain($secret)->toContain('***');
})->with([
    'url user info' => ['Downloading https://user:s3cr3tpass@repo.example.test/p.zip', 's3cr3tpass'],
    'url token only' => ['Cloning https://s3cr3tpass@repo.example.test/p.git', 's3cr3tpass'],
    'query token' => ['GET https://repo.example.test/p.zip?a=1&access_token=s3cr3tpass', 's3cr3tpass'],
    'key value' => ['DB_PASSWORD=s3cr3tpass', 's3cr3tpass'],
    'json value' => ['{"password": "s3cr3tpass"}', 's3cr3tpass'],
    'header' => ['Authorization: Bearer s3cr3tpass', 's3cr3tpass'],
    'github token' => ['bad token ghp_abcdefghijklmnopqrstuvwxyz0123', 'ghp_abcdefghijklmnopqrstuvwxyz0123'],
]);
