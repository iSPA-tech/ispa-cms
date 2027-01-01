import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import ajax from '@/ajax'
import { renderWithApp } from '@/test-utils/renderWithApp'
import UserShell from '../../../../cms/Core/admin/pages/user/user.vue'

/**
 * Defect D3 (2026-12-29): the shell of the user screens asked for the extra-information fields
 * (`GET meta-class?target=User`, which needs `meta_class.viewAny`) on every user screen. An account with `user.viewAny`
 * only got "no permission" messages on the list, which never shows those fields. The shell now asks only on the two
 * form screens, and asks the form's own endpoint (`users/form-meta`: user.create or user.update) instead of the Meta
 * Class settings list.
 */
const mockedAjax = vi.mocked(ajax)
const child = { template: '<div />' }

const metaCalls = async (name: string, path: string) => {
    await renderWithApp(UserShell, {
        route: { name, path },
        routes: [
            { path: '/user/manage', name: 'user-manage', component: child },
            { path: '/user/dashboard', name: 'user-dashboard', component: child },
            { path: '/user/create', name: 'user-create', component: child },
            { path: '/user/:uuid', name: 'user-detail', component: child },
            { path: '/user/:uuid/edit', name: 'user-update', component: child },
        ].filter((route) => route.name !== name),
        permissions: ['user.viewAny'],
        global: { plugins: [[VueQueryPlugin, { queryClient: new QueryClient({ defaultOptions: { queries: { retry: false } } }) }]] },
    })
    await flushPromises()

    // The Meta Class settings list (`meta_class.viewAny`) is never asked from a user screen (finding F5).
    expect(mockedAjax.get.mock.calls.filter(([url]) => String(url).includes('meta-class'))).toEqual([])

    return mockedAjax.get.mock.calls.filter(([url]) => url === '/users/form-meta').length
}

describe('user screens shell and the extra-information request (D3)', () => {
    beforeEach(() => {
        mockedAjax.get.mockReset()
        mockedAjax.get.mockResolvedValue({ data: { data: [] } })
    })

    it('does not ask for the extra-information fields on the list', async () => {
        expect(await metaCalls('user-manage', '/user/manage')).toBe(0)
    })

    it('does not ask for them on the dashboard or the detail screen', async () => {
        expect(await metaCalls('user-dashboard', '/user/dashboard')).toBe(0)
        expect(await metaCalls('user-detail', '/user/abc')).toBe(0)
    })

    it('asks for them on the create and edit screens', async () => {
        expect(await metaCalls('user-create', '/user/create')).toBe(1)
        mockedAjax.get.mockClear()
        expect(await metaCalls('user-update', '/user/abc/edit')).toBe(1)
    })

    it('keeps the create and edit forms on the form endpoint too', async () => {
        const { readFileSync } = await import('node:fs')
        const { resolve } = await import('node:path')
        for (const page of ['create.vue', 'update.vue', 'user.vue']) {
            const source = readFileSync(resolve(__dirname, '../../../../cms/Core/admin/pages/user', page), 'utf8')
            expect(source, page).not.toContain('useMetaClasses')
            expect(source, page).toContain('useUserFormMeta(')
        }
    })
})
