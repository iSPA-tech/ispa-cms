<?php

declare(strict_types=1);

use App\Support\Updates\CoreMarker;
use App\Support\Updates\UpdateBusyException;
use App\Support\Updates\UpdateGate;
use App\Support\Updates\UpdateLocks;
use App\Support\Updates\UpdateRecord;
use App\Support\Updates\UpdateRun;

/**
 * M7.7: who may run code of the site while an update is at work. Locks and crashes are tested with real processes,
 * because that is what they are about.
 */
beforeEach(function () {
    $this->base = sys_get_temp_dir().'/update-gate-'.bin2hex(random_bytes(6));
    mkdir($this->base.'/storage/framework', 0755, true);
    mkdir($this->base.'/storage/app/ispa', 0755, true);
    $this->base = realpath($this->base);
    UpdateRecord::useDir(null);
    UpdateGate::reset();
    $this->children = [];
});

afterEach(function () {
    UpdateRun::current()?->leave();
    UpdateGate::reset();
    foreach ($this->children as $child) {
        proc_terminate($child, 9);
        proc_close($child);
    }
    exec('rm -rf '.escapeshellarg($this->base));
    UpdateRecord::useDir(null);
});

/** Run PHP code in its own process and wait until it printed `ready`. */
function gateChild(object $t, string $code): mixed
{
    $file = $t->base.'/child-'.count($t->children).'.php';
    file_put_contents($file, '<?php require '.var_export(dirname(__DIR__, 3).'/vendor/autoload.php', true).'; $base = '.var_export($t->base, true).'; '.$code);
    $child = proc_open([PHP_BINARY, $file], [1 => ['pipe', 'w']], $pipes);
    $t->children[] = $child;
    expect(trim((string) fgets($pipes[1])))->toBe('ready');

    return $child;
}

function gateRecord(string $gate, string $kind = 'module'): array
{
    return ['id' => 'x', 'token' => 'secret', 'kind' => $kind, 'gate' => $gate];
}

test('a closed gate refuses every request, webhook, worker, schedule and command except the update itself', function () {
    foreach (['/', '/api/v1/webhooks/stripe', '/api/v2/admin/auth/sign-in'] as $path) {
        expect(UpdateGate::forRequest(gateRecord('closed'), $path))->toBe('refuse');
    }
    foreach (['queue:work', 'schedule:run', 'horizon:work', 'migrate', 'tinker', 'cms:recover'] as $command) {
        expect(UpdateGate::forCommand(gateRecord('closed'), $command))->toBe('refuse')
            ->and(UpdateGate::forCommand(gateRecord('closed'), $command, 'other'))->toBe('refuse')
            ->and(UpdateGate::forCommand(gateRecord('closed'), $command, 'secret'))->toBe('pass');
    }
    expect(UpdateGate::forCommand(gateRecord('closed'), 'cms:update-recover'))->toBe('pass');
});

test('while only the background is closed visitors are still served', function () {
    expect(UpdateGate::forRequest(gateRecord('background'), '/'))->toBe('pass')
        ->and(UpdateGate::forCommand(gateRecord('background'), 'queue:work'))->toBe('refuse');
});

test('while the new code is switched on a request waits and a worker does not start', function () {
    expect(UpdateGate::forRequest(gateRecord('activating'), '/'))->toBe('wait')
        ->and(UpdateGate::forCommand(gateRecord('activating'), 'queue:work'))->toBe('refuse');
});

/** Run `artisan $command` through the gate of the test site: exit code and seconds it took. */
function gatedCommand(object $t, string $command): array
{
    file_put_contents($t->base.'/artisan', '<?php require '.var_export(dirname(__DIR__, 3).'/vendor/autoload.php', true).'; App\Support\Updates\UpdateGate::enter(__DIR__); exit(0);');
    $start = microtime(true);
    // The way the scheduler and most jobs start a process.
    $exit = Symfony\Component\Process\Process::fromShellCommandline(escapeshellarg(PHP_BINARY).' '.escapeshellarg($t->base.'/artisan').' '.$command)->run();

    return [$exit, microtime(true) - $start];
}

