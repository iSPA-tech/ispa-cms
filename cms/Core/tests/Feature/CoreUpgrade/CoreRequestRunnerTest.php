<?php

declare(strict_types=1);

uses(\Cms\Core\Tests\TestCase::class, \Illuminate\Foundation\Testing\RefreshDatabase::class);

use Cms\Core\Models\BackgroundTask;
use Cms\Core\Services\BackgroundTasks\BackgroundTaskRecorder;
use Cms\Core\Services\CoreUpgrade\CoreRequestRunner;
use Cms\Core\Services\CoreUpgrade\CoreRunnerTick;
use Cms\Core\Services\CoreUpgrade\CoreUpgradeException;
use Cms\Core\Services\CoreUpgrade\CoreUpgradePreflight;
use Cms\Core\Services\CoreUpgrade\CoreUpgrader;
use Cms\Core\Services\CoreUpgrade\CoreUpgradeRequests;
use Cms\Core\Models\Backup\Backup;
use Cms\Core\Services\Backup\BackupGate;
use Cms\Core\Services\Backup\BackupRequiredException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/** Upgrader on a temp base that records run() and restore() and never swaps files. */
final class CrrFakeUpgrader extends CoreUpgrader
{
    /** @var list<array<int, mixed>> */
    public array $runs = [];

    public int $restores = 0;

    public ?Throwable $throw = null;

    /** @var list<?string> Every usePreparedBackup() call. */
    public array $prepared = [];

    public function usePreparedBackup(?string $uuid): void
    {
        $this->prepared[] = $uuid;
    }

    public function run(string $targetVersion, bool $overwriteModified, ?BackgroundTask $task = null, ?int $userId = null, array $extraPhpVersions = []): void
    {
        $this->runs[] = [$targetVersion, $overwriteModified, $task, $userId, $extraPhpVersions];
        if ($this->throw !== null) {
            throw $this->throw;
        }
    }

    /** @var list<?BackgroundTask> Every takeOver() call. */
    public array $takenOver = [];

    public bool $isWhole = true;

    public function takeOver(?BackgroundTask $task): bool
    {
        $this->takenOver[] = $task;

        return $this->isWhole;
    }

    public function restore(): void
    {
        $this->restores++;
        if ($this->throw !== null) {
            throw $this->throw;
        }
    }
}

/** A flat site installed from a core package, with a matching manifest. */
function crrBase(bool $manifest = true): string
{
    $base = realpath(sys_get_temp_dir()).'/crr-'.bin2hex(random_bytes(6));
    mkdir($base.'/app', 0775, true);
    file_put_contents($base.'/app/X.php', '<?php');
    if ($manifest) {
        file_put_contents($base.'/core-manifest.json', json_encode([
            'format' => 1, 'version' => '2026.11.0', 'php_min' => '8.1', 'built_at' => '2026-11-22T00:00:00+00:00',
            'composer_lock_sha256' => '', 'checked' => ['app/X.php' => hash_file('sha256', $base.'/app/X.php')], 'replaced' => [],
        ]));
    }

    return $base;
}

function crrRunner(string $base, CoreUpgrader $upgrader): CoreRequestRunner
{
    $preflight = new CoreUpgradePreflight(
        $base,
        null,
        static fn (string $path) => 10 ** 12,
        static fn (): array => ['at' => time(), 'user' => 'deploy', 'uid' => posix_geteuid(), 'php_version' => PHP_VERSION],
        static fn (): bool => false,
    );

    return new CoreRequestRunner($upgrader, $preflight, app(BackgroundTaskRecorder::class));
}

beforeEach(function () {
    // The wait for the web side's safety backup has its own tests; the others run without it.
    config(['core.upgrade.backup_wait_seconds' => 0]);
    $this->base = crrBase();
    $this->upgrader = new CrrFakeUpgrader($this->base);
    $this->runner = crrRunner($this->base, $this->upgrader);
    $this->requests = new CoreUpgradeRequests(app(BackgroundTaskRecorder::class), $this->base);
    $this->requestFile = $this->base.'/'.CoreRunnerTick::REQUEST_FILE;
    $this->heartbeatFile = $this->base.'/'.CoreRunnerTick::HEARTBEAT_FILE;
});

afterEach(function () {
    File::deleteDirectory($this->base);
});

test('cannot_run leaves no heartbeat and claims nothing', function () {
    $base = crrBase(false);
    try {
        $requests = new CoreUpgradeRequests(app(BackgroundTaskRecorder::class), $base);
        $task = $requests->create('upgrade', '2026.12.0', 7);
        $upgrader = new CrrFakeUpgrader($base);

        expect(crrRunner($base, $upgrader)->tick())->toBe('cannot_run')
            ->and(is_file($base.'/'.CoreRunnerTick::HEARTBEAT_FILE))->toBeFalse()
            ->and(is_file($base.'/'.CoreRunnerTick::REQUEST_FILE))->toBeTrue()
            ->and($task->refresh()->status)->toBe('queued')
            ->and($upgrader->runs)->toBe([]);
    } finally {
        File::deleteDirectory($base);
    }
});

