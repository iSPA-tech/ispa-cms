<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

namespace Cms\Core\Services\Security;

use App\Constants\UserType;
use App\Models\User;
use Cms\Core\Events\AuditLogEvent;
use Cms\Core\Facades\CMSLogger;
use Cms\Core\Models\Role;
use Cms\Core\Notifications\AdminNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Pause of the admin password sign-in after repeated failures. No table: counters live in the framework rate limiter.
 *
 * The counter belongs to the pair "name typed + address of the request", never to the account alone, so failures from
 * one place cannot keep a staff member out who signs in from another place. It is counted for every name, whether an
 * account exists or not, so the answers for a real and an unknown account are the same at every attempt.
 *
 * A second, wider counter per address (four times the limit) covers many names tried from one address. It replaces
 * the older address-only counter of five failures, which paused everybody behind one office address.
 *
 * The numbers come from {@see SignInSecuritySettings}: failures allowed and minutes of the pause.
 *
 * @package Cms\Core\Services\Security
 */
class AdminSignInLockout
{
    private const PREFIX = 'admin-sign-in:';

    /** The address-wide limit is this many times the per-pair limit. */
    public const ADDRESS_FACTOR = 4;

    /**
     * @param SignInSecuritySettings $settings Sign-in security settings.
     */
    public function __construct(private readonly SignInSecuritySettings $settings)
    {
    }

    /**
     * Whether the sign-in for this name from this address is paused. A paused sign-in is refused before the password
     * is looked at.
     *
     * @param string $username Name or e-mail as typed.
     * @param string|null $ip Address of the request.
     * @return bool
     */
    public function isLocked(string $username, ?string $ip): bool
    {
        return RateLimiter::tooManyAttempts($this->key('lock', $username, $ip), 1)
            || RateLimiter::tooManyAttempts($this->addressKey($ip), $this->settings->maxAttempts() * self::ADDRESS_FACTOR);
    }

    /**
     * Count one failed sign-in. When it reaches the limit the pause starts; the call that starts it writes the audit
     * entry and tells the Webmasters (only when the name belongs to a staff account, so made-up names tell nobody).
     *
     * @param string $username Name or e-mail as typed.
     * @param string|null $ip Address of the request.
     * @param User|null $account The staff account the name belongs to, when there is one.
     * @return bool True when this failure started the pause.
     */
    public function recordFailure(string $username, ?string $ip, ?User $account = null): bool
    {
        $seconds = $this->settings->lockMinutes() * 60;
        $failKey = $this->key('fail', $username, $ip);

        RateLimiter::hit($this->addressKey($ip), $seconds);
        if (RateLimiter::hit($failKey, $seconds) < $this->settings->maxAttempts()) {
            return false;
        }

        RateLimiter::clear($failKey);
        // The first request to place the lock is the one that started it; requests racing it see a higher count.
        if (RateLimiter::hit($this->key('lock', $username, $ip), $seconds) !== 1) {
            return false;
        }

        if ($account instanceof User && in_array($account->type, [UserType::WEBMASTER, UserType::ADMIN], true)) {
            $this->announce($account, $ip);
        }

        return true;
    }

    /**
     * The password was right: forget the failures of this name from this address. The address-wide counter runs out
     * by itself, so one working account cannot reset it for other names.
     *
     * @param string $username Name or e-mail as typed.
     * @param string|null $ip Address of the request.
     * @return void
     */
    public function clear(string $username, ?string $ip): void
    {
        RateLimiter::clear($this->key('fail', $username, $ip));
        RateLimiter::clear($this->key('lock', $username, $ip));
    }

    /**
     * Audit entry on the account and one in-app notice to every Webmaster. A delivery failure never undoes the pause.
     *
     * @param User $account Staff account whose sign-in is paused.
     * @param string|null $ip Address the failures came from.
     * @return void
     */
    private function announce(User $account, ?string $ip): void
    {
        $minutes = $this->settings->lockMinutes();

        try {
            event(new AuditLogEvent('admin-signIn-locked', ['ip' => (string) $ip, 'minutes' => $minutes], User::class, $account->id, 'fa fa-lock', 'danger'));

            $payload = ['account' => (string) ($account->username ?: $account->email), 'ip' => (string) $ip, 'minutes' => $minutes];
            foreach ($this->webmasters() as $webmaster) {
                $webmaster->notify(new AdminNotification('security.sign_in.locked', $payload));
            }
        } catch (Throwable) {
            CMSLogger::warning(['message' => 'Sign-in pause notice not delivered', 'type' => 'security.sign_in.locked']);
        }
    }

    /**
     * Every Webmaster: user id 1 and the holders of a role of level 0 (the rule of `User::isWebmaster()`).
     *
     * @return iterable<User>
     */
    private function webmasters(): iterable
    {
        $roleIds = Role::query()->get(['id', 'custom'])
            ->filter(static fn (Role $role): bool => (int) data_get($role->custom, 'level', 99) === 0)
            ->pluck('id')->all();
        $ids = $roleIds === [] ? [] : DB::table('role_user')->whereIn('role_id', $roleIds)->pluck('user_id')->all();
        $ids[] = 1;

        return User::query()->whereIn('id', array_unique($ids))->limit(50)->get();
    }

    /**
     * Limiter key of one counter of the pair: a keyed hash, so neither the name nor the address sits in the cache.
     *
     * @param string $kind `fail` or `lock`.
     * @param string $username Name or e-mail as typed.
     * @param string|null $ip Address of the request.
     * @return string
     */
    private function key(string $kind, string $username, ?string $ip): string
    {
        return self::PREFIX . $kind . ':' . hash_hmac('sha256', mb_strtolower(trim($username)) . '|' . $ip, (string) config('app.key'));
    }

    /**
     * Limiter key of the address-wide counter.
     *
     * @param string|null $ip Address of the request.
     * @return string
     */
    private function addressKey(?string $ip): string
    {
        return self::PREFIX . 'address:' . hash_hmac('sha256', (string) $ip, (string) config('app.key'));
    }
}
