<?php

declare(strict_types=1);

namespace App\Support\Updates;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerIdle;
use Illuminate\Queue\Jobs\SyncJob;

/**
 * Decides whether this process may run code of the site while an update is at work ({@see UpdateRecord}).
 *
 * bootstrap/app.php asks before any module is loaded, so the answer covers every way into the application: pages,
 * webhooks, the admin, the scheduler, queue workers and commands. Laravel's own maintenance mode does not do that: a
 * command ignores it, and a worker that is already running a job never hears of it. A process that may run is counted
 * ({@see UpdateLocks}), which is how the update learns that the old code has stopped.
 *
 * The update itself and the processes it starts carry the record's token in {@see self::RUN_ENV} and always pass.
 */
final class UpdateGate
{
    /** Environment variable that marks a process as part of the update; its value is the record's token. */
    public const RUN_ENV = 'ISPA_UPDATE_RUN';

    /** Set in a process that counts as work of the site: what it starts belongs to that work ({@see self::enterConsole()}). */
    public const WORK_ENV = 'ISPA_SITE_WORK';

    /** `ISPA_UPDATE_GATE=ignore php artisan ...`: an operator runs one command although the gate is closed. */
    public const OVERRIDE_ENV = 'ISPA_UPDATE_GATE';

    /** Exit code of a refused command (EX_TEMPFAIL: try again later). */
    public const EXIT_REFUSED = 75;

    /**
     * Admin API paths a Webmaster needs to look at a held update and decide. Everything else stays closed.
     */
    public const HELD_PATHS = [
        '/api/v2/admin/auth',
        '/api/v2/admin/account/info',
        '/api/v2/admin/account/sign-out',
        '/api/v2/admin/site-update',
        '/api/v2/admin/utilities/modules/installs',
        '/api/v2/admin/core-update',
        '/api/v2/admin/background-tasks',
    ];

    /** Commands that only look at, repair or finish an update, or clear caches; they never wait and are not counted. */
    private const ALWAYS = [
        'cms:update-recover', 'cms:core-upgrade', 'cms:core-upgrade-finish', 'cms:core-upgrade-backup', 'cms:core-health',
        'down', 'up', 'env', 'list', 'help', 'about', 'package:discover', 'key:generate', 'queue:restart', 'horizon:terminate',
        'schedule:finish', 'cache:clear', 'config:clear', 'route:clear', 'event:clear', 'view:clear', 'optimize:clear',
    ];

    /** Processes that live on and take up work again and again; they count themselves per round, not for their lifetime. */
    private const DAEMONS = ['queue:work', 'queue:listen', 'horizon', 'horizon:work', 'horizon:supervisor', 'schedule:work', 'reverb:start'];

    /** Commands that take up background work; the only ones refused under a Core marker of an older updater. */
    private const WORK = ['queue:work', 'queue:listen', 'schedule:run', 'schedule:work', 'horizon', 'horizon:work', 'horizon:supervisor'];

    /** Longest a request or command waits while the new code is being switched on, before it is told to come back. */
    private const ACTIVATION_WAIT_SECONDS = 10.0;

    /** Longest a new worker waits for the gate before it leaves and lets its supervisor start it again. */
    private const DAEMON_WAIT_SECONDS = 60.0;

    /** What {@see \Cms\Core\Services\Scheduler\SchedulerHeartbeat} reads: the last time the scheduler ran here. */
    private const SCHEDULER_BEAT = 'storage/app/core/scheduler-heartbeat';

    /** Seconds after a change of the live code in which a request drops what PHP remembers about file locations. */
    private const FRESH_CODE_SECONDS = 300;

    /** Touched each time a visitor looked for a dead updater ({@see self::pickUp()}). */
    private const VISIT_FILE = 'ispa-update-visit';

    /** Seconds without a sign of life of the update before a visitor looks; a scheduler has had its minute by then. */
    private const PICK_UP_SECONDS = 90;

    private static bool $entered = false;

    /** Whether the share this process holds is the one of a worker's round. */
    private static bool $round = false;

    /** Generation this process started under; null until the gate was passed. */
    private static ?string $generation = null;

