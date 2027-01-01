<?php

declare(strict_types=1);

uses(\Cms\Core\Tests\TestCase::class, \Illuminate\Foundation\Testing\RefreshDatabase::class);

use App\Constants\UserType;
use App\Models\User;
use App\Support\Modules\ArtisanSubprocess;
use App\Support\Modules\DatabaseActivator;
use App\Support\Modules\RuntimeModules;
use App\Support\Updates\UpdateRun;
use Cms\Core\Constants\CoreTableConstant;
use Cms\Core\Jobs\Modules\RebuildAdminJob;
use Cms\Core\Models\BackgroundTask;
use Cms\Core\Models\ModuleInstall;
use Cms\Core\Services\BackgroundTasks\BackgroundTaskRecorder;
use Cms\Core\Services\Backup\BackupGate;
use Cms\Core\Services\Modules\Install\ModuleInstaller;
use Cms\Core\Services\Modules\Packages\ReleaseManifest;
use App\Support\Modules\ModuleStatusService;
use Cms\Core\Services\Modules\Install\AdminRebuilder;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;

/**
 * the admin rebuild step. The process runner is faked; every folder is a temp dir removed after the test.
 */
beforeEach(function () {
    config(['cache.default' => 'array']);
    Cache::flush();
    URL::forceScheme('https');
    $this->tmp = realpath(tap(sys_get_temp_dir().'/admin-rebuild-'.bin2hex(random_bytes(6)), fn ($d) => mkdir($d, 0755, true)));
});

afterEach(function () {
    arRemoveTree($this->tmp);
    putenv('SECRET_X');
    putenv('DB_PASSWORD');
    unset($_SERVER['SECRET_X'], $_SERVER['DB_PASSWORD']);
});

/**
 * Remove a temp tree (links are unlinked, not followed).
 */
function arRemoveTree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        @unlink($path);

        return;
    }
    foreach (@scandir($path) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            arRemoveTree($path.'/'.$entry);
        }
    }
    @rmdir($path);
}

/**
 * Create `<tmp>/site/releases/3` with the deploy script; returns the release path.
 */
function arRelease(string $tmp, bool $withScript = true): string
{
    $release = $tmp.'/site/releases/3';
    mkdir($release.'/.github/deployment', 0755, true);
    if ($withScript) {
        file_put_contents($release.'/.github/deployment/admin-rebuild.sh', "#!/bin/bash\n");
    }

    return $release;
}

/**
 * Artisan runner with a fixed PHP binary, so the test does not depend on the host.
 */
function arArtisan(): ArtisanSubprocess
{
    return new class extends ArtisanSubprocess {
        public function phpBinary(): string
        {
            return '/usr/bin/php-cli-test';
        }
    };
}

/**
 * Rebuilder double returning a fixed result, or throwing.
 */
function arFakeRebuilder(bool $ok, ?string $code = null, bool $throw = false): AdminRebuilder
{
    return new class($ok, $code, $throw) extends AdminRebuilder {
        public function __construct(private readonly bool $ok, private readonly ?string $code, private readonly bool $throw)
        {
        }

        public function rebuild(): array
        {
            if ($this->throw) {
                throw new RuntimeException('boom');
            }

            return $this->ok
                ? ['ok' => true, 'errorCode' => null, 'outputDir' => '/abs/runtime/admin-builds/3-x', 'message' => 'ok']
                : ['ok' => false, 'errorCode' => $this->code, 'outputDir' => null, 'message' => 'failed'];
        }
    };
}

/**
 * Create an admin user; Webmaster when a level-0 role is attached.
 */
function arAdmin(string $email, bool $webmaster): User
{
    $user = User::query()->create(['name' => 'Rebuild Admin', 'email' => $email, 'password' => Hash::make('password')]);
    $user->forceFill(['type' => UserType::ADMIN])->save();
    if ($webmaster) {
        $roleId = (int) DB::table(CoreTableConstant::ROLES)->insertGetId([
            'name' => 'Webmaster '.uniqid(),
            'custom' => json_encode(['level' => 0]),
        ]);
        DB::table(CoreTableConstant::ROLE_USER)->insert(['role_id' => $roleId, 'user_id' => $user->id]);
    }

    return $user->fresh();
}

test('a base path outside releases/ is refused without running anything', function () {
    Process::fake();
    $dir = $this->tmp.'/plain/app';
    mkdir($dir, 0755, true);

    $result = (new AdminRebuilder(arArtisan(), $dir))->rebuild();

    expect($result['ok'])->toBeFalse()->and($result['errorCode'])->toBe(AdminRebuilder::ERROR_NOT_DEPLOYED);
    Process::assertNothingRan();
});

