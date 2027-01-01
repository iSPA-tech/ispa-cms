<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

/**
 * Staff password rule (Settings > Sign-in security), registered once through `Password::defaults()`.
 *
 * Default: at least 8 characters, no character class required. A Webmaster may raise the length (never below 6) and
 * ask for mixed case, a number and a symbol. The rule is picked up where a staff password is set or changed: creating
 * a user, an operator setting a user's password, the admin password reset and the own password change. Passwords
 * already in use keep working. Public forms that do not share those classes keep their own rule.
 */

use App\Constants\UserType;
use App\Models\User;
use Cms\Core\Http\Requests\Account\PostChangePasswordRequest;
use Cms\Core\Http\Requests\Auth\RegisterRequest;
use Cms\Core\Http\Requests\Auth\SetNewPasswordRequest;
use Cms\Core\Http\Requests\User\SetPasswordRequest;
use Cms\Core\Http\Requests\User\StoreUserRequest;
use Cms\Core\Http\Requests\Website\PostSetPasswordRequest;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Models\Setting;
use Cms\Core\Services\Security\SignInSecuritySettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\Sanctum;

uses(Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

const SPP_OLD_PASSWORD = 'old-one';

/** Create an account whose password (7 characters) is older than any rule. */
function sppUser(string $name, int $type = UserType::ADMIN, int $level = 5): User
{
    return User::query()->forceCreate([
        'uuid' => (string) Str::uuid(),
        'name' => $name,
        'username' => $name . '-' . Str::lower(Str::random(6)),
        'email' => $name . '-' . Str::lower(Str::random(6)) . '@example.com',
        'email_verified_at' => now(),
        'password' => Hash::make(SPP_OLD_PASSWORD),
        'type' => $type,
        'level' => $level,
        'status' => null,
    ]);
}

/** Whether the request class accepts the password (only its `password` rule is run). */
function sppAccepts(string $requestClass, string $password): bool
{
    $rules = (new $requestClass())->rules()['password'];

    return Validator::make(
        ['password' => $password, 'password_confirmation' => $password],
        ['password' => $rules],
    )->passes();
}

/** Save a change of the password rule. */
function sppRule(array $password): void
{
    app(SignInSecuritySettings::class)->update(['password' => $password]);
}

dataset('staff password requests', [
    'create a user' => [StoreUserRequest::class],
    'an operator sets a user password' => [SetPasswordRequest::class],
    'admin password reset' => [SetNewPasswordRequest::class],
]);

test('by default a staff password needs 8 characters and no character class', function (string $requestClass): void {
    expect(sppAccepts($requestClass, 'abcdefg'))->toBeFalse()
        ->and(sppAccepts($requestClass, 'abcdefgh'))->toBeTrue();
})->with('staff password requests');

test('the saved rule is applied where a staff password is set', function (string $requestClass): void {
    sppRule(['min_length' => 10, 'mixed_case' => true, 'numbers' => true, 'symbols' => true]);

    expect(sppAccepts($requestClass, 'Abcdefg1!'))->toBeFalse('9 characters')
        ->and(sppAccepts($requestClass, 'abcdefgh1!'))->toBeFalse('no upper case')
        ->and(sppAccepts($requestClass, 'Abcdefghi!'))->toBeFalse('no number')
        ->and(sppAccepts($requestClass, 'Abcdefghi1'))->toBeFalse('no symbol')
        ->and(sppAccepts($requestClass, 'Abcdefgh1!'))->toBeTrue();
})->with('staff password requests');

test('each switch asks for its own character class only', function (string $flag, string $refused, string $accepted): void {
    sppRule([$flag => true]);

    expect(sppAccepts(StoreUserRequest::class, $refused))->toBeFalse()
        ->and(sppAccepts(StoreUserRequest::class, $accepted))->toBeTrue();
})->with([
    'mixed case' => ['mixed_case', 'abcdefgh', 'Abcdefgh'],
    'number' => ['numbers', 'abcdefgh', 'abcdefg1'],
    'symbol' => ['symbols', 'abcdefgh', 'abcdefg!'],
]);

test('the own password change keeps its fixed rules and the saved rule can only add to them', function (): void {
    // Fixed rules of this request: 8 characters with lower case, upper case, a number and a symbol.
    expect(sppAccepts(PostChangePasswordRequest::class, 'abcdefgh'))->toBeFalse()
        ->and(sppAccepts(PostChangePasswordRequest::class, 'Abcdef1!'))->toBeTrue();

    sppRule(['min_length' => 12]);

    expect(sppAccepts(PostChangePasswordRequest::class, 'Abcdef1!'))->toBeFalse()
        ->and(sppAccepts(PostChangePasswordRequest::class, 'Abcdefghij1!'))->toBeTrue();
});

test('public forms that do not share those classes keep their own rule', function (): void {
    sppRule(['min_length' => 12, 'symbols' => true]);

    expect((new RegisterRequest())->rules()['password'])->toBe('required|confirmed|min:6')
        ->and((new PostSetPasswordRequest())->rules()['password'])->toBe('required|string|min:6|confirmed');
});

test('the length can never go below 6, whatever is stored', function (): void {
    Setting::query()->create([
        'setting_key' => SignInSecuritySettings::SETTING_KEY, 'type' => 'textarea', 'group_name' => 'security', 'name' => 'sign_in',
        'input_setting' => ['isPublic' => false, 'isEnv' => false, 'title' => 'Sign-in security'],
        'value' => json_encode(['password' => ['min_length' => 3]]),
    ]);

    expect(app(SignInSecuritySettings::class)->all()['password']['min_length'])->toBe(8)
        ->and(sppAccepts(StoreUserRequest::class, 'abc'))->toBeFalse();

    sppRule(['min_length' => 6]);
    expect(sppAccepts(StoreUserRequest::class, 'abcde'))->toBeFalse()
        ->and(sppAccepts(StoreUserRequest::class, 'abcdef'))->toBeTrue();
});

test('the rule has no online breach check', function (): void {
    sppRule(['min_length' => 10, 'mixed_case' => true, 'numbers' => true, 'symbols' => true]);

    $rule = Password::defaults();
    $uncompromised = (new ReflectionClass($rule))->getProperty('uncompromised');

    expect($uncompromised->getValue($rule))->toBeFalse();
});

test('a generated password meets the strictest rule', function (): void {
    sppRule(['min_length' => 20, 'mixed_case' => true, 'numbers' => true, 'symbols' => true]);

    foreach (range(1, 20) as $ignored) {
        $password = app(SignInSecuritySettings::class)->generatePassword();
        expect(strlen($password))->toBe(20)->and(sppAccepts(StoreUserRequest::class, $password))->toBeTrue();
    }
});

test('every generated password has small and capital letters and a number', function (): void {
    $settings = app(SignInSecuritySettings::class);
    $passwords = array_map(static fn (): string => $settings->generatePassword(), range(1, 2000));

    expect(array_filter($passwords, static fn (string $p): bool => ! preg_match('/(?=.*[a-z])(?=.*[A-Z])(?=.*\d)/', $p)))->toBe([]);
});

test('changing the own password in the admin follows the saved rule', function (): void {
    Event::fake();
    sppUser('filler', UserType::WEBMASTER, 0);
    $user = sppUser('staff');
    sppRule(['min_length' => 12]);
    Sanctum::actingAs($user, ['*']);
    $url = 'https://localhost/api/v2/admin/account/change-password';

    $short = $this->postJson($url, ['current_password' => SPP_OLD_PASSWORD, 'password' => 'Abcdef1!', 'password_confirmation' => 'Abcdef1!']);
    expect($short->json('status'))->not->toBe('success')
        ->and(Hash::check(SPP_OLD_PASSWORD, (string) $user->fresh()->password))->toBeTrue();

    $this->postJson($url, ['current_password' => SPP_OLD_PASSWORD, 'password' => 'Abcdefghij1!', 'password_confirmation' => 'Abcdefghij1!'])->assertOk();
    expect(Hash::check('Abcdefghij1!', (string) $user->fresh()->password))->toBeTrue();
});

test('an operator setting a user password follows the saved rule', function (): void {
    Event::fake();
    sppUser('filler', UserType::WEBMASTER, 0);
    $operator = sppUser('operator', UserType::ADMIN, 1);
    $role = Role::query()->create(['name' => 'ops ' . Str::random(4), 'custom' => ['level' => 1]]);
    $role->permissions()->attach(Permission::query()->create(['group' => 'user', 'name' => 'password', 'title' => 'Set passwords']));
    $operator->roles()->attach($role);
    $target = sppUser('target', UserType::ADMIN, 5);
    sppRule(['numbers' => true]);
    Sanctum::actingAs($operator->fresh(), ['*']);
    $url = 'https://localhost/api/v2/admin/user/' . $target->uuid . '/password';

    $refused = $this->putJson($url, ['auto_password' => false, 'password' => 'abcdefgh', 'password_confirmation' => 'abcdefgh']);
    expect($refused->json('status'))->not->toBe('success')
        ->and(Hash::check(SPP_OLD_PASSWORD, (string) $target->fresh()->password))->toBeTrue();

    $this->putJson($url, ['auto_password' => false, 'password' => 'abcdefg1', 'password_confirmation' => 'abcdefg1'])->assertOk();
    expect(Hash::check('abcdefg1', (string) $target->fresh()->password))->toBeTrue();
});

test('a password older than the rule still signs in', function (): void {
    sppUser('filler', UserType::WEBMASTER, 0);
    $user = sppUser('staff');
    sppRule(['min_length' => 16, 'mixed_case' => true, 'numbers' => true, 'symbols' => true]);

    $this->postJson('https://localhost/api/v2/admin/auth/sign-in', ['username' => $user->username, 'password' => SPP_OLD_PASSWORD])
        ->assertOk()->assertJsonPath('status', 'success')->assertJsonPath('data.type', 'auth');
});