test('idle writes a heartbeat', function () {
    expect($this->runner->tick())->toBe('idle')
        ->and(CoreRunnerTick::freshHeartbeat($this->base))->not->toBeNull();
});

test('an invalid request is removed without a claim', function () {
    $task = $this->requests->create('upgrade', '2026.12.0', 7);
    file_put_contents($this->requestFile, json_encode(['format' => 1, 'action' => 'upgrade', 'task_uuid' => $task->uuid, 'version' => '../x', 'web_php' => PHP_VERSION, 'requested_at' => 'now']));

    expect($this->runner->tick())->toBe('invalid')
        ->and(is_file($this->requestFile))->toBeFalse()
        ->and($task->refresh()->status)->toBe('queued')
        ->and($this->upgrader->runs)->toBe([]);
});

test('an upgrade request is claimed once', function () {
    $task = $this->requests->create('upgrade', '2026.12.0', 7);

    expect($this->runner->tick())->toBe('succeeded');
    expect($this->upgrader->runs)->toHaveCount(1);
    [$version, $overwrite, $runTask, $userId, $extra] = $this->upgrader->runs[0];
    expect($version)->toBe('2026.12.0')
        ->and($overwrite)->toBeFalse()
        ->and($runTask?->uuid)->toBe($task->uuid)
        ->and($userId)->toBe(7)
        ->and($extra)->toBe([PHP_VERSION])
        ->and(is_file($this->requestFile))->toBeFalse()
        ->and($task->refresh()->status)->toBe('running')
        ->and($task->started_at)->not->toBeNull();

    expect($this->runner->tick())->toBe('idle')
        ->and($this->upgrader->runs)->toHaveCount(1);
});

test('a busy lock answers busy and keeps the request', function () {
    $task = $this->requests->create('upgrade', '2026.12.0', 7);
    $lock = CoreRunnerTick::acquireLock($this->base);
    expect($lock)->not->toBeNull();

    try {
        expect($this->runner->tick())->toBe('busy')
            ->and(is_file($this->requestFile))->toBeTrue()
            ->and($task->refresh()->status)->toBe('queued')
            ->and($this->upgrader->runs)->toBe([]);
    } finally {
        CoreRunnerTick::releaseLock($lock);
    }
});

test('a request for a finished task answers not_claimed and is removed', function () {
    $task = $this->requests->create('upgrade', '2026.12.0', 7);
    app(BackgroundTaskRecorder::class)->succeed($task);

    expect($this->runner->tick())->toBe('not_claimed')
        ->and(is_file($this->requestFile))->toBeFalse()
        ->and($task->refresh()->status)->toBe('succeeded')
        ->and($this->upgrader->runs)->toBe([]);
});

test('a failing upgrade closes the task and leaves no request', function () {
    $task = $this->requests->create('upgrade', '2026.12.0', 7);
    $this->upgrader->throw = new CoreUpgradeException('CORE_TICKET', 'The hub refused the download.');

    expect($this->runner->tick())->toBe('failed');
    $task->refresh();
    expect($task->status)->toBe('failed')
        ->and($task->message_params['code'] ?? null)->toBe('CORE_TICKET')
        ->and($task->message)->toBe('text.modules.core_update.result.failed')
        ->and(is_file($this->requestFile))->toBeFalse();

    // The next minute does not retry.
    expect($this->runner->tick())->toBe('idle')
        ->and($this->upgrader->runs)->toHaveCount(1);
});

test('a Composer failure puts its last output lines in the log and not in the task', function () {
    $log = Log::spy();
    $task = $this->requests->create('upgrade', '2026.12.0', 7);
    $this->upgrader->throw = new CoreUpgradeException('CORE_COMPOSER_FAILED', 'Composer could not install.', null, ['composer_output' => "exit 2\ncurl error 28"]);

    expect($this->runner->tick())->toBe('failed');
    $log->shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => $message === 'Core upgrade request failed.'
        && ($context['composer_output'] ?? null) === "exit 2\ncurl error 28")->once();
    expect(json_encode($task->refresh()->getAttributes()))->not->toContain('curl error 28');
});

test('an unexpected error closes the task with a translation key, never the raw error', function () {
    $task = $this->requests->create('upgrade', '2026.12.0', 7);
    $this->upgrader->throw = new RuntimeException('Disk went away at /var/www/site.');

    expect($this->runner->tick())->toBe('failed');
    $task->refresh();
    expect($task->status)->toBe('failed')
        ->and($task->message_params['code'] ?? null)->toBe('CORE_UPGRADE_FAILED')
        ->and($task->message)->toBe('text.modules.core_update.result.failed')
        ->and($task->message)->not->toContain('Disk went away')
        ->and(json_encode($task->message_params))->not->toContain('Disk went away')
        ->and(is_file($this->requestFile))->toBeFalse();
});

