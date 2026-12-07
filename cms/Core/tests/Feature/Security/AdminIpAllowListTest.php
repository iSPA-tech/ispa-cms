<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

/**
 * Admin address list (Settings > Sign-in security) and its Webmaster-only settings API.
 *
 * Off by default. When on, the admin API and the admin sign-in routes answer only addresses on the list; the address
 * is the one the trusted-proxy setup yields, so a forwarding header from an untrusted peer changes nothing. Saving a
 * list without the saver's own address is refused. Two ways out work without the admin: the env switch and the
 * artisan command. `service` tokens (site back ends) are not held to the list.
 */

use App\Constants\UserType;
use App\Http\Middleware\ApiLocalization;
use App\Http\Middleware\HttpsProtocol;
use App\Http\Middleware\Localization;
use App\Models\User;
use Cms\Core\Events\AuditLogEvent;
use Cms\Core\Facades\CMSLogger;
use Cms\Core\Http\Middleware\ThrottlePerRoute;
use Cms\Core\Models\Role;
use Cms\Core\Models\Setting;
use Cms\Core\Services\Security\ApiTokenIssuer;
use Cms\Core\Services\Security\SignInSecuritySettings;
use Cms\Core\Services\Security\TokenAudience;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

uses(Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

const AIP_SETTINGS = '/api/v2/admin/security/sign-in-settings';
const AIP_SIGN_IN = '/api/v2/admin/auth/sign-in';
const AIP_OFFICE = '203.0.113.10';
const AIP_ELSEWHERE = '198.51.100.20';
const AIP_PASSWORD = 'right-password-1';

/** Create an account; a role level of 0 makes a Webmaster. */
function aipUser(string $name, ?int $roleLevel = null, int $type = UserType::ADMIN): User
{
    $user = User::query()->forceCreate([
        'uuid' => (string) Str::uuid(),
        'name' => $name,
        'username' => $name . '-' . Str::lower(Str::random(6)),
        'email' => $name . '-' . Str::lower(Str::random(6)) . '@example.com',
        'email_verified_at' => now(),
        'password' => Hash::make(AIP_PASSWORD),
        'type' => $type,
        'level' => 1,
        'status' => null,
    ]);
    if ($roleLevel !== null) {
        $user->roles()->attach(Role::query()->create(['name' => $name . ' ' . Str::random(4), 'custom' => ['level' => $roleLevel]]));
    }

    return $user;
}

/** A JSON request from the given address, with optional extra headers. */
function aipCall(string $method, string $uri, array $data = [], string $ip = AIP_OFFICE, array $headers = []): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])->json($method, $uri, $data, $headers);
}

/** Turn the list on with the given entries, as a saved setting. */
function aipTurnOn(array $entries = [AIP_OFFICE]): void
{
    app(SignInSecuritySettings::class)->update(['ip_allow_list' => ['enabled' => true, 'entries' => $entries]]);
}

beforeEach(function (): void {
    $this->withoutMiddleware([HttpsProtocol::class, Localization::class, ApiLocalization::class, ThrottleRequests::class, ThrottlePerRoute::class]);
    aipUser('filler'); // user id 1 is always a Webmaster
    $this->webmaster = aipUser('webmaster', 0);
    $this->manager = aipUser('manager', 50);
});

test('the list is off by default: any address reaches the admin and the sign-in', function (): void {
    expect(app(SignInSecuritySettings::class)->ipAllowListEnabled())->toBeFalse();

    aipCall('POST', AIP_SIGN_IN, ['username' => $this->manager->username, 'password' => AIP_PASSWORD], AIP_ELSEWHERE)
        ->assertOk()->assertJsonPath('status', 'success');

    Sanctum::actingAs($this->webmaster->fresh(), ['*']);
    aipCall('GET', AIP_SETTINGS, [], AIP_ELSEWHERE)->assertOk()->assertJsonPath('data.settings.ip_allow_list.enabled', false);
});

test('with the list on, an address on it uses the admin and any other address gets 403', function (): void {
    aipTurnOn([AIP_OFFICE, '2001:db8::/32']);
    Sanctum::actingAs($this->webmaster->fresh(), ['*']);

    aipCall('GET', AIP_SETTINGS, [], AIP_OFFICE)->assertOk();
    aipCall('GET', AIP_SETTINGS, [], '2001:db8::7')->assertOk();

    $denied = aipCall('GET', AIP_SETTINGS, [], AIP_ELSEWHERE);
    $denied->assertStatus(403)->assertJsonPath('error_code', 'ADMIN_IP_NOT_ALLOWED');
    expect($denied->json('data.settings'))->toBeNull();
});

