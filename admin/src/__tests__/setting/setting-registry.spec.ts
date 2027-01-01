import { beforeEach, describe, expect, it, vi } from 'vitest'

const state = vi.hoisted(() => ({
    allowed: (() => true) as (name: unknown) => boolean,
    webmaster: false,
    inactive: [] as string[],
}))

vi.mock('@/mixins', () => ({ rule: (name: unknown) => state.allowed(name) }))
vi.mock('@/hooks/useCan', () => ({ isWebmaster: () => state.webmaster }))
vi.mock('@/hooks/useActiveModules', () => ({
    isModuleActive: (name?: string) => !name || !state.inactive.includes(name),
}))
vi.mock('@/config/admin-modules', () => ({
    adminModuleSettings: [
        // A module group declared on the first entry only.
        { name: 'shop-payment', group: 'selling', groupText: 'text.shop.group', groupIcon: 'cart-outline', text: 'text.shop.payment', desc: 'text.shop.payment_desc', keywords: ['chuyển khoản', 'momo'], rule: 'order.viewAny', module: 'Ecommerce', moduleKey: 'ecommerce' },
        { name: 'shop-shipping', group: 'selling', text: 'text.shop.shipping', desc: 'text.shop.shipping_desc', keywords: ['phí giao hàng'], rule: 'order.viewAny', module: 'Ecommerce', moduleKey: 'ecommerce' },
        // The older shape: only `category: 'modules'`.
        { name: 'legacy-settings', category: 'modules', text: 'nav.a.legacy-settings', rule: 'legacy.admin', module: 'Legacy', moduleKey: 'legacy' },
        // A group nobody labelled falls back to "other modules" too.
        { name: 'orphan-settings', group: 'nameless', text: 'nav.a.orphan', rule: 'orphan.admin', module: 'Orphan', moduleKey: 'orphan' },
        // A module may add a page to a Core group; `hubText` replaces the menu wording.
        { name: 'mailer-settings', group: 'email', text: 'nav.a.bare-settings', hubText: 'text.mailer.hub_title', rule: 'mailer.admin', module: 'Mailer', moduleKey: 'mailer' },
    ],
}))

import {
    buildSettingGroups,
    filterSettingGroups,
    findSettingEntry,
    normalizeSearchText,
    QUICK_SETTING_NAMES,
    quickSettingEntries,
    settingBreadcrumb,
    settingGroupForRoute,
    settingGroups,
    visibleSettingGroups,
} from '@/config/setting-registry'

const keys = (groups: any[]) => groups.map((group) => group.key)
const names = (group: any) => group.entries.map((entry: any) => entry.name)
const group = (groups: any[], key: string) => groups.find((item) => item.key === key)

