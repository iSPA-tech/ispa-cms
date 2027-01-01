/**
 * Permission Contract, admin side: check C7, a control is drawn with its key and not without it.
 *
 * For the controls no screen spec proves (`helpers/permission-contract-controls.ts`), the real page is mounted with the
 * real element components, once for each set of keys that matters: only the opening keys, every other key of the same
 * groups, each single key of a combined rule, and the smallest sets that satisfy the rule. Components of the removed
 * Ant Design package are not stubbed: a page that still names one draws nothing here, as in the admin.
 *
 * Whether every control of the contract is either mounted here or proven elsewhere is checked by
 * `permission-contract.spec.ts`.
 */
import { flushPromises } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { IspaElement } from '@ispa-tech/element-vue'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import ajax from '@/ajax'
import { renderWithApp } from '@/test-utils/renderWithApp'
import { mountedScreens } from '../helpers/permission-contract-controls'
import {
    catalog, contract, contractTitle, available, keysOf, minimalSets, openIssues, satisfied, staleExceptions, type Issue, type Needs,
} from '../helpers/permission-contract'

vi.mock('@/config', async (importOriginal) => ({ ...(await importOriginal<Record<string, unknown>>()) }))
vi.mock('@/runtime', async () => {
    const { ref } = await import('vue')
    const row = { path: 'xa', status: 'published', for_web: true, for_adm: true, for_app: true, default_web: false, default_adm: false, default_app: false }
    const data = [{ ...row, id: 1, name: 'Live language', deleted_at: null }, { ...row, id: 2, name: 'Removed language', deleted_at: '2026-10-01 00:00:00' }]
    return { useAppRuntime: () => ({ locale: ref('en'), languages: ref({ data }) }) }
})

const groupOf = (key: string) => key.slice(0, key.lastIndexOf('.'))

/** The sets of keys a control is drawn for, each on top of the keys that open the screen. */
const keySets = (opensWith: Needs, needs: Needs, defined: string[]): string[][] => {
    const opening = minimalSets(opensWith)[0]
    const needed = keysOf(needs)
    const groups = [...needed, ...opening].map(groupOf)
    const others = defined.filter((key) => groups.includes(groupOf(key)) && !needed.includes(key))
    return [[], others, ...needed.map((key) => [key]), ...minimalSets(needs)].map((keys) => [...new Set([...opening, ...keys])])
}

/** Draws a control for each set of keys and compares it with the rule. One issue for each kind of disagreement. */
const checkControl = async (where: string, needs: Needs, sets: string[][], draw: (keys: string[]) => Promise<boolean[]>): Promise<Issue[]> => {
    const wrong: Record<string, string[]> = {}
    for (const keys of sets) {
        const expected = satisfied(needs, keys)
        const parts = await draw(keys)
        if (parts.length === 0 || parts.some((drawn) => drawn !== expected)) {
            ;(wrong[expected ? 'absent with its key' : 'drawn without its key'] ??= []).push(keys.join(' + '))
        }
    }
    return Object.entries(wrong).map(([kind, detail]) => ({ where: `C7 ${where}: ${kind}`, detail: detail.join('; ') }))
}