test('a failed restore stores the restore_failed key', function () {
    $task = $this->requests->create('restore', null, 7);
    $this->upgrader->throw = new CoreUpgradeException('CORE_NOTHING_TO_RESTORE', 'There is no interrupted core upgrade to restore.');

    expect($this->runner->tick())->toBe('failed');
    $task->refresh();
    expect($task->status)->toBe('failed')
        ->and($task->message)->toBe('text.modules.core_update.result.restore_failed')
        ->and($task->message_params['code'] ?? null)->toBe('CORE_NOTHING_TO_RESTORE');
});

test('a modified-files block stores the problem message and the files', function () {
    file_put_contents($this->base.'/app/X.php', '<?php // changed');
    $task = $this->requests->create('upgrade', '2026.12.0', 7);

    expect($this->runner->tick())->toBe('failed');
    $task->refresh();
    expect($task->message_params['code'] ?? null)->toBe('CORE_MODIFIED')
        ->and($task->message)->toBe('text.modules.core_update.result.failed')
        ->and($task->message_params['files'] ?? null)->toBe('app/X.php')
        ->and($this->upgrader->runs)->toBe([]);
});

test('a confirmed overwrite runs the upgrade over the modified files', function () {
    file_put_contents($this->base.'/app/X.php', '<?php // hot patch');
    $task = $this->requests->create('upgrade', '2026.12.0', 7, true);

    expect(json_decode((string) file_get_contents($this->requestFile), true)['overwrite_modified'] ?? null)->toBeTrue();
    expect($this->runner->tick())->toBe('succeeded');
    expect($this->upgrader->runs)->toHaveCount(1)
        ->and($this->upgrader->runs[0][1])->toBeTrue()
        ->and($task->refresh()->status)->toBe('running');
});

test('an overwrite flag that is not true, or on a restore, makes the request invalid', function () {
    $task = $this->requests->create('upgrade', '2026.12.0', 7);
    $request = json_decode((string) file_get_contents($this->requestFile), true);

    file_put_contents($this->requestFile, json_encode(['overwrite_modified' => 'yes'] + $request));
    expect((new CoreRunnerTick($this->base))->readRequest())->toBeNull();

    file_put_contents($this->requestFile, json_encode(['action' => 'restore', 'version' => null, 'overwrite_modified' => true] + $request));
    expect((new CoreRunnerTick($this->base))->readRequest())->toBeNull();

    file_put_contents($this->requestFile, json_encode($request));
    expect((new CoreRunnerTick($this->base))->readRequest()['overwrite_modified'] ?? null)->toBeFalse()
        ->and($task->refresh()->status)->toBe('queued');
});

test('admin rules block in the runner', function () {
    mkdir($this->base.'/cms/Foo', 0775, true);
    file_put_contents($this->base.'/cms/Foo/composer.json', '{}');
    $task = $this->requests->create('upgrade', '2026.12.0', 7);

    expect($this->runner->tick())->toBe('failed');
    $task->refresh();
    expect($task->status)->toBe('failed')
        ->and($task->message_params['code'] ?? null)->toBe('CORE_CUSTOM_DEPS')
        ->and($task->message)->toBe('text.modules.core_update.result.failed')
        ->and($this->upgrader->runs)->toBe([])
        ->and(is_file($this->requestFile))->toBeFalse();
});

test('a restore request runs restore and succeeds', function () {
    $task = $this->requests->create('restore', null, 7);

    expect($this->runner->tick())->toBe('succeeded');
    $task->refresh();
    expect($this->upgrader->restores)->toBe(1)
        ->and($this->upgrader->runs)->toBe([])
        ->and($task->status)->toBe('succeeded')
        ->and($task->result)->toBe(['restored' => true])
        ->and(is_file($this->requestFile))->toBeFalse();
});

test('an unfinished module install answers busy and keeps the request', function () {
    $task = $this->requests->create('upgrade', '2026.12.0', 7);
    $install = \Cms\Core\Models\ModuleInstall::query()->create([
        'uuid' => (string) \Illuminate\Support\Str::uuid(), 'name' => 'Probe', 'version' => '2026.1.0',
        'source' => \Cms\Core\Models\ModuleInstall::SOURCE_HUB, 'kind' => \Cms\Core\Models\ModuleInstall::KIND_INSTALL,
        'status' => \Cms\Core\Models\ModuleInstall::STATUS_QUEUED, 'requested_by' => 1, 'warnings' => [],
    ]);

    expect($this->runner->tick())->toBe('busy')
        ->and(is_file($this->requestFile))->toBeTrue()
        ->and($task->refresh()->status)->toBe('queued')
        ->and($this->upgrader->runs)->toBe([]);

    $install->forceFill(['status' => \Cms\Core\Models\ModuleInstall::STATUS_SUCCEEDED, 'finished_at' => now()])->save();
    expect($this->runner->tick())->toBe('succeeded')
        ->and($this->upgrader->runs)->toHaveCount(1);
});

