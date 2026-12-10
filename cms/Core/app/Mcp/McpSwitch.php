<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

namespace Cms\Core\Mcp;

use Cms\Core\Models\Setting;
use Throwable;

/**
 * Whether the MCP server of this site is on.
 *
 * The server decides first: config `core.mcp.enabled` (`CMS_MCP_ENABLED`) is tri-state. `true` keeps the server on and
 * `false` keeps it off (the admin switch is locked either way); unset lets the Webmaster's switch decide, a Core setting
 * row (`mcp.enabled`), off by default. While the server is off the MCP endpoint answers 404 and no token can be
 * created; existing tokens are kept and work again once it is switched back on.
 *
 * The setting row is written only here (through McpTokenController); the generic settings endpoints refuse it
 * (SettingController::PROTECTED_KEYS).
 */
final class McpSwitch
{
    public const SETTING_KEY = 'mcp.enabled';

    /** What the server says: `on`, `off` or `unset` (the admin decides). */
    public const SERVER_ON = 'on';

    public const SERVER_OFF = 'off';

    public const SERVER_UNSET = 'unset';

    public const AUDIT_ENABLED = 'mcp.server_enabled';

    public const AUDIT_DISABLED = 'mcp.server_disabled';

    /**
     * Server say from config: true, false or null (unset).
     */
    public function serverValue(): ?bool
    {
        $value = config('core.mcp.enabled');
        if ($value === null || $value === '') {
            return null;
        }
        if (is_bool($value)) {
            return $value;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
    }

    /**
     * The Webmaster's stored switch (false when absent or unreadable).
     */
    public function settingEnabled(): bool
    {
        try {
            $value = Setting::query()->where('setting_key', self::SETTING_KEY)->value('value');
        } catch (Throwable) {
            return false;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL);
    }

    /**
     * Whether the MCP server answers now.
     */
    public function enabled(): bool
    {
        return $this->serverValue() ?? $this->settingEnabled();
    }

    /**
     * Everything the admin switch shows.
     *
     * @return array{enabled: bool, setting: bool, locked: bool, server: string}
     */
    public function resolution(): array
    {
        $server = $this->serverValue();

        return [
            'enabled' => $this->enabled(),
            'setting' => $this->settingEnabled(),
            'locked' => $server !== null,
            'server' => match ($server) {
                true => self::SERVER_ON,
                false => self::SERVER_OFF,
                null => self::SERVER_UNSET,
            },
        ];
    }

    /**
     * Store the switch in the settings table (same row shape as other Core admin settings).
     */
    public function store(bool $enabled): void
    {
        $setting = Setting::withTrashed()->where('setting_key', self::SETTING_KEY)->first() ?? new Setting();
        if ($setting->trashed()) {
            $setting->restore();
        }
        $setting->fill([
            'setting_key' => self::SETTING_KEY,
            'type' => 'text',
            'group_name' => 'mcp',
            'name' => 'enabled',
            'input_setting' => ['isPublic' => false, 'isEnv' => false, 'title' => 'MCP server for AI agents'],
            'value' => $enabled ? '1' : '0',
        ])->save();
    }

    /**
     * Id of the setting row (0 when absent), for the audit entry.
     */
    public function settingId(): int
    {
        return (int) Setting::query()->where('setting_key', self::SETTING_KEY)->value('id');
    }
}