const mountScreen = async (id: string, permissions: string[]) => {
    const { load, answers, shows } = mountedScreens[id]
    vi.mocked(ajax).get.mockImplementation((url: any) => {
        const path = String(url).replace(/^\//, '')
        // The app loads its texts once; the screens under test show the keys.
        if (path.includes('/i18n/')) return Promise.resolve({ data: {} })
        return path in answers ? Promise.resolve({ data: answers[path] }) : Promise.reject(new Error(`Unexpected GET ${url}`))
    })
    const { wrapper } = await renderWithApp((await load()).default, {
        withAntd: false,
        route: { name: 'contract-screen', path: '/contract-screen' },
        routes: ['language-create', 'language-update', 'province-update'].map((name) => ({ path: `/${name}/:id?`, name, component: { template: '<div />' } })),
        permissions,
        global: {
            plugins: [
                [VueQueryPlugin, { queryClient: new QueryClient({ defaultOptions: { queries: { retry: false } } }) }],
                [IspaElement, { router: true }],
            ],
            provide: { languageRefetch: vi.fn() },
        } as any,
        globalMocks: { $isMobile: () => false },
        globalStubs: {
            breadcrumbs: { template: '<header><slot /></header>' },
            'i-box': { template: '<section><slot /></section>' },
            'i-icon': { props: ['icon'], template: '<i :data-icon="icon" />' },
            'select-input-enumerate-type': { template: '<div />' },
            'no-permission-error': { template: '<div data-no-permission />' },
        },
    })
    await flushPromises()
    expect(wrapper.text(), `the list of ${id} is drawn`).toContain(shows)
    return wrapper
}

describe.skipIf(!available)(contractTitle('Permission contract: controls'), () => {
    const cases = Object.entries(mountedScreens).flatMap(([id, screen]) => Object.keys(screen.controls).map((name) => [id, name] as const))

    beforeEach(() => {
        vi.mocked(ajax).get.mockReset()
    })

    it.each(cases)('C7: %s draws "%s" only with its key', async (id, name) => {
        const entry = contract.contracts.find((item) => item.id === id)
        const control = entry?.controls?.find((item) => item.name === name)
        expect(control, `${id} declares the control "${name}"`).toBeTruthy()

        const where = `${id} control ${name}`
        const issues = await checkControl(where, control!.needs, keySets(entry!.opens_with!, control!.needs, catalog), async (keys) => {
            const page = await mountScreen(id, keys)
            const drawn = mountedScreens[id].controls[name](page)
            page.unmount()
            return drawn
        })

        expect(openIssues(issues, contract.exceptions)).toEqual([])
        expect(staleExceptions(issues, contract.exceptions, `C7 ${where}:`)).toEqual([])
    })
})

describe('Permission contract controls self-tests', () => {
    const kinds = async (needs: Needs, drawn: (keys: string[]) => boolean[]) =>
        (await checkControl('x', needs, keySets('a.viewAny', needs, ['a.viewAny', 'a.one', 'a.two', 'a.three', 'b.one']), async (keys) => drawn(keys))).map((issue) => issue.where)

    it('draws for the opening keys, the other keys of the groups, each key alone and each sufficient set', () => {
        expect(keySets('a.viewAny', { allOf: ['a.one', 'a.two'] }, ['a.viewAny', 'a.one', 'a.two', 'a.three', 'b.one'])).toEqual([
            ['a.viewAny'], ['a.viewAny', 'a.three'], ['a.viewAny', 'a.one'], ['a.viewAny', 'a.two'], ['a.viewAny', 'a.one', 'a.two'],
        ])
    })

    it('accepts a control that follows its rule', async () => {
        expect(await kinds('a.one', (keys) => [keys.includes('a.one')])).toEqual([])
        expect(await kinds({ anyOf: ['a.one', 'a.two'] }, (keys) => [keys.includes('a.one') || keys.includes('a.two')])).toEqual([])
    })

    it.each<[string, Needs, (keys: string[]) => boolean[], string[]]>([
        ['a control drawn for everybody', 'a.one', () => [true], ['C7 x: drawn without its key']],
        ['a control never drawn', 'a.one', () => [false], ['C7 x: absent with its key']],
        ['a control that asks another key', 'a.one', (keys) => [keys.includes('a.three')], ['C7 x: drawn without its key', 'C7 x: absent with its key']],
        ['an allOf treated as anyOf', { allOf: ['a.one', 'a.two'] }, (keys) => [keys.includes('a.one') || keys.includes('a.two')], ['C7 x: drawn without its key']],
        ['a control of two parts with one ungated', 'a.one', (keys) => [keys.includes('a.one'), true], ['C7 x: drawn without its key']],
        ['a finder that looks at nothing', 'a.one', () => [], ['C7 x: drawn without its key', 'C7 x: absent with its key']],
    ])('finds %s', async (_name, needs, drawn, expected) => {
        expect(await kinds(needs, drawn)).toEqual(expected)
    })
})
