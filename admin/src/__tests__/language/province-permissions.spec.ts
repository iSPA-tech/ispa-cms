import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import ajax from '@/ajax'
import { renderWithApp } from '@/test-utils/renderWithApp'
import ProvinceManage from '../../../../cms/Core/admin/pages/language/province.vue'

const mockedAjax = vi.mocked(ajax)

// Finding F10 (2026-12-29): the page asked for the tree even where it only shows "no permission".
describe('provinces list follows province.viewAny', () => {
    const render = async (permissions: string[]) => {
        const { wrapper } = await renderWithApp(ProvinceManage, {
            permissions,
            globalStubs: {
                breadcrumbs: { template: '<div><slot /></div>' },
                'i-box': { template: '<div data-list><slot /></div>' },
                'i-empty': { template: '<div />' },
                'i-tree': { template: '<div />' },
                'no-permission-error': { template: '<div data-no-permission />' },
            },
        })
        await flushPromises()
        return wrapper
    }

    beforeEach(() => {
        mockedAjax.get.mockReset()
        mockedAjax.get.mockResolvedValue({ data: { status: 'success', data: [] } })
    })

    it('does not load the tree with language.viewAny or province.update alone', async () => {
        const wrapper = await render(['language.viewAny', 'province.update'])
        expect(wrapper.find('[data-no-permission]').exists()).toBe(true)
        expect(mockedAjax.get).not.toHaveBeenCalled()
    })

    it('loads the tree with province.viewAny', async () => {
        const wrapper = await render(['province.viewAny'])
        expect(wrapper.find('[data-list]').exists()).toBe(true)
        expect(mockedAjax.get).toHaveBeenCalledTimes(1)
        expect(mockedAjax.get.mock.calls[0][0]).toBe('province/getFolderTree/0')
    })
})
