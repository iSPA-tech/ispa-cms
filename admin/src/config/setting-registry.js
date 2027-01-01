/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

/**
 * The one list of settings pages. The Settings home (setting-hub.vue), the left menu of a settings page
 * (setting-category-layout.vue) and the settings breadcrumb (setting.vue) all read it.
 *
 * A group is `{ key, text, icon, hint?, folded?, pointer?, entries }`; an entry is
 * `{ name, text, desc, keywords, rule, webmasterOnly, module, group }`:
 *   - `name`     route name of the page
 *   - `text`     translation key of the title shown in the list, the left menu and the breadcrumb
 *   - `desc`     translation key of one plain line saying what the page changes
 *   - `keywords` everyday words people type in the search box (Vietnamese and English, never shown)
 *   - `rule`     permission the entry needs; `webmasterOnly` entries show to Webmasters only
 *
 * Modules add pages through `settings: [...]` in their `admin/module.js` (collected as `adminModuleSettings`):
 * `{ name, group, groupText?, groupIcon?, groupOrder?, text, hubText?, desc, keywords, rule, module }`. `group` is a
 * Core group key below or the module's own key; `groupText` (a translation key), `groupIcon` and `groupOrder` describe a
 * new group and may sit on any entry of it. Module groups sort by `groupOrder` (lower first, 100 when absent), then in
 * the order the modules load. `hubText` replaces `text` here when the menu wording is too bare for this list. An entry without a
 * usable `group` (the older `category: 'modules'` shape) lands in the "other modules" group.
 */
import { rule } from '@/mixins'
import { isWebmaster } from '@/hooks/useCan'
import { isModuleActive } from '@/hooks/useActiveModules'
import { adminModuleSettings } from '@/config/admin-modules'

/** Key of the group that collects module entries without a group of their own. */
export const OTHER_MODULES_GROUP = 'modules'

/** Core groups shown before the module groups, in this order. */
const LEADING_GROUPS = [
    {
        key: 'site',
        text: 'setting.hub.group.site',
        icon: 'web',
        entries: [
            {
                name: 'setting-basic',
                text: 'setting.hub.entry.basic',
                desc: 'setting.hub.desc.basic',
                keywords: ['tên trang', 'tên website', 'logo', 'favicon', 'biểu tượng', 'mô tả', 'khẩu hiệu', 'thương hiệu', 'site name', 'title', 'description', 'slogan', 'brand', 'icon'],
                rule: 'setting.viewAny',
            },
            {
                name: 'setting-contact',
                text: 'nav.a.setting-contact',
                desc: 'setting.hub.desc.contact',
                keywords: ['số điện thoại', 'điện thoại', 'hotline', 'địa chỉ', 'email liên hệ', 'giờ làm việc', 'phone', 'address', 'contact'],
                rule: 'setting.viewAny',
            },
            {
                name: 'setting-social',
                text: 'nav.a.setting-social',
                desc: 'setting.hub.desc.social',
                keywords: ['facebook', 'tiktok', 'youtube', 'zalo', 'instagram', 'mạng xã hội', 'mã theo dõi', 'google analytics', 'chat', 'điều khoản', 'chính sách', 'cookie', 'social', 'tracking'],
                rule: 'setting.viewAny',
            },
            {
                name: 'setting-homepage',
                text: 'nav.a.setting-homepage',
                desc: 'setting.hub.desc.homepage',
                keywords: ['trang chủ', 'trang đầu', 'trang tĩnh', 'homepage', 'home page', 'landing'],
                rule: 'setting.viewAny',
            },
            {
                name: 'setting-theme',
                text: 'nav.a.setting-theme',
                desc: 'setting.hub.desc.theme',
                keywords: ['màu', 'màu sắc', 'phông chữ', 'font chữ', 'bo góc', 'giao diện', 'color', 'colour', 'font', 'radius', 'theme'],
                rule: 'setting.viewAny',
            },
            {
                name: 'setting-site-templates',
                text: 'nav.a.setting-site-templates',
                desc: 'setting.hub.desc.site_templates',
                keywords: ['mẫu website', 'mẫu giao diện', 'mẫu trang web', 'trang chủ mẫu', 'website template', 'template', 'demo'],
                webmasterOnly: true,
            },
        ],
    },
    {
        key: 'email',
        text: 'setting.hub.group.email',
        icon: 'email',
        entries: [
            {
                name: 'setting-email',
                text: 'nav.a.setting-email',
                desc: 'setting.hub.desc.email',
                keywords: ['gửi thư', 'gửi email', 'máy chủ thư', 'người gửi', 'smtp', 'mail', 'mailgun', 'sender'],
                rule: 'setting.viewAny',
            },
            {
                name: 'setting-email-templates',
                text: 'nav.a.email_templates',
                desc: 'setting.hub.desc.email_templates',
                keywords: ['mẫu thư', 'nội dung email', 'thư xác nhận', 'thư thông báo', 'tiêu đề thư', 'template', 'email content'],
                rule: 'email_template.viewAny',
            },
        ],
    },
    {
        key: 'display',
        text: 'setting.hub.group.display',
        icon: 'monitor',
        entries: [
            {
                name: 'setting-menu',
                text: 'nav.a.menus',
                desc: 'setting.hub.desc.menu',
                keywords: ['menu', 'thanh menu', 'điều hướng', 'đầu trang', 'chân trang', 'liên kết', 'navigation', 'header', 'footer'],
                rule: 'menu.viewAny',
            },
            {
                name: 'setting-ads',
                text: 'setting.hub.entry.ads',
                desc: 'setting.hub.desc.ads',
                keywords: ['quảng cáo', 'banner', 'adsense', 'google ads', 'ads', 'advertising'],
                // Both keys, as the API answers (2026-12-29): the advertising key and the right to read settings.
                // Written as the plain spec that allOf(legacy(...), legacy(...)) of @/hooks/useCan builds.
                rule: {
                    t: 'allOf',
                    items: [
                        { t: 'legacy', r: 'setting', a: 'ads' },
                        { t: 'legacy', r: 'setting', a: 'viewAny' },
                    ],
                },
            },
            {
                name: 'setting-sitemap',
                text: 'nav.a.setting-sitemap',
                desc: 'setting.hub.desc.sitemap',
                keywords: ['sơ đồ trang', 'sitemap', 'google', 'tìm kiếm', 'seo', 'robots', 'search engine'],
                rule: 'setting.viewAny',
            },
            {
                name: 'setting-upload',
                text: 'setting.hub.entry.upload',
                desc: 'setting.hub.desc.upload',
                keywords: ['tải lên', 'tải tệp', 'hình ảnh', 'dung lượng', 'số ảnh', 'tệp', 'upload', 'file size', 'image'],
                rule: 'setting.viewAny',
            },
        ],
    },
]

