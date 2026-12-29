<?php

declare(strict_types=1);

namespace App\Http\Controllers\V2\Admin;

use App\Models\User;
use App\Services\Dashboard\AttentionRegistry;
use App\Support\SiteAddress;
use Cms\Core\Services\CoreUpgrade\CoreManifest;
use Cms\Core\Services\Platform\HubCredentials;
use App\Services\Dashboard\DashboardSummaryService;
use Cms\Core\Http\Controllers\AdminController;

/**
 * Serves the aggregate-only summary used by the main admin dashboard.
 */
class DashboardSummaryController extends AdminController
{
    /**
     * @param DashboardSummaryService $service Aggregation service.
     * @param AttentionRegistry $registry Per-user attention providers.
     */
    public function __construct(protected DashboardSummaryService $service, protected AttentionRegistry $registry)
    {
    }

    /**
     * Return the dashboard summary for the requested range.
     *
     * @return mixed Admin API response.
     */
    public function summary(): mixed
    {
        $range = (string) request()->query('range', '7d');
        $from = request()->query('from');
        $to = request()->query('to');
        $reload = filter_var(request()->query('reload'), FILTER_VALIDATE_BOOLEAN);

        $result = $this->service->summary(
            $range,
            is_string($from) ? $from : null,
            is_string($to) ? $to : null,
            $reload
        );

        // Read on every request, never cached: a site connected a minute ago must not show "not connected".
        $result['hub'] = $this->hub();

        // Per-user entries are appended after the cached, user-independent result.
        $user = request()->user();
        if ($user) {
            $extra = $this->registry->forUser($user);
            if ($extra !== []) {
                $result['attention'] = array_merge($result['attention'] ?? [], $extra);
            }
        }

        // Webmasters only, and never cached: the warning is gone right after the change on the server. The role is read
        // only when there is something to say.
        $environmentNotices = $this->environmentNotices();
        if ($environmentNotices !== [] && $user instanceof User && $user->isWebmaster()) {
            $result['notices'] = array_merge($environmentNotices, $result['notices'] ?? []);
        }

        return ires()->data($result);
    }

    /**
     * iSPA Hub state for the dashboard band: connected (a complete site id + secret pair), development (the site's own
     * domain is one the hub never calls back, so only free modules install) and the customer portal address.
     *
     * @return array{connected: bool, development: bool, portal_url: string}
     */
    private function hub(): array
    {
        $host = strtolower((string) parse_url((string) config('app.url', ''), PHP_URL_HOST));

        return [
            'connected' => app(HubCredentials::class)->isConfigured(),
            'development' => SiteAddress::isDevelopment($host),
            'portal_url' => rtrim((string) config('ispa-cms.platform_hub_url', 'https://ispa.tech'), '/') . '/portal',
            'version' => CoreManifest::installedVersion(),
        ];
    }

    /**
     * Warning for a site that visitors can reach but that still runs with the settings of a development machine
     * (APP_ENV=local, APP_DEBUG=true). The address of this request counts as well as APP_URL: a new site often still
     * has the APP_URL of `.env.example`.
     *
     * @return list<array{key: string, local: bool, debug: bool}>
     */
    private function environmentNotices(): array
    {
        $local = app()->environment('local');
        $debug = (bool) config('app.debug');
        $public = self::isPublicHost(request()->getHost())
            || self::isPublicHost((string) parse_url((string) config('app.url', ''), PHP_URL_HOST));

        return $public && ($local || $debug)
            ? [['key' => 'unsafe_environment', 'local' => $local, 'debug' => $debug]]
            : [];
    }

    /**
     * Whether visitors can reach a host: not a development domain, not a name of the own network (`*.local` or a name
     * without a dot).
     */
    private static function isPublicHost(string $host): bool
    {
        $host = strtolower($host);

        return !SiteAddress::isDevelopment($host)
            && !str_ends_with($host, '.local')
            && (str_contains($host, '.') || str_contains($host, ':'));
    }
}
