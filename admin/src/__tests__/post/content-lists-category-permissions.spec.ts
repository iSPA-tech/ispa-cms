import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import ajax from '@/ajax'
import { renderWithApp } from '@/test-utils/renderWithApp'
import PostManage from '../../../../cms/Content/admin/pages/manage.vue'
import PagesManage from '../../../../cms/Content/admin/pages/pages.vue'
import QaManage from '../../../../cms/Content/admin/pages/qa-manage.vue'

vi.mock('@/config', async (importOriginal) => ({ ...(await importOriginal<Record<string, unknown>>()) }))

const mockedAjax = vi.mocked(ajax)

const render = async (component: any, name: string, permissions: string[]) => {
    const { wrapper } = await renderWithApp(component, {
        route: { name, path: `/${name}` },
        permissions,
        global: {
            plugins: [[VueQueryPlugin, { queryClient: new QueryClient({ defaultOptions: { queries: { retry: false } } }) }]],
        } as any,
        globalStubs: {
            breadcrumbs: { template: '<div><slot /></div>' },
            'i-icon': { template: '<span />' },
            'i-filter': {
                props: ['schema'],
                template: '<div><span v-for="field in schema" :key="field.key" data-filter :data-key="field.key" /></div>',
                methods: { getValues: () => ({}), applyRoute: () => {} },
            },
            'i-bulk-action': {
                props: ['actions'],
                template: '<div><span v-for="action in actions" :key="action.key" data-bulk :data-key="action.key" /></div>',
            },
            'no-permission-error': { template: '<div />' },
            'a-table': { template: '<table />' },
            'i-table': { template: '<table />' },
        },
    })
    await flushPromises()
    const keys = (selector: string) => wrapper.findAll(selector).map((node: any) => node.attributes('data-key'))
    return { filters: keys('[data-filter]'), bulk: keys('[data-bulk]') }
}

// An account without category.viewAny got a category field, and a "change category" action, with nothing to choose.
describe('category controls of the content lists follow category.viewAny', () => {
    const post = ['post.viewAny', 'post.update', 'category.view', 'category.update']

    beforeEach(() => {
        mockedAjax.get.mockReset()
        mockedAjax.get.mockResolvedValue({ data: { data: [] } })
    })

    it.each([
        ['posts', PostManage, 'post-post'],
        ['pages', PagesManage, 'post-page'],
        ['questions', QaManage, 'post-qa'],
    ])('%s: the category filter', async (_label, component, name) => {
        expect((await render(component, name, post)).filters).toEqual(['keywords', 'status'])
        expect((await render(component, name, [...post, 'category.viewAny'])).filters).toEqual(['keywords', 'categoryId', 'status'])
    })

    it.each([
        ['posts', PostManage, 'post-post'],
        ['pages', PagesManage, 'post-page'],
    ])('%s: the "change category" bulk action', async (_label, component, name) => {
        const without = (await render(component, name, post)).bulk
        expect(without).toContain('publish')
        expect(without).not.toContain('change-category')
        expect((await render(component, name, [...post, 'category.viewAny'])).bulk).toContain('change-category')
    })
})

// The pages list drew publish, unpublish and delete for every account that could open it; the posts list already
// followed the keys the server asks (post.update, post.delete).
describe('bulk actions of the pages list follow the post keys', () => {
    beforeEach(() => {
        mockedAjax.get.mockReset()
        mockedAjax.get.mockResolvedValue({ data: { data: [] } })
    })

    it('draws no bulk action for a view-only account', async () => {
        expect((await render(PagesManage, 'post-page', ['post.viewAny', 'category.viewAny'])).bulk).toEqual([])
    })

    it('draws publish, unpublish and the category change with post.update, and no delete', async () => {
        const bulk = (await render(PagesManage, 'post-page', ['post.viewAny', 'post.update', 'category.viewAny'])).bulk
        expect(bulk).toEqual(['publish', 'unpublish', 'change-category'])
    })

    it('draws delete only with post.delete: update does not include it', async () => {
        expect((await render(PagesManage, 'post-page', ['post.viewAny', 'post.delete'])).bulk).toEqual(['delete'])
    })
})
