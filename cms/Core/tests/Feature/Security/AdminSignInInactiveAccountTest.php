<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */


declare(strict_types=1);

/**
 * A locked or inactive staff account does not get into the admin: every sign-in path (password, passkey, completion of
 * the second factor) answers as for a wrong password, and a token it still holds is refused in every token gate mode.
 */

use App\Constants\UserType;
use App\Enums\UserStatusEnum;
use App\Http\Middleware\ApiLocalization;
use App\Http\Middleware\HttpsProtocol;
use App\Http\Middleware\Localization;
use App\Models\User;
use App\Support\TokenGate;
use Cms\Core\Events\SendCodeVerify;
use Cms\Core\Http\Middleware\ThrottlePerRoute;
use Cms\Core\Models\AuthChallenge;
use Cms\Core\Services\Security\AdminMfaService;
use Cms\Core\Services\Security\ApiTokenIssuer;
use Cms\Core\Services\Security\TokenAudience;
use Cms\Core\Services\Security\TokenSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Passkey;
use ParagonIE\ConstantTime\Base64UrlSafe;

uses(Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

function inactiveStaff(?UserStatusEnum $status): User
{
    return User::query()->forceCreate([
        'uuid' => (string) Str::uuid(), 'name' => 'Staff', 'username' => 'staff-' . Str::lower(Str::random(6)),
        'email' => 'staff-' . Str::lower(Str::random(6)) . '@example.com', 'email_verified_at' => now(),
        'password' => Hash::make('right-password-1'), 'type' => UserType::ADMIN, 'level' => 1, 'status' => $status?->value,
    ]);
}

function inactivePasswordSignIn(User $user, string $password = 'right-password-1'): TestResponse
{
    return test()->postJson('/api/v2/admin/auth/sign-in', ['username' => $user->username, 'password' => $password]);
}

/** Sign in with a passkey of the account; only the cryptographic check of the package is replaced. */
function inactivePasskeySignIn(User $user): TestResponse
{
    $rawId = Str::random(32);
    $passkey = $user->passkeys()->create(['name' => 'Key', 'credential_id' => Base64UrlSafe::encodeUnpadded($rawId), 'credential' => []]);
    $passkey->forceFill(['kind' => 'passkey'])->save();
    app()->instance(VerifyPasskey::class, new class($passkey->refresh())
    {
        public function __construct(private readonly Passkey $passkey) {}

        public function __invoke(): Passkey
        {
            return $this->passkey;
        }
    });
    $clientData = json_encode(['type' => 'webauthn.get', 'challenge' => Base64UrlSafe::encodeUnpadded('challenge'), 'origin' => 'https://localhost', 'crossOrigin' => false]);

    return test()->postJson('/api/v2/admin/auth/passkey/login', [
        'challenge_id' => test()->postJson('/api/v2/admin/auth/passkey/options')->json('data.challenge_id'),
        'credential' => [
            'id' => Base64UrlSafe::encodeUnpadded($rawId), 'rawId' => Base64UrlSafe::encodeUnpadded($rawId), 'type' => 'public-key',
            'response' => [
                'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientData),
                'authenticatorData' => Base64UrlSafe::encodeUnpadded(str_repeat("\0", 32) . "\1" . pack('N', 0)),
                'signature' => Base64UrlSafe::encodeUnpadded('signature'),
                'userHandle' => null,
            ],
        ],
    ]);
}

/** Complete an open e-mail code challenge with the right code after the account got the given status. */
function inactiveSecondFactor(User $user, ?UserStatusEnum $status): TestResponse
{
    Event::fake([SendCodeVerify::class]);
    $challenge = app(AdminMfaService::class)->createChallenge($user, '127.0.0.1', 'pest', false, [], [AdminMfaService::METHOD_EMAIL_CODE]);
    $challenge->email_code_hash = hash_hmac('sha256', $challenge->uuid . '|123456', (string) config('app.key'));
    $challenge->save();
    DB::table('users')->where('id', $user->id)->update(['status' => $status?->value]);

    return test()->postJson('/api/v2/admin/auth/challenge', ['challenge_id' => $challenge->uuid, 'code' => '123456']);
}

function inactiveTokens(User $user): int
{
    return DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count();
}

beforeEach(function (): void {
    $this->withoutMiddleware([HttpsProtocol::class, Localization::class, ApiLocalization::class, ThrottleRequests::class, ThrottlePerRoute::class]);
    foreach (UserStatusEnum::cases() as $status) {
        DB::table('enumerates')->insertOrIgnore(['enum_key' => $status->value, 'type' => 'user_status', 'name' => $status->value]);
    }
    inactiveStaff(null); // user id 1 is always a Webmaster
});

dataset('not active', [UserStatusEnum::USER_BANNED, UserStatusEnum::USER_INACTIVE]);
dataset('active', ['no status' => [null], 'active' => [UserStatusEnum::USER_ACTIVE]]);

test('the right password of an account that is not active gets the answer of a wrong password', function (UserStatusEnum $status): void {
    $user = inactiveStaff($status);

    $wrong = inactivePasswordSignIn($user, 'wrong-password');
    $right = inactivePasswordSignIn($user);

    expect($right->json('data.token'))->toBeNull()
        ->and($right->getStatusCode())->toBe($wrong->getStatusCode())
        ->and($right->getContent())->toBe($wrong->getContent())
        ->and($right->json('message'))->toBe(__('mgs.auth.failed'))
        ->and(inactiveTokens($user))->toBe(0);
})->with('not active');

test('no second factor is asked of an account that is not active', function (UserStatusEnum $status): void {
    Event::fake([SendCodeVerify::class]);
    $user = inactiveStaff($status);
    app(AdminMfaService::class)->persistMfaMode($user, AdminMfaService::MODE_EMAIL_ONLY);

    expect(inactivePasswordSignIn($user)->json('message'))->toBe(__('mgs.auth.failed'))
        ->and(AuthChallenge::query()->count())->toBe(0);
    Event::assertNotDispatched(SendCodeVerify::class);
})->with('not active');

test('a passkey of an account that is not active gets the answer of a wrong password', function (UserStatusEnum $status): void {
    $user = inactiveStaff($status);
    $wrong = inactivePasswordSignIn($user, 'wrong-password');
    $response = inactivePasskeySignIn($user);

    expect($response->json('data.token'))->toBeNull()
        ->and($response->getStatusCode())->toBe($wrong->getStatusCode())
        ->and($response->getContent())->toBe($wrong->getContent())
        ->and(inactiveTokens($user))->toBe(0);
})->with('not active');

test('an account locked while its second factor was open does not complete the sign-in', function (UserStatusEnum $status): void {
    $user = inactiveStaff(UserStatusEnum::USER_ACTIVE);
    $wrong = inactivePasswordSignIn($user, 'wrong-password');
    $response = inactiveSecondFactor($user, $status);

    expect($response->json('data.token'))->toBeNull()
        ->and($response->getStatusCode())->toBe($wrong->getStatusCode())
        ->and($response->getContent())->toBe($wrong->getContent())
        ->and(inactiveTokens($user))->toBe(0);
})->with('not active');

test('a token of an account that is not active is refused by the admin in every mode', function (string $mode, UserStatusEnum $status): void {
    app(TokenSettings::class)->update(['mode' => $mode]);
    $user = inactiveStaff($status);
    $token = app(ApiTokenIssuer::class)->issue($user, TokenAudience::ADMIN, 'test', ['*'], Request::create('/'))->plainTextToken;

    $this->withToken($token)->getJson('/api/v2/admin/notifications/unread-count')
        ->assertUnauthorized()
        ->assertJsonFragment(['error_code' => 'TOKEN_INACTIVE_OWNER']);
})->with(['off', 'log', 'enforce'])->with('not active');

test('an active account signs in on every path and uses its token', function (?UserStatusEnum $status): void {
    $user = inactiveStaff($status);

    inactivePasswordSignIn($user)->assertOk()->assertJsonPath('status', 'success')->assertJsonPath('data.type', 'auth');
    inactivePasskeySignIn($user)->assertOk()->assertJsonPath('data.type', 'auth');
    // A new sign-in from the same device replaces the token of the one before, so the last one is used
    $last = inactiveSecondFactor($user, $status)->assertOk()->assertJsonPath('data.type', 'auth');

    $this->withToken((string) $last->json('data.token'))->getJson('/api/v2/admin/notifications/unread-count')->assertOk();
})->with('active');

test('a status padded with blanks to the width of the column reads as the status itself', function (UserStatusEnum $status, bool $active): void {
    // PostgreSQL returns a fixed-width column padded; the test database does not, so the padded value is stored as such.
    $padded = str_pad($status->value, 50);
    DB::table('enumerates')->insert(['enum_key' => $padded, 'type' => 'user_status', 'name' => $status->value]);
    $user = inactiveStaff($status);
    DB::table('users')->where('id', $user->id)->update(['status' => $padded]);
    $token = app(ApiTokenIssuer::class)->issue($user->refresh(), TokenAudience::ADMIN, 'test', ['*'], Request::create('/'))->plainTextToken;

    $response = $this->withToken($token)->getJson('/api/v2/admin/notifications/unread-count');

    expect($user->status)->toBe($padded)
        ->and(TokenGate::ownerIsActive($user))->toBe($active)
        ->and($response->getStatusCode())->toBe($active ? 200 : 401)
        ->and(inactivePasswordSignIn($user)->json('data.type'))->toBe($active ? 'auth' : null);
})->with(['active' => [UserStatusEnum::USER_ACTIVE, true], 'inactive' => [UserStatusEnum::USER_INACTIVE, false]]);