test('a queued core upgrade and a queued install never wait on each other: the install runs first, then the upgrade', function () {
    $task = $this->requests->create('upgrade', '2026.12.0', 7);
    $install = \Cms\Core\Models\ModuleInstall::query()->create([
        'uuid' => (string) \Illuminate\Support\Str::uuid(), 'name' => 'Probe', 'version' => '2026.1.0',
        'source' => \Cms\Core\Models\ModuleInstall::SOURCE_HUB, 'kind' => \Cms\Core\Models\ModuleInstall::KIND_INSTALL,
        'status' => \Cms\Core\Models\ModuleInstall::STATUS_QUEUED, 'requested_by' => 1, 'warnings' => [],
        'step_message' => \Cms\Core\Services\Modules\Install\InstallRunDispatcher::STEP_WAITING_FOR_SCHEDULER,
    ]);
    $dispatcher = new \Cms\Core\Services\Modules\Install\InstallRunDispatcher(app(\Cms\Core\Services\Scheduler\SchedulerHeartbeat::class), $this->base);

    // The core request is only queued: the install is claimed.
    expect($dispatcher->claimNext()?->uuid)->toBe($install->uuid);

    // The runner waits for the claimed (unfinished) install and keeps the request.
    expect($this->runner->tick())->toBe('busy')
        ->and(is_file($this->requestFile))->toBeTrue()
        ->and($task->refresh()->status)->toBe('queued')
        ->and(is_file($this->base.'/'.CoreRunnerTick::LOCK_FILE) ? CoreRunnerTick::lockHeld($this->base) : false)->toBeFalse();

    $install->forceFill(['status' => \Cms\Core\Models\ModuleInstall::STATUS_SUCCEEDED, 'finished_at' => now()])->save();
    expect($this->runner->tick())->toBe('succeeded')
        ->and($this->upgrader->runs)->toHaveCount(1);
});

test('the runner checks for an unfinished install only while it holds its lock, and releases the lock after', function () {
    $this->requests->create('upgrade', '2026.12.0', 7);
    \Cms\Core\Models\ModuleInstall::query()->create([
        'uuid' => (string) \Illuminate\Support\Str::uuid(), 'name' => 'Probe', 'version' => '2026.1.0',
        'source' => \Cms\Core\Models\ModuleInstall::SOURCE_HUB, 'kind' => \Cms\Core\Models\ModuleInstall::KIND_INSTALL,
        'status' => \Cms\Core\Models\ModuleInstall::STATUS_QUEUED, 'requested_by' => 1, 'warnings' => [],
    ]);
    $lockDuringCheck = [];
    \Illuminate\Support\Facades\DB::listen(function ($query) use (&$lockDuringCheck): void {
        if (str_contains($query->sql, \Cms\Core\Models\ModuleInstall::query()->getModel()->getTable())) {
            $lockDuringCheck[] = CoreRunnerTick::lockHeld($this->base);
        }
    });

    expect($this->runner->tick())->toBe('busy')
        ->and($lockDuringCheck)->not->toBe([])
        ->and(array_unique($lockDuringCheck))->toBe([true])
        ->and(CoreRunnerTick::lockHeld($this->base))->toBeFalse();
});

/** Backup gate whose ensure() returns a stored backup row, or throws when told to. */
function crrGate(bool $fail = false, string $code = 'BACKUP_DUMP_FAILED'): BackupGate
{
    return new class($fail, $code) extends BackupGate {
        public int $calls = 0;

        public function __construct(private bool $fail, private string $code)
        {
        }

        public function ensure(string $reason, ?int $userId, ?BackgroundTask $task = null): Backup
        {
            $this->calls++;
            if ($this->fail) {
                throw new BackupRequiredException($this->code);
            }

            return Backup::query()->create(['reason' => $reason, 'status' => Backup::STATUS_SUCCEEDED, 'db_driver' => 'sqlite', 'db_name' => 'x', 'format' => 'sqlite.gz', 'started_by' => $userId]);
        }
    };
}

test('an upgrade waits for the safety backup the web side takes', function () {
    config(['core.upgrade.backup_wait_seconds' => 600]);
    $task = $this->requests->create('upgrade', '2026.12.0', 7);

    expect($this->runner->tick())->toBe('waiting_backup')
        ->and(is_file($this->requestFile))->toBeTrue()
        ->and($task->refresh()->status)->toBe('queued')
        ->and($this->upgrader->runs)->toBe([]);
});