test('a release without the script is not deployed either', function () {
    Process::fake();
    $release = arRelease($this->tmp, false);

    $result = (new AdminRebuilder(arArtisan(), $release))->rebuild();

    expect($result['errorCode'])->toBe(AdminRebuilder::ERROR_NOT_DEPLOYED);
    Process::assertNothingRan();
});

test('success runs the script with an argv array, the site base dir and a 2400 second timeout', function () {
    $release = arRelease($this->tmp);
    Process::fake(['*' => Process::result(output: "log line\nADMIN_BUILD_OK /x/runtime/admin-builds/3-20261107\n", exitCode: 0)]);

    $result = (new AdminRebuilder(arArtisan(), $release))->rebuild();

    expect($result['ok'])->toBeTrue()
        ->and($result['errorCode'])->toBeNull()
        ->and($result['outputDir'])->toBe('/x/runtime/admin-builds/3-20261107');

    $script = $release.'/.github/deployment/admin-rebuild.sh';
    $base = realpath($this->tmp.'/site');
    Process::assertRan(fn ($process) => $process->command === ['bash', realpath($script), '/usr/bin/php-cli-test', $base]
        && $process->timeout === 2400);
});

/**
 * A core update in progress in the release: staging tree with the given admin files and the runner's state file.
 *
 * @param array<string, string> $adminFiles
 */
function arRunningUpgrade(string $release, array $adminFiles, ?string $stagingOverride = null): void
{
    $staging = $release.'/.ispa-runner/upgrade-staging/2026.11.55';
    foreach ($adminFiles as $rel => $body) {
        @mkdir(dirname($staging.'/tree/admin/'.$rel), 0700, true);
        file_put_contents($staging.'/tree/admin/'.$rel, $body);
    }
    file_put_contents($release.'/.ispa-runner/core-upgrade-state.json', json_encode(['from' => '2026.11.13', 'to' => '2026.11.55', 'staging' => $stagingOverride ?? $staging]));
}

function arWorkspace(string $tmp, array $files): string
{
    $workspace = $tmp.'/site/runtime/admin-workspace/admin';
    foreach ($files as $rel => $body) {
        @mkdir(dirname($workspace.'/'.$rel), 0755, true);
        file_put_contents($workspace.'/'.$rel, $body);
    }

    return $workspace;
}

test('during a core update the package admin source reaches the admin workspace before the deploy rebuild', function () {
    // The update that installs this code is run by the previous CoreUpgrader, which only calls this class.
    $release = arRelease($this->tmp);
    $workspace = arWorkspace($this->tmp, ['src/main.js' => 'shell-v1', 'src/modules/client/page.js' => 'client-page', 'VERSION' => "2026.11.13\n"]);
    arRunningUpgrade($release, ['src/main.js' => 'shell-v2', 'src/added.js' => 'added', 'VERSION' => "2026.11.55\n"]);
    Process::fake(['*' => Process::result(output: "ADMIN_BUILD_OK /x/y\n", exitCode: 0)]);

    $result = (new AdminRebuilder(arArtisan(), $release))->rebuild();

    expect($result['ok'])->toBeTrue()
        ->and(file_get_contents($workspace.'/src/main.js'))->toBe('shell-v2')
        ->and(file_get_contents($workspace.'/src/added.js'))->toBe('added')
        ->and(file_get_contents($workspace.'/src/modules/client/page.js'))->toBe('client-page')
        ->and(file_get_contents($workspace.'/VERSION'))->toBe("2026.11.13\n");
});

test('without a running core update, or with a staging path outside the runner folder, the workspace stays', function () {
    $release = arRelease($this->tmp);
    $workspace = arWorkspace($this->tmp, ['src/main.js' => 'shell-v1']);
    Process::fake(['*' => Process::result(output: "ADMIN_BUILD_OK /x/y\n", exitCode: 0)]);

    (new AdminRebuilder(arArtisan(), $release))->rebuild();
    expect(file_get_contents($workspace.'/src/main.js'))->toBe('shell-v1');

    $elsewhere = $this->tmp.'/elsewhere';
    @mkdir($elsewhere.'/tree/admin/src', 0700, true);
    file_put_contents($elsewhere.'/tree/admin/src/main.js', 'foreign');
    arRunningUpgrade($release, ['src/main.js' => 'shell-v2'], $elsewhere);

    (new AdminRebuilder(arArtisan(), $release))->rebuild();
    expect(file_get_contents($workspace.'/src/main.js'))->toBe('shell-v1');
});