test('with the list on, the sign-in and the other routes before sign-in are refused from another address', function (): void {
    aipTurnOn();
    $credentials = ['username' => $this->manager->username, 'password' => AIP_PASSWORD];

    $denied = aipCall('POST', AIP_SIGN_IN, $credentials, AIP_ELSEWHERE);
    $denied->assertStatus(403)->assertJsonPath('error_code', 'ADMIN_IP_NOT_ALLOWED');
    expect($denied->json('data.token'))->toBeNull();

    foreach (['passkey/options', 'two-factor', 'challenge', 'request-code', 'check-code', 'set-password'] as $route) {
        aipCall('POST', '/api/v2/admin/auth/' . $route, [], AIP_ELSEWHERE)->assertStatus(403);
    }

    aipCall('POST', AIP_SIGN_IN, $credentials, AIP_OFFICE)->assertOk()->assertJsonPath('status', 'success');
});

test('a range on the list lets the whole range in', function (): void {
    aipTurnOn(['203.0.113.0/24']);
    Sanctum::actingAs($this->webmaster->fresh(), ['*']);

    aipCall('GET', AIP_SETTINGS, [], '203.0.113.200')->assertOk();
    aipCall('GET', AIP_SETTINGS, [], '203.0.114.1')->assertStatus(403);
});

test('a forwarding header from an untrusted peer is ignored', function (): void {
    aipTurnOn();
    Sanctum::actingAs($this->webmaster->fresh(), ['*']);

    // The visitor is somewhere else and names the office address in the headers a proxy would set.
    foreach (['X-Forwarded-For', 'X-Real-IP', 'CF-Connecting-IP', 'Forwarded'] as $header) {
        $value = $header === 'Forwarded' ? 'for=' . AIP_OFFICE : AIP_OFFICE;
        aipCall('GET', AIP_SETTINGS, [], AIP_ELSEWHERE, [$header => $value])
            ->assertStatus(403)->assertJsonPath('error_code', 'ADMIN_IP_NOT_ALLOWED');
    }
});

test('a forwarding header from the trusted loopback proxy names the visitor', function (): void {
    aipTurnOn();
    Sanctum::actingAs($this->webmaster->fresh(), ['*']);

    aipCall('GET', AIP_SETTINGS, [], '127.0.0.1', ['X-Forwarded-For' => AIP_OFFICE])->assertOk();
    aipCall('GET', AIP_SETTINGS, [], '127.0.0.1', ['X-Forwarded-For' => AIP_ELSEWHERE])->assertStatus(403);
});

test('saving a list without the address of the person saving is refused and nothing is stored', function (): void {
    Sanctum::actingAs($this->webmaster->fresh(), ['*']);

    $response = aipCall('PUT', AIP_SETTINGS, ['ip_allow_list' => ['enabled' => true, 'entries' => [AIP_ELSEWHERE]]], AIP_OFFICE);

    $response->assertStatus(422)->assertJsonPath('error_code', 'CURRENT_IP_NOT_IN_LIST')->assertJsonPath('data.current_ip', AIP_OFFICE);
    expect(Setting::query()->where('setting_key', SignInSecuritySettings::SETTING_KEY)->exists())->toBeFalse()
        ->and(app(SignInSecuritySettings::class)->ipAllowListEnabled())->toBeFalse();
});

test('removing the own address from a list that is on is refused too', function (): void {
    aipTurnOn([AIP_OFFICE, AIP_ELSEWHERE]);
    Sanctum::actingAs($this->webmaster->fresh(), ['*']);

    aipCall('PUT', AIP_SETTINGS, ['ip_allow_list' => ['entries' => [AIP_ELSEWHERE]]], AIP_OFFICE)
        ->assertStatus(422)->assertJsonPath('error_code', 'CURRENT_IP_NOT_IN_LIST');

    expect(app(SignInSecuritySettings::class)->ipAllowList())->toBe([AIP_OFFICE, AIP_ELSEWHERE]);
});