    /**
     * Pass the gate, wait, or end the process here. Called once per process, before anything of the site is loaded.
     */
    public static function enter(string $basePath): void
    {
        if (self::$entered) {
            return;
        }
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            $argv = array_values(array_map('strval', (array) ($_SERVER['argv'] ?? [])));
            // Only artisan runs the site from a shell: test runners and the update runner (`ispa`) are not gated.
            if (basename($argv[0] ?? '') !== 'artisan') {
                return;
            }
            self::$entered = true;
            self::enterConsole($basePath, $argv);

            return;
        }
        self::$entered = true;
        self::enterWeb($basePath, self::pathOf((string) ($_SERVER['REQUEST_URI'] ?? '/'), (string) ($_SERVER['SCRIPT_NAME'] ?? '')));
    }

    /**
     * Let the running queue worker obey the gate: it takes no job while the gate refuses, and it stops when the live
     * code is no longer the code it was started with, whatever the cache store does with `queue:restart`.
     *
     * It counts as work only from taking a job until that job ended. Between two jobs it does not: while the site is
     * `down` or the queue is paused a worker never looks at the gate again, and the update would wait for it in vain.
     */
    public static function watchWorkers(Application $app): void
    {
        $app['events']->listen(WorkerIdle::class, static fn () => self::endRound());
        $app['events']->listen(JobAttempted::class, static function (JobAttempted $event): void {
            // A job that runs at once, inside another one or inside a request, ends nothing.
            if (! $event->job instanceof SyncJob) {
                self::endRound();
            }
        });
        $app['events']->listen(Looping::class, static function () use ($app): ?bool {
            return self::workerMayRun(static function () use ($app): void {
                $app['queue.worker']->shouldQuit = true;
            }) ? null : false;
        });
    }

    /**
     * @param callable(): void $quit stops the worker after this round
     */
    public static function workerMayRun(callable $quit, ?string $basePath = null): bool
    {
        self::$generation ??= UpdateRecord::generation($basePath);
        if (UpdateRecord::generation($basePath) !== self::$generation) {
            UpdateLocks::releaseShares();
            $quit();

            return false;
        }
        if (self::answer($basePath, 'queue:work') === 'pass' && UpdateLocks::share(UpdateLocks::BACKGROUND, $basePath) && self::answer($basePath, 'queue:work') === 'pass') {
            return self::$round = true;
        }
        UpdateLocks::releaseShares();

        return false;
    }

    private static function endRound(): void
    {
        if (self::$round) {
            self::$round = false;
            UpdateLocks::releaseShares();
        }
    }

    /** What a request to $path gets under $record: `pass`, `wait` or `refuse`. */
    public static function forRequest(?array $record, string $path): string
    {
        return match ($record['gate'] ?? UpdateRecord::GATE_OPEN) {
            UpdateRecord::GATE_OPEN, UpdateRecord::GATE_BACKGROUND => 'pass',
            UpdateRecord::GATE_ACTIVATING => 'wait',
            UpdateRecord::GATE_HELD => self::isHeldPath($path) ? 'pass' : 'refuse',
            default => 'refuse',
        };
    }

    /**
     * What `artisan $command` gets under $record: `pass`, `wait` or `refuse`.
     *
     * @param bool $ofWork started by a job, command or request that is itself at work: the update waits for that one, so
     *                     what it needs still runs while the background is closing
     */
    public static function forCommand(?array $record, string $command, ?string $token = null, bool $ofWork = false): string
    {
        if ($record === null || ($record['gate'] ?? '') === UpdateRecord::GATE_OPEN || in_array($command, self::ALWAYS, true) || $command === '') {
            return 'pass';
        }
        $own = (string) ($record['token'] ?? '');
        if ($own !== '' && $token !== null && hash_equals($own, $token)) {
            return 'pass';
        }

        if (in_array($command, self::WORK, true)) {
            return 'refuse';
        }

        return match (true) {
            ($record['kind'] ?? '') === CoreMarker::KIND => 'pass',
            $record['gate'] === UpdateRecord::GATE_ACTIVATING => 'wait',
            $record['gate'] === UpdateRecord::GATE_BACKGROUND && $ofWork => 'pass',
            default => 'refuse',
        };
    }

    /** The record that counts now: this updater's, else the marker an older Core updater left for the code it placed. */
    public static function record(?string $basePath = null): ?array
    {
        return UpdateRecord::read($basePath) ?? CoreMarker::record($basePath);
    }

    /** Forget what this process passed (tests only). */
    public static function reset(): void
    {
        self::$entered = false;
        self::$generation = null;
        self::$round = false;
        UpdateLocks::releaseShares();
    }

    /** Path of a request inside the site, which may live in a folder of its domain (`/shop/index.php`). */
    public static function pathOf(string $uri, string $script): string
    {
        $path = (string) parse_url($uri, PHP_URL_PATH);
        $folder = basename($script) === 'index.php' ? rtrim(str_replace('\\', '/', dirname($script)), '/') : '';

        return $folder !== '' && str_starts_with($path, $folder . '/') ? substr($path, strlen($folder)) : $path;
    }

    private static function answer(?string $basePath, string $command): string
    {
        $token = getenv(self::RUN_ENV);

        return self::forCommand(self::record($basePath), $command, $token === false ? null : $token, getenv(self::WORK_ENV) !== false);
    }

    private static function enterWeb(string $basePath, string $path): void
    {
        $until = microtime(true) + self::ACTIVATION_WAIT_SECONDS;
        while (true) {
            $record = self::record($basePath);
            $answer = self::forRequest($record, $path);
            if ($record !== null) {
                self::pickUp($basePath, $record);
            }
            if ($answer === 'pass') {
                if (($record['gate'] ?? null) === UpdateRecord::GATE_HELD) {
                    break; // Looking at a held update is not work the update has to wait for.
                }
                if (UpdateLocks::share(UpdateLocks::WEB, $basePath)) {
                    // Read again: the gate may have closed between the first look and the lock.
                    if (self::forRequest(self::record($basePath), $path) === 'pass') {
                        break;
                    }
                    UpdateLocks::releaseShares();
                }
            } elseif ($answer === 'refuse' || microtime(true) >= $until) {
                self::showAdmin($basePath, $path);
                self::answerUpdating($record, $path);
            }
            usleep(50_000);
        }
        self::$generation = UpdateRecord::generation($basePath);
        self::forgetOldLocations($basePath);
    }

    /**
     * Start what the scheduler starts every minute, when an update has been silent for longer than that and its process
     * is dead. On simple hosting without a scheduler, where the admin itself starts a Core update, nothing else would
     * ever open the site again. It is the same command, so it does no more than the scheduler: one process carries the
     * update on, and after three attempts a person is asked.
     *
     * @param array<string, mixed> $record
     */
    private static function pickUp(string $basePath, array $record): void
    {
        if (($record['gate'] ?? '') === UpdateRecord::GATE_HELD || ! function_exists('exec')) {
            return;
        }
        $visit = UpdateRecord::dir($basePath) . '/' . self::VISIT_FILE;
        $silent = time() - max((int) ($record['updated_at'] ?? 0), (int) @filemtime($visit), (int) @filemtime($basePath . '/' . CoreMarker::FILE));
        if ($silent < self::PICK_UP_SECONDS || ! @touch($visit) || UpdateLocks::runTaken($basePath)) {
            return;
        }
        // Under PHP-FPM PHP_BINARY is not the command line one; the updater noted the one it ran with.
        $php = is_string($record['php'] ?? null) && $record['php'] !== '' ? $record['php'] : PHP_BINDIR . '/php';
        @exec(escapeshellarg($php) . ' ' . escapeshellarg($basePath . '/artisan') . ' cms:update-recover --auto >/dev/null 2>&1 &');
    }

    /**
     * @param list<string> $argv
     */
    private static function enterConsole(string $basePath, array $argv): void
    {
        $command = '';
        foreach (array_slice($argv, 1) as $argument) {
            if ($argument !== '' && $argument[0] !== '-') {
                $command = $argument;
                break;
            }
        }
        self::$generation = UpdateRecord::generation($basePath);
        $token = getenv(self::RUN_ENV);
        if ($command === '' || in_array($command, self::ALWAYS, true) || getenv(self::OVERRIDE_ENV) === 'ignore'
            || ($token !== false && $token !== '' && $token === (self::record($basePath)['token'] ?? null))) {
            return;
        }

        $daemon = in_array($command, self::DAEMONS, true) && ! in_array('--once', $argv, true);
        $until = microtime(true) + ($daemon ? self::DAEMON_WAIT_SECONDS : self::ACTIVATION_WAIT_SECONDS);
        while (($answer = self::answer($basePath, $command)) !== 'pass' || (! $daemon && ! self::shareCommand($basePath, $command))) {
            if (! $daemon && ($answer === 'refuse' || microtime(true) >= $until)) {
                self::refuseCommand($basePath, $command);
            }
            if (microtime(true) >= $until) {
                exit(0);
            }
            usleep($daemon ? 500_000 : 50_000);
        }
        // The code this process loads from here on is the code that is live now.
        self::$generation = UpdateRecord::generation($basePath);
    }

    private static function shareCommand(string $basePath, string $command): bool
    {
        if (UpdateLocks::share(UpdateLocks::BACKGROUND, $basePath) && self::answer($basePath, $command) === 'pass') {
            return true;
        }
        UpdateLocks::releaseShares();

        return false;
    }

    /**
     * End a command that may not run now. The scheduler's minute is where an update whose process died is picked up
     * again; it leaves quietly, because cron would mail any output every minute.
     */
    private static function refuseCommand(string $basePath, string $command): never
    {
        if ($command === 'schedule:run') {
            // The scheduler does run here, and the next step of the update may have to know that.
            $beat = $basePath . '/' . self::SCHEDULER_BEAT;
            if (is_dir(dirname($beat)) || @mkdir(dirname($beat), 0775, true)) {
                @file_put_contents($beat, (string) time(), LOCK_EX);
            }
            if (! UpdateLocks::runTaken($basePath)) {
                $process = proc_open([PHP_BINARY, $basePath . '/artisan', 'cms:update-recover', '--auto'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'a'], ['file', '/dev/null', 'a']], $pipes, $basePath);
                if (is_resource($process)) {
                    proc_close($process);
                }
            }
            exit(0);
        }
        fwrite(STDERR, "This site is being updated, so `{$command}` was not run. Try again in a few minutes.\n"
            . "To see where the update stands: php artisan cms:update-recover\n");
        exit(self::EXIT_REFUSED);
    }

    /**
     * PHP keeps the resolved location of files for up to two minutes per process, so a web process that served the old
     * version would still find its folder through the module link after the switch. Cached configuration and routes are
     * compiled code: OPcache is asked to look at the new files at once.
     */
    private static function forgetOldLocations(string $basePath): void
    {
        $age = UpdateRecord::generationAge($basePath);
        if ($age === null) {
            return;
        }
        // OPcache told never to look at files again keeps the old code of every path that stayed the same.
        if (! filter_var(ini_get('opcache.validate_timestamps'), FILTER_VALIDATE_BOOLEAN) && function_exists('opcache_get_status')) {
            $statistics = (@opcache_get_status(false) ?: [])['opcache_statistics'] ?? [];
            if ($statistics !== [] && max((int) $statistics['start_time'], (int) $statistics['last_restart_time']) <= time() - $age) {
                @opcache_reset();
            }
        }
        if ($age > self::FRESH_CODE_SECONDS) {
            return;
        }
        clearstatcache(true);
        if ($age <= 10 && function_exists('opcache_invalidate')) {
            foreach (glob($basePath . '/bootstrap/cache/*.php') ?: [] as $cached) {
                @opcache_invalidate($cached);
            }
        }
    }

    private static function isHeldPath(string $path): bool
    {
        foreach (self::HELD_PATHS as $allowed) {
            if (str_starts_with($path . '/', $allowed . '/')) {
                return true;
            }
        }

        // The texts of the admin: `/api/{version}/i18n/...`. Without them the sign-in page shows bare keys.
        return preg_match('#^/api/[\w.-]+/i18n/#', $path) === 1;
    }

    /**
     * Send the page of the admin for an address inside it (`/iPanel/dashboard`). The web server sends the same file for
     * `/iPanel/` without asking anybody; it holds no data, and the admin itself then says what the update waits for.
     * Without this, a Webmaster who signs in or reloads a page while the update is held reads "come back later" and
     * never gets the question.
     */
    private static function showAdmin(string $basePath, string $path): void
    {
        $file = $basePath . '/public/iPanel/index.html';
        if (! in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true) || str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'json')
            || preg_match('#^/i[pP]anel(/[^.]*)?$#', $path) !== 1 || ! is_file($file)) {
            return;
        }
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        readfile($file);
        exit;
    }

    /**
     * 503 without the framework. A webhook sender reads the status and delivers again later; nothing was accepted.
     *
     * @param array<string, mixed>|null $record
     */
    private static function answerUpdating(?array $record, string $path): never
    {
        $held = ($record['gate'] ?? null) === UpdateRecord::GATE_HELD;
        http_response_code(503);
        header('Retry-After: ' . ($held ? '300' : '15'));
        header('Cache-Control: no-store');
        if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'json') || str_contains($path, '/api/')) {
            header('Content-Type: application/json');
            echo json_encode([
                'success' => false,
                'code' => 503,
                'error_code' => $held ? 'SITE_UPDATE_HELD' : 'SITE_UPDATING',
                'message' => $held
                    ? 'Website đang tạm dừng để quản trị viên xử lý một bản cập nhật chưa hoàn tất.'
                    : 'Website đang được cập nhật. Vui lòng thử lại sau ít phút.',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
        header('Content-Type: text/html; charset=utf-8');
        if (in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
            header('Refresh: ' . ($held ? '60' : '10'));
        }
        echo '<!doctype html><html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Đang cập nhật</title></head>'
            . '<body style="margin:0;min-height:100vh;display:grid;place-items:center;font:18px/1.6 system-ui,sans-serif;color:#111827;background:#fff">'
            . '<main style="padding:24px;max-width:32rem;text-align:center"><h1 style="font-size:24px;margin:0 0 8px">Website đang được cập nhật</h1>'
            . '<p style="margin:0">' . ($held ? 'Vui lòng quay lại sau.' : 'Việc này thường chỉ mất vài phút. Trang sẽ tự tải lại.') . '</p>'
            . '<p lang="en" style="margin:8px 0 0;color:#4b5563">This website is being updated. ' . ($held ? 'Please come back later.' : 'The page will reload shortly.') . '</p></main></body></html>';
        exit;
    }
}
