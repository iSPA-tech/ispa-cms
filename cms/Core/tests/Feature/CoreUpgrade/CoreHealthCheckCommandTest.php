<?php

declare(strict_types=1);

uses(\Cms\Core\Tests\TestCase::class);

use Cms\Core\Services\CoreUpgrade\CoreHealthCheck;

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/core-health-cmd-'.bin2hex(random_bytes(4));
    mkdir($this->dir, 0700, true);
    $this->result = $this->dir.'/health-result.json';
});

afterEach(function () {
    @unlink($this->result);
    @rmdir($this->dir);
});

function chcBind(array $failures): void
{
    app()->instance(CoreHealthCheck::class, new class($failures) extends CoreHealthCheck {
        public function __construct(private array $failures)
        {
        }

        public function check(): array
        {
            return $this->failures;
        }
    });
}

test('a healthy site writes ok to the result file', function () {
    chcBind([]);

    $this->artisan('cms:core-health', ['--result' => $this->result])->assertSuccessful();

    expect(json_decode((string) file_get_contents($this->result), true))->toBe(['ok' => true, 'failures' => []])
        ->and(fileperms($this->result) & 0777)->toBe(0600);
});

test('failing probes are written with the command failing', function () {
    chcBind(['GET / answered HTTP 500']);

    $this->artisan('cms:core-health', ['--result' => $this->result])->assertFailed();

    expect(json_decode((string) file_get_contents($this->result), true))->toBe(['ok' => false, 'failures' => ['GET / answered HTTP 500']]);
});

test('the check compiles views outside the shared folder and puts it back', function () {
    $shared = config('view.compiled');
    $seen = new \ArrayObject();
    app()->instance(CoreHealthCheck::class, new class($seen) extends CoreHealthCheck {
        public function __construct(private \ArrayObject $seen)
        {
        }

        public function check(): array
        {
            $this->seen['compiled'] = config('view.compiled');

            return [];
        }
    });

    $this->artisan('cms:core-health', ['--result' => $this->result])->assertSuccessful();

    expect($seen['compiled'])->not->toBe($shared)
        ->and(config('view.compiled'))->toBe($shared);
});

test('a result path that is not a json file is refused', function () {
    chcBind([]);

    $this->artisan('cms:core-health', ['--result' => $this->dir.'/result.txt'])->assertFailed();

    expect(file_exists($this->dir.'/result.txt'))->toBeFalse();
});
