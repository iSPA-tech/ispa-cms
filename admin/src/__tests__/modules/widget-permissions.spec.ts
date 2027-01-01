import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import AreaAddDrawer from '../../../../cms/Widget/admin/components/area-add-drawer.vue'
import Placements from '../../../../cms/Widget/admin/pages/placements.vue'

const granted = vi.hoisted(() => new Set<string>())
const api = vi.hoisted(() => ({ listSlotsWithAreaCount: vi.fn(), listTargetContexts: vi.fn(), listPlaceableWidgets: vi.fn(), listWidgetDefinitionCatalog: vi.fn() }))
const toast = vi.hoisted(() => vi.fn())
const layout = vi.hoisted(() => ({ state: { status: 'ready' }, extras: { languages: [] }, hasUnsavedChanges: () => false, bootstrap: vi.fn(), dispose: vi.fn(), contentFor: () => null }))

vi.mock('@/mixins', () => ({ can: (key: string) => granted.has(key), iAlert: vi.fn() }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key, te: () => false }), createI18n: () => ({ global: { t: (key: string) => key }, install: vi.fn() }) }))
vi.mock('vue-router', () => ({ useRoute: () => ({ query: {} }), useRouter: () => ({ replace: vi.fn() }) }))
vi.mock('@/config', () => ({ defaultLocale: 'vi' }))
vi.mock('../../../../cms/Widget/admin/api', () => api)
vi.mock('../../../../cms/Widget/admin/use-widget-site-layout', () => ({ useWidgetSiteLayout: () => layout }))
vi.mock('../../../../cms/Widget/admin/widget-error-toast', () => ({ iWidgetError: toast }))

let wrapper: any
const options = { global: { mocks: { $t: (key: string) => key }, renderStubDefaultSlot: true }, shallow: true }
const open = async (component: any, props: Record<string, unknown> = {}) => {
    wrapper = mount(component, { ...options, props })
    await flushPromises()
    return wrapper
}

describe('Widget area editor asks each list with its own key', () => {
    beforeEach(() => {
        vi.clearAllMocks()
        granted.clear()
        api.listSlotsWithAreaCount.mockResolvedValue({ slots: [], areaCount: 0 })
        api.listPlaceableWidgets.mockResolvedValue([])
        api.listWidgetDefinitionCatalog.mockResolvedValue({ data: [] })
    })
    afterEach(() => wrapper.unmount())

    it('areas: without widget_layout.viewAny the unavailable state shows and nothing is asked', async () => {
        granted.add('widget_layout.update')
        await open(Placements)
        expect(api.listSlotsWithAreaCount).not.toHaveBeenCalled()
        expect(toast).not.toHaveBeenCalled()
        expect(wrapper.find('[data-test="areas-failed-state"]').exists()).toBe(true)
    })

    it('areas: with the key the list is read', async () => {
        granted.add('widget_layout.viewAny')
        await open(Placements)
        expect(api.listSlotsWithAreaCount).toHaveBeenCalledTimes(1)
        expect(wrapper.find('[data-test="no-areas-state"]').exists()).toBe(true)
    })

    it.each([
        [[], 0, 0],
        [['widget.viewAny'], 1, 0],
        [['widget_instance.viewAny'], 0, 1],
    ])('add drawer with %j', async (keys, library, catalog) => {
        keys.forEach((key) => granted.add(key))
        await open(AreaAddDrawer, { open: true, layout, slot: { key: 'site.header', supported_scope_types: ['global'] } })
        expect(api.listPlaceableWidgets).toHaveBeenCalledTimes(library)
        expect(api.listWidgetDefinitionCatalog).toHaveBeenCalledTimes(catalog)
    })
})
