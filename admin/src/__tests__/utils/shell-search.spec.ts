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
        { name: 'shop-shipping', group: 'selling', groupText: 'text.shop.group', groupIcon: 'cart-outline', text: 'text.shop.shipping', desc: 'text.shop.shipping_desc', keywords: ['phí giao hàng', 'phí ship'], rule: 'order.viewAny', module: 'Ecommerce', moduleKey: 'ecommerce' },
    ],
}))

import { visibleSettingGroups } from '@/config/setting-registry'
import { navDisabled, navHidden, navRowShown, visibleNavLinks } from '@/utils/navVisibility'
import { searchShell, SHELL_SEARCH_LIMIT } from '@/utils/shellSearch'

const WORDS: Record<string, string> = {
    'nav.dashboard': 'Bảng điều khiển',
    'nav.a.posts': 'Bài viết',
    'nav.a.manage': 'Quản lý',
    'text.type.post': 'bài viết',
    'nav.a.categories': 'Danh mục',
    'nav.a.orders': 'Đơn hàng',
    'nav.a.order-list': 'Tất cả đơn hàng',
    'nav.a.order-returns': 'Đơn trả hàng',
    'nav.a.mail': 'Hộp thư',
    'nav.a.settings': 'Cài đặt',
    'nav.a.menus': 'Menu',
    'nav.a.setting-contact': 'Thông tin liên hệ',
    'setting.hub.desc.contact': 'Số điện thoại, email và địa chỉ hiện trên trang',
    'nav.a.setting-email': 'Gửi email',
    'text.shop.shipping': 'Giao hàng',
    'text.shop.shipping_desc': 'Phí và cách giao hàng cho khách',
}
const t = (key: string) => WORDS[key] ?? key

const hiddenFlag = { value: false }
const NAV = [
    { name: 'dashboard', group: 'dashboard', text: 'nav.dashboard', rule: '', icon: 'home' },
    {
        name: 'post-dashboard',
        group: 'post',
        text: 'nav.a.posts',
        rule: 'post.viewAny',
        icon: 'text-box-edit-outline',
        children: [
            { name: 'post-post', text: ['nav.a.manage', 'text.type.post'], rule: 'post.viewAny' },
            { divider: true },
            { heading: 'nav.a.categories' },
            { name: 'post-category', text: ['nav.a.categories'], rule: 'category.viewAny' },
            { name: 'post-hidden', text: ['nav.a.hidden'], rule: 'post.viewAny', hidden: () => hiddenFlag.value },
            // The dashboard again: a route listed twice is offered once.
            { name: 'post-dashboard', text: ['nav.a.posts'], rule: 'post.viewAny' },
        ],
    },
    {
        name: 'order-dashboard',
        group: 'order',
        text: 'nav.a.orders',
        rule: 'order.viewAny',
        icon: 'cart-outline',
        children: [
            {
                name: 'order-list',
                text: ['nav.a.order-list'],
                rule: 'order.viewAny',
                children: [{ name: 'order-returns', text: ['nav.a.order-returns'], rule: 'order.return' }],
            },
        ],
    },
    {
        name: 'mail-dashboard',
        group: 'mail',
        text: 'nav.a.mail',
        rule: 'mail.viewAny',
        icon: 'email',
        children: [{ name: 'mail-inbox', text: ['nav.a.mail-inbox'], rule: 'mail.viewAny', disabled: 'text.mail.connect_first' }],
    },
    { name: 'setting-hub', group: 'setting', text: 'nav.a.settings', rule: ['setting.viewAny', 'order.viewAny'], icon: 'cog-sync' },
]

const names = (items: any[]) => items.map((item) => item.name)
const run = (query: string, nav: any[] = NAV) =>
    searchShell({ query, navLinks: visibleNavLinks(nav), settingGroups: visibleSettingGroups(), t })

describe('sidebar rows the search may offer', () => {
    beforeEach(() => {
        state.allowed = () => true
        state.webmaster = false
        state.inactive = []
        hiddenFlag.value = false
    })

    it('reads hidden, disabled and "row shown" the way the sidebar does', () => {
        expect(navHidden({ hidden: true })).toBe(true)
        expect(navHidden({ hidden: () => false })).toBe(false)
        expect(navDisabled({ disabled: () => 'text.reason' })).toBe('text.reason')
        expect(navDisabled({ disabled: false })).toBe('')
        expect(navRowShown({ divider: true })).toBe(false)
        expect(navRowShown({ heading: 'x' })).toBe(false)
        expect(navRowShown({ name: 'a', rule: 'a.view' })).toBe(true)
        state.allowed = () => false
        expect(navRowShown({ name: 'a', rule: 'a.view' })).toBe(false)
    })

    it('lists every link once, children and third level included, without dividers, headings or greyed-out rows', () => {
        const links = visibleNavLinks(NAV)
        expect(names(links)).toEqual([
            'dashboard',
            'post-dashboard',
            'post-post',
            'post-category',
            'post-hidden',
            'order-dashboard',
            'order-list',
            'order-returns',
            'mail-dashboard',
            'setting-hub',
        ])
        expect(links.find((link) => link.name === 'post-post')).toEqual({
            name: 'post-post',
            text: ['nav.a.manage', 'text.type.post'],
            icon: 'text-box-edit-outline',
            parent: ['nav.a.posts'],
        })
        expect(links.find((link) => link.name === 'order-returns')?.parent).toEqual(['nav.a.orders'])
    })

    it('drops a row whose rule fails, a hidden row, and everything under a group the person may not open', () => {
        hiddenFlag.value = true
        state.allowed = (name) => name !== 'category.viewAny' && name !== 'order.return' && name !== 'mail.viewAny'
        expect(names(visibleNavLinks(NAV))).toEqual([
            'dashboard',
            'post-dashboard',
            'post-post',
            'order-dashboard',
            'order-list',
            'setting-hub',
        ])
        state.allowed = (name) => name !== 'order.viewAny'
        expect(names(visibleNavLinks(NAV))).not.toContain('order-returns')
    })
})

