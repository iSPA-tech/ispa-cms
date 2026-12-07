<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

namespace Cms\Core\Services\Security;

use Cms\Core\Facades\CMSLogger;
use Cms\Core\Support\IpAllowList;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The admin address list: when a Webmaster turned it on, the admin API and the admin sign-in answer only requests
 * whose address is on the list. Off by default.
 *
 * The address is `$request->ip()`, which is what the application's trusted-proxy setup yields
 * (`App\Http\Middleware\TrustProxies` trusts the loopback addresses only). A forwarding header sent by any other peer
 * is ignored, so a visitor cannot name an allowed address in `X-Forwarded-For`. A site behind a CDN or a load
 * balancer must hand the real visitor address to PHP at the web server (nginx `set_real_ip_from` + `real_ip_header`
 * for the proxy ranges), else every request shows the proxy address: see
 * `cms/Core/guidelines/sign-in-security.md`.
 *
 * Two ways out of a wrong list, both outside the admin: `ADMIN_IP_ALLOW_LIST_DISABLED=true` in `.env` and
 * `php artisan cms:admin-ip-allow-list-clear`.
 *
 * @package Cms\Core\Services\Security
 */
class AdminIpGate
{
    public const ERROR_CODE = 'ADMIN_IP_NOT_ALLOWED';

    /**
     * @param SignInSecuritySettings $settings Sign-in security settings.
     */
    public function __construct(private readonly SignInSecuritySettings $settings)
    {
    }

    /**
     * Whether the env switch turns the check off.
     *
     * @return bool
     */
    public function disabledByEnv(): bool
    {
        return (bool) config('core.sign_in_security.ip_allow_list_disabled', false);
    }

    /**
     * Whether the check runs for requests right now.
     *
     * @return bool
     */
    public function active(): bool
    {
        return ! $this->disabledByEnv() && $this->settings->ipAllowListEnabled();
    }

    /**
     * Whether the request may reach the admin.
     *
     * @param Request $request Incoming request.
     * @return bool
     */
    public function allows(Request $request): bool
    {
        return ! $this->active() || IpAllowList::contains($this->settings->ipAllowList(), $request->ip());
    }

    /**
     * The 403 answer for a request the list refuses, or null when the request may pass. The refusal is written to the
     * application log and sent to the alert channel, at most once per address within the configured minutes.
     *
     * @param Request $request Incoming request.
     * @return Response|null
     */
    public function refusal(Request $request): ?Response
    {
        if ($this->allows($request)) {
            return null;
        }

        $this->log($request);

        return ires()
            ->forbidden(__('mgs.auth.ip-not-allowed', ['ip' => (string) $request->ip()]))
            ->errorCode(self::ERROR_CODE)
            ->toResponse($request);
    }

    /**
     * One log line per refused address and time window.
     *
     * @param Request $request Refused request.
     * @return void
     */
    private function log(Request $request): void
    {
        try {
            $minutes = max(1, (int) config('core.sign_in_security.denied_log_minutes', 10));
            RateLimiter::attempt(
                'admin-ip-denied-log:' . hash('sha256', (string) $request->ip()),
                1,
                static function () use ($request): void {
                    $entry = [
                        'message' => 'Admin request refused: address is not on the admin address list',
                        'type' => 'security.admin_ip.denied',
                        'ip' => (string) $request->ip(),
                        'path' => $request->path(),
                    ];
                    // The application log always has the line; the alert channel may not be set up on a site.
                    Log::warning($entry['message'], ['type' => $entry['type'], 'ip' => $entry['ip'], 'path' => $entry['path']]);
                    CMSLogger::warning($entry);
                },
                $minutes * 60,
            );
        } catch (Throwable) {
            // Logging must never turn a refusal into an error page.
        }
    }
}