test('what a job at work starts still runs while the background is closing, and nobody else does', function () {
    UpdateRecord::write(gateRecord('background'), $this->base);
    expect(gatedCommand($this, 'cms:probe')[0])->toBe(UpdateGate::EXIT_REFUSED);

    UpdateRecord::clear($this->base);
    expect(UpdateLocks::share(UpdateLocks::BACKGROUND, $this->base))->toBeTrue();
    UpdateRecord::write(gateRecord('background'), $this->base);
    expect(gatedCommand($this, 'cms:probe')[0])->toBe(0)
        // It may not take up new work, and once the site is closed nothing runs any more.
        ->and(gatedCommand($this, 'queue:work --once')[0])->toBe(UpdateGate::EXIT_REFUSED);
    UpdateRecord::write(gateRecord('closed'), $this->base);
    expect(gatedCommand($this, 'cms:probe')[0])->toBe(UpdateGate::EXIT_REFUSED);

    UpdateLocks::releaseShares();
    UpdateRecord::write(gateRecord('background'), $this->base);
    expect(gatedCommand($this, 'cms:probe')[0])->toBe(UpdateGate::EXIT_REFUSED);
});

test('a command that comes while the new code is switched on waits for it', function () {
    UpdateRecord::write(gateRecord('activating'), $this->base);
    gateChild($this, 'echo "ready\n"; usleep(700_000); App\Support\Updates\UpdateRecord::clear($base);');
    [$exit, $seconds] = gatedCommand($this, 'cms:probe');
    expect($exit)->toBe(0)->and($seconds)->toBeGreaterThan(0.4);
});

test('a held update lets a Webmaster sign in and decide, and nothing else', function () {
    foreach (['auth/sign-in', 'account/info', 'account/sign-out', 'site-update', 'site-update/decision', 'utilities/modules/installs'] as $path) {
        expect(UpdateGate::forRequest(gateRecord('held'), '/api/v2/admin/' . $path))->toBe('pass');
    }
    expect(UpdateGate::forRequest(gateRecord('held'), '/api/2026.12.27/i18n/adm/vi/a.json'))->toBe('pass');
    foreach (['/api/v2/admin/site-updates-other', '/api/v2/admin/orders', '/api/v2/admin/user/list', '/api/v2/admin/account', '/api/v2/admin/account/sign-in-as', '/checkout', '/blog/i18n/a.json'] as $path) {
        expect(UpdateGate::forRequest(gateRecord('held'), $path))->toBe('refuse');
    }
    expect(UpdateGate::forCommand(gateRecord('held'), 'schedule:run'))->toBe('refuse');
});

test('without an update, and while one only prepares, everything passes', function () {
    foreach ([null, gateRecord('open')] as $record) {
        expect(UpdateGate::forRequest($record, '/'))->toBe('pass')->and(UpdateGate::forCommand($record, 'queue:work'))->toBe('pass');
    }
});

test('a record that cannot be read closes the site instead of opening it', function () {
    file_put_contents(UpdateRecord::path($this->base), '{"id":');

    expect(UpdateGate::forRequest(UpdateGate::record($this->base), '/'))->toBe('refuse');
});