describe('settings registry', () => {
    beforeEach(() => {
        state.allowed = () => true
        state.webmaster = false
        state.inactive = []
    })

    it('orders the groups: website, email, display, module groups, other modules, account, automation, technical', () => {
        expect(keys(settingGroups)).toEqual(['site', 'email', 'display', 'selling', 'modules', 'account', 'automation', 'technical'])
        expect(group(settingGroups, 'technical').folded).toBe(true)
        expect(names(group(settingGroups, 'site'))).toEqual(['setting-basic', 'setting-contact', 'setting-social', 'setting-homepage', 'setting-theme', 'setting-site-templates'])
        expect(names(group(settingGroups, 'display'))).toEqual(['setting-menu', 'setting-ads', 'setting-sitemap', 'setting-upload'])
        expect(names(group(settingGroups, 'account'))).toEqual(['setting-security-tokens', 'setting-sign-in-security', 'setting-backups'])
        expect(names(group(settingGroups, 'technical'))).toEqual([
            'setting-dashboard',
            'setting-advanced',
            'setting-modules',
            'setting-config-packages',
            'setting-starter-packs',
            'setting-cache',
            'setting-api-logs',
            'setting-system-logs',
            'setting-enumerate',
            'setting-enumerate-type',
            'setting-meta-class',
            'setting-meta-attribute',
            'setting-meta-value',
            'setting-custom-fields',
        ])
    })

    it('keeps the permission rule and the Webmaster flag of every Core page', () => {
        const rules = Object.fromEntries(
            settingGroups.flatMap((item: any) => item.entries).map((entry: any) => [entry.name, entry.webmasterOnly ? 'webmaster' : entry.rule])
        )
        expect(rules).toMatchObject({
            'setting-basic': 'setting.viewAny',
            'setting-contact': 'setting.viewAny',
            'setting-social': 'setting.viewAny',
            'setting-homepage': 'setting.viewAny',
            'setting-theme': 'setting.viewAny',
            'setting-email': 'setting.viewAny',
            'setting-email-templates': 'email_template.viewAny',
            'setting-menu': 'menu.viewAny',
            // Both keys together, as the API asks since 2026-12-29 (finding F6, step 1).
            'setting-ads': { t: 'allOf', items: [{ t: 'legacy', r: 'setting', a: 'ads' }, { t: 'legacy', r: 'setting', a: 'viewAny' }] },
            'setting-sitemap': 'setting.viewAny',
            'setting-upload': 'setting.viewAny',
            'setting-security-tokens': '',
            'setting-sign-in-security': 'webmaster',
            'setting-backups': 'webmaster',
            'setting-agentic': 'agentic.viewAny',
            'setting-ai-runtime': 'webmaster',
            'setting-dashboard': 'setting.viewAny',
            'setting-advanced': 'setting.viewAny',
            'setting-modules': 'setting.viewAny',
            'setting-config-packages': 'webmaster',
            'setting-starter-packs': 'starter_pack.view',
            'setting-cache': 'setting.viewAny',
            'setting-api-logs': 'api_log.viewAny',
            'setting-system-logs': 'webmaster',
            'setting-enumerate': 'enumerate.viewAny',
            'setting-enumerate-type': 'enumerates_type.viewAny',
            'setting-meta-class': 'meta_class.viewAny',
            'setting-meta-attribute': 'meta_attribute.viewAny',
            'setting-meta-value': 'meta_attribute.viewAny',
            'setting-custom-fields': 'custom_field.view',
        })
    })

    it('gives every Core page a title, a one-line purpose and search words', () => {
        const core = settingGroups.flatMap((item: any) => item.entries).filter((entry: any) => !entry.module)
        expect(core.length).toBe(31)
        for (const entry of core) {
            expect(entry.text, entry.name).toBeTruthy()
            expect(entry.desc, entry.name).toBeTruthy()
            expect(entry.keywords.length, entry.name).toBeGreaterThan(0)
        }
    })

    it('builds one group per module group key and takes the label from whichever entry carries it', () => {
        const selling = group(settingGroups, 'selling')
        expect(selling).toMatchObject({ text: 'text.shop.group', icon: 'cart-outline' })
        expect(names(selling)).toEqual(['shop-payment', 'shop-shipping'])
        expect(selling.entries[1]).toMatchObject({ desc: 'text.shop.shipping_desc', keywords: ['phí giao hàng'], rule: 'order.viewAny', module: 'Ecommerce', group: 'selling' })
    })

    it('sorts module groups by groupOrder, then by load order, with "other modules" last', () => {
        const entry = (name: string, group: string, extra: Record<string, unknown> = {}) => ({ name, group, groupText: `text.${group}`, text: name, rule: '', ...extra })
        const built = buildSettingGroups([
            { name: 'old', category: 'modules', text: 'old', rule: '' },
            entry('a', 'alpha'),
            entry('b', 'beta', { groupOrder: 20 }),
            entry('c', 'gamma'),
            entry('d', 'delta', { groupOrder: 10 }),
        ])
        expect(keys(built)).toEqual(['site', 'email', 'display', 'delta', 'beta', 'alpha', 'gamma', 'modules', 'account', 'automation', 'technical'])
    })

    it('puts entries without a usable group into "other modules"', () => {
        const other = group(settingGroups, 'modules')
        expect(other).toMatchObject({ text: 'setting.hub.modules', icon: 'puzzle' })
        expect(names(other)).toEqual(['legacy-settings', 'orphan-settings'])
        expect(other.entries[0]).toMatchObject({ desc: '', keywords: [] })
    })

    it('lets a module add a page to a Core group, titled by its hubText', () => {
        const email = group(settingGroups, 'email')
        expect(names(email)).toEqual(['setting-email', 'setting-email-templates', 'mailer-settings'])
        expect(email.entries[2].text).toBe('text.mailer.hub_title')
    })

    it('has no module groups when no module declares settings', () => {
        expect(keys(buildSettingGroups([]))).toEqual(['site', 'email', 'display', 'account', 'automation', 'technical'])
    })

    it('filters entries by permission rule and drops empty groups', () => {
        state.allowed = (name) => name === 'order.viewAny'
        const visible = visibleSettingGroups()
        expect(keys(visible)).toEqual(['selling'])
        expect(names(visible[0])).toEqual(['shop-payment', 'shop-shipping'])
    })

    it('shows Webmaster-only pages to Webmasters only, whatever the rules say', () => {
        const shown = () => visibleSettingGroups().flatMap((item: any) => names(item))
        expect(shown()).not.toContain('setting-site-templates')
        expect(shown()).not.toContain('setting-backups')
        expect(shown()).not.toContain('setting-sign-in-security')
        expect(shown()).not.toContain('setting-config-packages')
        expect(shown()).not.toContain('setting-system-logs')
        expect(shown()).not.toContain('setting-ai-runtime')
        state.webmaster = true
        state.allowed = () => false
        expect(shown()).toEqual([
            'setting-site-templates',
            'setting-sign-in-security',
            'setting-backups',
            'setting-ai-runtime',
            'setting-config-packages',
            'setting-system-logs',
        ])
    })

    it('hides the pages of a module that is not active on this site', () => {
        state.inactive = ['Ecommerce', 'Legacy']
        const visible = visibleSettingGroups()
        expect(keys(visible)).not.toContain('selling')
        expect(names(group(visible, 'modules'))).toEqual(['orphan-settings'])
    })

    it('keeps the workflows pointer only for people allowed to open workflows', () => {
        expect(group(visibleSettingGroups(), 'automation').pointer).toMatchObject({ name: 'workflows', rule: 'workflow_project.viewAny' })
        state.allowed = (name) => name !== 'workflow_project.viewAny'
        expect(group(visibleSettingGroups(), 'automation').pointer).toBeNull()
    })

    it('finds the group of a page by route name, then by the older category of the route', () => {
        expect(findSettingEntry('setting-cache')?.group.key).toBe('technical')
        expect(findSettingEntry('nope')).toBeNull()
        expect(settingGroupForRoute({ name: 'setting-contact', path: '/iPanel/setting/general/contact' }).key).toBe('site')
        expect(settingGroupForRoute({ name: 'unlisted', path: '/x', meta: { settingCategory: 'system' } }).key).toBe('technical')
        expect(settingGroupForRoute({ name: 'unlisted', path: '/iPanel/setting/content/something' }).key).toBe('display')
        expect(settingGroupForRoute({ name: 'unlisted', path: '/iPanel/setting/automation/x' }).key).toBe('automation')
        expect(settingGroupForRoute({ name: 'unlisted', path: '/elsewhere' }).key).toBe('site')
    })

    it('builds the breadcrumb: the home alone, or a link back plus the page name and its purpose', () => {
        const t = (key: string) => `[${key}]`
        expect(settingBreadcrumb('setting-hub', t)).toEqual({
            items: [{ icon: 'cog-sync', title: '[nav.a.settings]', text: '[nav.a.settings]' }],
            description: '',
        })
        expect(settingBreadcrumb('setting-contact', t)).toEqual({
            items: [
                { icon: 'cog-sync', title: '[nav.a.settings]', name: 'setting-hub' },
                { text: '[nav.a.setting-contact]', title: '[nav.a.setting-contact]' },
            ],
            description: '[setting.hub.desc.contact]',
        })
        // A settings route the registry does not list keeps a labelled link back to the home.
        expect(settingBreadcrumb('setting-workflows', t).items).toEqual([
            { icon: 'cog-sync', title: '[nav.a.settings]', text: '[nav.a.settings]', name: 'setting-hub' },
        ])
    })
})

