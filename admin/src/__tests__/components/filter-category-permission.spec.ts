import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import ajax from '@/ajax'

vi.mock('@/config', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    CATEGORY_TYPE_STR_POST: 'article',
}))

const mockedAjax = vi.mocked(ajax)

// Defect D7 (admin permission pass, 2026-12-29): the shared list filter asked for the categories on its own. With real
// permission checks an account that may open the posts list but holds no category.viewAny got "no permission"
// messages there. The filter now asks only for an account that may read categories.
describe('filter bar category list follows category.viewAny', () => {
    const categoryCalls = () => mockedAjax.get.mock.calls.filter(([url]) => url === 'category').length

    const mountFilter = async (permissions: string[], allowedFields: string[]) => {
        const { renderWithApp } = await import('@/test-utils/renderWithApp')
        const Filter = (await import('@/components/filter.vue')).default
        const { wrapper } = await renderWithApp(Filter, {
            props: { allowedFields, module: 'post' },
            permissions,
            globalStubs: {
                'i-select': { template: '<select />' },
                'i-cascader': { template: '<div data-category-field />' },
                'select-input-status': { template: '<select />' },
            },
            global: { plugins: [[VueQueryPlugin, { queryClient: new QueryClient({ defaultOptions: { queries: { retry: false } } }) }]] },
        })
        await flushPromises()
        return wrapper
    }

    beforeEach(() => {
        mockedAjax.get.mockReset()
        mockedAjax.get.mockResolvedValue({ data: { data: [] } })
    })

    it('does not ask without category.viewAny', async () => {
        await mountFilter(['post.viewAny'], ['categoryId'])
        expect(categoryCalls()).toBe(0)
    })

    it('asks with category.viewAny when the list has a category filter', async () => {
        await mountFilter(['post.viewAny', 'category.viewAny'], ['categoryId'])
        expect(categoryCalls()).toBe(1)
    })

    it('shows the category field only with category.viewAny', async () => {
        const field = '[data-category-field]'
        expect((await mountFilter(['post.viewAny', 'category.view'], ['categoryId'])).find(field).exists()).toBe(false)
        expect((await mountFilter(['post.viewAny', 'category.viewAny'], ['categoryId'])).find(field).exists()).toBe(true)
    })

    it('still does not ask when the list has no category filter', async () => {
        await mountFilter(['post.viewAny', 'category.viewAny'], ['keyword'])
        expect(categoryCalls()).toBe(0)
    })
})