test('the marker of an older Core updater closes the new code until its database is ready', function () {
    expect(UpdateGate::record($this->base))->toBeNull();
    file_put_contents($this->base.'/'.CoreMarker::FILE, '{"format":1,"from":"2026.12.23","to":"2026.12.24"}');

    $record = UpdateGate::record($this->base);
    expect(UpdateGate::forRequest($record, '/checkout'))->toBe('refuse')
        ->and(UpdateGate::forCommand($record, 'queue:work'))->toBe('refuse')
        ->and(UpdateGate::forCommand($record, 'schedule:run'))->toBe('refuse')
        // An updater from before the finishing command migrates by itself, without a token.
        ->and(UpdateGate::forCommand($record, 'migrate'))->toBe('pass')
        ->and(UpdateGate::forCommand($record, 'cms:modules-sync-permissions'))->toBe('pass');

    CoreMarker::ready($this->base);
    expect(UpdateGate::record($this->base))->toBeNull();

    // The next update writes another marker, which the old answer does not open.
    file_put_contents($this->base.'/'.CoreMarker::FILE, '{"format":1,"from":"2026.12.24","to":"2026.12.25"}');
    expect(UpdateGate::record($this->base))->not->toBeNull();
});

test('closing waits for a running job and a running request, and gives up without a change when one does not end', function (string $kind) {
    gateChild($this, 'App\Support\Updates\UpdateLocks::share('.var_export($kind, true).', $base); echo "ready\n"; sleep(60);');
    $run = UpdateRun::begin('module', 'Probe', '1.0.0', '1.1.0', [], $this->base);

    expect(fn () => $run->close(0.3, 0.3))->toThrow(UpdateBusyException::class)
        ->and(UpdateRecord::read($this->base)['gate'])->toBe('open');

    // The process is killed without a chance to say so: its lock goes with it.
    proc_terminate($this->children[0], 9);
    $run->close(5, 5);
    expect(UpdateRecord::read($this->base)['gate'])->toBe('closed');
})->with([UpdateLocks::BACKGROUND, UpdateLocks::WEB]);

test('the job the update runs in does not wait for itself', function () {
    expect(UpdateLocks::share(UpdateLocks::BACKGROUND, $this->base))->toBeTrue();
    $run = UpdateRun::begin('module', 'Probe', null, '1.0.0', [], $this->base);

    $run->close(1, 1);
    expect($run->gate())->toBe('closed');
});

test('two updates of one site never run together', function () {
    gateChild($this, 'App\Support\Updates\UpdateRun::begin("core", "Core", "1", "2", [], $base); echo "ready\n"; sleep(60);');

    expect(fn () => UpdateRun::begin('module', 'Probe', null, '1.0.0', [], $this->base))->toThrow(UpdateBusyException::class)
        ->and(UpdateRun::resume($this->base))->toBeNull();
});

test('after the updater is killed its record is carried on by the next process, and no new update starts before', function () {
    gateChild($this, '$r = App\Support\Updates\UpdateRun::begin("module", "Probe", "1", "2", ["row" => 7], $base); $r->close(1, 1); $r->phase("migrating", ["pending" => ["a"]]); echo "ready\n"; sleep(60);');
    proc_terminate($this->children[0], 9);
    usleep(200_000);

    expect(fn () => UpdateRun::begin('module', 'Other', null, '1.0.0', [], $this->base))->toThrow(UpdateBusyException::class);

    $run = UpdateRun::resume($this->base);
    expect($run->isPhase('migrating'))->toBeTrue()
        ->and($run->gate())->toBe('closed')
        ->and($run->data('row'))->toBe(7)
        ->and($run->data('pending'))->toBe(['a'])
        ->and($run->record()['attempts'])->toBe(1);

    $run->finish();
    expect(UpdateRecord::read($this->base))->toBeNull()->and(UpdateLocks::runTaken($this->base))->toBeFalse();
});

test('children of the update carry its token, and nothing does after it ended', function () {
    $run = UpdateRun::begin('module', 'Probe', null, '1.0.0', [], $this->base);
    $token = $run->record()['token'];

    expect(getenv(UpdateGate::RUN_ENV))->toBe($token)
        ->and(\App\Support\Modules\ArtisanSubprocess::KEPT_VARIABLES)->toContain(UpdateGate::RUN_ENV);
    $run->finish();
    expect(getenv(UpdateGate::RUN_ENV))->toBeFalse();
});

