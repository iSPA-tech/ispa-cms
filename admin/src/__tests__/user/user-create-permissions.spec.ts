import { flushPromises } from '@vue/test-utils'
import { ref } from 'vue'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { IspaElement } from '@ispa-tech/element-vue'
import { renderWithApp } from '@/test-utils/renderWithApp'
import UserShell from '../../../../cms/Core/admin/pages/user/user.vue'
import UserCreate from '../../../../cms/Core/admin/pages/user/create.vue'

/*
 * The create form follows the permission contract (user.form.create): the server creates a user only for `user.create`
 * and `user.role` together, and lets the creator choose the account type only with `user.type`.
 */

const ajax = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn(), post: vi.fn() }))
const granted = vi.hoisted(() => ({ keys: [] as string[] }))
const storage = vi.hoisted(() => new Map<string, any>())

vi.mock('@vueuse/core', async (importOriginal) => {
    const vue = await import('vue')
    return {
        ...(await importOriginal<typeof import('@vueuse/core')>()),
        useStorage: (key: string, initialValue: any) => {
            if (!storage.has(key)) storage.set(key, vue.ref(/account[-_]data/i.test(key) ? { id: 99, name: 'Staff' } : initialValue))
            return storage.get(key)
        },
    }
})

vi.mock('@/ajax', () => ({ default: ajax }))
vi.mock('@/mixins', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@/mixins')>()),
    iAlert: vi.fn(),
    rule: (key: string) => granted.keys.includes(key),
}))
vi.mock('@/runtime', () => ({ useAppRuntime: () => ({ locale: ref('en') }) }))

const mountWith = async (keys: string[]) => {
    granted.keys = keys
    const { wrapper } = await renderWithApp(UserShell, {
        attachTo: document.body,
        withAntd: false,
        route: { name: 'user-create' },
        routes: [
            { path: '/user/create', name: 'user-create', component: UserCreate },
            { path: '/user/manage', name: 'user-manage', component: { template: '<div />' } },
        ],
        global: {
            plugins: [
                [VueQueryPlugin, { queryClient: new QueryClient({ defaultOptions: { queries: { retry: false } } }) }],
                [IspaElement, { router: true }],
            ],
        } as any,
        globalStubs: {
            breadcrumbs: { template: '<header><slot /></header>' },
            'i-box': { template: '<section><slot /></section>' },
            'i-icon': true,
            'media-selection': true,
            'select-input-user-role': { template: '<div data-testid="roles-field" />' },
            'meta-attribute-input': true,
            'no-permission-error': { template: '<div data-testid="no-permission" />' },
        },
    })
    await flushPromises()
    await flushPromises()
    const drawn = {
        form: wrapper.find('form').exists(),
        roles: wrapper.find('[data-testid="roles-field"]').exists(),
        type: wrapper.text().includes('text.u.type'),
        refused: wrapper.find('[data-testid="no-permission"]').exists(),
    }
    wrapper.unmount()
    return drawn
}

describe('user create form follows its keys', () => {
    beforeEach(() => {
        document.body.innerHTML = ''
        localStorage.clear()
        storage.clear()
        ajax.get.mockResolvedValue({ data: { status: 'success', data: [] } })
    })

    it('draws no form, so no role field, without user.role', async () => {
        expect(await mountWith(['user.create', 'user.type'])).toEqual({ form: false, roles: false, type: false, refused: true })
    })

    it('draws the role field and no type field with user.create and user.role', async () => {
        expect(await mountWith(['user.create', 'user.role'])).toEqual({ form: true, roles: true, type: false, refused: false })
    })

    it('draws the type field with user.type', async () => {
        expect(await mountWith(['user.create', 'user.role', 'user.type'])).toEqual({ form: true, roles: true, type: true, refused: false })
    })
})
