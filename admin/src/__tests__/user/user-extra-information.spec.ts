import { flushPromises } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { IspaElement } from '@ispa-tech/element-vue'
import { renderWithApp } from '@/test-utils/renderWithApp'
import UserShell from '../../../../cms/Core/admin/pages/user/user.vue'
import UserUpdate from '../../../../cms/Core/admin/pages/user/update.vue'

/* Saving a user nobody changed sends back the extra information that was read, whichever request answers first. */

const ajax = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn(), post: vi.fn() }))

vi.mock('@/ajax', () => ({ default: ajax }))
vi.mock('@/mixins', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@/mixins')>()),
    iAlert: vi.fn(),
    rule: () => true,
}))
vi.mock('@/runtime', async () => {
    const { ref } = await import('vue')
    return { useAppRuntime: () => ({ locale: ref('en') }) }
})

const UUID = '0193f0e0-0000-7000-8000-000000000012'
const CLASSES = [
    {
        id: 1,
        name: 'Account',
        options: [
            { id: 11, name: 'birthday', type: 'date', input_type: 'date', is_filter: true, options: [] },
            { id: 12, name: 'website', type: 'string', input_type: 'url', is_filter: true, options: [] },
            { id: 13, name: 'gender', type: 'tinyInt', input_type: 'number', is_filter: true, options: [] },
            { id: 14, name: 'wedding', type: 'date', input_type: 'date', is_filter: true, options: [] },
        ],
    },
]
/** What the edit endpoint sends: it names the attribute `id`. */
const stored = () => ({
    id: 12,
    uuid: UUID,
    name: 'Nguyễn Văn An',
    username: 'nguyen-van-an',
    email: 'an@example.test',
    type: 3,
    status: 'user_active',
    roles: [],
    avatar: null,
    meta: {
        birthday: { meta_id: 1, class_id: 1, type: 'date', id: 11, value: '1990-05-19T17:00:00.000000Z' },
        website: { meta_id: 2, class_id: 1, type: 'string', id: 12, value: 'https://example.com' },
        gender: { meta_id: 3, class_id: 1, type: 'tinyInt', id: 13, value: 0 },
        wedding: { meta_id: 0, class_id: 1, type: 'date', id: 14, value: '' },
    },
})

const later = () => {
    let release = () => {}
    const gate = new Promise<void>((resolve) => (release = resolve))
    return { gate, release }
}

/** Open the edit page, let the two requests answer in the given order, save, and return what the server receives. */
const saveUntouched = async (first: 'user' | 'attributes') => {
    const user = later()
    const attributes = later()
    ajax.get.mockImplementation(async (url: string) => {
        if (url === `user/${UUID}/edit`) {
            await user.gate
            return { data: { status: 'success', data: stored() } }
        }
        if (url.includes('meta-class')) {
            await attributes.gate
            return { data: { status: 'success', data: { data: CLASSES } } }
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
            'select-input-user-role': true,
            'meta-attribute-input': true,
            'no-permission-error': true,
        },
    })
    for (const request of first === 'user' ? [user, attributes] : [attributes, user]) {
        await flushPromises()
        request.release()
        await flushPromises()
    }
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    const [url, body] = ajax.put.mock.calls.at(-1)!
    expect(url).toBe(`user/${UUID}`)
    const { meta } = JSON.parse(JSON.stringify(body))
    return Object.fromEntries(Object.entries<any>(meta).map(([name, { class_id, value }]) => [name, { class_id, value }]))
}

describe('user form, extra information', () => {
    beforeEach(() => {
        document.body.innerHTML = ''
        ajax.put.mockReset().mockResolvedValue({ data: { status: 'success', message: 'Saved' } })
    })

    it.each(['user', 'attributes'] as const)('keeps what was read when the %s request answers first', async (first) => {
        const sent = await saveUntouched(first)

        expect(sent).toMatchObject({
            birthday: { class_id: 1, value: '1990-05-19T17:00:00.000Z' },
            website: { class_id: 1, value: 'https://example.com' },
            gender: { class_id: 1, value: 0 },
        })
        expect(sent.wedding.value).toBeNull()
    })
})
