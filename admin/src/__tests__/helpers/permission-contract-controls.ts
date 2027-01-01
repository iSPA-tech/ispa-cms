import type { VueWrapper } from '@vue/test-utils'

/**
 * Controls of the permission contract that no screen spec proves: how to mount the screen and how to recognise each
 * control. `permission-contract-controls.spec.ts` draws them for every relevant set of keys; the names are those of the
 * contract entry. A finder returns one boolean for each element the control consists of.
 */
type Finder = (page: VueWrapper<any>) => boolean[]
type MountedScreen = {
    load: () => Promise<{ default: any }>
    /** What the API answers to the GET calls of the screen. */
    answers: Record<string, unknown>
    /** Text of a row: proof that the list itself was drawn when a control is missing. */
    shows: string
    controls: Record<string, Finder>
}

const has = (selector: string): Finder => (page) => [page.find(selector).exists()]
const success = (data: unknown) => ({ status: 'success', data })

export const mountedScreens: Record<string, MountedScreen> = {
    'menu.list': {
        load: () => import('../../../../cms/Core/admin/pages/setting/menu.vue'),
        answers: { menu: success({ data: [{ id: 7, name: 'Main menu', group_key: 'main_menu', items: [] }] }), enumerate: success([]) },
        shows: 'Main menu',
        controls: {
            create: (page) => [page.findAll('button').some((button) => button.text() === 'nav.b.create')],
            edit: has('[aria-label="nav.b.edit Main menu"]'),
            delete: has('[aria-label="nav.b.delete Main menu"]'),
        },
    },
    'province.list': {
        load: () => import('../../../../cms/Core/admin/pages/language/province.vue'),
        answers: { 'province/getFolderTree/0': success([{ id: 1, uuid: 'p-1', name: 'Hanoi', type: 1, children_count: 0 }]) },
        shows: 'Hanoi',
        controls: {
            edit: has('[aria-label="nav.b.edit Hanoi"]'),
            delete: has('[aria-label="nav.b.delete Hanoi"]'),
        },
    },
    'enumerate.list': {
        load: () => import('../../../../cms/Core/admin/pages/setting/enumerate.vue'),
        answers: {
            enumerate: success({ data: [{ id: 5, name: 'On sale', enum_key: 'selling', type: 'status', type_id: 2 }], total: 1 }),
            'enumerate-type': success([{ id: 2, name: 'Status', key_name: 'status' }]),
        },
        shows: 'On sale',
        controls: {
            'create form': has('form'),
            delete: has('[data-icon="delete"]'),
        },
    },
    'language.list': {
        load: () => import('../../../../cms/Core/admin/pages/language/manage.vue'),
        answers: {},
        shows: 'Live language',
        controls: {
            'edit and platform switches': (page) => [
                page.find('[aria-label="nav.b.update"]').exists(),
                page.findAll('[data-language-id="1"][data-column="for_web"] button').some((node) => !(node.element as HTMLButtonElement).disabled),
            ],
            restore: has('[aria-label="nav.b.restore"]'),
        },
    },
}

/** The controls of a contract entry that are mounted here. */
export const mountedControlsOf = (id: string): string[] => Object.keys(mountedScreens[id]?.controls ?? {})