test('a worker takes no job while the gate is closed and leaves once the live code is not the code it started with', function () {
    $quit = 0;
    $may = function () use (&$quit): bool {
        return UpdateGate::workerMayRun(function () use (&$quit): void {
            $quit++;
        }, $this->base);
    };

    expect($may())->toBeTrue()->and(UpdateLocks::sharing(UpdateLocks::BACKGROUND))->toBeTrue();

    UpdateRecord::write(gateRecord('background'), $this->base);
    expect($may())->toBeFalse()->and(UpdateLocks::sharing(UpdateLocks::BACKGROUND))->toBeFalse()->and($quit)->toBe(0);

    UpdateRecord::clear($this->base);
    expect($may())->toBeTrue();

    UpdateRecord::newGeneration($this->base);
    expect($may())->toBeFalse()->and($quit)->toBe(1)->and(UpdateLocks::sharing(UpdateLocks::BACKGROUND))->toBeFalse();
});

test('a held update is carried on only after a person decided, and the decision survives another crash', function () {
    $run = UpdateRun::begin('module', 'Probe', '1.0.0', '1.1.0', [], $this->base);
    $run->phase(UpdateRun::MIGRATING);
    $run->hold('BOOM');
    expect(UpdateRun::resume($this->base))->toBeNull()
        ->and(UpdateRun::decide(UpdateRun::REOPEN, $this->base))->toBeTrue();

    // The process that carries it out dies too: the next one still goes back, not forward.
    UpdateRun::resume($this->base)->shut();
    UpdateRun::current()->leave();
    $run = UpdateRun::resume($this->base);
    expect($run->decision())->toBe(UpdateRun::REOPEN)
        ->and($run->record()['attempts'])->toBe(2);

    $run->hold('AGAIN');
    expect(UpdateRun::resume($this->base))->toBeNull()
        ->and(UpdateRun::decide(UpdateRun::RETRY, $this->base))->toBeTrue();
    UpdateRun::resume($this->base)->finish();
    expect(UpdateRun::decide(UpdateRun::RETRY, $this->base))->toBeFalse();
});

test('only a process of the update can open the site for it, and the updater takes that over', function () {
    $run = UpdateRun::begin('core', 'Core', '1', '2', [], $this->base);
    $run->close(1, 1);
    $token = getenv(UpdateGate::RUN_ENV);

    putenv(UpdateGate::RUN_ENV.'=stranger');
    UpdateRun::openFromChild($this->base);
    expect(UpdateRecord::read($this->base)['gate'])->toBe('closed');

    putenv(UpdateGate::RUN_ENV.'='.$token);
    $before = UpdateRecord::generation($this->base);
    UpdateRun::openFromChild($this->base);
    expect(UpdateRecord::read($this->base)['gate'])->toBe('open')
        ->and(UpdateRecord::generation($this->base))->not->toBe($before);
    $run->reload();
    $run->phase('synced');
    expect(UpdateRecord::read($this->base))->toMatchArray(['gate' => 'open', 'phase' => 'synced']);
    $run->finish();
});

test('a held site answers only at the listed addresses, not at every address that contains one', function () {
    foreach (['/shop/api/v2/admin/auth/checkout', '/x/api/v2/admin/site-update', '/shop/api/x/i18n/checkout'] as $path) {
        expect(UpdateGate::forRequest(gateRecord('held'), $path))->toBe('refuse');
    }
    // A site in a folder of its domain: the folder is not part of the address the list means.
    expect(UpdateGate::pathOf('/shop/api/v2/admin/site-update?x=/y', '/shop/index.php'))->toBe('/api/v2/admin/site-update')
        ->and(UpdateGate::pathOf('/api/v2/admin/site-update', '/index.php'))->toBe('/api/v2/admin/site-update')
        ->and(UpdateGate::pathOf('/api/v2/admin/site-update', '/public/index.php'))->toBe('/api/v2/admin/site-update')
        ->and(UpdateGate::pathOf('/shop/api/v2/admin/site-update', '/index.php'))->toBe('/shop/api/v2/admin/site-update')
        ->and(UpdateGate::pathOf('/shop/api/v2/admin/site-update', '/shop/api/v2/admin/site-update'))->toBe('/shop/api/v2/admin/site-update');
});