test('turning the list on needs at least one address, and lines that are no address are named', function (): void {
    Sanctum::actingAs($this->webmaster->fresh(), ['*']);

    aipCall('PUT', AIP_SETTINGS, ['ip_allow_list' => ['enabled' => true, 'entries' => []]])
        ->assertStatus(422)->assertJsonPath('error_code', 'IP_ALLOW_LIST_EMPTY');

    aipCall('PUT', AIP_SETTINGS, ['ip_allow_list' => ['enabled' => true, 'entries' => AIP_OFFICE . "\noffice\n10.0.0.0/40"]])
        ->assertStatus(422)->assertJsonPath('error_code', 'IP_ALLOW_LIST_INVALID')->assertJsonPath('data.invalid', ['office', '10.0.0.0/40']);

    expect(Setting::query()->where('setting_key', SignInSecuritySettings::SETTING_KEY)->exists())->toBeFalse();
});

test('a Webmaster saves a list that has the own address, as text with one address per line', function (): void {
    Event::fake([AuditLogEvent::class]);
    Sanctum::actingAs($this->webmaster->fresh(), ['*']);

    $response = aipCall('PUT', AIP_SETTINGS, ['ip_allow_list' => ['enabled' => true, 'entries' => "203.0.113.0/24\n" . AIP_ELSEWHERE . "\n\n203.0.113.0/24"]]);

    $response->assertOk()
        ->assertJsonPath('data.settings.ip_allow_list.enabled', true)
        ->assertJsonPath('data.settings.ip_allow_list.entries', ['203.0.113.0/24', AIP_ELSEWHERE])
        ->assertJsonPath('data.current_ip', AIP_OFFICE)
        ->assertJsonPath('data.changed', ['ip_allow_list.enabled', 'ip_allow_list.entries']);
    Event::assertDispatched(AuditLogEvent::class, fn (AuditLogEvent $event): bool => $event->action === 'security.sign_in_settings.updated'
        && $event->changed === ['changed' => ['ip_allow_list.enabled', 'ip_allow_list.entries']]);

    aipCall('GET', AIP_SETTINGS, [], '192.0.2.99')->assertStatus(403);
});

test('only a Webmaster reads or changes the settings', function (): void {
    aipCall('GET', AIP_SETTINGS)->assertStatus(401);
    aipCall('PUT', AIP_SETTINGS, ['lockout' => ['max_attempts' => 3]])->assertStatus(401);

    Sanctum::actingAs($this->manager->fresh(), ['*']);
    aipCall('GET', AIP_SETTINGS)->assertStatus(403);
    aipCall('PUT', AIP_SETTINGS, ['lockout' => ['max_attempts' => 3]])->assertStatus(403);

    expect(app(SignInSecuritySettings::class)->maxAttempts())->toBe(5);
});

test('numbers outside the limits are refused', function (array $body): void {
    Sanctum::actingAs($this->webmaster->fresh(), ['*']);

    aipCall('PUT', AIP_SETTINGS, $body)->assertStatus(422);
    expect(Setting::query()->where('setting_key', SignInSecuritySettings::SETTING_KEY)->exists())->toBeFalse();
})->with([
    'password shorter than 6' => [['password' => ['min_length' => 5]]],
    'password longer than 64' => [['password' => ['min_length' => 65]]],
    'fewer than 3 attempts' => [['lockout' => ['max_attempts' => 2]]],
    'more than 20 attempts' => [['lockout' => ['max_attempts' => 21]]],
    'no pause' => [['lockout' => ['minutes' => 0]]],
    'pause longer than a day' => [['lockout' => ['minutes' => 1441]]],
    'more than 50 addresses' => [['ip_allow_list' => ['entries' => array_map(static fn (int $i): string => '10.0.0.' . $i, range(1, 51))]]],
]);

test('way out 1: the env switch turns the check off whatever is saved', function (): void {
    aipTurnOn();
    Sanctum::actingAs($this->webmaster->fresh(), ['*']);
    aipCall('GET', AIP_SETTINGS, [], AIP_ELSEWHERE)->assertStatus(403);

    config(['core.sign_in_security.ip_allow_list_disabled' => true]);

    aipCall('GET', AIP_SETTINGS, [], AIP_ELSEWHERE)->assertOk()
        ->assertJsonPath('data.ip_allow_list_disabled_by_env', true)
        ->assertJsonPath('data.settings.ip_allow_list.enabled', true);
    aipCall('POST', AIP_SIGN_IN, ['username' => $this->manager->username, 'password' => AIP_PASSWORD], AIP_ELSEWHERE)
        ->assertOk()->assertJsonPath('status', 'success');
});

