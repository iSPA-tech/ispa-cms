<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

namespace Cms\Core\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use Cms\Core\Models\Setting;
use Illuminate\Support\Collection;

/**
 * "Set up your website" checklist of the admin Settings home: which of the basics a site needs are filled in.
 *
 * Each item is derived from saved settings (or the mail config they sync to), so it turns done as soon as the
 * operator saves the matching page. Only the item keys and a done flag go out; labels and links live in the admin.
 *
 * @package Cms\Core\Http\Controllers\V2\Admin
 */
class SettingSetupStatusController extends Controller
{
    /**
     * Item key => setting keys (a trailing `%` matches every language row); the item is done when any key has a value.
     */
    private const SETTING_ITEMS = [
        'site_name' => ['basic.title.%'],
        'logo' => ['image.logo'],
        'favicon' => ['image.favicon'],
        'contact' => ['contact.phone', 'contact.mobile', 'contact.email_contact', 'contact.address.%'],
        'social' => ['social.url.%', 'social.social.tiktok'],
    ];

    /** Mailers that never deliver a message to a customer. */
    private const NON_DELIVERING_MAILERS = ['log', 'array'];

    /**
     * GET v2/admin/setting/setup-status: `{items: [{key, done}], done, total}` for holders of `setting.viewAny`.
     */
    public function __invoke(): mixed
    {
        if (!user()?->can('viewAny', Setting::class)) {
            return ires()->error()->message(__('mgs.no.permission'));
        }

        $rows = $this->settingRows();
        $items = [];
        foreach (self::SETTING_ITEMS as $key => $patterns) {
            $items[] = ['key' => $key, 'done' => $this->anyFilled($rows, $patterns)];
        }
        // Email sits fourth, after the identity items, in the order the admin lists them.
        array_splice($items, 4, 0, [['key' => 'email', 'done' => $this->mailDelivers()]]);

        return ires()->data([
            'items' => $items,
            'done' => count(array_filter($items, fn (array $item) => $item['done'])),
            'total' => count($items),
        ]);
    }

    /**
     * Every setting row the checklist reads, loaded once (values go through the model cast, so encrypted rows read plain).
     *
     * @return Collection<int, Setting>
     */
    private function settingRows(): Collection
    {
        $patterns = array_merge(...array_values(self::SETTING_ITEMS));

        return Setting::query()
            ->where(function ($query) use ($patterns) {
                foreach ($patterns as $pattern) {
                    str_ends_with($pattern, '%')
                        ? $query->orWhere('setting_key', 'like', $pattern)
                        : $query->orWhere('setting_key', $pattern);
                }
            })
            ->get(['id', 'setting_key', 'type', 'value', 'input_setting']);
    }

    /**
     * @param Collection<int, Setting> $rows
     * @param list<string> $patterns
     */
    private function anyFilled(Collection $rows, array $patterns): bool
    {
        return $rows->contains(function (Setting $row) use ($patterns) {
            foreach ($patterns as $pattern) {
                $matches = str_ends_with($pattern, '%')
                    ? str_starts_with((string)$row->setting_key, substr($pattern, 0, -1))
                    : $row->setting_key === $pattern;
                if ($matches && self::filled($row->value)) {
                    return true;
                }
            }

            return false;
        });
    }

    /**
     * A value counts when it holds text; image settings store a JSON list, so `[]` / `{}` / `null` are empty.
     */
    private static function filled(mixed $value): bool
    {
        if (is_array($value)) {
            return array_filter($value, fn ($item) => $item !== null && $item !== '') !== [];
        }
        $text = trim((string)$value);
        if ($text === '') {
            return false;
        }
        if (in_array($text[0], ['[', '{'], true) || $text === 'null') {
            $decoded = json_decode($text, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return self::filled(is_array($decoded) ? $decoded : (string)$decoded);
            }
        }

        return true;
    }

    /**
     * The site can email customers: a delivering mailer, an SMTP host when the mailer is SMTP, and a sender address.
     */
    private function mailDelivers(): bool
    {
        $mailer = (string)config('mail.default');
        if ($mailer === '' || in_array($mailer, self::NON_DELIVERING_MAILERS, true)) {
            return false;
        }
        if ($mailer === 'smtp' && trim((string)config('mail.mailers.smtp.host')) === '') {
            return false;
        }

        return trim((string)config('mail.from.address')) !== '';
    }
}