test('the web side takes the backup, the task stays queued, and the runner reuses it', function () {
    config(['core.upgrade.backup_wait_seconds' => 600]);
    $task = $this->requests->create('upgrade', '2026.12.0', 7);
    $gate = crrGate();

    expect($this->requests->prepareBackup($gate))->toBe('prepared')
        ->and($this->requests->prepareBackup($gate))->toBe('idle')
        ->and($gate->calls)->toBe(1);
    $uuid = $task->refresh()->result[CoreUpgradeRequests::PREPARED_BACKUP_KEY];
    expect($task->status)->toBe('queued')->and($uuid)->toBeString();

    expect($this->runner->tick())->toBe('succeeded')
        ->and($this->upgrader->prepared)->toBe([$uuid])
        ->and($this->upgrader->runs)->toHaveCount(1);
});

test('a failed web-side backup fails the task and removes the request', function () {
    $task = $this->requests->create('upgrade', '2026.12.0', 7);

    expect($this->requests->prepareBackup(crrGate(true)))->toBe('failed')
        ->and($task->refresh()->status)->toBe('failed')
        ->and($task->message_params['code'] ?? null)->toBe('CORE_BACKUP_FAILED')
        ->and($task->message)->toBe('text.modules.core_update.result.CORE_BACKUP_FAILED')
        ->and(is_file($this->requestFile))->toBeFalse();
    expect($this->runner->tick())->toBe('idle')->and($this->upgrader->runs)->toBe([]);
});

test('a web-side backup without disk space says so', function () {
    $task = $this->requests->create('upgrade', '2026.12.0', 7);

    expect($this->requests->prepareBackup(crrGate(true, 'BACKUP_NO_SPACE')))->toBe('failed')
        ->and($task->refresh()->message_params['code'] ?? null)->toBe('CORE_BACKUP_NO_SPACE')
        ->and($task->message)->toBe('text.modules.core_update.result.CORE_BACKUP_NO_SPACE');
});

test('a backup folder the web user cannot write fails the task before any backup, with its own message', function () {
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        $this->markTestSkipped('root can write any folder');
    }
    $locked = $this->base.'/locked-backups';
    mkdir($locked, 0500);
    config(['core.backup.staging_path' => $locked.'/staging', 'core.backup.local_root' => $locked.'/local']);
    $task = $this->requests->create('upgrade', '2026.12.0', 7);
    $gate = crrGate();

    try {
        expect($this->requests->prepareBackup($gate))->toBe('failed');
    } finally {
        chmod($locked, 0700);
    }
    expect($gate->calls)->toBe(0)
        ->and($task->refresh()->status)->toBe('failed')
        ->and($task->message_params['code'] ?? null)->toBe('CORE_BACKUP_NOT_WRITABLE')
        ->and($task->message)->toBe('text.modules.core_update.result.CORE_BACKUP_NOT_WRITABLE')
        ->and(is_file($this->requestFile))->toBeFalse();
});

test('after the wait the runner takes its own backup', function () {
    config(['core.upgrade.backup_wait_seconds' => 600]);
    $task = $this->requests->create('upgrade', '2026.12.0', 7);

    expect($this->runner->tick(time() + 601))->toBe('succeeded')
        ->and($this->upgrader->prepared)->toBe([null])
        ->and($this->upgrader->runs)->toHaveCount(1);
});

test('a restore request never waits for a backup and takes none on the web side', function () {
    config(['core.upgrade.backup_wait_seconds' => 600]);
    $this->requests->create('restore', null, 7);
    $gate = crrGate();

    expect($this->requests->prepareBackup($gate))->toBe('idle')
        ->and($gate->calls)->toBe(0)
        ->and($this->runner->tick())->toBe('succeeded')
        ->and($this->upgrader->restores)->toBe(1);
});

test('the scheduler starts the web-side backup only while an upgrade request waits', function () {
    file_put_contents($this->base.'/artisan', '<?php');
    $spawned = [];
    $launcher = new \Cms\Core\Services\CoreUpgrade\CoreRunnerLauncher($this->base, function (array $command) use (&$spawned): void {
        $spawned[] = $command;
    });
    $backupCommands = static fn (array $all): array => array_values(array_filter($all, static fn (array $c): bool => in_array(\Cms\Core\Console\Commands\CoreUpgradeBackupCommand::NAME, $c, true)));

    $launcher->tick();
    expect($backupCommands($spawned))->toBe([]);

    $this->requests->create('upgrade', '2026.12.0', 7);
    $launcher->tick();
    expect($backupCommands($spawned))->toHaveCount(1)
        ->and($backupCommands($spawned)[0][1])->toBe($this->base.'/artisan');
});

test('simple hosting: a group-writable code folder of the web user is tightened, then it can be the runner', function () {
    if (posix_geteuid() === 0) {
        $this->markTestSkipped('root never runs the upgrade');
    }
    chmod($this->base, 0775);

    expect(CoreRunnerTick::selfRunner($this->base))->toBeFalse()
        ->and(CoreRunnerTick::tightenBase($this->base))->toBeTrue();
    clearstatcache();
    expect(fileperms($this->base) & 0777)->toBe(0755)
        ->and(CoreRunnerTick::tightenBase($this->base))->toBeFalse()
        ->and(CoreRunnerTick::selfRunner($this->base))->toBeTrue();
});

