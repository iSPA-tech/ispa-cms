<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

namespace Cms\Core\Services\Security;

use Cms\Core\Models\Setting;
use Cms\Core\Support\IpAllowList;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Throwable;

/**
 * Sign-in security settings of admin staff: the password rule, the sign-in lockout numbers and the admin address
 * list. One setting row (`security.sign_in`, a JSON object), same storage as {@see TokenSettings}.
 *
 * Defaults keep a site working as before it had these settings: passwords of at least 8 characters with no character
 * class required, 5 failed sign-ins pause the sign-in for 15 minutes, the address list is off. Stored values outside
 * the limits fall back to the default, so a damaged row can never loosen the password rule below 6 characters or turn
 * the address list on with entries nobody saved.
 *
 * @package Cms\Core\Services\Security
 */
class SignInSecuritySettings
{
    public const SETTING_KEY = 'security.sign_in';

    public const CACHE_KEY = 'security:sign_in_settings';

    public const MIN_PASSWORD_LENGTH = 6;
    public const MAX_PASSWORD_LENGTH = 64;
    public const DEFAULT_PASSWORD_LENGTH = 8;

    public const MIN_ATTEMPTS = 3;
    public const MAX_ATTEMPTS = 20;
    public const DEFAULT_ATTEMPTS = 5;

    public const MIN_LOCK_MINUTES = 1;
    public const MAX_LOCK_MINUTES = 1440;
    public const DEFAULT_LOCK_MINUTES = 15;

    /** @var array<string, mixed>|null */
    private ?array $loaded = null;

    /**
     * Settings of a site that never saved any.
     *
     * @return array{password: array{min_length: int, mixed_case: bool, numbers: bool, symbols: bool}, lockout: array{max_attempts: int, minutes: int}, ip_allow_list: array{enabled: bool, entries: list<string>}}
     */
    public static function defaults(): array
    {
        return [
            'password' => [
                'min_length' => self::DEFAULT_PASSWORD_LENGTH,
                'mixed_case' => false,
                'numbers' => false,
                'symbols' => false,
            ],
            'lockout' => [
                'max_attempts' => self::DEFAULT_ATTEMPTS,
                'minutes' => self::DEFAULT_LOCK_MINUTES,
            ],
            'ip_allow_list' => [
                'enabled' => false,
                'entries' => [],
            ],
        ];
    }

    /**
     * The normalized settings. Read once per instance through a short-lived cache snapshot (the address gate asks on
     * every admin request).
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        if ($this->loaded === null) {
            $this->loaded = $this->normalize($this->readSnapshot());
        }

        return $this->loaded;
    }

    /**
     * The validation rule of a staff password, as registered through `Password::defaults()`.
     *
     * @return Password
     */
    public function passwordRule(): Password
    {
        $password = $this->all()['password'];
        $rule = Password::min($password['min_length']);
        if ($password['mixed_case']) {
            $rule->mixedCase();
        }
        if ($password['numbers']) {
            $rule->numbers();
        }
        if ($password['symbols']) {
            $rule->symbols();
        }

        return $rule;
    }

    /**
     * A random password that passes the current rule (for "set a password automatically").
     *
     * @return string
     */
    public function generatePassword(): string
    {
        $password = $this->all()['password'];
        $length = max(12, $password['min_length']);

        // Letters and numbers always; symbols only when the rule asks for one. Str::password promises a letter, not one of
        // each case: now and then a password had only small or only capital letters, and the rule for mixed case refused it.
        do {
            $generated = Str::password($length, true, true, $password['symbols'], false);
        } while (! preg_match('/[a-z]/', $generated) || ! preg_match('/[A-Z]/', $generated));

        return $generated;
    }

    /**
     * Failed sign-ins allowed for one account from one address before the sign-in pauses.
     *
     * @return int
     */
    public function maxAttempts(): int
    {
        return $this->all()['lockout']['max_attempts'];
    }

    /**
     * Minutes the failures are counted for and the pause lasts.
     *
     * @return int
     */
    public function lockMinutes(): int
    {
        return $this->all()['lockout']['minutes'];
    }

    /**
     * Whether the saved setting turns the admin address list on (the env switch is checked by the gate).
     *
     * @return bool
     */
    public function ipAllowListEnabled(): bool
    {
        return $this->all()['ip_allow_list']['enabled'];
    }

    /**
     * The saved address list.
     *
     * @return list<string>
     */
    public function ipAllowList(): array
    {
        return $this->all()['ip_allow_list']['entries'];
    }

    /**
     * Save a partial change and return the names of the values that changed (`password.min_length`, ...).
     *
     * @param array<string, mixed> $changes Validated change: any of `password`, `lockout`, `ip_allow_list`.
     * @return list<string>
     */
    public function update(array $changes): array
    {
        $before = $this->normalize($this->readStored());
        $after = $this->normalize($this->merge($before, $changes));
        $changed = $this->diffKeys($before, $after);

        $this->write($after);

        return $changed;
    }

    /**
     * Turn the address list off and empty it (the artisan way out). Returns how many entries were removed.
     *
     * @return int
     */
    public function clearIpAllowList(): int
    {
        $current = $this->normalize($this->readStored());
        $removed = count($current['ip_allow_list']['entries']);
        $current['ip_allow_list'] = ['enabled' => false, 'entries' => []];

        $this->write($current);

        return $removed;
    }