/** Core groups shown after the module groups, in this order. */
const TRAILING_GROUPS = [
    {
        key: 'account',
        text: 'setting.hub.group.account',
        icon: 'shield-check',
        entries: [
            {
                name: 'setting-security-tokens',
                text: 'setting.hub.entry.security',
                desc: 'setting.hub.desc.security',
                keywords: ['đăng nhập', 'đăng xuất', 'thiết bị', 'phiên', 'bảo mật', 'session', 'device', 'sign out', 'logout', 'token', 'security'],
                // Open to every operator: the page lists the sign-ins of their own account.
                rule: '',
            },
            {
                name: 'setting-sign-in-security',
                text: 'nav.a.setting-sign-in-security',
                desc: 'text.sign_in_security.hub_desc',
                keywords: ['mật khẩu', 'độ dài mật khẩu', 'khóa đăng nhập', 'nhập sai', 'địa chỉ ip', 'giới hạn ip', 'bảo mật', 'password', 'lockout', 'ip', 'allow list', 'whitelist', 'security'],
                webmasterOnly: true,
            },
            {
                name: 'setting-backups',
                text: 'nav.a.setting-backups',
                desc: 'setting.hub.desc.backups',
                keywords: ['sao lưu', 'khôi phục', 'bản sao', 'dữ liệu', 'backup', 'restore'],
                webmasterOnly: true,
            },
        ],
    },
    {
        key: 'automation',
        text: 'setting.hub.automation',
        icon: 'robot',
        // The workflows have their own sidebar group; people who may open them get a line pointing there.
        pointer: {
            name: 'workflows',
            rule: 'workflow_project.viewAny',
            text: 'setting.hub.workflows_moved',
            link: 'setting.hub.workflows_open',
        },
        entries: [
            {
                name: 'setting-agentic',
                text: 'text.agentic.cms',
                desc: 'setting.hub.desc.agentic',
                keywords: ['trợ lý ai', 'ai', 'tự động', 'chờ duyệt', 'agent', 'agentic', 'assistant', 'automation'],
                rule: 'agentic.viewAny',
            },
            {
                name: 'setting-ai-runtime',
                text: 'text.ai_runtime.title',
                desc: 'setting.hub.desc.ai_runtime',
                keywords: ['ai', 'mô hình', 'dịch vụ ai', 'nhà cung cấp', 'openai', 'claude', 'gemini', 'model', 'provider'],
                webmasterOnly: true,
            },
        ],
    },
    {
        key: 'technical',
        text: 'setting.hub.group.technical',
        hint: 'setting.hub.group.technical_hint',
        icon: 'tools',
        // Pages for the people who build the site: one click away, folded until asked for.
        folded: true,
        entries: [
            {
                name: 'setting-dashboard',
                text: 'setting.hub.server_dashboard',
                desc: 'setting.hub.server_dashboard_desc',
                keywords: ['máy chủ', 'hiệu suất', 'bộ nhớ', 'ổ đĩa', 'server', 'cpu', 'ram', 'disk', 'performance'],
                rule: 'setting.viewAny',
            },
            {
                name: 'setting-advanced',
                text: 'nav.a.setting-advanced',
                desc: 'setting.hub.desc.advanced',
                keywords: ['bảo trì', 'múi giờ', 'captcha', 'chống spam', 'khoá api', 'telegram', 'maintenance', 'timezone', 'recaptcha', 'api key'],
                rule: 'setting.viewAny',
            },
            {
                name: 'setting-modules',
                text: 'nav.a.setting-modules',
                desc: 'setting.hub.desc.modules',
                keywords: ['mô-đun', 'module', 'tính năng', 'bật tắt', 'cập nhật', 'cài thêm', 'plugin', 'update'],
                rule: 'setting.viewAny',
            },
            {
                name: 'setting-config-packages',
                text: 'nav.a.setting-config-packages',
                desc: 'setting.hub.desc.config_packages',
                keywords: ['gói cấu hình', 'xuất cấu hình', 'nhập cấu hình', 'chuyển trang', 'export', 'import', 'configuration'],
                webmasterOnly: true,
            },
            {
                name: 'setting-starter-packs',
                text: 'nav.a.starter_packs',
                desc: 'setting.hub.desc.starter_packs',
                keywords: ['gói khởi tạo', 'nội dung mẫu', 'trang mẫu', 'dựng nhanh', 'starter', 'demo content', 'template'],
                rule: 'starter_pack.view',
            },
            {
                name: 'setting-cache',
                text: 'nav.a.setting-cache',
                desc: 'setting.hub.desc.cache',
                keywords: ['bộ nhớ đệm', 'tải nhanh', 'tốc độ', 'cache', 'speed'],
                rule: 'setting.viewAny',
            },
            {
                name: 'setting-api-logs',
                text: 'nav.a.api_logs',
                desc: 'setting.hub.desc.api_logs',
                keywords: ['nhật ký', 'lịch sử api', 'kết nối', 'api', 'log', 'request'],
                rule: 'api_log.viewAny',
            },
            {
                name: 'setting-system-logs',
                text: 'nav.a.setting-system-logs',
                desc: 'text.system_logs.hub_desc',
                keywords: ['nhật ký hệ thống', 'nhật ký lỗi', 'tệp log', 'lỗi', 'laravel.log', 'log', 'error', 'debug', 'stack trace'],
                webmasterOnly: true,
            },
            {
                name: 'setting-enumerate',
                text: 'nav.a.enumerates',
                desc: 'setting.hub.desc.enumerate',
                keywords: ['danh mục giá trị', 'giá trị chọn sẵn', 'lựa chọn', 'enum', 'enumerate', 'options'],
                rule: 'enumerate.viewAny',
            },
            {
                name: 'setting-enumerate-type',
                text: 'nav.a.enumerates_types',
                desc: 'setting.hub.desc.enumerate_type',
                keywords: ['nhóm giá trị', 'phân loại', 'enum type', 'enumerate type'],
                rule: 'enumerates_type.viewAny',
            },
            {
                name: 'setting-meta-class',
                text: 'nav.a.meta_classes',
                desc: 'setting.hub.desc.meta_class',
                keywords: ['nhóm thuộc tính', 'lớp thuộc tính', 'meta class', 'attribute group'],
                rule: 'meta_class.viewAny',
            },
            {
                name: 'setting-meta-attribute',
                text: 'nav.a.meta_attributes',
                desc: 'setting.hub.desc.meta_attribute',
                keywords: ['thuộc tính', 'màu sắc', 'kích cỡ', 'attribute', 'meta'],
                rule: 'meta_attribute.viewAny',
            },
            {
                name: 'setting-meta-value',
                text: 'nav.a.meta_values',
                desc: 'setting.hub.desc.meta_value',
                keywords: ['giá trị thuộc tính', 'attribute value', 'meta value'],
                rule: 'meta_attribute.viewAny',
            },
            {
                name: 'setting-custom-fields',
                text: 'nav.a.custom_fields',
                desc: 'setting.hub.desc.custom_fields',
                keywords: ['trường tùy chỉnh', 'trường tuỳ chỉnh', 'ô nhập', 'biểu mẫu', 'custom field', 'form field'],
                rule: 'custom_field.view',
            },
        ],
    },
]

