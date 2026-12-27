<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

namespace Cms\Core\Mcp;

use Cms\Core\Mcp\Tools\McpAbility;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * What an MCP token may do, and whether it is paused, all kept in the token's abilities.
 *
 * - `mcp:scope:<name>`: a permission the Webmaster ticked ({@see McpScope}), for example `mcp:scope:webmail.read`.
 * - `mcp:item:<module>:<id>`: something picked for the permissions of a module, for example one mailbox.
 * - `mcp:paused`: the Webmaster paused the token. A paused token has no `mcp:read`, so the MCP gate refuses it like
 *   any other unusable token; resuming gives `mcp:read` back.
 *
 * Tokens made before permissions existed hold no `mcp:scope:` ability. They keep reading the registered resources, all
 * of them or those of their `mcp:module:<key>` abilities, and nothing a module declares by itself (mail, for example).
 */
final class McpTokenScope
{
    /** Prefix of a permission ability. */
    public const SCOPE_PREFIX = 'mcp:scope:';

    /** Prefix of a picked item ability. */
    public const ITEM_PREFIX = 'mcp:item:';

    /** Prefix of the module limit of an older token. */
    public const MODULE_PREFIX = 'mcp:module:';

    /** Marker of a paused token. */
    public const PAUSED = 'mcp:paused';

    /** Token ability of a permission. */
    public static function ability(string $scope): string
    {
        return self::SCOPE_PREFIX.$scope;
    }

    /** Read permission of a registered resource (`helpdesk/tickets` → `helpdesk.tickets.read`). */
    public static function resourceScope(string $resourceKey): string
    {
        return strtolower(str_replace('/', '.', $resourceKey)).'.read';
    }

    /**
     * Permissions of the token, or null for a token made before permissions existed.
     *
     * @return list<string>|null
     */
    public static function scopes(PersonalAccessToken $token): ?array
    {
        $scopes = self::withPrefix($token, self::SCOPE_PREFIX);

        return $scopes === [] ? null : $scopes;
    }

    /**
     * Items picked for the permissions of each module.
     *
     * @return array<string, list<string>>
     */
    public static function items(PersonalAccessToken $token): array
    {
        $items = [];
        foreach (self::withPrefix($token, self::ITEM_PREFIX) as $entry) {
            [$module, $id] = array_pad(explode(':', $entry, 2), 2, '');
            $items[$module][] = $id;
        }

        return $items;
    }

    /**
     * Module keys an older token is limited to, or null when it reads every module.
     *
     * @return list<string>|null
     */
    public static function modules(PersonalAccessToken $token): ?array
    {
        $modules = self::withPrefix($token, self::MODULE_PREFIX);

        return $modules === [] ? null : $modules;
    }

    /** Whether the Webmaster paused the token. */
    public static function paused(PersonalAccessToken $token): bool
    {
        return in_array(self::PAUSED, self::abilities($token), true);
    }

    /**
     * Abilities of a token with these permissions and picked items, running or paused.
     *
     * @param  list<string>  $scopes
     * @param  array<string, list<string>>  $items  keyed by module key
     * @return list<string>
     */
    public static function abilitiesFor(array $scopes, array $items, bool $paused): array
    {
        $abilities = [$paused ? self::PAUSED : McpAbility::READ];
        foreach ($scopes as $scope) {
            $abilities[] = self::ability($scope);
        }
        foreach ($items as $module => $ids) {
            foreach ($ids as $id) {
                $abilities[] = self::ITEM_PREFIX.$module.':'.$id;
            }
        }

        return $abilities;
    }

    /**
     * The token's abilities, running or paused, with everything else kept as it is.
     *
     * @return list<string>
     */
    public static function abilitiesWithPause(PersonalAccessToken $token, bool $paused): array
    {
        return [$paused ? self::PAUSED : McpAbility::READ, ...array_values(array_diff(self::abilities($token), [self::PAUSED, McpAbility::READ]))];
    }

    /** Module key of a resource key (`helpdesk/tickets` → `helpdesk`). */
    public static function moduleKey(string $resourceKey): string
    {
        return strtolower((string) strtok($resourceKey, '/'));
    }

    /**
     * Whether the token may use the read tools of this resource. A token with permissions or a module limit never sees a
     * read tool without a resource (the safe side).
     */
    public static function allows(PersonalAccessToken $token, ?string $resourceKey): bool
    {
        $scopes = self::scopes($token);
        if ($scopes !== null) {
            return $resourceKey !== null && in_array(self::resourceScope($resourceKey), $scopes, true);
        }
        $modules = self::modules($token);

        return $modules === null || ($resourceKey !== null && in_array(self::moduleKey($resourceKey), $modules, true));
    }

    /**
     * What follows the prefix in the token's abilities that start with it.
     *
     * @return list<string>
     */
    private static function withPrefix(PersonalAccessToken $token, string $prefix): array
    {
        $found = [];
        foreach (self::abilities($token) as $ability) {
            if (str_starts_with($ability, $prefix)) {
                $found[] = substr($ability, strlen($prefix));
            }
        }

        return $found;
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
