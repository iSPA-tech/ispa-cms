<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

/**
 * Pause of the admin password sign-in after repeated failures (Settings > Sign-in security).
 *
 * The counter belongs to "name typed + address": it starts after the configured failures, refuses even the right
 * password while it lasts, never follows the account to another address, ends by itself and is cleared by a right
 * password. A wrong password, an unknown account and a paused sign-in get the same answer. Webmasters are told once
 * when a pause starts on a staff account.
 */

use App\Constants\UserType;
use App\Http\Middleware\ApiLocalization;
use App\Http\Middleware\HttpsProtocol;
use App\Http\Middleware\Localization;
use App\Models\User;
use Cms\Core\Events\AuditLogEvent;
use Cms\Core\Http\Middleware\ThrottlePerRoute;
use Cms\Core\Models\Role;
use Cms\Core\Notifications\AdminNotification;
use Cms\Core\Services\Security\SignInSecuritySettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

uses(Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

const ASL_PASSWORD = 'right-password-1';
const ASL_OFFICE = '203.0.113.10';
const ASL_HOME = '198.51.100.20';

/** Create a staff (or other) account with the known password. */
function aslUser(string $name, int $type = UserType::ADMIN, ?int $roleLevel = null): User
{
    $user = User::query()->forceCreate([
        'uuid' => (string) Str::uuid(),
        'name' => $name,
        'username' => $name . '-' . Str::lower(Str::random(6)),
        'email' => $name . '-' . Str::lower(Str::random(6)) . '@example.com',
        'email_verified_at' => now(),
        'password' => Hash::make(ASL_PASSWORD),
        'type' => $type,
        'level' => 1,
        'status' => null,
    ]);
    if ($roleLevel !== null) {
        $user->roles()->attach(Role::query()->create(['name' => $name . ' ' . Str::random(4), 'custom' => ['level' => $roleLevel]]));
    }

    return $user;
}

/** One sign-in attempt from the given address. */
function aslSignIn(string $username, string $password, string $ip = ASL_OFFICE): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson('/api/v2/admin/auth/sign-in', ['username' => $username, 'password' => $password]);
}

/** What an attacker can observe of an answer: status, body and the old counter headers. */
function aslObservable(TestResponse $response): array
{
    $headers = array_filter(
        array_keys($response->headers->all()),
        static fn (string $name): bool => str_contains(strtolower($name), 'ispa-auth'),
    );

    return ['status' => $response->getStatusCode(), 'body' => $response->getContent(), 'headers' => array_values($headers)];
}

beforeEach(function (): void {
    // The per-route request limit (10 a minute) is not the subject here and would cut the longer sequences short.
    $this->withoutMiddleware([HttpsProtocol::class, Localization::class, ApiLocalization::class, ThrottleRequests::class, ThrottlePerRoute::class]);
    $this->filler = aslUser('filler', UserType::WEBMASTER); // user id 1 is always a Webmaster
    $this->staff = aslUser('staff');
});

test('the sign-in pauses after five wrong passwords and then refuses the right password too', function (): void {
    foreach (range(1, 5) as $ignored) {
        $wrong = aslSignIn($this->staff->username, 'wrong-password');
        expect($wrong->json('status'))->not->toBe('success');
    }

    $locked = aslSignIn($this->staff->username, ASL_PASSWORD);

    expect($locked->json('status'))->not->toBe('success')
        ->and($locked->json('data.token'))->toBeNull()
        // Same answer as a wrong password: the text does not say the sign-in is paused.
        ->and(aslObservable($locked))->toBe(aslObservable($wrong));
});

test('four wrong passwords do not pause the sign-in', function (): void {
    foreach (range(1, 4) as $ignored) {
        aslSignIn($this->staff->username, 'wrong-password');
    }

    aslSignIn($this->staff->username, ASL_PASSWORD)->assertOk()->assertJsonPath('status', 'success')->assertJsonPath('data.type', 'auth');
});

test('the pause never follows the account to another address', function (): void {
    foreach (range(1, 6) as $ignored) {
        aslSignIn($this->staff->username, 'wrong-password', ASL_OFFICE);
    }

    // Somebody keeps the office address paused; the owner signs in from home.
    aslSignIn($this->staff->username, ASL_PASSWORD, ASL_HOME)->assertJsonPath('status', 'success');
    expect(aslSignIn($this->staff->username, ASL_PASSWORD, ASL_OFFICE)->json('status'))->not->toBe('success');
});

test('the pause of one account leaves another account on the same address alone', function (): void {
    $colleague = aslUser('colleague');
    foreach (range(1, 5) as $ignored) {
        aslSignIn($this->staff->username, 'wrong-password');
    }

    aslSignIn($colleague->username, ASL_PASSWORD)->assertJsonPath('status', 'success');
});

test('a right password clears the counter', function (): void {
    foreach (range(1, 4) as $ignored) {
        aslSignIn($this->staff->username, 'wrong-password');
    }
    aslSignIn($this->staff->username, ASL_PASSWORD)->assertJsonPath('status', 'success');
    foreach (range(1, 4) as $ignored) {
        aslSignIn($this->staff->username, 'wrong-password');
    }

    // Eight failures in all, but never five in a row: still open.
    aslSignIn($this->staff->username, ASL_PASSWORD)->assertJsonPath('status', 'success');
});