test('way out 2: the artisan command turns the list off and empties it, and keeps the other settings', function (): void {
    app(SignInSecuritySettings::class)->update(['lockout' => ['max_attempts' => 7], 'password' => ['min_length' => 10]]);
    aipTurnOn([AIP_OFFICE, '203.0.113.0/24']);
    Sanctum::actingAs($this->webmaster->fresh(), ['*']);
    aipCall('GET', AIP_SETTINGS, [], AIP_ELSEWHERE)->assertStatus(403);

    $this->artisan('cms:admin-ip-allow-list-clear')
        ->expectsOutputToContain('Entries removed: 2')
        ->assertExitCode(0);

    aipCall('GET', AIP_SETTINGS, [], AIP_ELSEWHERE)->assertOk()
        ->assertJsonPath('data.settings.ip_allow_list', ['enabled' => false, 'entries' => []])
        ->assertJsonPath('data.settings.lockout.max_attempts', 7)
        ->assertJsonPath('data.settings.password.min_length', 10);
});

test('a refused address is logged once within the log window, not on every request', function (): void {
    aipTurnOn();
    Sanctum::actingAs($this->webmaster->fresh(), ['*']);
    CMSLogger::spy();
    Log::spy();

    foreach (range(1, 4) as $ignored) {
        aipCall('GET', AIP_SETTINGS, [], AIP_ELSEWHERE)->assertStatus(403);
    }
    aipCall('GET', AIP_SETTINGS, [], '192.0.2.44')->assertStatus(403);

    CMSLogger::shouldHaveReceived('warning')
        ->withArgs(fn (array $entry): bool => ($entry['type'] ?? null) === 'security.admin_ip.denied' && $entry['ip'] === AIP_ELSEWHERE)
        ->once();
    CMSLogger::shouldHaveReceived('warning')
        ->withArgs(fn (array $entry): bool => ($entry['type'] ?? null) === 'security.admin_ip.denied' && $entry['ip'] === '192.0.2.44')
        ->once();
    // The application log has the same two lines, whether or not an alert channel is set up.
    foreach ([AIP_ELSEWHERE, '192.0.2.44'] as $address) {
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context = []): bool => ($context['type'] ?? null) === 'security.admin_ip.denied' && $context['ip'] === $address)
            ->once();
    }
});

test('a damaged stored row never turns the list on or loosens the numbers', function (): void {
    Setting::query()->create([
        'setting_key' => SignInSecuritySettings::SETTING_KEY, 'type' => 'textarea', 'group_name' => 'security', 'name' => 'sign_in',
        'input_setting' => ['isPublic' => false, 'isEnv' => false, 'title' => 'Sign-in security'],
        'value' => json_encode([
            'password' => ['min_length' => 1, 'symbols' => 'yes'],
            'lockout' => ['max_attempts' => 9999, 'minutes' => -5],
            'ip_allow_list' => ['enabled' => true, 'entries' => ['not-an-address']],
        ]),
    ]);

    expect(app(SignInSecuritySettings::class)->all())->toBe(SignInSecuritySettings::defaults());
});

test('a service token of a site back end is not held to the staff address list; a staff token is', function (): void {
    Route::middleware(['auth:sanctum', 'api.admin:admin,service'])->get('/api/_probe/admin-gate', static fn () => response()->json(['ok' => true]));
    aipTurnOn();
    $issuer = app(ApiTokenIssuer::class);
    $service = $issuer->issue($this->manager, TokenAudience::SERVICE, 'site back end', ['*'], null)->plainTextToken;
    $staff = $issuer->issue($this->manager, TokenAudience::ADMIN, 'laptop', ['*'], null)->plainTextToken;

    $call = static function (string $plain): TestResponse {
        app('auth')->forgetGuards();

        return aipCall('GET', '/api/_probe/admin-gate', [], AIP_ELSEWHERE, ['Authorization' => 'Bearer ' . $plain]);
    };

    $call($service)->assertOk();
    $call($staff)->assertStatus(403)->assertJsonPath('error_code', 'ADMIN_IP_NOT_ALLOWED');
});