test('the code folder of another user is never touched and cannot be self-run', function () {
    chmod($this->base, 0775);
    $other = posix_geteuid() + 4242;

    expect(CoreRunnerTick::tightenBase($this->base, $other))->toBeFalse()
        ->and(CoreRunnerTick::selfRunner($this->base, $other))->toBeFalse();
    clearstatcache();
    expect(fileperms($this->base) & 0777)->toBe(0775);
});

test('the web-side backup hands over to the runner at once', function () {
    file_put_contents($this->base.'/artisan', '<?php');
    file_put_contents($this->base.'/ispa', '<?php');
    $spawned = [];
    app()->instance(\Cms\Core\Services\CoreUpgrade\CoreRunnerLauncher::class, new \Cms\Core\Services\CoreUpgrade\CoreRunnerLauncher($this->base, function (array $command) use (&$spawned): void {
        $spawned[] = $command;
    }));
    app()->instance(CoreUpgradeRequests::class, $this->requests);
    app()->instance(BackupGate::class, crrGate());
    $this->requests->create('upgrade', '2026.12.0', 7);

    $this->artisan(\Cms\Core\Console\Commands\CoreUpgradeBackupCommand::NAME)->assertExitCode(0);

    $runner = array_values(array_filter($spawned, static fn (array $c): bool => in_array('--run-requested', $c, true)));
    expect($runner)->toHaveCount(1)->and($runner[0][1])->toBe($this->base.'/ispa');
});

/** Rebuilder double for the runner: counts the builds and returns a fixed result, or throws. */
final class CrrFakeRebuilder extends \Cms\Core\Services\Modules\Install\AdminRebuilder
{
    public int $calls = 0;

    /** @param array{ok: bool, errorCode: ?string}|null $result Null throws. */
    public function __construct(private readonly ?array $result)
    {
    }

    public function rebuild(): array
    {
        $this->calls++;
        if ($this->result === null) {
            throw new RuntimeException('vite crashed');
        }

        return $this->result + ['outputDir' => null, 'message' => 'x'];
    }
}

function crrAdminRunner(string $base, CoreUpgrader $upgrader, CrrFakeRebuilder $rebuilder): CoreRequestRunner
{
    $preflight = new CoreUpgradePreflight(
        $base,
        null,
        static fn (string $path) => 10 ** 12,
        static fn (): array => ['at' => time(), 'user' => 'deploy', 'uid' => posix_geteuid(), 'php_version' => PHP_VERSION],
        static fn (): bool => false,
    );

    return new CoreRequestRunner($upgrader, $preflight, app(BackgroundTaskRecorder::class), null, $rebuilder);
}

test('an admin build asked by the web side is built by the runner, which leaves the result for it', function () {
    $rebuilder = new CrrFakeRebuilder(['ok' => true, 'errorCode' => null]);
    $runner = crrAdminRunner($this->base, $this->upgrader, $rebuilder);
    $id = (string) \Illuminate\Support\Str::uuid();
    CoreRunnerTick::writeRequest($this->base, CoreRunnerTick::ACTION_ADMIN_BUILD, $id, null, PHP_VERSION);

    expect($runner->tick())->toBe('succeeded')
        ->and($rebuilder->calls)->toBe(1)
        ->and(is_file($this->requestFile))->toBeFalse()
        ->and(CoreRunnerTick::readAdminBuildResult($this->base, $id))->toBe(['ok' => true, 'error_code' => null])
        ->and(CoreRunnerTick::readAdminBuildResult($this->base, (string) \Illuminate\Support\Str::uuid()))->toBeNull()
        ->and($this->upgrader->runs)->toBe([])
        ->and(BackgroundTask::query()->count())->toBe(0);

    expect($runner->tick())->toBe('idle')->and($rebuilder->calls)->toBe(1);
});