    /**
     * The settings a change would give, without saving (the controller checks the result before it saves).
     *
     * @param array<string, mixed> $changes Validated change.
     * @return array<string, mixed>
     */
    public function preview(array $changes): array
    {
        return $this->normalize($this->merge($this->normalize($this->readStored()), $changes));
    }

    /**
     * Keep only known keys with values inside the limits; anything else becomes the default.
     *
     * @param array<string, mixed> $raw Stored or candidate settings.
     * @return array<string, mixed>
     */
    public function normalize(array $raw): array
    {
        $out = self::defaults();

        $length = $raw['password']['min_length'] ?? null;
        if (is_int($length) && $length >= self::MIN_PASSWORD_LENGTH && $length <= self::MAX_PASSWORD_LENGTH) {
            $out['password']['min_length'] = $length;
        }
        foreach (['mixed_case', 'numbers', 'symbols'] as $flag) {
            if (is_bool($raw['password'][$flag] ?? null)) {
                $out['password'][$flag] = $raw['password'][$flag];
            }
        }

        $attempts = $raw['lockout']['max_attempts'] ?? null;
        if (is_int($attempts) && $attempts >= self::MIN_ATTEMPTS && $attempts <= self::MAX_ATTEMPTS) {
            $out['lockout']['max_attempts'] = $attempts;
        }
        $minutes = $raw['lockout']['minutes'] ?? null;
        if (is_int($minutes) && $minutes >= self::MIN_LOCK_MINUTES && $minutes <= self::MAX_LOCK_MINUTES) {
            $out['lockout']['minutes'] = $minutes;
        }

        $entries = $raw['ip_allow_list']['entries'] ?? null;
        if (is_array($entries)) {
            $clean = array_values(array_filter(IpAllowList::normalize($entries), IpAllowList::isValid(...)));
            $out['ip_allow_list']['entries'] = array_slice($clean, 0, IpAllowList::MAX_ENTRIES);
        }
        // The list is on only with at least one usable entry: an empty list would refuse every address.
        $out['ip_allow_list']['enabled'] = ($raw['ip_allow_list']['enabled'] ?? null) === true
            && $out['ip_allow_list']['entries'] !== [];

        return $out;
    }

    /**
     * Lay a partial change over the current settings.
     *
     * @param array<string, mixed> $base Current settings.
     * @param array<string, mixed> $changes Partial change.
     * @return array<string, mixed>
     */
    private function merge(array $base, array $changes): array
    {
        foreach (['password', 'lockout', 'ip_allow_list'] as $group) {
            foreach ((array) ($changes[$group] ?? []) as $key => $value) {
                $base[$group][$key] = $value;
            }
        }

        return $base;
    }

    /**
     * Names of the values that differ.
     *
     * @param array<string, mixed> $before Settings before.
     * @param array<string, mixed> $after Settings after.
     * @return list<string>
     */
    private function diffKeys(array $before, array $after): array
    {
        $changed = [];
        foreach ($after as $group => $values) {
            foreach ($values as $key => $value) {
                if (($before[$group][$key] ?? null) !== $value) {
                    $changed[] = $group . '.' . $key;
                }
            }
        }

        return $changed;
    }

    /**
     * Store the settings row and drop the snapshot.
     *
     * @param array<string, mixed> $settings Normalized settings.
     * @return void
     */
    private function write(array $settings): void
    {
        $setting = Setting::withTrashed()->where('setting_key', self::SETTING_KEY)->first() ?? new Setting();
        if ($setting->trashed()) {
            $setting->restore();
        }
        $setting->fill([
            'setting_key' => self::SETTING_KEY,
            'type' => 'textarea',
            'group_name' => 'security',
            'name' => 'sign_in',
            'input_setting' => ['isPublic' => false, 'isEnv' => false, 'title' => 'Sign-in security'],
            'value' => json_encode($settings, JSON_THROW_ON_ERROR),
        ])->save();

        $this->loaded = $settings;
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * The stored settings through the cache snapshot. A cache failure reads the row directly.
     *
     * @return array<string, mixed>
     */
    private function readSnapshot(): array
    {
        $seconds = max(0, (int) config('core.sign_in_security.settings_cache_seconds', 60));
        if ($seconds === 0) {
            return $this->readStored();
        }

        try {
            // Only a row that was really read is kept: a failed read is never remembered.
            $cached = Cache::remember(self::CACHE_KEY, $seconds, fn (): array => $this->fetch());

            return is_array($cached) ? $cached : $this->readStored();
        } catch (Throwable) {
            return $this->readStored();
        }
    }

    /**
     * The stored row, decoded; an unreadable row gives the defaults.
     *
     * @return array<string, mixed>
     */
    private function readStored(): array
    {
        try {
            return $this->fetch();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Read and decode the stored row (empty when the site never saved one). Throws when the database cannot be read.
     *
     * @return array<string, mixed>
     */
    private function fetch(): array
    {
        // Read through the model: private rows are encrypted at rest and the cast decrypts them.
        $value = Setting::query()->where('setting_key', self::SETTING_KEY)->first()?->value;
        $decoded = is_array($value) ? $value : (is_string($value) ? json_decode($value, true) : null);

        return is_array($decoded) ? $decoded : [];
    }
}
