<?php

declare(strict_types=1);

uses(\Cms\Core\Tests\TestCase::class);

use Cms\Core\Services\CoreUpgrade\CoreUpdatingPage;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

beforeEach(function () {
    $this->base = sys_get_temp_dir().'/core-updating-'.bin2hex(random_bytes(6));
    mkdir($this->base.'/storage/framework', 0755, true);
    $this->file = $this->base.'/'.CoreUpdatingPage::FILE;
    $this->page = new CoreUpdatingPage($this->base);
});

afterEach(function () {
    File::deleteDirectory($this->base);
});

/** What public/index.php does: load the file, then go on to the autoloader. */
function cupRequest(string $file, string $accept = 'text/html'): string
{
    $code = 'register_shutdown_function(function () { echo "|", http_response_code() ?: "none"; }); $_SERVER["HTTP_ACCEPT"] = $argv[2]; $_SERVER["REQUEST_METHOD"] = "GET"; require $argv[1]; echo "BOOTED";';
    $process = new Process([PHP_BINARY, '-r', $code, $file, $accept]);
    $process->mustRun();

    return $process->getOutput();
}

test('while shown, a request gets a 503 before the autoloader is loaded; hiding it removes the file', function () {
    $this->page->show();

    expect(cupRequest($this->file))->toContain('Website đang được cập nhật')->toEndWith('|503')->not->toContain('BOOTED')
        ->and(json_decode(explode('|', cupRequest($this->file, 'application/json'))[0], true))->toHaveKey('message')
        ->and(fileperms($this->file) & 0777)->toBe(0644);

    $this->page->hide();
    expect(scandir(dirname($this->file)))->toBe(['.', '..']);
});

test('a page left by a killed update stops answering by itself and the next update renews it', function () {
    $this->page->show();
    touch($this->file, time() - CoreUpdatingPage::MAX_SECONDS - 1);
    expect(cupRequest($this->file))->toBe('BOOTED|none');

    $this->page->show();
    clearstatcache();
    expect(cupRequest($this->file))->toEndWith('|503');
});

test('the file of php artisan down is neither replaced nor removed', function () {
    file_put_contents($this->file, '<?php // artisan down');

    $this->page->show();
    $this->page->hide();

    expect(file_get_contents($this->file))->toBe('<?php // artisan down');
});

test('a site without a framework folder is left alone', function () {
    File::deleteDirectory($this->base.'/storage');

    $this->page->show();
    $this->page->hide();

    expect(file_exists($this->base.'/storage'))->toBeFalse();
});
