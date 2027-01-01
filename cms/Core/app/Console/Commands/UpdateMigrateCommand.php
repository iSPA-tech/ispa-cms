<?php

declare(strict_types=1);

namespace Cms\Core\Console\Commands;

use App\Support\Updates\UpdateGate;
use Cms\Core\Services\Modules\Install\InterruptedMigration;
use Cms\Core\Services\Modules\Install\MigrationPlan;
use Cms\Core\Services\Modules\Install\UpdateMigrationLock;
use Illuminate\Console\Command;
use Illuminate\Database\Events\MigrationEnded;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Support\Facades\DB;
use Nwidart\Modules\Facades\Module as ModuleFacade;
use Throwable;

/**
 * Runs the migrations of an update in a process of their own, one such process per database.
 *
 * The updater starts it with the new version's code in view ({@see \App\Support\Modules\RuntimeModules::VIEW_ENV}) while
 * the site still runs the old one. A database lock covers the run: when the updater is killed, this process (or the
 * `ALTER TABLE` it started) can go on for minutes, and the next attempt has to wait for it instead of migrating beside
 * it. Which migrations were started is kept in a file as it happens and added up over all attempts, so whoever carries
 * the update on knows whether the old code can still go back.
 */
class UpdateMigrateCommand extends Command
{
    public const NAME = 'cms:update-migrate';

    /**
     * Seconds a change of a table waits for a query or transaction that uses it. Everything that comes after the
     * waiting change waits behind it, so with visitors on the site a long wait is worse than a failed update.
     */
    private const TABLE_WAIT_SECONDS = 20;

    protected $signature = 'cms:update-migrate
        {module? : Module whose migrations run; without it every registered migration (Core update)}
        {--wait=20 : Seconds to wait for a migration run that is still at work}
        {--expect= : Version of the module this process must see, so the old version is never migrated by mistake}
        {--result= : File the progress is written to as JSON}';

    protected $description = 'Run the migrations of an update; called by the updater.';

    protected $hidden = true;

    /** @var array{state: string, touched: list<string>, running: ?string, error: ?string} */
    private array $progress = ['state' => 'none', 'touched' => [], 'running' => null, 'error' => null];

    public function handle(UpdateMigrationLock $lock): int
    {
        $name = (string) $this->argument('module');
        $folder = null;
        if ($name !== '') {
            $module = ModuleFacade::find($name);
            $expected = (string) $this->option('expect');
            if ($module === null || ($expected !== '' && (string) $module->get('version') !== $expected)) {
                $this->components->error("This process does not see {$name} {$expected}.");

                return self::FAILURE;
            }
            $folder = $module->getPath();
        }
        try {
            $free = $lock->acquire((int) $this->option('wait'));
        } catch (Throwable $e) {
            report($e);

            return $this->end(mb_substr($e->getMessage(), 0, 500));
        }
        if (! $free) {
            // The file belongs to the run that holds the lock.
            $this->components->error('Another migration run is still at work on this database.');

            return UpdateGate::EXIT_REFUSED;
        }

        try {
            $this->progress['touched'] = self::readResult((string) $this->option('result'))['touched'];
            $this->keep(['state' => 'running']);
            $events = $this->laravel['events'];
            $events->listen(MigrationStarted::class, function (MigrationStarted $event): void {
                $migration = self::nameOf($event->migration);
                $this->keep(['running' => $migration, 'touched' => array_values(array_unique([...$this->progress['touched'], $migration]))]);
                InterruptedMigration::remember($migration);
            });
            $events->listen(MigrationEnded::class, fn () => $this->keep(['running' => null]));

            $this->limitTableWait();
            $files = $folder === null ? $this->siteMigrations() : MigrationPlan::files($folder);
            $completed = InterruptedMigration::complete($files);
            if ($completed !== null) {
                $this->keep(['touched' => array_values(array_unique([...$this->progress['touched'], $completed]))]);
                $this->components->info("Completed {$completed}, which an earlier attempt left unfinished.");
            }
            $status = $folder === null
                ? $this->call('migrate', ['--force' => true])
                : $this->call('module:migrate', ['module' => $name, '--force' => true]);
            if ($status !== self::SUCCESS) {
                return $this->end('The migrations did not finish.');
            }
            $left = array_keys(MigrationPlan::notRun($files));
            if ($left !== []) {
                return $this->end('Migrations are still to run: ' . implode(', ', array_slice($left, 0, 5)) . '.');
            }
            InterruptedMigration::forget();

            return $this->end(null);
        } catch (Throwable $e) {
            report($e);

            return $this->end(class_basename($e) . ': ' . mb_substr($e->getMessage(), 0, 500));
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{state: string, touched: list<string>, running: ?string, error: ?string}
     */
    public static function readResult(string $path): array
    {
        $read = $path !== '' && is_file($path) ? json_decode((string) @file_get_contents($path), true) : null;

        return [
            'state' => is_string($read['state'] ?? null) ? $read['state'] : 'none',
            'touched' => array_values(array_filter((array) ($read['touched'] ?? []), 'is_string')),
            'running' => is_string($read['running'] ?? null) ? $read['running'] : null,
            'error' => is_string($read['error'] ?? null) ? $read['error'] : null,
        ];
    }

    /** Whether the migrating process ended without an answer: killed, or out of memory. It may simply be tried again. */
    public static function died(string $path): bool
    {
        return self::readResult($path)['state'] === 'running';
    }

    /**
     * Everything a Core update migrates: what the modules of the site registered, and what the release itself holds.
     *
     * @return array<string, string>
     */
    private function siteMigrations(): array
    {
        $files = MigrationPlan::files(base_path('cms/Core')) + MigrationPlan::files(base_path());
        foreach ($this->laravel['migrator']->paths() as $path) {
            foreach (glob($path . '/*.php') ?: [] as $file) {
                $files[basename($file, '.php')] ??= $file;
            }
        }

        return $files;
    }

    private function limitTableWait(): void
    {
        $connection = DB::connection();
        match ($connection->getDriverName()) {
            'mysql', 'mariadb' => $connection->statement('SET SESSION lock_wait_timeout = ' . self::TABLE_WAIT_SECONDS),
            'pgsql' => $connection->statement("SET lock_timeout = '" . self::TABLE_WAIT_SECONDS . "s'"),
            default => null,
        };
    }

    private function end(?string $error): int
    {
        $this->keep(['state' => $error === null ? 'done' : 'failed', 'error' => $error]);
        if ($error !== null) {
            $this->components->error($error);
        }

        return $error === null ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function keep(array $changes): void
    {
        $this->progress = $changes + $this->progress;
        $path = (string) $this->option('result');
        if ($path === '') {
            return;
        }
        $temp = $path . '.tmp-' . bin2hex(random_bytes(4));
        if (@file_put_contents($temp, (string) json_encode($this->progress, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)) === false || ! @rename($temp, $path)) {
            @unlink($temp);
            // Without this file a crash would leave nobody knowing what ran.
            throw new \RuntimeException('The migration progress cannot be written.');
        }
    }

    private static function nameOf(object $migration): string
    {
        $file = (new \ReflectionClass($migration))->getFileName();

        return basename(is_string($file) ? $file : 'unknown', '.php');
    }
}
