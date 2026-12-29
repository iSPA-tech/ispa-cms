<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

namespace App\Http\Middleware;

use App\Support\SiteAddress;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class HttpsProtocol
{
    /**
     * Send plain HTTP requests to HTTPS, except on a local site and on a development address: a new site runs on
     * `production`, and whoever tries it with `php artisan serve` has no certificate on the own machine.
     *
     * The environment comes from the application: `getenv('APP_ENV')` is empty when the configuration is cached. A
     * request that a proxy received over HTTPS is left alone even when that proxy is not trusted (TrustProxies trusts
     * the own machine only): its visitor is on HTTPS already, and a redirect would send the browser in circles. Of
     * several proxies the first one spoke with the visitor, so the first value counts.
     *
     * @param Request $request
     * @param Closure(Request): (Response) $next
     *
     * @return Response
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (!$request->secure()
            && !app()->environment('local')
            && !SiteAddress::isDevelopment($request->getHost())
            && strtolower(trim(explode(',', (string) $request->headers->get('X-Forwarded-Proto'))[0])) !== 'https') {
            return redirect()->secure($request->getRequestUri());
        }

        return $next($request);
    }
}