test('the runner builds the admin for the module install that waits on it, and reports a failed build by its code', function () {
    // The install asking for the build is unfinished until the build is done: waiting for it would never end.
    \Cms\Core\Models\ModuleInstall::query()->create([
        'uuid' => (string) \Illuminate\Support\Str::uuid(), 'name' => 'Probe', 'version' => '2026.1.0',
        'source' => \Cms\Core\Models\ModuleInstall::SOURCE_HUB, 'kind' => \Cms\Core\Models\ModuleInstall::KIND_UPGRADE,
        'status' => \Cms\Core\Models\ModuleInstall::STATUS_MIGRATING, 'requested_by' => 1, 'warnings' => [],
    ]);
    $rebuilder = new CrrFakeRebuilder(['ok' => false, 'errorCode' => \Cms\Core\Services\Modules\Install\AdminRebuilder::ERROR_NOT_DEPLOYED]);
    $id = (string) \Illuminate\Support\Str::uuid();
    CoreRunnerTick::writeRequest($this->base, CoreRunnerTick::ACTION_ADMIN_BUILD, $id, null, PHP_VERSION);

    expect(crrAdminRunner($this->base, $this->upgrader, $rebuilder)->tick())->toBe('failed')
        ->and($rebuilder->calls)->toBe(1)
        ->and(CoreRunnerTick::readAdminBuildResult($this->base, $id))->toBe(['ok' => false, 'error_code' => 'MODULE_ADMIN_BUILD_NOT_DEPLOYED']);

    $throwing = new CrrFakeRebuilder(null);
    $id = (string) \Illuminate\Support\Str::uuid();
    CoreRunnerTick::writeRequest($this->base, CoreRunnerTick::ACTION_ADMIN_BUILD, $id, null, PHP_VERSION);
    expect(crrAdminRunner($this->base, $this->upgrader, $throwing)->tick())->toBe('failed')
        ->and(CoreRunnerTick::readAdminBuildResult($this->base, $id))->toBe(['ok' => false, 'error_code' => 'MODULE_ADMIN_BUILD_FAILED']);
});

test('an admin build waits while another runner holds the lock, and one naming a version is invalid', function () {
    $rebuilder = new CrrFakeRebuilder(['ok' => true, 'errorCode' => null]);
    $runner = crrAdminRunner($this->base, $this->upgrader, $rebuilder);
    CoreRunnerTick::writeRequest($this->base, CoreRunnerTick::ACTION_ADMIN_BUILD, (string) \Illuminate\Support\Str::uuid(), null, PHP_VERSION);
    $lock = CoreRunnerTick::acquireLock($this->base);
    try {
        expect($runner->tick())->toBe('busy')->and(is_file($this->requestFile))->toBeTrue()->and($rebuilder->calls)->toBe(0);
    } finally {
        CoreRunnerTick::releaseLock($lock);
    }

    file_put_contents($this->requestFile, json_encode(['format' => 1, 'action' => 'admin-build', 'task_uuid' => (string) \Illuminate\Support\Str::uuid(), 'version' => '2026.12.0', 'web_php' => PHP_VERSION, 'requested_at' => 'now']));
    expect($runner->tick())->toBe('invalid')->and($rebuilder->calls)->toBe(0)->and(is_file($this->requestFile))->toBeFalse();
});

test('a deploy-package refusal holds for its version until the site composer.lock changes', function () {
    // 2026-12-08/09, a production site: the admin offered Update to 2026.12.04 again after the runner refused it for PHP
    // packages only a deploy installs, and each press took another safety backup.
    file_put_contents($this->base.'/composer.lock', '{"packages":[{"name":"laravel/framework"}]}');
    $task = $this->requests->create('upgrade', '2026.12.4', 7);
    app(BackgroundTaskRecorder::class)->fail($task, CoreUpgradeRequests::failureMessage('CORE_NEEDS_DEPLOY'), [
        'code' => 'CORE_NEEDS_DEPLOY', 'modules' => 'spomky-labs/aes-key-wrap, symfony/polyfill-php81',
        'to' => '2026.12.4', 'lock_sha' => CoreUpgradeRequests::lockHash($this->base),
    ]);

    expect($task->refresh()->message)->toBe('text.modules.core_update.result.CORE_NEEDS_DEPLOY')
        ->and(CoreUpgradeRequests::deployRefusal($this->base, '2026.12.4'))->toBe('spomky-labs/aes-key-wrap, symfony/polyfill-php81')
        ->and(CoreUpgradeRequests::deployRefusal($this->base, '2026.12.5'))->toBeNull();

    // A deploy brought the packages: the same version may be asked for again.
    file_put_contents($this->base.'/composer.lock', '{"packages":[{"name":"laravel/framework"},{"name":"spomky-labs/aes-key-wrap"}]}');
    expect(CoreUpgradeRequests::deployRefusal($this->base, '2026.12.4'))->toBeNull();
});

/*
 * M7.7: the first update to a Core that knows the update gate is run by an updater that does not. Killed after the swap,
 * it leaves new code whose gate stays closed on its marker; nobody could press "restore" in an admin that is closed.
 */
test('the runner puts the old files back when an updater without a record was killed, before it looks at requests', function () {
    $task = $this->requests->create('upgrade', '2026.12.0', 7);
    mkdir($this->base.'/.ispa-runner', 0700);
    file_put_contents($this->base.'/'.CoreUpgradePreflight::PRIVATE_STATE_FILE, '{}');
    file_put_contents($this->base.'/'.CoreUpgradePreflight::STATE_FILE, '{"format":1,"from":"2026.11.0","to":"2026.12.0"}');

    expect($this->runner->tick())->toBe('recovered')
        ->and($this->upgrader->restores)->toBe(1)
        ->and($this->upgrader->runs)->toBe([])
        // The request of the admin is still there for the next minute.
        ->and($task->refresh()->status)->toBe('queued')
        ->and(is_file($this->requestFile))->toBeTrue()
        ->and(CoreRunnerTick::lockHeld($this->base))->toBeFalse();
});

