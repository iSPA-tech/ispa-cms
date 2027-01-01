import { describe, expect, it, vi } from 'vitest'

vi.mock('@/mixins', () => ({
    perm: (moduleName: string) => moduleName,
    rule: () => true,
}))

import { router } from '../../config/route'
import mainNav from '../../config/navigation'
import { settingGroups } from '@/config/setting-registry'

/**
 * Permission contract between the menu, the Settings hub and the screens they open (defects D4 and D5, 2026-12-29).
 * A screen must be refused at its address exactly where the menu or the hub hides its entry; a screen with an empty
 * rule opens for every signed-in account.
 */
const findRoute = (routes: any[], name: string): any => {
    for (const route of routes) {
        if (route?.name === name && !route.redirect) return route
        const child = findRoute(route?.children || [], name)
        if (child) return child
    }
    return undefined
}
const routeRule = (name: string) => findRoute(router.options.routes as any[], name)?.meta?.rule
const leafRules = (items: any[] = []): string[] =>
    items.flatMap((item) => (item.children?.length ? [item.rule, ...leafRules(item.children)] : [item.rule]))

describe('Languages menu (D4)', () => {
    const group: any = mainNav.find((item: any) => item.group === 'language')

    it('shows the group for the permissions of its own entries, not for a contact permission', () => {
        const own = [...new Set(leafRules(group.children))].sort()

        expect(own).not.toContain('')
        expect([group.rule].flat().sort()).toEqual(own)
        expect([group.rule].flat()).not.toContain('contact.viewAny')
    })

    it('gives every Languages screen the rule of the API it reads', () => {
        expect({
            'language-manage': routeRule('language-manage'),
            'language-create': routeRule('language-create'),
            'language-update': routeRule('language-update'),
            'province-manage': routeRule('province-manage'),
            'province-update': routeRule('province-update'),
            'language-translate-web': routeRule('language-translate-web'),
            'language-translate-app': routeRule('language-translate-app'),
            'language-translate-admin': routeRule('language-translate-admin'),
            'language-translate-email': routeRule('language-translate-email'),
        }).toEqual({
            'language-manage': 'language.viewAny',
            'language-create': 'language.create',
            'language-update': 'language.update',
            'province-manage': 'province.viewAny',
            'province-update': 'province.update',
            'language-translate-web': 'translate.viewAny',
            'language-translate-app': 'translate.viewAny',
            'language-translate-admin': 'translate.viewAny',
            'language-translate-email': 'email.viewAny',
        })
    })
})

describe('Settings screens (D5)', () => {
    const entries = settingGroups.flatMap((group: any) => group.entries)

    it('refuses a settings screen at its address for the same rule that hides its hub entry', () => {
        const mismatches = entries
            .filter((entry: any) => entry.rule && findRoute(router.options.routes as any[], entry.name))
            .filter((entry: any) => {
                const rule = routeRule(entry.name)
                return JSON.stringify([rule].flat().sort()) !== JSON.stringify([entry.rule].flat().sort())
            })
            .map((entry: any) => `${entry.name}: hub ${JSON.stringify(entry.rule)}, screen ${JSON.stringify(routeRule(entry.name))}`)

        expect(mismatches).toEqual([])
    })

    // Finding F6, step 1: the advertising screen needs both keys, as its API does
    // (ispa-cms SettingAdsPermissionTest). The hub entry and the address use the same composed rule.
    it('opens the advertising screen only with setting.ads and setting.viewAny together', () => {
        const expected = { t: 'allOf', items: [{ t: 'legacy', r: 'setting', a: 'ads' }, { t: 'legacy', r: 'setting', a: 'viewAny' }] }

        expect(entries.find((entry: any) => entry.name === 'setting-ads')?.rule).toEqual(expected)
        expect(routeRule('setting-ads')).toEqual(expected)
    })

    it('keeps Webmaster-only hub entries on Webmaster-only screens', () => {
        const open = entries
            .filter((entry: any) => entry.webmasterOnly && findRoute(router.options.routes as any[], entry.name))
            .filter((entry: any) => findRoute(router.options.routes as any[], entry.name)?.meta?.webmasterOnly !== true)
            .map((entry: any) => entry.name)

        expect(open).toEqual([])
    })

    it('leaves only the reviewed settings screens open to every signed-in account', () => {
        const screens = router
            .getRoutes()
            .filter((route: any) => /\/setting(\/|$)/.test(route.path) && !route.path.includes('/account/'))
            .filter((route: any) => route.name && !route.redirect)
        const seen = screens.length
        const open = screens
            // A rule is a key, a list of keys (any of them), or a composed spec such as allOf(...).
            .filter((route: any) => !route.meta?.rule?.length && !route.meta?.rule?.t && !route.meta?.webmasterOnly)
            .map((route: any) => String(route.name))

        expect(seen).toBeGreaterThan(20)
        expect(open.sort()).toEqual(REVIEWED_OPEN_SETTING_SCREENS)
    })
})

/**
 * Settings screens that carry no rule on purpose. Each one is reviewed here; a new rule-less screen fails the test.
 * - setting-security-tokens: every account manages its own sessions and devices.
 */
const REVIEWED_OPEN_SETTING_SCREENS: string[] = ['setting-security-tokens']