test('a scheduler that is turned away still leaves its sign of life, because the next step of the update asks for it', function () {
    UpdateRecord::write(gateRecord('closed'), $this->base);
    $beat = $this->base.'/storage/app/core/scheduler-heartbeat';

    expect(gatedCommand($this, 'cms:probe')[0])->toBe(UpdateGate::EXIT_REFUSED)->and(is_file($beat))->toBeFalse()
        ->and(gatedCommand($this, 'schedule:run')[0])->toBe(0)
        ->and((int) file_get_contents($beat))->toBeGreaterThan(time() - 30);
});

test('without a scheduler a visitor starts what carries a dead update on, once in a while', function (array $changes, bool $alive, bool $starts) {
    file_put_contents($this->base.'/artisan', '<?php file_put_contents(__DIR__."/carried-on", implode(" ", array_slice($argv, 1))."\n", FILE_APPEND);');
    UpdateRecord::write($changes + ['php' => PHP_BINARY, 'updated_at' => time() - 120] + gateRecord('closed'), $this->base);
    if ($alive) {
        gateChild($this, 'App\Support\Updates\UpdateLocks::acquireRun(1, $base); echo "ready\n"; sleep(30);');
    }
    $visit = '<?php require '.var_export(dirname(__DIR__, 3).'/vendor/autoload.php', true).'; (new ReflectionMethod(App\Support\Updates\UpdateGate::class, "enterWeb"))->invoke(null, '.var_export($this->base, true).', "/"); echo "PASSED";';
    file_put_contents($this->base.'/visit.php', $visit);
    $said = '';
    foreach ([1, 2, 3] as $_) {
        $said .= shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($this->base.'/visit.php').' 2>&1');
    }
    for ($i = 0; $i < 40 && $starts && ! is_file($this->base.'/carried-on'); $i++) {
        usleep(50_000);
    }
    usleep(200_000);

    expect(is_file($this->base.'/carried-on') ? file_get_contents($this->base.'/carried-on') : '')->toBe($starts ? "cms:update-recover --auto\n" : '')
        ->and(str_contains($said, 'PASSED'))->toBe(($changes['gate'] ?? 'closed') === 'open')
        ->and($said)->not->toContain('Warning');
})->with([
    'silent and dead' => [[], false, true],
    'dead while the site is open' => [['gate' => 'open'], false, true],
    'a scheduler may still come' => [['updated_at' => time() + 600], false, false],
    'its process lives' => [[], true, false],
    'a person has to decide' => [['gate' => 'held'], false, false],
]);

/** What a request gets from the closed gate: status and body. `PASSED` means that the site itself would answer. */
function gateAnswer(object $t, string $path, string $accept = 'text/html', string $method = 'GET'): string
{
    $file = $t->base.'/answer.php';
    file_put_contents($file, '<?php require '.var_export(dirname(__DIR__, 3).'/vendor/autoload.php', true).'; [, $path, $_SERVER["HTTP_ACCEPT"], $_SERVER["REQUEST_METHOD"]] = $argv;'
        .' register_shutdown_function(static function () { echo "|", http_response_code() ?: 200; });'
        .' (new ReflectionMethod(App\Support\Updates\UpdateGate::class, "enterWeb"))->invoke(null, '.var_export($t->base, true).', $path); echo "PASSED";');

    return (string) shell_exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, $file, $path, $accept, $method])).' 2>&1');
}

