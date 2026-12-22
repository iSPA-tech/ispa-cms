import { mount } from '@vue/test-utils'
import { mdiChurch, mdiEmailFastOutline, mdiLinkVariant, mdiMapMarkerPath, mdiRadar, mdiTextBoxSearchOutline } from '@mdi/js'
import { describe, expect, it } from 'vitest'

import { IIcon, IspaElement } from '@ispa-tech/element-vue'
import { iconMaps } from '@/config/icon-maps'
import mainNav from '@/config/navigation'

const mountIcon = (icon: string) =>
    mount(IIcon, {
        props: { icon },
        // The package icon draws from the map the admin hands to the plugin (main.js).
        global: { plugins: [[IspaElement, { icons: iconMaps }]] },
    })

describe('module menu icons', () => {
    it.each([
        ['Gợi ý Affiliate', 'link-variant', mdiLinkVariant],
        ['Handbook', 'church', mdiChurch],
        ['AutoDiscover', 'radar', mdiRadar],
        ['MailHub', 'email-fast-outline', mdiEmailFastOutline],
        ['AgentResearch', 'text-box-search-outline', mdiTextBoxSearchOutline],
        ['Map path', 'map-marker-path', mdiMapMarkerPath],
    ])('maps %s sidebar icon key', (_label, icon, expectedPath) => {
        const wrapper = mountIcon(icon)

        const svg = wrapper.find('svg')
        expect(svg.exists()).toBe(true)
        expect(svg.attributes('viewBox')).toBe('0 0 24 24')
        expect(wrapper.find('path').attributes('d')).toBe(expectedPath)
    })

    it('registers every icon of the sidebar, so no row falls back to the "missing" icon', () => {
        const rows = (items: any[]): any[] => items.filter(Boolean).flatMap((item) => [item, ...rows(item.children || [])])
        const drawn = rows(mainNav as any[]).filter(({ icon }) => icon)
        // Only guards against an empty walk: a release carries fewer modules, so fewer rows.
        expect(drawn.length).toBeGreaterThan(30)
        expect(drawn.filter(({ icon }) => !(icon in iconMaps)).map(({ name, icon }) => `${name}: ${icon}`)).toEqual([])
    })
})