test('the update of a dead updater does not stay "running" and block the next one for hours', function () {
    $dead = BackgroundTask::query()->create(['type' => CoreUpgradeRequests::TASK_TYPE, 'module' => 'Core', 'label' => 'x', 'status' => BackgroundTask::STATUS_RUNNING, 'started_at' => now()]);
    mkdir($this->base.'/.ispa-runner', 0700);
    @mkdir($this->base.'/'.CoreRunnerTick::DIR, 0775, true);
    file_put_contents($this->base.'/'.CoreUpgradePreflight::PRIVATE_STATE_FILE, '{}');
    file_put_contents($this->base.'/'.CoreUpgradePreflight::STATE_FILE, '{"format":1,"from":"2026.11.0","to":"2026.12.0"}');

    expect($this->runner->tick())->toBe('recovered')
        ->and($dead->refresh()->status)->toBe(BackgroundTask::STATUS_FAILED)
        ->and($dead->message_params['code'])->toBe('CORE_RUNNER_DIED');
});

test('the scheduler of the new version starts the runner when an older updater died, and leaves a living one alone', function () {
    $old = base_path();
    $this->app->setBasePath($this->base);
    try {
        mkdir($this->base.'/.ispa-runner', 0700);
        @mkdir($this->base.'/'.CoreRunnerTick::DIR, 0775, true);
        file_put_contents($this->base.'/'.CoreUpgradePreflight::PRIVATE_STATE_FILE, '{}');
        file_put_contents($this->base.'/'.CoreUpgradePreflight::STATE_FILE, '{"format":1,"from":"2026.11.0","to":"2026.12.0"}');
        $started = [];
        $recovery = new \Cms\Core\Services\Updates\SiteUpdateRecovery($this->upgrader, new \Cms\Core\Services\CoreUpgrade\CoreRunnerLauncher($this->base, function (array $command) use (&$started): void {
            $started[] = array_slice($command, 1);
        }));

        $lock = CoreRunnerTick::acquireLock($this->base);
        expect($recovery->state()['state'])->toBe('running')->and($recovery->auto())->toBe('running')->and($started)->toBe([]);
        CoreRunnerTick::releaseLock($lock);

        expect($recovery->state()['state'])->toBe('interrupted')->and($recovery->auto())->toBe('interrupted')
            ->and($started)->toBe([[$this->base.'/ispa', 'upgrade', '--run-requested']]);
    } finally {
        $this->app->setBasePath($old);
    }
});

test('a restore the runner cannot do is reported and tried again, never taken for done', function () {
    mkdir($this->base.'/.ispa-runner', 0700);
    mkdir($this->base.'/storage/app/ispa', 0775, true);
    file_put_contents($this->base.'/'.CoreUpgradePreflight::PRIVATE_STATE_FILE, '{}');
    file_put_contents($this->base.'/'.CoreUpgradePreflight::STATE_FILE, '{"format":1}');
    $this->upgrader->throw = new CoreUpgradeException('CORE_RESTORE_FAILED', 'x');

    expect($this->runner->tick())->toBe('failed')->and($this->runner->tick())->toBe('failed')
        ->and($this->upgrader->restores)->toBe(2);
});

test('an older updater that died after the new version was ready: the runner finishes it, and puts files back only when they are mixed', function (bool $whole) {
    $dead = BackgroundTask::query()->create(['type' => CoreUpgradeRequests::TASK_TYPE, 'module' => 'Core', 'label' => 'x', 'status' => BackgroundTask::STATUS_RUNNING, 'started_at' => now()]);
    mkdir($this->base.'/.ispa-runner', 0700);
    mkdir($this->base.'/storage/app/ispa', 0775, true);
    file_put_contents($this->base.'/'.CoreUpgradePreflight::PRIVATE_STATE_FILE, '{}');
    file_put_contents($this->base.'/'.CoreUpgradePreflight::STATE_FILE, '{"format":1,"from":"2026.11.0","to":"2026.12.0"}');
    \App\Support\Updates\CoreMarker::ready($this->base);
    $this->upgrader->isWhole = $whole;

    expect($this->runner->tick())->toBe('recovered')
        ->and($this->upgrader->takenOver)->toHaveCount(1)
        ->and($this->upgrader->takenOver[0]->is($dead))->toBeTrue()
        ->and($this->upgrader->restores)->toBe($whole ? 0 : 1)
        ->and($dead->refresh()->status)->toBe($whole ? BackgroundTask::STATUS_RUNNING : BackgroundTask::STATUS_FAILED);
})->with(['whole' => [true], 'mixed' => [false]]);
