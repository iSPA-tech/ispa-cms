<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

namespace Cms\Core\Http\Controllers\V2\Admin;

use Cms\Core\Events\AuditLogEvent;
use Cms\Core\Http\Controllers\AdminController;
use Cms\Core\Http\Requests\Admin\UpdateSignInSecurityRequest;
use Cms\Core\Models\Setting;
use Cms\Core\Services\Security\AdminIpGate;
use Cms\Core\Services\Security\AdminSignInLockout;
use Cms\Core\Services\Security\SignInSecuritySettings;
use Cms\Core\Support\IpAllowList;
use Illuminate\Http\Request;

/**
 * Webmaster-only admin API of the sign-in security settings (Settings > Sign-in security): the staff password rule,
 * the sign-in pause after failures and the admin address list. Access is enforced by the `admin.webmaster` route
 * middleware.
 *
 * A change that would turn the address list on (or keep it on) without the address of the person saving it is refused,
 * so nobody closes the admin on themselves from the admin.
 *
 * @package Cms\Core\Http\Controllers\V2\Admin
 */
class SecuritySignInSettingsController extends AdminController
{
    /**
     * @param SignInSecuritySettings $settings Settings store.
     * @param AdminIpGate $gate Admin address gate.
     */
    public function __construct(
        private readonly SignInSecuritySettings $settings,
        private readonly AdminIpGate $gate,
    ) {
        parent::__construct();
    }

    /**
     * Show the settings, their limits, the address of this request and whether the env switch is on.
     *
     * @param Request $request Admin request.
     * @return mixed Admin API response.
     */
    public function show(Request $request): mixed
    {
        return ires()->data($this->payload($request));
    }

    /**
     * Save a partial change.
     *
     * @param UpdateSignInSecurityRequest $request Validated change.
     * @return mixed Admin API response with the saved settings.
     */
    public function update(UpdateSignInSecurityRequest $request): mixed
    {
        $changes = $request->changes();

        $invalid = IpAllowList::validate($changes['ip_allow_list']['entries'] ?? []);
        if ($invalid !== []) {
            return ires()->error()->code(422)->errorCode('IP_ALLOW_LIST_INVALID')
                ->data(['invalid' => array_slice($invalid, 0, 10)])
                ->message('Some lines are not an address or a range.');
        }
        // Read the row itself, not the gate's snapshot: the check below must see what is saved right now.
        $current = $this->settings->preview([]);
        $candidate = $this->settings->preview($changes);

        $wantsList = (bool) ($changes['ip_allow_list']['enabled'] ?? $current['ip_allow_list']['enabled']);
        if ($wantsList) {
            if ($candidate['ip_allow_list']['entries'] === []) {
                return ires()->error()->code(422)->errorCode('IP_ALLOW_LIST_EMPTY')
                    ->message('Add at least one address before turning the list on.');
            }
            if (! IpAllowList::contains($candidate['ip_allow_list']['entries'], $request->ip())) {
                return ires()->error()->code(422)->errorCode('CURRENT_IP_NOT_IN_LIST')
                    ->data(['current_ip' => (string) $request->ip()])
                    ->message('The list does not contain the address you are using now, so saving it would close the admin on you.');
            }
        }

        $changed = $this->settings->update($changes);
        if ($changed !== []) {
            event(new AuditLogEvent(
                'security.sign_in_settings.updated',
                ['changed' => $changed],
                Setting::class,
                (int) Setting::query()->where('setting_key', SignInSecuritySettings::SETTING_KEY)->value('id'),
                'fa fa-shield',
                'warning',
            ));
        }

        return ires()->data($this->payload($request) + ['changed' => $changed]);
    }

    /**
     * Payload shared by show and update.
     *
     * @param Request $request Admin request.
     * @return array<string, mixed>
     */
    private function payload(Request $request): array
    {
        return [
            'settings' => $this->settings->all(),
            'limits' => [
                'password_min_length' => ['min' => SignInSecuritySettings::MIN_PASSWORD_LENGTH, 'max' => SignInSecuritySettings::MAX_PASSWORD_LENGTH],
                'lockout_max_attempts' => ['min' => SignInSecuritySettings::MIN_ATTEMPTS, 'max' => SignInSecuritySettings::MAX_ATTEMPTS],
                'lockout_minutes' => ['min' => SignInSecuritySettings::MIN_LOCK_MINUTES, 'max' => SignInSecuritySettings::MAX_LOCK_MINUTES],
                'ip_allow_list_entries' => IpAllowList::MAX_ENTRIES,
            ],
            'address_wide_attempts' => $this->settings->maxAttempts() * AdminSignInLockout::ADDRESS_FACTOR,
            'current_ip' => (string) $request->ip(),
            'ip_allow_list_disabled_by_env' => $this->gate->disabledByEnv(),
        ];
    }
}
