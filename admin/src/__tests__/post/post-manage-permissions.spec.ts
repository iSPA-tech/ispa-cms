import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import ajax from '@/ajax'
import { message } from '@ispa-tech/element-vue'
import { renderWithApp } from '@/test-utils/renderWithApp'
import PostManage from '../../../../cms/Content/admin/pages/manage.vue'

vi.mock('@ispa-tech/element-vue', async (importOriginal) => ({ ...(await importOriginal<object>()), message: {
        error: vi.fn(),
        success: vi.fn(),
        warning: vi.fn(),
    } }))

vi.mock('@/config', () => ({
    CATEGORY_TYPE: { article: 0 },
    CATEGORY_TYPE_STR_POST: 'article',
    CACHE_KEY_ACCOUNT_DATA: 'CACHE_KEY_ACCOUNT_DATA',
    COOKIE_KEY_LOCALE: 'iSpa-locale',
    defaultLocale: 'en',
    basePath: '/iPanel/',
    apiUrl: 'https://example.com/',
    url: 'https://example.com/',
    cookie: { get: vi.fn(), set: vi.fn(), remove: vi.fn(), getAll: vi.fn() },
}))

const mockedAjax = vi.mocked(ajax)

const postRow = {
    id: 7,
    uuid: 'post-uuid-1',
    name: 'Tổng thống Hàn Quốc cảm ơn Tòa Thánh',
    slug: 'vatican-news-tong-thong-han-quoc-cam-on-toa-thanh',
    status: 'status_draft',
    isPublished: false,
    isDeleted: false,
    category: { name: 'Thế giới' },
    image: null,
    created_at: '2026-09-19 09:15:00',
    published_at: '2026-09-18 14:30:00',
    author: { id: 3, username: 'editor', name: 'Nguyễn Văn A' },
}

const renderPostManage = async (permissions: string[]) => {
    const queryClient = new QueryClient({
        defaultOptions: {
            queries: { retry: false },
            mutations: { retry: false },
        },
    })

    return renderWithApp(PostManage, {
        route: { name: 'post-post', path: '/post/post' },
        permissions,
        global: {
            plugins: [[VueQueryPlugin, { queryClient }]],
        },
        globalStubs: {
            breadcrumbs: { template: '<div><slot /></div>' },
            'i-button': { template: '<button type="button"><slot /></button>' },
            'i-icon': { template: '<span />' },
            'i-filter': {
                template: '<div />',
                methods: { getValues: () => ({}), applyRoute: () => {} },
            },
            'i-bulk-action': {
                props: ['actions'],
                template: '<div><span v-for="action in actions" :key="action.key" data-bulk :data-key="action.key" /><slot name="extra-actions" :disabled="false" /></div>',
            },
            'image-v3': { template: '<img />' },
            'no-permission-error': { template: '<div />' },
            'a-skeleton': { template: '<div />' },
            'i-skeleton': { template: '<div />' },
            'a-table': {
                props: ['columns', 'dataSource'],
                template: `<table>
                    <thead><tr><th v-for="column in columns" :key="column.key || 'actions'" :data-column="column.key">
                        <slot name="headerCell" :column="column">{{ column.title }}</slot>
                    </th></tr></thead>
                    <tbody><tr v-for="row in dataSource" :key="row.uuid">
                        <td v-for="column in columns" :key="column.key || 'actions'" :data-column="column.key">
                            <slot name="bodyCell" :column="column" :record="row" />
                        </td>
                    </tr></tbody>
                </table>`,
            },
        },
    })
}


/**
 * Permission contract of the posts list (defect D1). The server side is PostController plus AbstractModelPolicy:
 * create needs post.create; view and update need the permission or the row belongs to the account (`user_id`); delete
 * needs post.delete and restore needs post.restore or post.delete, with no owner exception in practice; the status
 * switch (PUT post/{uuid}/quick) needs post.update with no owner exception. The server side of each line is proven in
 * ispa-cms cms/Content/tests/Feature/PostPermissionMatrixTest.php. A control the account may not use is not drawn.
 */
const OTHERS = { ...postRow, user_id: 99 }
const DELETED = { ...postRow, id: 9, uuid: 'post-uuid-3', user_id: 99, isDeleted: true }
const OWN = { ...postRow, id: 10, uuid: 'post-uuid-4', user_id: 'test-account' }
// The author's own rows outside the author rule of PostPolicy (own draft only): waiting for approval, published, and
// a deleted post that was published; plus the author's own deleted draft, which they may bring back.
const OWN_PENDING = { ...OWN, id: 11, uuid: 'post-uuid-5', status: 'status_pending' }
const OWN_PUBLISHED = { ...OWN, id: 12, uuid: 'post-uuid-6', status: 'status_published', isPublished: true }
const OWN_DELETED_PUBLISHED = { ...OWN_PUBLISHED, id: 13, uuid: 'post-uuid-7', isDeleted: true }
const OWN_DELETED_DRAFT = { ...OWN, id: 14, uuid: 'post-uuid-8', isDeleted: true }