test('a person who opens or reloads a page of the admin gets the admin, which says what the update waits for', function (string $gate) {
    mkdir($this->base.'/public/iPanel', 0755, true);
    file_put_contents($this->base.'/public/iPanel/index.html', '<div id="app"></div>');
    UpdateRecord::write(gateRecord($gate), $this->base);

    foreach (['/iPanel', '/iPanel/dashboard', '/iPanel/setting/system/modules'] as $page) {
        expect(gateAnswer($this, $page))->toBe('<div id="app"></div>|200');
    }
    // No data, no missing file of the admin as a page, and nothing beside the admin.
    foreach (['/api/v2/admin/order', '/iPanel/assets/index-old.js', '/', '/iPanelx', '/en/iPanel/dashboard'] as $other) {
        expect(gateAnswer($this, $other))->toEndWith('|503')->not->toContain('id="app"');
    }
    expect(gateAnswer($this, '/iPanel/dashboard', 'application/json'))->toEndWith('|503')
        ->and(gateAnswer($this, '/iPanel/dashboard', method: 'POST'))->toEndWith('|503');
})->with([UpdateRecord::GATE_CLOSED, UpdateRecord::GATE_HELD]);

test('without a built admin its addresses say that the site is updated', function () {
    UpdateRecord::write(gateRecord(UpdateRecord::GATE_HELD), $this->base);

    expect(gateAnswer($this, '/iPanel/dashboard'))->toContain('Website đang được cập nhật')->toEndWith('|503');
});

/**
 * Let the gate close while $code is between its look at the gate and its lock: the lock file is taken, so the process
 * waits there. Whatever the timing, it may never print `in`; without the second look it does in most rounds.
 */
