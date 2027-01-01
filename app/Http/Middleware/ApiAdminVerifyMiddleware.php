<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\TokenGate;
use Closure;
use Cms\Core\Services\Security\AdminIpGate;
use Cms\Core\Services\Security\TokenAudience;
use Cms\Core\Services\Workflow\PreAction\PreActionGate;
use Illuminate\Http\Request;
use App\Constants\UserType;

/**
 * The admin gate (alias `api.admin`): only Webmaster and Admin accounts pass, and the bearer token must also
 * pass the shared {@see TokenGate}: issued for the admin audience (or the audiences named as parameters, as in
 * `api.admin:admin,service` on the v3 admin routes), owner active, not idle, not expired; refused in `enforce`, counted in
 * `log`, ignored in `off`. A browser session (no bearer token, as the crawler web pages use) still passes on the account
 * type alone. An expired token is refused in every mode (resolver fix), and so is any credential of an account that is not
 * active: a locked staff account never opens the admin, whatever the token gate mode.
 *
 * A staff request that passed all of that is then held to the admin address list when a Webmaster turned it on
 * ({@see AdminIpGate}, off by default): 403 `ADMIN_IP_NOT_ALLOWED` from an address that is not on the list. Tokens of
 * the `service` audience are the credentials of site back ends, not staff sign-ins, and are not held to that list.
 *
 * Last, a request that may write arms the workflow checks that run before a record is saved or deleted
 * ({@see PreActionGate}) for the length of the request: they apply to what this staff member saves here, never to
 * service tokens, jobs, commands or the public site.
 */
class ApiAdminVerifyMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param Request $request
     * @param Closure(Request): mixed $next
     * @param string ...$audiences Token audiences the route accepts; default `admin`.
     *
     * @return mixed
     */
    public function handle(Request $request, Closure $next, string ...$audiences): mixed
    {
        $audiences = $audiences === [] ? [TokenAudience::ADMIN] : $audiences;
        $decision = app(TokenGate::class)->forRequest($request, [...$audiences, TokenGate::SESSION], 'api.admin');
        $user = $decision['owner'];

        if ($user) {
            $request->setUserResolver(static fn () => $user);
        }

        $userType = (int) ($user?->type ?? -1);

        if (!$user instanceof User || !in_array($userType, [UserType::WEBMASTER, UserType::ADMIN], true)) {
            return ires()
                ->unauthorized(__('mgs.no.permission'));
        }

        // A token issued for another audience (for example a staff member's mobile `account` token) never opens the admin
        // API, whatever the token gate mode: that is what lets staff accounts sign in to the apps.
        $tokenAudience = $decision['token']?->getAttribute('audience');
        if (is_string($tokenAudience) && $tokenAudience !== '' && ! in_array($tokenAudience, $audiences, true)) {
            return ires()
                ->unauthorized(__('mgs.no.permission'))
                ->errorCode(TokenGate::errorCode(TokenGate::REASON_AUDIENCE));
        }

        if ($decision['outcome'] === TokenGate::DENY) {
            return ires()
                ->unauthorized(__('mgs.no.permission'))
                ->errorCode(TokenGate::errorCode($decision['reason']));
        }

        // The token gate only logs an inactive owner in its default mode; the admin refuses it in every mode.
        if (! TokenGate::ownerIsActive($user)) {
            return ires()
                ->unauthorized(__('mgs.no.permission'))
                ->errorCode(TokenGate::errorCode(TokenGate::REASON_INACTIVE_OWNER));
        }

        if ($tokenAudience !== TokenAudience::SERVICE && ($refusal = app(AdminIpGate::class)->refusal($request)) !== null) {
            return $refusal;
        }

        // Checks that run before a record is saved or deleted apply to this staff member's writes only: armed here,
        // after every refusal above, and disarmed when the request ends (PreActionGate; nothing happens while no such
        // workflow is published).
        PreActionGate::enter($request, $user, is_string($tokenAudience) ? $tokenAudience : null);
        try {
            return $next($request);
        } finally {
            PreActionGate::leave();
        }
    }
}