const seen = (wrapper: any) => {
    const rows = wrapper.findAll('tbody tr')
    const has = (row: any, id: string) => row.find(`[data-testid="${id}"]`).exists()
    const rowState = (row: any) => ['post-row-view', 'post-row-edit', 'post-row-delete', 'post-row-restore', 'post-status']
        .filter((id) => has(row, id))
        .map((id) => id.replace('post-row-', '').replace('post-', ''))
    return {
        create: wrapper.find('[data-testid="post-create"]').exists(),
        comments: wrapper.find('[data-testid="post-comments"]').exists(),
        bulk: wrapper.findAll('[data-bulk]').map((node: any) => node.attributes('data-key')),
        bulkAuthors: wrapper.find('[data-bulk-authors-open]').exists(),
        others: rowState(rows[0]),
        deleted: rowState(rows[1]),
        own: rowState(rows[2]),
        ownLeftDraft: [rows[3], rows[4], rows[5]].map(rowState),
        ownDeletedDraft: rowState(rows[6]),
    }
}

const mountWith = async (permissions: string[]) => {
    const { wrapper } = await renderPostManage(['post.viewAny', ...permissions])
    await flushPromises()
    return seen(wrapper)
}

describe('PostManage controls follow the permission contract (D1)', () => {
    beforeEach(() => {
        mockedAjax.get.mockReset()
        mockedAjax.get.mockImplementation((url) => {
            if (url === 'post') {
                return Promise.resolve({
                    data: { data: { data: [OTHERS, DELETED, OWN, OWN_PENDING, OWN_PUBLISHED, OWN_DELETED_PUBLISHED, OWN_DELETED_DRAFT], currentPage: 1, perPage: 20, total: 7 } },
                })
            }
            if (url === 'category') return Promise.resolve({ data: { data: [] } })
            return Promise.reject(new Error(`Unexpected GET ${url}`))
        })
    })

    it('draws no action for an account that only has post.viewAny, except on its own rows', async () => {
        expect(await mountWith([])).toEqual({
            create: false,
            comments: false,
            bulk: [],
            bulkAuthors: false,
            others: [],
            deleted: [],
            // The author's own draft: view, edit and delete, never the status switch (publishing needs post.update).
            own: ['view', 'edit', 'delete'],
            // Once it has left draft, or was deleted after that, the author keeps the view only.
            ownLeftDraft: [['view'], ['view'], ['view']],
            ownDeletedDraft: ['view', 'edit', 'restore'],
        })
    })

    it('adds only the view button with post.view', async () => {
        const state = await mountWith(['post.view'])
        expect(state.others).toEqual(['view'])
        expect(state.deleted).toEqual(['view'])
        expect(state.create).toBe(false)
        expect(state.bulk).toEqual([])
    })

    it('adds only the create button with post.create', async () => {
        const state = await mountWith(['post.create'])
        expect(state.create).toBe(true)
        expect(state.others).toEqual([])
        expect(state.bulk).toEqual([])
    })

    it('adds edit, the status switch and the update bulk actions with post.update, not delete', async () => {
        const state = await mountWith(['post.update'])
        expect(state.others).toEqual(['edit', 'status'])
        expect(state.deleted).toEqual(['edit', 'status'])
        // The category change also needs category.viewAny: without the list there is nothing to choose.
        expect(state.bulk).toEqual(['publish', 'unpublish'])
        expect(state.bulkAuthors).toBe(true)
        expect(state.create).toBe(false)
    })

    it('adds the category change with post.update and category.viewAny together', async () => {
        expect((await mountWith(['post.update', 'category.viewAny'])).bulk).toEqual(['publish', 'unpublish', 'change-category'])
        expect((await mountWith(['category.viewAny'])).bulk).toEqual([])
    })

    it('adds delete, restore and the delete bulk action with post.delete, not edit', async () => {
        const state = await mountWith(['post.delete'])
        expect(state.others).toEqual(['delete'])
        expect(state.deleted).toEqual(['restore'])
        expect(state.bulk).toEqual(['delete'])
        expect(state.bulkAuthors).toBe(false)
    })

    it('shows restore with post.restore alone', async () => {
        const state = await mountWith(['post.restore'])
        expect(state.others).toEqual([])
        expect(state.deleted).toEqual(['restore'])
    })

    it('shows the comments button with comment.viewAny', async () => {
        expect((await mountWith(['comment.viewAny'])).comments).toBe(true)
    })

    it('keeps every control for an account with all post permissions', async () => {
        expect(
            await mountWith(['post.view', 'post.create', 'post.update', 'post.delete', 'post.restore', 'comment.viewAny', 'category.viewAny'])
        ).toEqual({
            create: true,
            comments: true,
            bulk: ['publish', 'unpublish', 'change-category', 'delete'],
            bulkAuthors: true,
            others: ['view', 'edit', 'delete', 'status'],
            deleted: ['view', 'edit', 'restore', 'status'],
            own: ['view', 'edit', 'delete', 'status'],
            ownLeftDraft: [['view', 'edit', 'delete', 'status'], ['view', 'edit', 'delete', 'status'], ['view', 'edit', 'restore', 'status']],
            ownDeletedDraft: ['view', 'edit', 'restore', 'status'],
        })
    })

    // Defect D7 (2026-12-29): the list asked for the category filter on its own, and an account without
    // category.viewAny got a "no permission" message on a list it may open.
    it('asks for the category filter only when the account may read categories', async () => {
        const categoryCalls = () => mockedAjax.get.mock.calls.filter(([url]) => url === 'category').length

        await mountWith([])
        expect(categoryCalls()).toBe(0)

        await mountWith(['category.viewAny'])
        expect(categoryCalls()).toBe(1)
    })
})