/**
 * The older URL categories (`/setting/<category>/...`, route meta `settingCategory`) and the group that took over each.
 * Used only for a settings route the registry does not list.
 */
const LEGACY_CATEGORY_GROUPS = {
    general: 'site',
    content: 'display',
    data: 'technical',
    system: 'technical',
    automation: 'automation',
}

/**
 * Bring one entry to the registry shape.
 *
 * @param {object} raw Entry as declared (Core list or a module's `settings` item).
 * @param {string} group Key of the group the entry lands in.
 * @returns {object} Registry entry.
 */
const toEntry = (raw, group) => ({
    name: raw.name,
    text: raw.hubText || raw.text,
    desc: raw.desc || '',
    keywords: Array.isArray(raw.keywords) ? raw.keywords : [],
    rule: raw.rule ?? '',
    webmasterOnly: raw.webmasterOnly === true,
    ...(raw.module ? { module: raw.module } : {}),
    ...(raw.moduleKey ? { moduleKey: raw.moduleKey } : {}),
    group,
})

/**
 * Build the full group list: Core groups with the module groups between them. Pure (no permission or module checks).
 *
 * @param {object[]} [moduleEntries] Module settings entries (`adminModuleSettings`).
 * @returns {object[]} Groups in display order, each with its entries.
 */
