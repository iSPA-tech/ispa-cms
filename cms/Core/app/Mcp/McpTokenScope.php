<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

namespace Cms\Core\Mcp;

use Cms\Core\Admin\Resources\ResourceRegistry;
use Cms\Core\Mcp\Tools\McpAbility;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Nwidart\Modules\Facades\Module;

/**
 * Which modules an MCP token may read, and whether it is paused, both kept in the token's abilities.
 *
 * - `mcp:module:<key>`: the token reads only the resources of the listed modules. A token with no such ability reads
 *   every module (tokens made before modules could be picked keep working as before). `<key>` is the module part of
 *   a resource key (`helpdesk` in `helpdesk/tickets`), the same word that starts the tool names.
 * - `mcp:paused`: the Webmaster paused the token. A paused token has no `mcp:read`, so the MCP gate refuses it like
 *   any other unusable token; resuming gives `mcp:read` back.
 */
final class McpTokenScope
{
    /** Prefix of a module ability. */
    public const MODULE_PREFIX = 'mcp:module:';

    /** Marker of a paused token. */
    public const PAUSED = 'mcp:paused';

    /**
     * Module keys the token is limited to, or null when it reads every module.
     *
     * @return list<string>|null
     */
    public static function modules(PersonalAccessToken $token): ?array
    {
        $modules = [];
        foreach (self::abilities($token) as $ability) {
            if (str_starts_with($ability, self::MODULE_PREFIX)) {
                $modules[] = substr($ability, strlen(self::MODULE_PREFIX));
            }
        }

        return $modules === [] ? null : $modules;
    }

    /**
     * Whether the Webmaster paused the token.
     */
    public static function paused(PersonalAccessToken $token): bool
    {
        return in_array(self::PAUSED, self::abilities($token), true);
    }

    /**
     * Abilities of a token with these modules (empty = every module), running or paused.
     *
     * @param  list<string>  $modules
     * @return list<string>
     */
    public static function abilitiesFor(array $modules, bool $paused): array
    {
        $abilities = [$paused ? self::PAUSED : McpAbility::READ];
        foreach (array_values(array_unique($modules)) as $module) {
            $abilities[] = self::MODULE_PREFIX.$module;
        }

        return $abilities;
    }

    /**
     * Module key of a resource key (`helpdesk/tickets` → `helpdesk`).
     */
    public static function moduleKey(string $resourceKey): string
    {
        return strtolower((string) strtok($resourceKey, '/'));
    }

    /**
     * Whether a tool of this resource is inside the token's modules. A token limited to modules never sees a tool
     * without a resource (the safe side); a token without a limit sees it.
     */
    public static function allows(PersonalAccessToken $token, ?string $resourceKey): bool
    {
        $modules = self::modules($token);
        if ($modules === null) {
            return true;
        }

        return $resourceKey !== null && in_array(self::moduleKey($resourceKey), $modules, true);
    }

    /**
     * Modules a token can be limited to: enabled modules with at least one registered resource, never Game modules.
     * `name` is the module's name in words (`DigitalLibrary` → `Digital Library`).
     *
     * @return list<array{key: string, name: string}>
     */
    public static function available(): array
    {
        $keys = [];
        foreach (app(ResourceRegistry::class)->keys() as $resourceKey) {
            $keys[self::moduleKey($resourceKey)] = true;
        }

        $modules = [];
        foreach (Module::all() as $module) {
            $name = $module->getName();
            $key = self::keyOfModule(strtolower($name), strtolower((string) $module->get('alias')), $keys);
            if ($key === null || str_starts_with($key, 'game') || str_starts_with(strtolower($name), 'game') || ! $module->isEnabled()) {
                continue;
            }
            $modules[$key] = ['key' => $key, 'name' => Str::headline($name)];
        }
        ksort($modules);

        return array_values($modules);
    }

    /**
     * The resource module key this module answers to (its name or its alias, the schema endpoint's rule), if any.
     *
     * @param  array<string, true>  $keys
     */
    private static function keyOfModule(string $name, string $alias, array $keys): ?string
    {
        if (isset($keys[$name])) {
            return $name;
        }

        return $alias !== '' && isset($keys[$alias]) ? $alias : null;
    }

    /**
     * Abilities of the token as strings.
     *
     * @return list<string>
     */
    private static function abilities(PersonalAccessToken $token): array
    {
        return array_values(array_filter((array) $token->abilities, 'is_string'));
    }
}
