<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;

trait CreatesApplication
{
    /**
     * Creates the application.
     */
    public function createApplication(): Application
    {
        self::isolateModulesStatusesFile();
        self::isolateUpdateState();
        self::silenceAlertChannels();

        $app = require __DIR__.'/../bootstrap/app.php';
        self::isolateStorageForParallelWorker($app);

        if (! is_file(dirname(__DIR__) . '/.env')) {
            $app->useEnvironmentPath(__DIR__ . '/Fixtures');
            $app->loadEnvironmentFrom('testing.env');
        }

        $app->make(Kernel::class)->bootstrap();

        // laravel-modules registers module translations through the Module facade the first time the translator is
        // resolved. Resolve it here, before any test mocks that facade: how many modules an install has decides
        // whether boot already did, and a mock without allEnabled() would otherwise answer the first __() call.
        $app->make('translator');

        return $app;
    }

    /**
     * Tests boot with the developer's own .env: without this, a test that makes something fail on purpose posts its
     * alert to the real Telegram, Discord or Slack channel. Set before the .env is read, which never replaces a value
     * that is already there. A test of an alert channel sets its own config and fakes HTTP.
     */
    private static function silenceAlertChannels(): void
    {
        foreach ([
            'TELEGRAM_BOT_TOKEN', 'TELEGRAM_CHAT_ID', 'DISCORD_BOT_TOKEN', 'DISCORD_CHANNEL_ID_GENERAL',
            'LOG_SLACK_WEBHOOK_URL', 'LOG_SLACK_WEBHOOK_URL_CRITICAL', 'FLARE_KEY',
        ] as $key) {
            putenv($key.'=');
            $_ENV[$key] = $_SERVER[$key] = '';
        }
    }

    /**
     * The state of an update is one file per site: tests of two processes would take each other's update for theirs,
     * and a test that closes the gate would close the developer's own site.
     */
    private static function isolateUpdateState(): void
    {
        static $dir = null;
        if ($dir === null) {
            $dir = sys_get_temp_dir().'/ispa-update-state-'.getmypid();
            @mkdir($dir, 0700);
            register_shutdown_function(static function () use ($dir): void {
                array_map('unlink', glob($dir.'/*') ?: []);
                @rmdir($dir);
            });
        }
        // A test that leaves an update unfinished must not leave it to the next one.
        array_map('unlink', glob($dir.'/*.json') ?: []);
        \App\Support\Updates\UpdateRecord::useDir($dir);
    }

    /**
     * Give each pest --parallel worker its own storage folder.
     *
     * paratest sets TEST_TOKEN in every worker. Many tests write fixed paths under storage/ (templates, uploads,
     * sitemaps, compiled views); worker processes running them at the same time overwrite or delete each other's
     * files. Set before the kernel boots, so every config value built from storage_path() uses the worker's folder.
     * The first application of a worker starts from an empty folder (nothing of storage/app is copied: a development
     * checkout can hold gigabytes there); later ones reuse it.
     */
    private static function isolateStorageForParallelWorker(Application $app): void
    {
        static $storage = null;

        $token = getenv('TEST_TOKEN');
        if ($token === false || $token === '') {
            return;
        }

        if ($storage === null) {
            $storage = dirname(__DIR__) . '/storage/framework/testing/parallel-' . preg_replace('/\W/', '', (string) $token);
            $files = new \Illuminate\Filesystem\Filesystem();
            $files->deleteDirectory($storage);
            foreach (['app/public', 'framework/cache/data', 'framework/sessions', 'framework/views', 'framework/testing', 'framework/bootstrap-cache', 'logs'] as $dir) {
                $files->ensureDirectoryExists($storage . '/' . $dir);
            }

            // Commands under test (optimize:clear, optimize) delete or write bootstrap/cache/*.php; a worker
            // requiring packages.php while another deletes it fails. Each worker gets its own cache files.
            foreach (['PACKAGES' => 'packages', 'SERVICES' => 'services', 'CONFIG' => 'config', 'ROUTES' => 'routes-v7', 'EVENTS' => 'events'] as $key => $name) {
                $value = $storage . '/framework/bootstrap-cache/' . $name . '.php';
                putenv("APP_{$key}_CACHE={$value}");
                $_ENV["APP_{$key}_CACHE"] = $_SERVER["APP_{$key}_CACHE"] = $value;
            }
        }

        $app->useStoragePath($storage);
    }

    /**
     * Point the file module activator at a per-process copy of modules_statuses.json.
     *
     * Tests that enable or disable modules persist through the activator; without this
     * they rewrite the tracked file and parallel workers race on it.
     */
    private static function isolateModulesStatusesFile(): void
    {
        static $copy = null;

        if ($copy !== null || getenv('MODULES_STATUSES_FILE') !== false) {
            return;
        }

        $source = dirname(__DIR__) . '/modules_statuses.json';
        $dir = dirname(__DIR__) . '/storage/framework/testing';
        if (! is_file($source) || (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir))) {
            return;
        }

        $copy = $dir . '/modules_statuses.' . getmypid() . '.json';
        copy($source, $copy);
        putenv('MODULES_STATUSES_FILE=' . $copy);
        $_ENV['MODULES_STATUSES_FILE'] = $copy;
        $_SERVER['MODULES_STATUSES_FILE'] = $copy;
        register_shutdown_function(static function () use ($copy): void {
            @unlink($copy);
        });

        // Some runners exit without running shutdown handlers; drop copies of dead processes.
        foreach (glob($dir . '/modules_statuses.*.json') ?: [] as $stale) {
            $pid = (int) preg_replace('/\D/', '', basename($stale, '.json'));
            if ($pid > 0 && $stale !== $copy && function_exists('posix_kill') && ! posix_kill($pid, 0)) {
                @unlink($stale);
            }
        }
    }
}