test('the process environment drops every inherited variable except the kept ones', function () {
    $release = arRelease($this->tmp);
    putenv('SECRET_X=1');
    putenv('DB_PASSWORD=hunter2');
    Process::fake(['*' => Process::result(output: "ADMIN_BUILD_OK /x/y\n", exitCode: 0)]);

    (new AdminRebuilder(arArtisan(), $release))->rebuild();

    Process::assertRan(function ($process) {
        $env = $process->environment;

        return ($env['SECRET_X'] ?? null) === false
            && ($env['DB_PASSWORD'] ?? null) === false
            && ! array_key_exists('PATH', $env)
            && ! array_key_exists('HOME', $env);
    });
});

test('a non-zero exit, or a zero exit without the marker, is a failure', function () {
    $release = arRelease($this->tmp);

    Process::fake(['*' => Process::result(output: "ADMIN_BUILD_OK /x/y\n", errorOutput: 'npm failed', exitCode: 1)]);
    expect((new AdminRebuilder(arArtisan(), $release))->rebuild()['errorCode'])->toBe(AdminRebuilder::ERROR_FAILED);

    Process::fake(['*' => Process::result(output: "done\n", exitCode: 0)]);
    $result = (new AdminRebuilder(arArtisan(), $release))->rebuild();
    expect($result['ok'])->toBeFalse()->and($result['errorCode'])->toBe(AdminRebuilder::ERROR_FAILED);
});

/**
 * Carry on an install whose new version is live already, so what is left is the admin rebuild and closing the row.
 *
 * @return array{0: ModuleInstall, 1: BackgroundTask}
 */
