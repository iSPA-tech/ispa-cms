import { flushPromises } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { renderWithApp } from '@/test-utils/renderWithApp'
import { getHomepageSetting, searchFilterPosts } from '@/libs'
import Homepage from '../../../../cms/Core/admin/pages/setting/homepage.vue'

vi.mock('@/libs', () => ({
    getHomepageSetting: vi.fn(),
    updateHomepageSetting: vi.fn(),
    searchFilterPosts: vi.fn(),
}))

const stubs = { SelectInputPost: { template: '<div data-testid="page-select" />' }, 'i-icon': true }

const mountPage = async (permissions: string[]) => {
    const { wrapper } = await renderWithApp(Homepage, { permissions, globalStubs: stubs })
    await flushPromises()
    return wrapper
}

beforeEach(() => {
    vi.mocked(getHomepageSetting).mockReset().mockResolvedValue({ data: { homepage: 'static-page', static_id: '12' } })
    vi.mocked(searchFilterPosts).mockReset().mockResolvedValue({ data: [{ id: 12, name: 'About us' }] })
})

describe('home page setting', () => {
    it('draws the form and the Save button for setting.update', async () => {
        const wrapper = await mountPage(['setting.viewAny', 'setting.update', 'post.viewAny'])
        expect(wrapper.find('[data-testid="homepage-save-bar"] button').exists()).toBe(true)
        expect(wrapper.find('[data-testid="page-select"]').exists()).toBe(true)
        expect(wrapper.find('[data-testid="homepage-value"]').exists()).toBe(false)
        expect(searchFilterPosts).not.toHaveBeenCalled()
    })

    it('keeps the saved page as text, without the page picker, for setting.update without post.viewAny', async () => {
        const wrapper = await mountPage(['setting.viewAny', 'setting.update'])
        expect(wrapper.find('[data-testid="homepage-save-bar"] button').exists()).toBe(true)
        expect(wrapper.find('[data-testid="page-select"]').exists()).toBe(false)
        expect(wrapper.get('[data-testid="homepage-page-value"]').text()).toBe('#12')
        expect(searchFilterPosts).not.toHaveBeenCalled()
    })

    it('shows the chosen option and page as text, without Save, for a read-only account', async () => {
        const wrapper = await mountPage(['setting.viewAny', 'post.viewAny'])
        expect(wrapper.find('[data-testid="homepage-save-bar"]').exists()).toBe(false)
        expect(wrapper.find('input, select, [data-testid="page-select"]').exists()).toBe(false)
        expect(wrapper.get('[data-testid="homepage-value"]').text()).toBe('text.s.homepage_static')
        expect(wrapper.get('[data-testid="homepage-page-value"]').text()).toBe('About us')
    })

    it('does not ask for pages without post.viewAny and shows the page number', async () => {
        const wrapper = await mountPage(['setting.viewAny'])
        expect(searchFilterPosts).not.toHaveBeenCalled()
        expect(wrapper.get('[data-testid="homepage-page-value"]').text()).toBe('#12')
    })

    it('shows no page row when the home page is not a static page', async () => {
        vi.mocked(getHomepageSetting).mockResolvedValue({ data: { homepage: 'latest-post', static_id: null } })
        const wrapper = await mountPage(['setting.viewAny'])
        expect(wrapper.get('[data-testid="homepage-value"]').text()).toBe('text.s.homepage_latest_blog')
        expect(wrapper.find('[data-testid="homepage-page-value"]').exists()).toBe(false)
    })
})