describe('settings search', () => {
    const vi_VN: Record<string, string> = {
        'nav.a.setting-contact': 'Thông tin liên hệ',
        'setting.hub.desc.contact': 'Số điện thoại, email, địa chỉ và giờ làm việc hiện trên trang để khách liên hệ.',
        'setting.hub.entry.basic': 'Tên, logo và mô tả trang',
        'text.shop.group': 'Bán hàng',
        'text.shop.shipping': 'Giao hàng',
        'setting.hub.group.technical': 'Kỹ thuật',
    }
    const t = (key: string) => vi_VN[key] ?? key
    const found = (query: string) => filterSettingGroups(settingGroups, query, t).flatMap((item: any) => names(item))

    it('folds case, Vietnamese tone marks and "đ"', () => {
        expect(normalizeSearchText('  Số   ĐIỆN thoại ')).toBe('so dien thoai')
        expect(normalizeSearchText('Kỹ thuật')).toBe('ky thuat')
        expect(normalizeSearchText('Đường dẫn')).toBe('duong dan')
        expect(normalizeSearchText(null)).toBe('')
        // Text typed with composed or decomposed marks compares the same.
        expect(normalizeSearchText('hoá đơn'.normalize('NFD'))).toBe(normalizeSearchText('hoá đơn'.normalize('NFC')))
    })

    it('finds a page from its description typed without tone marks', () => {
        expect(found('so dien thoai')).toEqual(['setting-contact'])
        expect(found('SỐ ĐIỆN THOẠI')).toEqual(['setting-contact'])
    })

    it('finds a page from its title and from its everyday keywords', () => {
        expect(found('logo')).toContain('setting-basic')
        expect(found('phi giao hang')).toEqual(['shop-shipping'])
        expect(found('momo')).toEqual(['shop-payment'])
    })

    it('needs every typed word, in any order', () => {
        expect(found('thoai dien')).toEqual(['setting-contact'])
        expect(found('dien thoai momo')).toEqual([])
    })

    it('lists the whole group when the group name is typed', () => {
        expect(found('ban hang')).toEqual(['shop-payment', 'shop-shipping'])
        expect(found('ky thuat').length).toBe(14)
    })

    it('returns the groups untouched for an empty query and nothing for no match', () => {
        expect(filterSettingGroups(settingGroups, '   ', t)).toBe(settingGroups)
        expect(filterSettingGroups(settingGroups, 'zzzz-khong-co', t)).toEqual([])
    })

    it('names the "frequently used" pages once, in order, and resolves the ones a person may open with their group icon', () => {
        expect(QUICK_SETTING_NAMES).toEqual([
            'setting-menu',
            'setting-basic',
            'setting-email',
            'setting-agentic',
            'setting-contact',
            'setting-email-templates',
        ])
        // Every name is a page of the registry.
        expect(QUICK_SETTING_NAMES.filter((name) => !findSettingEntry(name))).toEqual([])
        expect(quickSettingEntries().map((entry: any) => [entry.name, entry.icon])).toEqual([
            ['setting-menu', 'monitor'],
            ['setting-basic', 'web'],
            ['setting-email', 'email'],
            ['setting-agentic', 'robot'],
            ['setting-contact', 'web'],
            ['setting-email-templates', 'email'],
        ])

        state.allowed = (name) => name !== 'setting.viewAny'
        expect(quickSettingEntries().map((entry: any) => entry.name)).toEqual(['setting-menu', 'setting-agentic', 'setting-email-templates'])
        state.allowed = () => false
        expect(quickSettingEntries()).toEqual([])
    })
})
