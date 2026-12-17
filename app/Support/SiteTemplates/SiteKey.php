<?php

declare(strict_types=1);

namespace App\Support\SiteTemplates;

use Cms\Core\Services\Modules\Install\InstallRunDispatcher;

/**
 * Cache and lock keys of website templates, scoped to this site. Sites that share one Redis and a cache prefix (all
 * derived from the same app name) must never see each other's switch, download or run locks, or each other's "designs
 * in use" answer. The suffix is the site hash the module installer uses for its start lock.
 */
final class SiteKey
{
    public static function of(string $key): string
    {
        return $key . ':' . InstallRunDispatcher::siteHash();
    }
}
