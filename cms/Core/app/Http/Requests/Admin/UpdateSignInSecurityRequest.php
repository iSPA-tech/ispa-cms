<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

namespace Cms\Core\Http\Requests\Admin;

use Cms\Core\Services\Security\SignInSecuritySettings;
use Cms\Core\Support\IpAllowList;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A change of the sign-in security settings. Every key is optional, so a partial change is possible; numbers outside
 * the limits are a 422 (the controller names entries that are not an address or a range). Authorization is the
 * `admin.webmaster` route middleware.
 *
 * `ip_allow_list.entries` accepts a list, or one text with one address per line (commas and spaces also separate).
 *
 * @package Cms\Core\Http\Requests\Admin
 */
class UpdateSignInSecurityRequest extends FormRequest
{
    /**
     * Access is enforced by route middleware.
     *
     * @return bool
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Turn the address text into a clean list before validation.
     *
     * @return void
     */
    protected function prepareForValidation(): void
    {
        $list = $this->input('ip_allow_list');
        if (is_array($list) && array_key_exists('entries', $list) && (is_array($list['entries']) || is_string($list['entries']) || $list['entries'] === null)) {
            $list['entries'] = IpAllowList::normalize($list['entries']);
            $this->merge(['ip_allow_list' => $list]);
        }
    }

    /**
     * Validation rules.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'password' => ['sometimes', 'array'],
            'password.min_length' => ['sometimes', 'integer', 'min:' . SignInSecuritySettings::MIN_PASSWORD_LENGTH, 'max:' . SignInSecuritySettings::MAX_PASSWORD_LENGTH],
            'password.mixed_case' => ['sometimes', 'boolean'],
            'password.numbers' => ['sometimes', 'boolean'],
            'password.symbols' => ['sometimes', 'boolean'],
            'lockout' => ['sometimes', 'array'],
            'lockout.max_attempts' => ['sometimes', 'integer', 'min:' . SignInSecuritySettings::MIN_ATTEMPTS, 'max:' . SignInSecuritySettings::MAX_ATTEMPTS],
            'lockout.minutes' => ['sometimes', 'integer', 'min:' . SignInSecuritySettings::MIN_LOCK_MINUTES, 'max:' . SignInSecuritySettings::MAX_LOCK_MINUTES],
            'ip_allow_list' => ['sometimes', 'array'],
            'ip_allow_list.enabled' => ['sometimes', 'boolean'],
            'ip_allow_list.entries' => ['sometimes', 'array', 'max:' . IpAllowList::MAX_ENTRIES],
            'ip_allow_list.entries.*' => ['string', 'max:64'],
        ];
    }

    /**
     * The change with typed values: integers and booleans as such, entries as a clean list.
     *
     * @return array<string, mixed>
     */
    public function changes(): array
    {
        $data = $this->validated();
        $out = [];

        foreach (['min_length' => 'int', 'mixed_case' => 'bool', 'numbers' => 'bool', 'symbols' => 'bool'] as $key => $type) {
            if (array_key_exists($key, (array) ($data['password'] ?? []))) {
                $out['password'][$key] = $type === 'int' ? (int) $data['password'][$key] : $this->boolean('password.' . $key);
            }
        }
        foreach (['max_attempts', 'minutes'] as $key) {
            if (array_key_exists($key, (array) ($data['lockout'] ?? []))) {
                $out['lockout'][$key] = (int) $data['lockout'][$key];
            }
        }
        if (array_key_exists('enabled', (array) ($data['ip_allow_list'] ?? []))) {
            $out['ip_allow_list']['enabled'] = $this->boolean('ip_allow_list.enabled');
        }
        if (array_key_exists('entries', (array) ($data['ip_allow_list'] ?? []))) {
            $out['ip_allow_list']['entries'] = IpAllowList::normalize((array) $data['ip_allow_list']['entries']);
        }

        return $out;
    }
}
