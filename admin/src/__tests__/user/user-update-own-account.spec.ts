import { flushPromises } from '@vue/test-utils'
import { ref } from 'vue'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { IspaElement } from '@ispa-tech/element-vue'
import { renderWithApp } from '@/test-utils/renderWithApp'
import UserShell from '../../../../cms/Core/admin/pages/user/user.vue'
import UserUpdate from '../../../../cms/Core/admin/pages/user/update.vue'

/*
 * Milestone 5: nobody changes their own roles or account type (the server refuses it), so the edit form does not
 * draw those two fields on the account of the person who is signed in. On another account they follow `user.role`
 * and `user.type`.
 */

const ajax = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn(), post: vi.fn() }))
const granted = vi.hoisted(() => ({ keys: [] as string[] }))
const storage = vi.hoisted(() => new Map<string, any>())
const accountKeys = vi.hoisted(() => new Set<string>(['CACHE_KEY_ACCOUNT_DATA', 'iSpa-app-localhost-account-data-test-build']))

// The signed-in account, as the pages read it
vi.mock('@vueuse/core', async (importOriginal) => {
    const vue = await import('vue')
    return {
        ...(await importOriginal<typeof import('@vueuse/core')>()),
        useStorage: (key: string, initialValue: any) => {
            // The pages build the account key from the app name; the spec keeps one account under one name
            const name = /account[-_]data/i.test(key) ? 'account' : key
            if (name === 'account') accountKeys.add(key)
            if (!storage.has(name)) storage.set(name, vue.ref(initialValue))
            return storage.get(name)
        },
    }
})

vi.mock('@/ajax', () => ({ default: ajax }))
vi.mock('@/mixins', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@/mixins')>()),
    iAlert: vi.fn(),
    rule: (key: string) => granted.keys.includes(key),
}))
vi.mock('@/runtime', async () => {
    const { ref } = await import('vue')
    return { useAppRuntime: () => ({ locale: ref('en') }) }
})

const UUID = '0193f0e0-0000-7000-8000-000000000012'

const mountFor = async (signedInId: number, keys: string[]) => {
    granted.keys = keys
    storage.clear()
    storage.set('account', ref({ id: signedInId, name: 'Staff' }))
    // A page that reads the browser storage itself sees the same account
    localStorage.clear()
    for (const key of accountKeys) localStorage.setItem(key, JSON.stringify({ id: signedInId, name: 'Staff' }))
    ajax.get.mockImplementation(async (url: string) => {
        if (url === `user/${UUID}/edit`) {
            return {
                data: {
                    status: 'success',
                    data: { id: 12, uuid: UUID, name: 'An', username: 'an', email: 'an@example.test', type: 0, status: 'user_active', roles: [], avatar: null, meta: {} },
                },
            }
        }
        return { data: { status: 'success', data: [] } }
    })
    const { wrapper } = await renderWithApp(UserShell, {
        attachTo: document.body,
        withAntd: false,
        route: { name: 'user-update', params: { uuid: UUID } },
        routes: [
            { path: '/user/update/:uuid', name: 'user-update', component: UserUpdate },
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
            'no-permission-error': true,
        },
    })
    await flushPromises()
    await flushPromises()
    return {
        roles: wrapper.find('[data-testid="roles-field"]').exists(),
        type: wrapper.text().includes('text.u.type'),
        form: wrapper.find('form').exists(),
    }
}

describe('user edit form, roles and account type', () => {
    beforeEach(() => {
        document.body.innerHTML = ''
    })

    it('draws both fields on another account with user.role and user.type', async () => {
        expect(await mountFor(99, ['user.update', 'user.role', 'user.type'])).toEqual({ roles: true, type: true, form: true })
    })

    it('draws neither field on the own account, whatever the keys', async () => {
        expect(await mountFor(12, ['user.update', 'user.role', 'user.type'])).toEqual({ roles: false, type: false, form: true })
    })

    it('draws only the role field on another account with user.role', async () => {
        expect(await mountFor(99, ['user.update', 'user.role'])).toEqual({ roles: true, type: false, form: true })
    })

    it('draws only the type field on another account with user.type', async () => {
        expect(await mountFor(99, ['user.update', 'user.type'])).toEqual({ roles: false, type: true, form: true })
    })

    it('draws neither field on another account without the two keys', async () => {
        expect(await mountFor(99, ['user.update'])).toEqual({ roles: false, type: false, form: true })
    })
})