export const buildSettingGroups = (moduleEntries = adminModuleSettings) => {
    const core = (groups) => groups.map((group) => ({ ...group, entries: group.entries.map((entry) => toEntry(entry, group.key)) }))
    const leading = core(LEADING_GROUPS)
    const trailing = core(TRAILING_GROUPS)
    const byKey = new Map([...leading, ...trailing].map((group) => [group.key, group]))

    // A group label may sit on any entry of the group, so collect the labels first.
    const labels = {}
    moduleEntries.forEach((entry) => {
        if (entry?.group && entry.groupText && !labels[entry.group]) {
            labels[entry.group] = {
                text: entry.groupText,
                icon: entry.groupIcon || 'puzzle',
                order: Number.isFinite(entry.groupOrder) ? entry.groupOrder : 100,
            }
        }
    })

    const moduleGroups = []
    moduleEntries.forEach((raw) => {
        if (!raw?.name) return
        const key = raw.group && (byKey.has(raw.group) || labels[raw.group]) ? raw.group : OTHER_MODULES_GROUP
        let group = byKey.get(key)
        if (!group) {
            group =
                key === OTHER_MODULES_GROUP
                    ? { key, text: 'setting.hub.modules', icon: 'puzzle', entries: [] }
                    : { key, ...labels[key], entries: [] }
            byKey.set(key, group)
            moduleGroups.push(group)
        }
        group.entries.push(toEntry(raw, key))
    })
    // Groups a module ranks come first; "other modules" closes the module groups. The sort is stable, so groups of the
    // same rank keep the order the modules loaded in.
    const rank = (group) => (group.key === OTHER_MODULES_GROUP ? Infinity : (group.order ?? 100))
    moduleGroups.sort((a, b) => (rank(a) === rank(b) ? 0 : rank(a) - rank(b)))

    return [...leading, ...moduleGroups, ...trailing]
}

/** Every settings group of this build, before permission and module checks. */
export const settingGroups = buildSettingGroups()

/**
 * An entry shows when its permission rule passes (Webmaster-only entries: the account is a Webmaster) and the module
 * that owns it is active on this site.
 *
 * @param {object} entry Registry entry.
 * @returns {boolean}
 */
export const isSettingEntryVisible = (entry) =>
    (entry.webmasterOnly ? isWebmaster() : rule(entry.rule)) && isModuleActive(entry.module)

/**
 * Groups limited to what the signed-in person may open; empty groups are dropped and a pointer line stays only for
 * people allowed to follow it.
 *
 * @param {object[]} [groups] Groups from `buildSettingGroups`.
 * @returns {object[]} Visible groups.
 */
export const visibleSettingGroups = (groups = settingGroups) =>
    groups
        .map((group) => ({
            ...group,
            entries: group.entries.filter(isSettingEntryVisible),
            pointer: group.pointer && rule(group.pointer.rule) ? group.pointer : null,
        }))
        .filter((group) => group.entries.length > 0)

