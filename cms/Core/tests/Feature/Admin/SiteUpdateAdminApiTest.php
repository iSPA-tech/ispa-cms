<?php

declare(strict_types=1);

uses(\Cms\Core\Tests\TestCase::class, \Illuminate\Foundation\Testing\RefreshDatabase::class);

use App\Constants\UserType;
use App\Models\User;
use App\Support\Updates\UpdateGate;
use App\Support\Updates\UpdateRecord;
use Cms\Core\Constants\CoreTableConstant;
use Cms\Core\Models\AuditLog;
use Cms\Core\Services\CoreUpgrade\CoreRunnerLauncher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;

/** M7.7: a Webmaster can see why the site is closed and answer, while everything else of it is closed. */
beforeEach(function () {
    URL::forceScheme('https');
    $this->spawned = new ArrayObject();
    $this->app->instance(CoreRunnerLauncher::class, new CoreRunnerLauncher(base_path(), fn (array $command) => $this->spawned->append(array_slice($command, 1))));
    $this->held = [
        'id' => str_repeat('a', 16), 'token' => str_repeat('b', 32), 'kind' => 'module', 'name' => 'Demo', 'from' => null, 'to' => '2026.12.02',
        'phase' => 'migrating', 'gate' => 'held', 'held_code' => 'MODULE_INSTALL_MIGRATE_FAILED', 'started_at' => 1, 'updated_at' => 2, 'attempts' => 1,
        'data' => ['install' => 'u-1', 'candidate' => ['old_version' => '2026.12.01'], 'failed_migration' => '2026_12_01_000001_change_demo', 'failure' => 'boom'],
    ];
});

function suaSignIn(bool $webmaster = true): User
{
    // User id 1 is always a Webmaster, so it is somebody else.
    foreach (['first@test.local', 'admin@test.local'] as $email) {
        $user = User::query()->create(['name' => 'Admin', 'email' => $email, 'password' => Hash::make('password')]);
        $user->forceFill(['type' => UserType::ADMIN])->save();
    }
    if ($webmaster) {
        $role = (int) DB::table(CoreTableConstant::ROLES)->insertGetId(['name' => 'Webmaster', 'custom' => json_encode(['level' => 0])]);
        DB::table(CoreTableConstant::ROLE_USER)->insert(['role_id' => $role, 'user_id' => $user->id]);
    }
    Sanctum::actingAs($user = $user->fresh());

    return $user;
}

test('only a Webmaster sees and answers', function () {
    suaSignIn(false);
    UpdateRecord::write($this->held);

    $this->getJson('/api/v2/admin/site-update')->assertForbidden();
    $this->postJson('/api/v2/admin/site-update/decision', ['decision' => 'retry'])->assertForbidden();
    expect(UpdateRecord::read()['decision'] ?? null)->toBeNull();
});

test('the state names the update, the step it stopped at and why, and never its token', function () {
    suaSignIn();
    $this->getJson('/api/v2/admin/site-update')->assertOk()->assertJsonPath('data.state', 'none');

    UpdateRecord::write($this->held);
    $answer = $this->getJson('/api/v2/admin/site-update')->assertOk();
    expect($answer->json('data'))->toMatchArray([
        'state' => 'held', 'kind' => 'module', 'name' => 'Demo', 'from' => '2026.12.01', 'to' => '2026.12.02', 'phase' => 'migrating', 'closed' => true,
        'code' => 'MODULE_INSTALL_MIGRATE_FAILED', 'migration' => '2026_12_01_000001_change_demo', 'error' => 'boom', 'can_reopen' => true, 'decision' => null,
    ])->and($answer->getContent())->not->toContain($this->held['token']);
});

test('an answer is stored, audited and carried out at once', function () {
    $user = suaSignIn();
    UpdateRecord::write($this->held);

    $this->postJson('/api/v2/admin/site-update/decision', ['decision' => 'retry'])->assertStatus(202)->assertJsonPath('data.decision', 'retry');

    expect(UpdateRecord::read())->toMatchArray(['gate' => 'held', 'decision' => 'retry'])
        ->and($this->spawned->getArrayCopy())->toBe([[base_path('artisan'), 'cms:update-recover', '--auto']]);
    $row = AuditLog::query()->where('action', 'like', '%site_update.decided')->sole();
    expect($row->changed)->toMatchArray(['decision' => 'retry', 'name' => 'Demo', 'to' => '2026.12.02'])->and((int) $row->user_id)->toBe((int) $user->id);
});

test('opening the site with the version before needs its own confirmation', function () {
    suaSignIn();
    UpdateRecord::write($this->held);

    $this->postJson('/api/v2/admin/site-update/decision', ['decision' => 'reopen'])->assertStatus(422)->assertJsonPath('error_code', 'SITE_UPDATE_CONFIRMATION_REQUIRED');
    $this->postJson('/api/v2/admin/site-update/decision', ['decision' => 'drop'])->assertStatus(422);
    expect(UpdateRecord::read()['decision'] ?? null)->toBeNull();

    $this->postJson('/api/v2/admin/site-update/decision', ['decision' => 'reopen', 'confirm' => true])->assertStatus(202);
    expect(UpdateRecord::read()['decision'])->toBe('reopen');
});

test('an update nobody asked about cannot be answered', function (?string $gate) {
    suaSignIn();
    if ($gate !== null) {
        UpdateRecord::write(['gate' => $gate] + $this->held);
    }

    $this->postJson('/api/v2/admin/site-update/decision', ['decision' => 'retry'])->assertStatus(409)->assertJsonPath('error_code', 'SITE_UPDATE_NOT_HELD');
    expect($this->spawned->getArrayCopy())->toBe([]);
})->with(['none' => [null], 'at work' => ['closed'], 'open' => ['open']]);

test('the gate lets these routes and signing in through while a held update closes the rest', function () {
    foreach (['/api/v2/admin/site-update' => 'pass', '/api/v2/admin/site-update/decision' => 'pass', '/api/v2/admin/auth/me' => 'pass', '/api/v2/admin/orders' => 'refuse', '/' => 'refuse', '/api/v2/public/payments/stripe/webhook' => 'refuse'] as $path => $answer) {
        expect(UpdateGate::forRequest($this->held, $path))->toBe($answer, $path);
        expect(UpdateGate::forRequest(['gate' => 'closed'] + $this->held, $path))->toBe('refuse', $path);
    }
});
