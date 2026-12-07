<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

namespace Cms\Core\Http\Middleware;

use Closure;
use Cms\Core\Services\Security\AdminIpGate;
use Illuminate\Http\Request;

/**
 * Admin address list on the routes that run before a sign-in exists (`v2/admin/auth/*`: password and passkey sign-in,
 * second-factor steps, password reset). Signed-in admin requests are checked inside the `api.admin` gate.
 *
 * @package Cms\Core\Http\Middleware
 */
class EnforceAdminIpAllowList
{
    /**
     * Refuse the request with 403 `ADMIN_IP_NOT_ALLOWED` when the list is on and the address is not on it.
     *
     * @param Request $request Incoming request.
     * @param Closure(Request): mixed $next Next middleware.
     * @return mixed
     */
    public function handle(Request $request, Closure $next): mixed
    {
        return app(AdminIpGate::class)->refusal($request) ?? $next($request);
    }
}