/**
 * Find a settings page by route name.
 *
 * @param {string} routeName Route name.
 * @param {object[]} [groups] Groups to search.
 * @returns {{group: object, entry: object}|null} The entry and its group, or null when the registry does not list it.
 */
export const findSettingEntry = (routeName, groups = settingGroups) => {
    for (const group of groups) {
        const entry = group.entries.find((item) => item.name === routeName)
        if (entry) return { group, entry }
    }
    return null
}

/**
 * The pages people open most, as route names, in the order the Settings home lists them under "Frequently used".
 * Defined here once; a name the registry does not list, or the person may not open, is skipped.
 */
export const QUICK_SETTING_NAMES = [
    'setting-menu',
    'setting-basic',
    'setting-email',
    'setting-agentic',
    'setting-contact',
    'setting-email-templates',
]

/**
 * The "Frequently used" shortcuts this person sees: the registry entries behind `QUICK_SETTING_NAMES`, each with the
 * icon of its group.
 *
 * @param {object[]} [groups] Groups the person may open (`visibleSettingGroups`).
 * @param {string[]} [names] Route names, in display order.
 * @returns {object[]} Registry entries with an `icon`.
 */
export const quickSettingEntries = (groups = visibleSettingGroups(), names = QUICK_SETTING_NAMES) =>
    names
        .map((name) => findSettingEntry(name, groups))
        .filter(Boolean)
        .map(({ group, entry }) => ({ ...entry, icon: group.icon }))

/**
 * The group a settings route belongs to: by route name first, then by the older category (route meta
 * `settingCategory`, or the URL segment after `/setting/`), and the first group when nothing matches.
 *
 * @param {{name?: string, path?: string, meta?: object}} route Current route.
 * @param {object[]} [groups] Groups to search.
 * @returns {object} A group.
 */
export const settingGroupForRoute = (route, groups = settingGroups) => {
    const found = findSettingEntry(route?.name, groups)
    if (found) return found.group
    const segments = String(route?.path || '').split('/')
    const at = segments.indexOf('setting')
    const category = route?.meta?.settingCategory || (at >= 0 ? segments[at + 1] : '')
    return groups.find((group) => group.key === LEGACY_CATEGORY_GROUPS[category]) || groups[0]
}

/**
 * Breadcrumb of a settings page (admin-ui-conventions §1): the Settings home alone on the home itself, otherwise an
 * icon link back to it followed by the page name. `description` is the page's one-line purpose, when it has one.
 *
 * @param {string} routeName Current route name.
 * @param {(key: string) => string} t Translate function.
 * @param {object[]} [groups] Groups to search.
 * @returns {{items: object[], description: string}}
 */
export const settingBreadcrumb = (routeName, t, groups = settingGroups) => {
    const home = t('nav.a.settings')
    const found = findSettingEntry(routeName, groups)
    if (!found) {
        const root = { icon: 'cog-sync', title: home, text: home }
        return { items: [routeName === 'setting-hub' ? root : { ...root, name: 'setting-hub' }], description: '' }
    }
    const title = t(found.entry.text)
    return {
        items: [
            { icon: 'cog-sync', title: home, name: 'setting-hub' },
            { text: title, title },
        ],
        description: found.entry.desc ? t(found.entry.desc) : '',
    }
}

/**
 * Text as the search compares it: lower case, Vietnamese tone marks and "đ" folded to plain letters, single spaces.
 * "Số điện thoại" and "so dien thoai" become the same string.
 *
 * @param {unknown} value Any text.
 * @returns {string}
 */
export const normalizeSearchText = (value) =>
    String(value ?? '')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .replace(/[\u0111\u0110]/g, 'd')
        .toLowerCase()
        .replace(/\s+/g, ' ')
        .trim()

/**
 * Keep the entries that match every word of the query, in their title, description, keywords or group name.
 * An empty query returns the groups untouched.
 *
 * @param {object[]} groups Groups (usually the visible ones).
 * @param {string} query What the person typed.
 * @param {(key: string) => string} [t] Translate function for titles and descriptions.
 * @returns {object[]} Groups that still hold a match.
 */
export const filterSettingGroups = (groups, query, t = (key) => key) => {
    const words = normalizeSearchText(query).split(' ').filter(Boolean)
    if (words.length === 0) return groups
    return groups
        .map((group) => {
            const groupText = normalizeSearchText(t(group.text))
            const entries = group.entries.filter((entry) => {
                const haystack = normalizeSearchText(
                    [t(entry.text), entry.desc ? t(entry.desc) : '', ...entry.keywords, groupText].join(' ')
                )
                return words.every((word) => haystack.includes(word))
            })
            return { ...group, entries }
        })
        .filter((group) => group.entries.length > 0)
}