function gateClosesMeanwhile(object $t, string $kind, string $gate, string $code): string
{
    $said = '';
    for ($round = 0; $round < 8; $round++) {
        UpdateRecord::clear($t->base);
        UpdateLocks::usable($t->base); // makes the files
        $lock = fopen($t->base.'/storage/framework/ispa-activity-'.$kind.'.lock', 're'); // 'e': the child must not hold it too
        flock($lock, LOCK_EX);
        $file = $t->base.'/race.php';
        file_put_contents($file, '<?php require '.var_export(dirname(__DIR__, 3).'/vendor/autoload.php', true).'; $base = '.var_export($t->base, true).'; echo "ready\n"; '.$code);
        $child = proc_open([PHP_BINARY, $file, 'cms:probe'], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        fgets($pipes[1]);
        usleep(15_000);
        UpdateRecord::write(gateRecord($gate), $t->base);
        fclose($lock);
        $said .= stream_get_contents($pipes[1]);
        proc_close($child);
    }

    return $said;
}

test('a gate that closes just before the lock is taken still keeps everybody out', function (string $kind, string $gate, string $code) {
    expect(gateClosesMeanwhile($this, $kind, $gate, $code))->not->toContain('PASSED');
})->with([
    'a worker' => ['background', 'background', 'if (App\Support\Updates\UpdateGate::workerMayRun(fn () => null, $base)) { echo "PASSED"; }'],
    'a command' => ['background', 'closed', '(new ReflectionMethod(App\Support\Updates\UpdateGate::class, "enterConsole"))->invoke(null, $base, ["artisan", "cms:probe"]); echo "PASSED";'],
    'a request' => ['web', 'closed', '(new ReflectionMethod(App\Support\Updates\UpdateGate::class, "enterWeb"))->invoke(null, $base, "/"); echo "PASSED";'],
]);

test('a command that a last request started is waited for as well', function () {
    gateChild($this, 'use App\Support\Updates\{UpdateLocks, UpdateRecord};
        UpdateLocks::share("web", $base); echo "ready\n";
        while ((UpdateRecord::read($base)["gate"] ?? "") !== "closed") { usleep(1000); }
        // Handed over without a gap: the background was already found empty.
        $own = fopen($base."/storage/framework/ispa-activity-background.lock", "r"); flock($own, LOCK_SH);
        UpdateLocks::releaseShares(); usleep(500_000); touch($base."/done");');
    $run = UpdateRun::begin('module', 'Probe', '1.0.0', '1.1.0', [], $this->base);

    $run->close(5, 5);

    expect($run->gate())->toBe('closed')->and(is_file($this->base.'/done'))->toBeTrue();
});

test('a worker counts as work only while it has a job: not when idle, and not when the site is down after one', function (bool $withJob) {
    // The real worker of Laravel: it gets a job or none, then the site goes `down`, and Looping is not fired any more.
    $file = $this->base.'/worker.php';
    file_put_contents($file, '<?php require '.var_export(dirname(__DIR__, 3).'/vendor/autoload.php', true).';
        $base = '.var_export($this->base, true).'; $down = false; $jobs = '.var_export($withJob, true).' ? 1 : 0;
        $app = new Illuminate\Foundation\Application($base);
        $app->instance("events", $events = new Illuminate\Events\Dispatcher($app));
        App\Support\Updates\UpdateGate::watchWorkers($app);
        $job = Mockery::mock(Illuminate\Contracts\Queue\Job::class)->shouldIgnoreMissing();
        $job->shouldReceive("fire")->andReturnUsing(function () use (&$down) {
            $down = true; // `artisan down` while the job runs.
            fwrite(STDERR, App\Support\Updates\UpdateLocks::sharing("background") ? "counted" : "not counted");
        });
        $job->shouldReceive("payload")->andReturn([]);
        $queue = new class($job, $jobs) { public function __construct(public $job, public $jobs) {} public function getConnectionName() { return "x"; } public function pop($q = null) { return $this->jobs-- > 0 ? $this->job : null; } public function __call($m, $a) { return null; } };
        $manager = Mockery::mock(Illuminate\Contracts\Queue\Factory::class); $manager->shouldReceive("connection")->andReturn($queue); $manager->shouldReceive("getName")->andReturn("x"); $manager->shouldReceive("isPaused")->andReturn(false);
        $exceptions = Mockery::mock(Illuminate\Contracts\Debug\ExceptionHandler::class); $exceptions->shouldReceive("report")->andReturnUsing(function ($e) { fwrite(STDERR, $e->getMessage()); });
        $worker = new class($manager, $events, $exceptions, function () use (&$down) { return $down; }) extends Illuminate\Queue\Worker {
            public $onSleep;
            public function sleep($s) { ($this->onSleep)(); usleep(50000); }
        };
        $worker->onSleep = function () use (&$down) { $down = true; echo "ready\n"; };
        $worker->daemon("x", "default", new Illuminate\Queue\WorkerOptions(sleep: 1));');
    $child = proc_open([PHP_BINARY, $file], [1 => ['pipe', 'w'], 2 => ['file', $this->base.'/err', 'w']], $pipes);
    $said = trim((string) fgets($pipes[1]));
    $free = UpdateLocks::drain(UpdateLocks::BACKGROUND, 1, $this->base);
    proc_terminate($child, 9);
    proc_close($child);

    expect($said)->toBe('ready')
        ->and((string) file_get_contents($this->base.'/err'))->toBe($withJob ? 'counted' : '')
        ->and($free)->toBeTrue();
})->with(['idle' => false, 'after a job' => true]);

test('a job that runs at once inside another one does not end the work of the outer one', function () {
    $app = new Illuminate\Foundation\Application($this->base);
    $app->instance('events', $events = new Illuminate\Events\Dispatcher($app));
    UpdateGate::watchWorkers($app);
    $events->until(new Illuminate\Queue\Events\Looping('x', 'default'));
    $sync = new Illuminate\Queue\Jobs\SyncJob($app, '{}', 'sync', 'sync');

    $events->dispatch(new Illuminate\Queue\Events\JobAttempted('sync', $sync));

    expect(UpdateLocks::sharing(UpdateLocks::BACKGROUND))->toBeTrue();
});
