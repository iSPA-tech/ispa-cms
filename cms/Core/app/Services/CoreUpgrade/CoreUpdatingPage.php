<?php

declare(strict_types=1);

namespace Cms\Core\Services\CoreUpgrade;

use App\Support\Updates\UpdateRecord;

/**
 * Static "being updated" answer (503) for the seconds an in-place update has no loadable vendor/: between the first
 * replaced file and the rebuilt Composer autoloader every request would end in a PHP error. `public/index.php` loads
 * Laravel's `storage/framework/maintenance.php` before the autoloader, so this needs no framework and no new hook.
 *
 * It never touches the file of `php artisan down`. It answers as long as the update has a record
 * ({@see \App\Support\Updates\UpdateRecord}, in the same folder), which outlives a killed updater until another process
 * has put the site right; without a record it stops {@see self::MAX_SECONDS} after it was written, so a page left over
 * never closes the site.
 */
final class CoreUpdatingPage
{
    public const FILE = 'storage/framework/maintenance.php';

    /** Longest time the page answers without an update record, counted from the file's own time (so a cached copy of the code cannot extend it). */
    public const MAX_SECONDS = 180;

    private const MARK = 'ispa-core-updating-page';

    private readonly string $path;

    public function __construct(string $base)
    {
        $this->path = rtrim($base, '/\\').'/'.self::FILE;
    }

    public function show(): void
    {
        if (! is_dir(dirname($this->path)) || ((file_exists($this->path) || is_link($this->path)) && ! $this->isOurs())) {
            return;
        }
        // Written aside, then renamed: a request never loads half a file, and a planted link is replaced, not followed.
        $temp = $this->path.'.tmp-'.bin2hex(random_bytes(8));
        $handle = @fopen($temp, 'x');
        if ($handle === false) {
            return;
        }
        $code = self::code();
        $written = fwrite($handle, $code);
        fclose($handle);
        @chmod($temp, 0644);
        if ($written !== strlen($code) || ! @rename($temp, $this->path)) {
            @unlink($temp);
        }
    }

    public function hide(): void
    {
        if ($this->isOurs()) {
            @unlink($this->path);
        }
    }

    private function isOurs(): bool
    {
        return is_file($this->path) && ! is_link($this->path)
            && str_contains((string) @file_get_contents($this->path, false, null, 0, 200), self::MARK);
    }

    private static function code(): string
    {
        return '<?php // '.self::MARK."\n".'clearstatcache();'."\n".'if (is_file(__DIR__.\'/'.UpdateRecord::FILE.'\') || time() - (int) @filemtime(__FILE__) < '.self::MAX_SECONDS.<<<'PHP'
) {
    http_response_code(503);
    header('Retry-After: 15');
    header('Cache-Control: no-store');
    if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
        header('Content-Type: application/json');
        echo '{"message":"Website đang được cập nhật. Vui lòng thử lại sau ít phút."}';
        exit;
    }
    header('Content-Type: text/html; charset=utf-8');
    if (in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
        header('Refresh: 10');
    }
    echo '<!doctype html><html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Đang cập nhật</title></head>'
        .'<body style="margin:0;min-height:100vh;display:grid;place-items:center;font:18px/1.6 system-ui,sans-serif;color:#111827;background:#fff">'
        .'<main style="padding:24px;max-width:32rem;text-align:center"><h1 style="font-size:24px;margin:0 0 8px">Website đang được cập nhật</h1>'
        .'<p style="margin:0">Việc này thường chỉ mất vài giây. Trang sẽ tự tải lại.</p>'
        .'<p lang="en" style="margin:8px 0 0;color:#4b5563">This website is being updated. The page will reload shortly.</p></main></body></html>';
    exit;
}

PHP;
    }
}