describe('header search matching', () => {
    beforeEach(() => {
        state.allowed = () => true
        state.webmaster = false
        state.inactive = []
        hiddenFlag.value = false
    })

    it('returns nothing for an empty query', () => {
        expect(run('   ')).toMatchObject({ query: '', pages: [], settings: [], options: [], enter: null })
    })

    it('finds pages by label or group label, ignoring case and tone marks, best title first', () => {
        const result = run('BAI VIET')
        // Title starts with the words, then titles holding them, then matches through the group label.
        expect(names(result.pages)).toEqual(['post-dashboard', 'post-post', 'post-category', 'post-hidden'])
        expect(result.pages[1]).toMatchObject({ kind: 'page', title: 'Quản lý bài viết', desc: 'Bài viết', to: { name: 'post-post' } })
        expect(result.settings).toEqual([])
        expect(names(run('don tra').pages)).toEqual(['order-returns'])
    })

    it('finds settings by title, description and keywords, with the one-line description and the group icon', () => {
        const byDesc = run('so dien thoai')
        expect(names(byDesc.settings)).toEqual(['setting-contact'])
        expect(byDesc.settings[0]).toMatchObject({
            kind: 'setting',
            title: 'Thông tin liên hệ',
            desc: 'Số điện thoại, email và địa chỉ hiện trên trang',
            icon: 'web',
            to: { name: 'setting-contact' },
        })
        expect(names(run('Phi Ship').settings)).toEqual(['shop-shipping'])
        expect(names(run('hotline').settings)).toEqual(['setting-contact'])
    })

    it('puts pages and settings in their own sections, pages first in the option order', () => {
        const result = run('cai dat')
        expect(names(result.pages)).toEqual(['setting-hub'])
        const mail = run('email')
        expect(mail.settings.length).toBeGreaterThan(1)
        expect(mail.options).toEqual([...mail.pages, ...mail.settings])
        expect(new Set(mail.options.map((option: any) => option.id)).size).toBe(mail.options.length)
    })

    it('shows at most six per section', () => {
        const many = Array.from({ length: 9 }, (_, index) => ({ name: `page-${index}`, text: [`Trang mẫu ${index}`], icon: '', parent: [] }))
        const result = searchShell({ query: 'trang mau', navLinks: many, settingGroups: [], t })
        expect(SHELL_SEARCH_LIMIT).toBe(6)
        expect(names(result.pages)).toEqual(['page-0', 'page-1', 'page-2', 'page-3', 'page-4', 'page-5'])
        // "a" is in many settings titles, descriptions and keywords.
        expect(run('a').settings.length).toBe(6)
    })

    it('lists a settings page that is also a sidebar row once, under settings', () => {
        const nav = [...NAV, { name: 'setting-menu', group: 'menu', text: 'nav.a.menus', rule: 'menu.viewAny', icon: 'menu' }]
        const result = run('menu', nav)
        expect(names(result.settings)).toContain('setting-menu')
        expect(names(result.pages)).not.toContain('setting-menu')
    })

    it('offers only the settings the person may open', () => {
        state.allowed = (name) => name !== 'order.viewAny'
        expect(run('phi ship').settings).toEqual([])
        state.allowed = () => true
        state.inactive = ['Ecommerce']
        expect(run('phi ship').settings).toEqual([])
        // Webmaster-only pages stay out for everyone else.
        expect(names(run('sao luu').settings)).toEqual([])
        state.webmaster = true
        expect(names(run('sao luu').settings)).toEqual(['setting-backups'])
    })

    it('sends Enter to the Settings home with the words when a setting matches, otherwise to the first page', () => {
        expect(run('  so dien thoai ').enter).toEqual({ name: 'setting-hub', query: { q: 'so dien thoai' } })
        expect(run('don tra').enter).toEqual({ name: 'order-returns' })
        expect(run('zzzz')).toMatchObject({ options: [], enter: null, hub: true })
    })

    it('never sends a person to a Settings home their sidebar does not link to', () => {
        // Only the "sign-ins" page is open to everyone; the home needs a settings permission.
        state.allowed = (name) => name === '' || name === undefined
        const result = run('dang nhap')
        expect(result.hub).toBe(false)
        expect(names(result.settings)).toEqual(['setting-security-tokens'])
        expect(result.enter).toEqual({ name: 'setting-security-tokens' })
    })
})
