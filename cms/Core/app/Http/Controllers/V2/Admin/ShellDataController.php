<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

namespace Cms\Core\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use Cms\Core\Models\Language;
use Cms\Core\Models\Setting;

/**
 * The little the admin shell needs to work for a signed-in staff account that may read neither the settings list
 * (`setting.viewAny`) nor the language list (`language.viewAny`): the content editors draw language tabs, the image
 * limits of a post and a gallery, and the website title of the SEO preview.
 *
 * This is not a way around those two keys. It answers a fixed allow-list of three setting names and a fixed list of
 * language fields, read-only, and grants nothing: the Settings and Languages screens and their APIs keep their keys.
 * A new value goes on the lists below only when a screen open to ordinary staff cannot work without it.
 *
 * @package Cms\Core\Http\Controllers\V2\Admin
 */
class ShellDataController extends Controller
{
    /** Setting keys (a trailing `.%` matches every language row). None of them is a secret or a system value. */
    public const SETTING_KEYS = [
        'upload.max_image_count.post',
        'upload.max_image_count.gallery',
        'basic.title.%',
    ];

    public const SETTING_FIELDS = ['setting_key', 'group_name', 'name', 'type', 'value', 'language_id'];

    public const LANGUAGE_FIELDS = [
        'id', 'name', 'path', 'path_alias', 'code', 'flag', 'status',
        'default_web', 'default_adm', 'default_app', 'for_web', 'for_adm', 'for_app',
    ];

    /**
     * GET v2/admin/shell-data: `{settings: {data: [...]}, languages: {data: [...]}}`, the shapes the shell already
     * keeps for the full lists.
     */
    public function __invoke(): mixed
    {
        $settings = Setting::query()
            ->where(function ($query): void {
                foreach (self::SETTING_KEYS as $key) {
                    str_ends_with($key, '.%')
                        ? $query->orWhere('setting_key', substr($key, 0, -2))->orWhere('setting_key', 'like', $key)
                        : $query->orWhere('setting_key', $key);
                }
            })
            ->orderBy('id')
            ->get()
            ->map(fn (Setting $setting): array => collect(self::SETTING_FIELDS)
                ->mapWithKeys(fn (string $field): array => [$field => $setting->getAttribute($field)])->all())
            ->all();

        $languages = Language::query()->orderBy('id')->get(self::LANGUAGE_FIELDS)
            ->map(fn (Language $language): array => $language->only(self::LANGUAGE_FIELDS))->all();

        return ires()->data(['settings' => ['data' => $settings], 'languages' => ['data' => $languages]]);
    }
}
