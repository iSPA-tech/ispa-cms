<?php

declare(strict_types=1);

namespace Cms\Core\Services\Settings;

use Cms\Content\Models\Post;
use Cms\Core\Models\Setting;
use Throwable;

/**
 * The Content page a Default site shows as its home (setting `homepage.page_uuid`). It lives in the database, never in
 * `.env`: the iPanel homepage screen and the website template switcher both write it here. It is read straight from
 * the settings table, so a change shows on the next request without regenerating the settings snapshot.
 *
 * A site with more than one language may set a home page per language under `homepage.page_uuid.<language_id>` (the
 * settings table's per-language key form); a language without its own key uses the plain key. The website template
 * switcher writes the per-language keys; the iPanel homepage screen writes the plain key.
 *
 * Other projects keep the `.env` homepage keys (`HOMEPAGE_TYPE`, `HOMEPAGE_STATIC_ID`).
 */
class HomepageSetting
{
    public const KEY = 'homepage.page_uuid';

    /** The project folder whose home reads this setting. */
    public const PROJECT = 'Default';

    public static function appliesToSite(): bool
    {
        return config('ispa-cms.folder_name', 'Default') === self::PROJECT;
    }

    /**
     * The chosen page's uuid, or null for the project's own home. With a language id, that language's own home page
     * when it has one, else the plain key.
     */
    public function pageUuid(?int $languageId = null): ?string
    {
        if ($languageId !== null) {
            $own = $this->read(self::KEY . '.' . $languageId);
            if ($own !== null) {
                return $own;
            }
        }

        return $this->read(self::KEY);
    }

    /**
     * The per-language home pages that are set, by language id.
     *
     * @return array<int, string>
     */
    public function languageUuids(): array
    {
        try {
            $rows = Setting::query()->where('setting_key', 'like', self::KEY . '.%')->pluck('value', 'setting_key');
        } catch (Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $key => $value) {
            $id = substr((string) $key, strlen(self::KEY) + 1);
            if (ctype_digit($id) && is_string($value) && $value !== '') {
                $out[(int) $id] = $value;
            }
        }
        ksort($out);

        return $out;
    }

    /** The value of one key exactly as stored (no fallback), or null. */
    public function storedUuid(?int $languageId = null): ?string
    {
        return $this->read($languageId === null ? self::KEY : self::KEY . '.' . $languageId);
    }

    private function read(string $key): ?string
    {
        try {
            $value = Setting::query()->where('setting_key', $key)->first()?->value;
        } catch (Throwable) {
            // Settings are unreadable before installation or migrations; the project's own home applies.
            return null;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Store the chosen page's uuid, or null to go back to the project's own home. With a language id, that language's
     * own home page (null: the language uses the plain key again).
     */
    public function store(?string $pageUuid, ?int $languageId = null): void
    {
        $key = $languageId === null ? self::KEY : self::KEY . '.' . $languageId;
        $setting = Setting::query()->firstOrNew(['setting_key' => $key], [
            'type' => 'text',
            'group_name' => 'homepage',
            'name' => 'page_uuid',
            'input_setting' => [
                'required' => false, 'multiple' => false, 'min' => -1, 'max' => -1, 'language' => false,
                'title' => 'setting.homepage.page_uuid', 'description' => 'setting.homepage.page_uuid_desc',
                'rows' => 3, 'editor' => null, 'options' => [], 'parent_group' => null, 'isEnv' => false, 'isPublic' => false,
            ],
        ]);
        $setting->value = $pageUuid !== null && $pageUuid !== '' ? $pageUuid : null;
        if ($languageId !== null) {
            $setting->language_id = $languageId;
        }
        $setting->save();
    }

    /** The uuid of the Content page with this id, or null when it is not a page (or Content is not installed). */
    public function uuidOfPage(int $postId): ?string
    {
        if (! class_exists(Post::class)) {
            return null;
        }

        $uuid = Post::query()->whereKey($postId)->where('type', 'page')->value('uuid');

        return is_string($uuid) && $uuid !== '' ? $uuid : null;
    }

    /** The id of the chosen page, for the iPanel page picker; null when none is chosen or it is gone. */
    public function pageId(): ?int
    {
        $uuid = $this->pageUuid();
        if ($uuid === null || ! class_exists(Post::class)) {
            return null;
        }

        $id = Post::query()->where('uuid', $uuid)->where('type', 'page')->value('id');

        return $id !== null ? (int) $id : null;
    }
}
