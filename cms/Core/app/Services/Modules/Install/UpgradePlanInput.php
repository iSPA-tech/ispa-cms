<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

namespace Cms\Core\Services\Modules\Install;

use App\Support\Modules\RuntimeModules;
use App\Support\Modules\RuntimePrecedence;
use Cms\Core\Services\CoreUpgrade\CoreManifest;
use Cms\Core\Services\CoreUpgrade\CoreUpdateChecker;
use Cms\Core\Services\CoreUpgrade\CoreUpgrader;
use Cms\Core\Services\Platform\PlatformHubException;

/**
 * The state of this site and what the hub offers it, as {@see UpgradePlanner} reads them. Reads only.
 */
final class UpgradePlanInput
{
    public function __construct(
        private readonly ModuleCatalog $catalog,
        private readonly CoreUpdateChecker $checker,
        private readonly CoreUpgrader $upgrader,
    ) {
    }

    /**
     * What runs here, without asking the hub.
     *
     * `updatable` is false for a module that only a deploy of the site changes: a release module that is not listed for
     * online updates. `handover`: listed, so its package has to name a Core range. `own_copy`: such a module that runs
     * from its own update now. `packaged`: the Core package brings it.
     *
     * @return array{cms: string, core: array{version: ?string, api: int}, modules: array<string, array<string, mixed>>}
     */
    public function installed(): array
    {
        $core = $this->catalog->installedState('Core');
        $modules = [];
        $packaged = $this->upgrader->packagedModules();
        foreach (array_unique(array_merge($this->catalog->releaseNames(), $this->catalog->runtimeNames())) as $name) {
            if ($name === 'Core') {
                continue;
            }
            $state = $this->catalog->installedState($name);
            if (! $state['enabled'] && $state['installed'] === 'release' && ! $state['handover']) {
                continue; // A folder the release carries and this site does not use.
            }
            $modules[$name] = [
                'version' => $state['installed_version'],
                'api' => $state['installed_api'],
                'requires' => $this->requires($name, $state['source']),
                'enabled' => $state['enabled'],
                'updatable' => $state['installed'] === 'runtime' || $state['handover'],
                'handover' => $state['handover'],
                'own_copy' => $state['handover'] && $state['source'] === 'runtime',
                'packaged' => array_key_exists($name, $packaged),
            ];
        }
        ksort($modules, SORT_STRING | SORT_FLAG_CASE);

        return ['cms' => CoreManifest::installedVersion(), 'core' => ['version' => $core['installed_version'], 'api' => $core['installed_api']], 'modules' => $modules];
    }

    /**
     * What the hub offers this site now: the next Core, and every version of the modules it has.
     *
     * @return array{core: ?array<string, mixed>, modules: array<string, list<array<string, mixed>>>}
     *
     * @throws PlatformHubException when the module catalog can not be read
     */
    public function offered(bool $refresh = false): array
    {
        if ($refresh) {
            $this->catalog->forget();
        }
        $modules = [];
        foreach ($this->catalog->hubEntries() as $entry) {
            $modules[$entry['name']] = $entry['versions'];
        }

        return ['core' => $this->checker->latest($refresh), 'modules' => $modules];
    }

    /**
     * @return array<array-key, mixed>
     */
    private function requires(string $name, string $source): array
    {
        $root = $source === 'runtime' ? RuntimeModules::path() : $this->catalog->releasePath();
        $decoded = $root === null ? null : json_decode((string) @file_get_contents($root . DIRECTORY_SEPARATOR . $name . DIRECTORY_SEPARATOR . 'module.json'), true);

        return is_array($decoded) && is_array($decoded['requires'] ?? null) ? $decoded['requires'] : [];
    }
}