function arRunEnable(AdminRebuilder $rebuilder, bool $customCode): array
{
    $manifest = ReleaseManifest::fromVerifiedBytes(json_encode([
        'format' => 1, 'name' => 'ProbeRebuild', 'version' => '2026.1.0', 'zip_sha256' => str_repeat('a', 64),
        'zip_size' => 10, 'unpacked_size' => 10, 'files' => ['ProbeRebuild/module.json' => str_repeat('b', 64)],
        'requires' => [], 'irreversible' => false, 'custom_code' => $customCode, 'php_min' => '8.3',
        'built_at' => '2026-11-07T10:00:00Z', 'key_id' => '0123456789abcdef',
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

    $recorder = new BackgroundTaskRecorder();
    $task = $recorder->start(ModuleInstall::TASK_TYPE, 'Core', null);
    $install = ModuleInstall::query()->create([
        'name' => 'ProbeRebuild', 'version' => '2026.1.0', 'source' => ModuleInstall::SOURCE_HUB,
        'status' => ModuleInstall::STATUS_PLACING, 'background_task_uuid' => $task->uuid, 'warnings' => [],
    ]);

    $statuses = new class extends ModuleStatusService {
        public function change(string $name, bool $enabled, ?User $by, string $reason, bool $refreshCaches = true): void
        {
        }
    };
    $artisan = new class extends ArtisanSubprocess {
        public function run(array $args, int $timeout): ProcessResult
        {
            return new FakeProcessResult(command: implode(' ', $args), exitCode: 0);
        }
    };
    $installer = new ModuleInstaller(Mockery::mock(BackupGate::class), $recorder, statuses: $statuses, artisan: $artisan, adminRebuilder: $rebuilder);
    $run = UpdateRun::begin(ModuleInstaller::RUN_KIND, $install->name, null, $install->version, ['install' => $install->uuid]);
    try {
        (fn () => $this->complete($run, $install, $manifest, $task, true))->call($installer);
    } finally {
        $run->finish();
    }

    return [$install->refresh(), $task->refresh()];
}

test('a failed rebuild is a warning: the install still succeeds', function () {
    [$install, $task] = arRunEnable(arFakeRebuilder(false, AdminRebuilder::ERROR_FAILED), true);

    expect($install->status)->toBe(ModuleInstall::STATUS_SUCCEEDED)
        ->and($install->error_code)->toBeNull()
        ->and(collect($install->warnings)->pluck('code')->all())->toBe(['MODULE_ADMIN_BUILD_FAILED'])
        ->and($install->warnings[0]['message'])->toContain('retry')
        ->and($task->status)->toBe(BackgroundTask::STATUS_SUCCEEDED)
        ->and($task->result['warnings'])->toBe(['MODULE_ADMIN_BUILD_FAILED']);
});

test('a not-deployed or throwing rebuilder is a warning too', function () {
    [$install] = arRunEnable(arFakeRebuilder(false, AdminRebuilder::ERROR_NOT_DEPLOYED), true);
    expect($install->status)->toBe(ModuleInstall::STATUS_SUCCEEDED)
        ->and(collect($install->warnings)->pluck('code')->all())->toBe(['MODULE_ADMIN_BUILD_NOT_DEPLOYED']);

    [$install] = arRunEnable(arFakeRebuilder(false, null, true), true);
    expect($install->status)->toBe(ModuleInstall::STATUS_SUCCEEDED)
        ->and(collect($install->warnings)->pluck('code')->all())->toBe(['MODULE_ADMIN_BUILD_FAILED']);
});

test('a good rebuild adds no warning, and a module without custom code never calls the rebuilder', function () {
    [$install] = arRunEnable(arFakeRebuilder(true), true);
    expect($install->status)->toBe(ModuleInstall::STATUS_SUCCEEDED)->and($install->warnings)->toBe([]);

    [$install] = arRunEnable(arFakeRebuilder(false, null, true), false);
    expect($install->status)->toBe(ModuleInstall::STATUS_SUCCEEDED)->and($install->warnings)->toBe([]);
});

test('the retry endpoint queues a rebuild task and job for a Webmaster', function () {
    Queue::fake();
    Sanctum::actingAs(arAdmin('rebuild-webmaster@test.local', true));

    $response = $this->postJson('/api/v2/admin/utilities/modules/admin-rebuild')->assertStatus(202);

    $task = BackgroundTask::query()->where('uuid', $response->json('data.task_uuid'))->firstOrFail();
    expect($task->type)->toBe('core.admin_build')->and($task->module)->toBe('Core')
        ->and($task->status)->toBe(BackgroundTask::STATUS_QUEUED);
    Queue::assertPushed(RebuildAdminJob::class, fn (RebuildAdminJob $job) => $job->taskUuid === $task->uuid && $job->tries === 1);

    // Running the job with a fake rebuilder closes the task.
    (new RebuildAdminJob($task->uuid))->handle(arFakeRebuilder(true), new BackgroundTaskRecorder());
    $task->refresh();
    expect($task->status)->toBe(BackgroundTask::STATUS_SUCCEEDED)
        ->and($task->result)->toBe(['output' => '3-x']);
});

test('a failing rebuild fails the task with the error code', function () {
    $task = (new BackgroundTaskRecorder())->start('core.admin_build', 'Core', null);

    (new RebuildAdminJob($task->uuid))->handle(arFakeRebuilder(false, AdminRebuilder::ERROR_FAILED), new BackgroundTaskRecorder());

    expect($task->refresh()->status)->toBe(BackgroundTask::STATUS_FAILED)
        ->and((string) $task->message)->toContain('MODULE_ADMIN_BUILD_FAILED');
});

test('a second delivery of the rebuild job leaves a live build alone and closes a dead one', function () {
    $recorder = new BackgroundTaskRecorder();
    $redelivered = new \Illuminate\Queue\MaxAttemptsExceededException();
    $live = $recorder->running($recorder->start('core.admin_build', 'Core', null));
    $job = new RebuildAdminJob($live->uuid);

    $this->travel(10)->minutes();
    $job->failed($redelivered);
    expect($live->refresh()->status)->toBe(BackgroundTask::STATUS_RUNNING);

    $this->travel($job->timeout)->seconds();
    $job->failed($redelivered);
    expect($live->refresh()->status)->toBe(BackgroundTask::STATUS_FAILED);

    // The build's own worker reports its timeout at once.
    $timedOut = $recorder->running($recorder->start('core.admin_build', 'Core', null));
    (new RebuildAdminJob($timedOut->uuid))->failed(new \Illuminate\Queue\TimeoutExceededException());
    expect($timedOut->refresh()->status)->toBe(BackgroundTask::STATUS_FAILED);
});

test('the retry endpoint answers 409 while an install is unfinished', function () {
    Queue::fake();
    Sanctum::actingAs(arAdmin('rebuild-webmaster2@test.local', true));
    ModuleInstall::query()->create([
        'name' => 'Probe', 'version' => '2026.1.0', 'source' => ModuleInstall::SOURCE_HUB,
        'status' => ModuleInstall::STATUS_QUEUED, 'background_task_uuid' => (string) \Illuminate\Support\Str::uuid(),
    ]);

    $this->postJson('/api/v2/admin/utilities/modules/admin-rebuild')
        ->assertStatus(409)
        ->assertJsonPath('error_code', 'MODULE_INSTALL_RUNNING');
    Queue::assertNothingPushed();
});

test('a non-Webmaster admin gets 403 and nothing is queued', function () {
    Queue::fake();
    arAdmin('rebuild-filler@test.local', false); // user id 1 is always a Webmaster
    Sanctum::actingAs(arAdmin('rebuild-editor@test.local', false));

    $this->postJson('/api/v2/admin/utilities/modules/admin-rebuild')->assertForbidden();

    expect(BackgroundTask::query()->where('type', 'core.admin_build')->count())->toBe(0);
    Queue::assertNothingPushed();
});

/** An install row that ended with the given warning codes (`finished_at` = $at). */
function arInstallRow(array $codes, string $at): ModuleInstall
{
    return ModuleInstall::query()->create([
        'name' => 'Probe', 'version' => '2026.12.01', 'source' => ModuleInstall::SOURCE_HUB,
        'status' => ModuleInstall::STATUS_SUCCEEDED, 'background_task_uuid' => (string) \Illuminate\Support\Str::uuid(),
        'warnings' => array_map(static fn (string $code): array => ['code' => $code, 'message' => $code, 'details' => []], $codes),
        'started_at' => $at, 'finished_at' => $at,
    ]);
}

test('the state says a rebuild is needed after a failed admin build until a rebuild succeeds', function () {
    Sanctum::actingAs(arAdmin('rebuild-state@test.local', true));
    $url = '/api/v2/admin/utilities/modules/admin-rebuild';

    $this->getJson($url)->assertOk()->assertJsonPath('data.needed', false)->assertJsonPath('data.task', null);

    arInstallRow(['MODULE_WARN_CUSTOM_CODE', 'MODULE_ADMIN_BUILD_FAILED'], '2026-12-07 23:51:00');
    $this->getJson($url)->assertOk()->assertJsonPath('data.needed', true);

    // A failed retry keeps it needed; a successful one after the install clears it.
    $recorder = new BackgroundTaskRecorder();
    $recorder->fail($recorder->start('core.admin_build', 'Core', null), 'MODULE_ADMIN_BUILD_FAILED: x');
    $this->getJson($url)->assertJsonPath('data.needed', true)->assertJsonPath('data.task.status', 'failed');

    $recorder->succeed($recorder->start('core.admin_build', 'Core', null));
    $this->getJson($url)->assertJsonPath('data.needed', false)->assertJsonPath('data.task.status', 'succeeded');
});

test('a later install that rebuilt the admin cleanly clears the need', function () {
    Sanctum::actingAs(arAdmin('rebuild-state2@test.local', true));
    arInstallRow(['MODULE_WARN_CUSTOM_CODE', 'MODULE_ADMIN_BUILD_FAILED'], '2026-12-07 10:00:00');
    arInstallRow(['MODULE_WARN_CUSTOM_CODE'], '2026-12-07 11:00:00');

    $this->getJson('/api/v2/admin/utilities/modules/admin-rebuild')->assertOk()->assertJsonPath('data.needed', false);
});

test('a second press while a rebuild is queued follows it instead of queueing another', function () {
    Queue::fake();
    Sanctum::actingAs(arAdmin('rebuild-twice@test.local', true));
    $open = (new BackgroundTaskRecorder())->start('core.admin_build', 'Core', null);

    $this->postJson('/api/v2/admin/utilities/modules/admin-rebuild')
        ->assertStatus(202)
        ->assertJsonPath('data.task_uuid', $open->uuid);
    expect(BackgroundTask::query()->where('type', 'core.admin_build')->count())->toBe(1);
    Queue::assertNothingPushed();
});

test('the scheduler queues the rebuild by itself while the admin needs one, waiting longer after each failed retry', function () {
    Queue::fake();
    $state = new \Cms\Core\Services\Modules\Install\AdminRebuildState();
    $tasks = fn (): int => BackgroundTask::query()->where('type', 'core.admin_build')->count();
    $this->travelTo('2026-12-10 09:00:00');

    // A fine admin: nothing is queued.
    expect($state->queueAutomaticRetry())->toBeNull();
    Queue::assertNothingPushed();

    arInstallRow(['MODULE_WARN_CUSTOM_CODE', 'MODULE_ADMIN_BUILD_FAILED'], '2026-12-10 08:00:00');
    $first = $state->queueAutomaticRetry();
    expect($first)->not->toBeNull()->and($first->started_by)->toBeNull();
    Queue::assertPushed(RebuildAdminJob::class, fn (RebuildAdminJob $job) => $job->taskUuid === $first->uuid);

    // While it is queued nothing else is.
    expect($state->queueAutomaticRetry())->toBeNull()->and($tasks())->toBe(1);

    // It failed: one hour before the next try, then two hours.
    $recorder = new BackgroundTaskRecorder();
    $recorder->fail($first->refresh(), 'MODULE_ADMIN_BUILD_FAILED: x');
    $this->travelTo('2026-12-10 09:59:00');
    expect($state->queueAutomaticRetry())->toBeNull();
    $this->travelTo('2026-12-10 10:00:01');
    $second = $state->queueAutomaticRetry();
    expect($second)->not->toBeNull();
    $recorder->fail($second->refresh(), 'MODULE_ADMIN_BUILD_FAILED: x');
    $this->travelTo('2026-12-10 11:30:00');
    expect($state->queueAutomaticRetry())->toBeNull();
    $this->travelTo('2026-12-10 12:00:02');
    $third = $state->queueAutomaticRetry();
    expect($third)->not->toBeNull();

    // A rebuild that succeeds ends the retries.
    $recorder->succeed($third->refresh());
    $this->travelTo('2026-12-11 12:00:00');
    expect($state->queueAutomaticRetry())->toBeNull()->and($tasks())->toBe(3);
});

test('no automatic rebuild while a module install is unfinished, and the retry is on the schedule', function () {
    Queue::fake();
    arInstallRow(['MODULE_WARN_CUSTOM_CODE', 'MODULE_ADMIN_BUILD_FAILED'], '2026-12-10 08:00:00');
    ModuleInstall::query()->create([
        'name' => 'Other', 'version' => '2026.12.01', 'source' => ModuleInstall::SOURCE_HUB,
        'status' => ModuleInstall::STATUS_PLACING, 'background_task_uuid' => (string) \Illuminate\Support\Str::uuid(),
        'started_at' => now(),
    ]);

    expect((new \Cms\Core\Services\Modules\Install\AdminRebuildState())->queueAutomaticRetry())->toBeNull();
    Queue::assertNothingPushed();

    $names = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->map(fn ($event) => $event->description);
    expect($names)->toContain('core:admin-rebuild-retry');
});

test('a non-Webmaster admin cannot read the rebuild state', function () {
    arAdmin('rebuild-state-filler@test.local', false);
    Sanctum::actingAs(arAdmin('rebuild-state-editor@test.local', false));

    $this->getJson('/api/v2/admin/utilities/modules/admin-rebuild')->assertForbidden();
});

/**
 * A flat site (not a deployed release) whose update runner wrote a fresh heartbeat as the owner of the code folder.
 * Returns the base; the web side is simulated with another uid.
 */
function arRunnerSite(string $tmp, bool $heartbeat = true, int $at = 0): string
{
    $base = $tmp.'/flat';
    mkdir($base, 0755, true);
    if ($heartbeat) {
        mkdir($base.'/storage/app/ispa', 0775, true);
        file_put_contents($base.'/'.\Cms\Core\Services\CoreUpgrade\CoreRunnerTick::HEARTBEAT_FILE, json_encode([
            'format' => 1, 'at' => $at ?: time(), 'user' => 'owner', 'uid' => fileowner($base), 'php_version' => PHP_VERSION,
        ]));
    }

    return $base;
}

test('on a site whose code belongs to the update runner, the web side hands the build over and returns its result', function () {
    $base = arRunnerSite($this->tmp);
    Process::fake();
    $seen = null;
    // The runner's minute: it takes the request, builds, and leaves the result.
    $runner = function () use ($base, &$seen): void {
        $tick = new \Cms\Core\Services\CoreUpgrade\CoreRunnerTick($base);
        if ($tick->hasRequestFile()) {
            $seen = $tick->readRequest();
            $tick->removeRequest();
            \Cms\Core\Services\CoreUpgrade\CoreRunnerTick::writeAdminBuildResult($base, $seen['task_uuid'], true, null);
        }
    };

    $result = (new AdminRebuilder(arArtisan(), $base, fileowner($base) + 1, $runner))->rebuild();

    expect($result['ok'])->toBeTrue()
        ->and($result['errorCode'])->toBeNull()
        ->and($seen['action'])->toBe('admin-build')
        ->and($seen['version'])->toBeNull()
        ->and(glob($base.'/storage/app/ispa/admin-build-result*'))->toBe([]);
    Process::assertNothingRan();

    // A build the runner could not do comes back with its code.
    $failing = function () use ($base): void {
        $tick = new \Cms\Core\Services\CoreUpgrade\CoreRunnerTick($base);
        if (($request = $tick->readRequest()) !== null) {
            $tick->removeRequest();
            \Cms\Core\Services\CoreUpgrade\CoreRunnerTick::writeAdminBuildResult($base, $request['task_uuid'], false, AdminRebuilder::ERROR_NOT_DEPLOYED);
        }
    };
    $result = (new AdminRebuilder(arArtisan(), $base, fileowner($base) + 1, $failing))->rebuild();
    expect($result['ok'])->toBeFalse()->and($result['errorCode'])->toBe(AdminRebuilder::ERROR_NOT_DEPLOYED);
});

test('on a deployed site whose code belongs to the update runner, the web side hands the build over instead of running the script', function () {
    $release = arRelease($this->tmp);
    mkdir($release.'/storage/app/ispa', 0775, true);
    file_put_contents($release.'/'.\Cms\Core\Services\CoreUpgrade\CoreRunnerTick::HEARTBEAT_FILE, json_encode([
        'format' => 1, 'at' => time(), 'user' => 'owner', 'uid' => fileowner($release), 'php_version' => PHP_VERSION,
    ]));
    Process::fake();
    $seen = null;
    $runner = function () use ($release, &$seen): void {
        $tick = new \Cms\Core\Services\CoreUpgrade\CoreRunnerTick($release);
        if ($tick->hasRequestFile()) {
            $seen = $tick->readRequest();
            $tick->removeRequest();
            \Cms\Core\Services\CoreUpgrade\CoreRunnerTick::writeAdminBuildResult($release, $seen['task_uuid'], true, null);
        }
    };

    $result = (new AdminRebuilder(arArtisan(), $release, fileowner($release) + 1, $runner))->rebuild();

    expect($result['ok'])->toBeTrue()->and($seen['action'])->toBe('admin-build');
    Process::assertNothingRan();

    // The runner itself runs the deploy script.
    Process::fake(['*' => Process::result(output: "ADMIN_BUILD_OK /x/runtime/admin-builds/3-1\n", exitCode: 0)]);
    $result = (new AdminRebuilder(arArtisan(), $release, fileowner($release), fn () => throw new RuntimeException('no wait')))->rebuild();
    expect($result['ok'])->toBeTrue()->and($result['outputDir'])->toBe('/x/runtime/admin-builds/3-1');
    Process::assertRan(fn ($process) => $process->command[0] === 'bash');
});

test('a runner that stops before it takes the request fails the build and the request is taken back', function () {
    $start = time();
    $base = arRunnerSite($this->tmp, true, $start);
    $now = $start;
    $sleep = function (int $seconds) use (&$now): void {
        $now += 200;
    };

    $result = (new AdminRebuilder(arArtisan(), $base, fileowner($base) + 1, $sleep, function () use (&$now): int {
        return $now;
    }))->rebuild();

    expect($result['ok'])->toBeFalse()
        ->and($result['errorCode'])->toBe(AdminRebuilder::ERROR_FAILED)
        ->and(is_file($base.'/'.\Cms\Core\Services\CoreUpgrade\CoreRunnerTick::REQUEST_FILE))->toBeFalse();
});

test('a request that goes away without a result (a runner that does not know it) fails once the runner lock is free', function () {
    $base = arRunnerSite($this->tmp);
    $sleep = function () use ($base): void {
        (new \Cms\Core\Services\CoreUpgrade\CoreRunnerTick($base))->removeRequest();
    };

    $result = (new AdminRebuilder(arArtisan(), $base, fileowner($base) + 1, $sleep))->rebuild();

    expect($result['ok'])->toBeFalse()->and($result['errorCode'])->toBe(AdminRebuilder::ERROR_FAILED);
});

test('a build the runner holds past the time limit fails', function () {
    $start = time();
    $base = arRunnerSite($this->tmp, true, $start);
    $now = $start;
    $lock = null;
    $sleep = function () use ($base, &$now, &$lock): void {
        $lock ??= \Cms\Core\Services\CoreUpgrade\CoreRunnerTick::acquireLock($base);
        (new \Cms\Core\Services\CoreUpgrade\CoreRunnerTick($base))->removeRequest();
        $now += AdminRebuilder::TIMEOUT;
    };

    try {
        $result = (new AdminRebuilder(arArtisan(), $base, fileowner($base) + 1, $sleep, function () use (&$now): int {
        return $now;
    }))->rebuild();
    } finally {
        \Cms\Core\Services\CoreUpgrade\CoreRunnerTick::releaseLock($lock);
    }

    expect($lock)->not->toBeNull()->and($result['ok'])->toBeFalse()->and($result['errorCode'])->toBe(AdminRebuilder::ERROR_FAILED);
});

test('a waiting core update request is never overwritten by an admin build', function () {
    $base = arRunnerSite($this->tmp);
    $upgrade = (string) \Illuminate\Support\Str::uuid();
    \Cms\Core\Services\CoreUpgrade\CoreRunnerTick::writeRequest($base, 'upgrade', $upgrade, '2026.12.9', PHP_VERSION);

    $result = (new AdminRebuilder(arArtisan(), $base, fileowner($base) + 1, fn () => throw new RuntimeException('no wait')))->rebuild();

    expect($result['ok'])->toBeFalse()
        ->and($result['errorCode'])->toBe(AdminRebuilder::ERROR_FAILED)
        ->and((new \Cms\Core\Services\CoreUpgrade\CoreRunnerTick($base))->readRequest()['task_uuid'])->toBe($upgrade);
});

test('the code owner itself, or a site without a live runner, builds here as before', function () {
    $requestFile = fn (string $base): string => $base.'/'.\Cms\Core\Services\CoreUpgrade\CoreRunnerTick::REQUEST_FILE;
    Process::fake();

    // The runner: no admin sources here, so the local build says not deployed.
    $base = arRunnerSite($this->tmp);
    $result = (new AdminRebuilder(arArtisan(), $base, fileowner($base), fn () => throw new RuntimeException('no wait')))->rebuild();
    expect($result['errorCode'])->toBe(AdminRebuilder::ERROR_NOT_DEPLOYED)->and(is_file($requestFile($base)))->toBeFalse();

    // No heartbeat: nobody would take the request.
    arRemoveTree($base);
    $base = arRunnerSite($this->tmp, false);
    $result = (new AdminRebuilder(arArtisan(), $base, fileowner($base) + 1, fn () => throw new RuntimeException('no wait')))->rebuild();
    expect($result['errorCode'])->toBe(AdminRebuilder::ERROR_NOT_DEPLOYED)->and(is_file($requestFile($base)))->toBeFalse();
    Process::assertNothingRan();
});

test('a build the runner takes late still gets its whole time', function () {
    // Review finding: the time limit counted from the request, so a slow build taken late was reported as failed.
    $start = time();
    $base = arRunnerSite($this->tmp, true, $start);
    $now = $start;
    $lock = null;
    $step = 0;
    $sleep = function () use ($base, &$now, &$lock, &$step): void {
        $step++;
        if ($step === 1) {
            $lock = \Cms\Core\Services\CoreUpgrade\CoreRunnerTick::acquireLock($base);
            $request = (new \Cms\Core\Services\CoreUpgrade\CoreRunnerTick($base))->readRequest();
            (new \Cms\Core\Services\CoreUpgrade\CoreRunnerTick($base))->removeRequest();
            file_put_contents($base.'/taken-id', $request['task_uuid']);
            $now += 100;
        } elseif ($step === 2) {
            $now += AdminRebuilder::TIMEOUT - 50;
        } else {
            \Cms\Core\Services\CoreUpgrade\CoreRunnerTick::writeAdminBuildResult($base, (string) file_get_contents($base.'/taken-id'), true, null);
        }
    };

    try {
        $result = (new AdminRebuilder(arArtisan(), $base, fileowner($base) + 1, $sleep, function () use (&$now): int {
            return $now;
        }))->rebuild();
    } finally {
        \Cms\Core\Services\CoreUpgrade\CoreRunnerTick::releaseLock($lock);
    }

    expect($result['ok'])->toBeTrue()->and($step)->toBe(3);
});

test('a runner that stays busy and never takes the request fails after the pickup time', function () {
    $start = time();
    $base = arRunnerSite($this->tmp, true, $start);
    $now = $start;
    $lock = null;
    $sleep = function () use ($base, &$now, &$lock): void {
        // Another runner holds the lock (a core update) and keeps writing its heartbeat.
        $lock ??= \Cms\Core\Services\CoreUpgrade\CoreRunnerTick::acquireLock($base);
        $now += 60;
        file_put_contents($base.'/'.\Cms\Core\Services\CoreUpgrade\CoreRunnerTick::HEARTBEAT_FILE, json_encode([
            'format' => 1, 'at' => $now, 'user' => 'owner', 'uid' => fileowner($base), 'php_version' => PHP_VERSION,
        ]));
    };

    try {
        $result = (new AdminRebuilder(arArtisan(), $base, fileowner($base) + 1, $sleep, function () use (&$now): int {
            return $now;
        }))->rebuild();
    } finally {
        \Cms\Core\Services\CoreUpgrade\CoreRunnerTick::releaseLock($lock);
    }

    expect($result['ok'])->toBeFalse()
        ->and($result['errorCode'])->toBe(AdminRebuilder::ERROR_FAILED)
        ->and($now - $start)->toBe(AdminRebuilder::RUNNER_PICKUP_SECONDS)
        ->and(is_file($base.'/'.\Cms\Core\Services\CoreUpgrade\CoreRunnerTick::REQUEST_FILE))->toBeFalse();
});
