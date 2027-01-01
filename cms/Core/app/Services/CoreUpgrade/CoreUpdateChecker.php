<?php

namespace Cms\Core\Services\CoreUpgrade;

use App\Support\Modules\RuntimePrecedence;
use Cms\Core\Services\Modules\Install\ModuleCatalog;
use Cms\Core\Services\Platform\PlatformHubClient;
use Closure;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Newest core version offered by the hub (the `core` entry of the signed catalog). Never throws: an unconnected
 * hub, an old hub without a core entry, or a bad answer all read as "no information" (null, or the value cached
 * before when there is one).
 */
final class CoreUpdateChecker
{
    public const CACHE_KEY = 'core-upgrade:latest:v1';

    public const TTL_SECONDS = 3600;

    /** @var (Closure(): PlatformHubClient)|null */
    private ?Closure $clientFactory;

    /**
     * @param  (callable(): PlatformHubClient)|null  $clientFactory  Builds the hub client lazily (default: from config).
     */
    public function __construct(?callable $clientFactory = null)
    {
        $this->clientFactory = $clientFactory !== null ? Closure::fromCallable($clientFactory) : null;
    }

    /**
     * A normal call answers from the cache for an hour. With `$refresh` the cache is skipped: the hub is asked and a
     * usable answer replaces the cached one; when the hub does not answer (or has no usable core entry) the value
     * cached before is kept and returned, never wiped.
     *
     * @return array{version: string, notes_url: ?string, module?: array{version: string, api: int}}|null
     */
    public function latest(bool $refresh = false): ?array
    {
        $cached = null;
        try {
            $stored = Cache::get(self::CACHE_KEY);
            $cached = is_array($stored) && isset($stored['version']) ? $stored : null;
            // The hub answers for the version this site runs, so an answer kept from before an update is asked again.
            $running = CoreManifest::installedVersion();
            if ($cached !== null && ! $refresh && Cache::get(self::CACHE_KEY.':for') === $running) {
                return $cached;
            }

            $client = $this->clientFactory !== null ? ($this->clientFactory)() : new PlatformHubClient();
            $core = $client->get(ModuleCatalog::HUB_PATH, ['cms' => $running])['core'] ?? null;
            $latest = $this->validated($core);
            if ($latest !== null) {
                Cache::put(self::CACHE_KEY, $latest, self::TTL_SECONDS);
                Cache::put(self::CACHE_KEY.':for', $running, self::TTL_SECONDS);
            }

            return $latest ?? $cached;
        } catch (Throwable) {
            return $cached;
        }
    }

    /**
     * @return array{version: string, notes_url: ?string, module?: array{version: string, api: int}}|null
     */
    private function validated(mixed $core): ?array
    {
        if (! is_array($core) || ($core['kind'] ?? null) !== 'core') {
            return null;
        }
        $version = $core['version'] ?? null;
        if (! is_string($version) || preg_match('/^[0-9A-Za-z][0-9A-Za-z.+-]{0,63}$/', $version) !== 1) {
            return null;
        }
        $notes = $core['notes_url'] ?? null;
        $notes = is_string($notes) && str_starts_with($notes, 'https://') ? $notes : null;

        // The Core module inside the release, which is what modules ask for; absent from a hub that predates it.
        $module = $core['module'] ?? null;
        $module = is_array($module) && preg_match('/^\d+(?:\.\d+)*$/', is_string($module['version'] ?? null) ? $module['version'] : '') === 1
            ? ['module' => ['version' => $module['version'], 'api' => RuntimePrecedence::apiOf($module)]]
            : [];

        return ['version' => $version, 'notes_url' => $notes] + $module;
    }
}