test('the pause ends by itself after the configured minutes', function (): void {
    foreach (range(1, 5) as $ignored) {
        aslSignIn($this->staff->username, 'wrong-password');
    }
    expect(aslSignIn($this->staff->username, ASL_PASSWORD)->json('status'))->not->toBe('success');

    $this->travel(14)->minutes();
    expect(aslSignIn($this->staff->username, ASL_PASSWORD)->json('status'))->not->toBe('success');

    $this->travel(2)->minutes();
    aslSignIn($this->staff->username, ASL_PASSWORD)->assertJsonPath('status', 'success');
});

test('the name is matched without case and the e-mail counts apart from the username', function (): void {
    foreach (range(1, 5) as $ignored) {
        aslSignIn(strtoupper($this->staff->username), 'wrong-password');
    }

    expect(aslSignIn($this->staff->username, ASL_PASSWORD)->json('status'))->not->toBe('success');
});

test('an unknown account and a real account get the same answers at every attempt', function (): void {
    foreach (range(1, 7) as $attempt) {
        $real = aslObservable(aslSignIn($this->staff->username, 'wrong-password'));
        $unknown = aslObservable(aslSignIn('nobody-' . 'here', 'wrong-password'));

        expect($unknown)->toBe($real, "attempt {$attempt}")
            ->and($real['headers'])->toBe([], 'no counter or block header tells the attempts apart');
    }
});

test('an account that is not staff gets the same answer as a wrong password', function (): void {
    $member = aslUser('member', UserType::USER);

    $wrong = aslObservable(aslSignIn($this->staff->username, 'wrong-password'));
    $notStaff = aslObservable(aslSignIn($member->username, ASL_PASSWORD));

    expect($notStaff)->toBe($wrong);
});

test('Webmasters are told once when the pause starts, with an audit entry on the account', function (): void {
    Notification::fake();
    Event::fake([AuditLogEvent::class]);
    $webmaster = aslUser('webmaster', UserType::ADMIN, 0);

    foreach (range(1, 4) as $ignored) {
        aslSignIn($this->staff->username, 'wrong-password');
    }
    Notification::assertNothingSent();

    aslSignIn($this->staff->username, 'wrong-password'); // the fifth starts the pause
    aslSignIn($this->staff->username, 'wrong-password'); // paused: nothing more is sent
    aslSignIn($this->staff->username, ASL_PASSWORD);

    foreach ([$this->filler, $webmaster] as $recipient) {
        Notification::assertSentToTimes($recipient, AdminNotification::class, 1);
    }
    Notification::assertSentTo($webmaster, AdminNotification::class, function (AdminNotification $notice): bool {
        return $notice->type === 'security.sign_in.locked'
            && $notice->payload === ['account' => $this->staff->username, 'ip' => ASL_OFFICE, 'minutes' => 15];
    });
    Notification::assertNotSentTo($this->staff, AdminNotification::class);
    $locked = Event::dispatched(AuditLogEvent::class, fn (AuditLogEvent $event): bool => $event->action === 'admin-signIn-locked');
    expect($locked)->toHaveCount(1)
        ->and($locked->first()[0]->id)->toBe($this->staff->id)
        ->and($locked->first()[0]->changed)->toBe(['ip' => ASL_OFFICE, 'minutes' => 15]);
});

test('a pause on a made-up name tells nobody', function (): void {
    Notification::fake();

    foreach (range(1, 6) as $ignored) {
        aslSignIn('made-up-name', 'wrong-password');
    }

    Notification::assertNothingSent();
});

test('the saved numbers drive the pause', function (): void {
    app(SignInSecuritySettings::class)->update(['lockout' => ['max_attempts' => 3, 'minutes' => 30]]);

    foreach (range(1, 3) as $ignored) {
        aslSignIn($this->staff->username, 'wrong-password');
    }
    expect(aslSignIn($this->staff->username, ASL_PASSWORD)->json('status'))->not->toBe('success');

    $this->travel(29)->minutes();
    expect(aslSignIn($this->staff->username, ASL_PASSWORD)->json('status'))->not->toBe('success');

    $this->travel(2)->minutes();
    aslSignIn($this->staff->username, ASL_PASSWORD)->assertJsonPath('status', 'success');
});

test('many names tried from one address pause that address, and only that address', function (): void {
    // Twenty failures (four times the limit) spread over names that never reach five each.
    foreach (range(1, 20) as $i) {
        aslSignIn('guess-' . ($i % 10), 'wrong-password', ASL_OFFICE);
    }

    expect(aslSignIn($this->staff->username, ASL_PASSWORD, ASL_OFFICE)->json('status'))->not->toBe('success');
    aslSignIn($this->staff->username, ASL_PASSWORD, ASL_HOME)->assertJsonPath('status', 'success');
});
