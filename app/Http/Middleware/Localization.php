<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

namespace App\Http\Middleware;

use App\Support\LocaleManager;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class Localization
{
    /**
     * Handle an incoming request.
     *
     * @param Request $request
     * @param Closure $next
     *
     * @return mixed
     */
    public function handle(Request $request, Closure $next): mixed
    {
        $lang = LocaleManager::determineForWeb($request);

        app()->setLocale($lang);
        // Only a choice of the visitor is kept in the session (LocaleManager::rememberChoice): a language worked out
        // from the browser or the site default is worked out again on the next visit.
        $request->attributes->add(['locale' => $lang]);

        $response = $next($request);

        // Without a choice the page language comes from the browser, so shared caches must keep one copy per language.
        if ($response instanceof Response && LocaleManager::isMultilingual() && LocaleManager::chosenForWeb($request) === null
            && !in_array('Accept-Language', $response->getVary(), true)) {
            $response->setVary('Accept-Language', false);
        }

        return $response;
    }
}
