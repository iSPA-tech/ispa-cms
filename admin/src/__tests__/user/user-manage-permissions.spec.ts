import { beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick, ref } from 'vue'
import { renderWithApp } from '@/test-utils/renderWithApp'
import UserManage from '../../../../cms/Core/admin/pages/user/manage.vue'
import { asElementField } from '@/__tests__/helpers/element-stubs'

const granted = vi.hoisted(() => ({ keys: [] as string[] }))
const resendUserEmailVerificationMock = vi.hoisted(() => vi.fn())
const userRows = vi.hoisted(() => ({ value: [] as Array<Record<string, unknown>> }))
const pickedKeys = vi.hoisted(() => ({ ref: null as any }))

vi.mock('@/config', () => ({
    CACHE_KEY_ACCOUNT_DATA: 'CACHE_KEY_ACCOUNT_DATA',
    CACHE_KEY_SIGN_IN_AS_META: 'CACHE_KEY_SIGN_IN_AS_META',
    COOKIE_KEY_LOCALE: 'iSpa-locale',
    COOKIE_KEY_IMPERSONATE_ORIGINAL_LOCALE: 'impersonate-original-locale',
    COOKIE_KEY_IMPERSONATE_ORIGINAL_TOKEN: 'impersonate-original-token',
    COOKIE_KEY_TOKEN: 'iSpa-token',
    defaultFilterParams: { page: 1, pageSize: 20 },
}))

vi.mock('@/config/cookies', () => ({
    cookie: {
        getAll: vi.fn(() => ({})),
        set: vi.fn(),
        remove: vi.fn(),
    },
}))

vi.mock('@/libs', () => ({
    deleteUser: vi.fn(),
    resendUserEmailVerification: resendUserEmailVerificationMock,
    signInAsUser: vi.fn(),
    updateUser: vi.fn(),
    updateUserPassword: vi.fn(),
}))

vi.mock('@/mixins', () => ({
    iAlert: vi.fn(),
    objectAssignOnlyByKeyHasValue: (_target, source) => source,
    rule: (key: string) => granted.keys.includes(key),
}))

vi.mock('@/components/user-tag-apply-modal.vue', () => ({ default: { name: 'UserTagApplyModal', template: '<div />' } }))

vi.mock('@/hooks', () => ({
    useBulkSelection: (keys: unknown) => {
        pickedKeys.ref = keys
        return { rowSelection: {} }
    },
    useEnumerates: () => ({ data: ref({ data: [] }) }),
    useUsersByFilter: () => ({
        data: ref({
            data: {
                data: userRows.value,
                currentPage: 1,
                perPage: 20,
                total: userRows.value.length,
            },
        }),
        refetch: vi.fn(),
        isLoading: ref(false),
        isFetching: ref(false),
    }),
}))

vi.mock('@ispa-tech/element-vue', async (importOriginal) => ({ ...(await importOriginal<object>()), Form: {
        useForm: () => ({
            clearValidate: vi.fn(),
            resetFields: vi.fn(),
        }),
    },
    message: {
        error: vi.fn(),
        success: vi.fn(),
        warning: vi.fn(),
    } }))

const globalStubs = {
    breadcrumbs: { template: '<div><slot /></div>' },
    'i-filter': {
        props: ['defaults'],
        template: '<div />',
        methods: {
            getValues() {
                return this.defaults
            },
            applyRoute: () => {},
        },
    },
    'i-bulk-action': { template: '<div />' },
    'i-icon': { template: '<span />' },
    'i-badge': { template: '<span><slot /></span>' },
    'i-switch': { template: '<button type="button" />' },
    'a-table': {
        props: ['dataSource'],
        template: `
            <div>
                <div v-for="(record, index) in dataSource" :key="record.uuid">
                    <slot name="bodyCell" :column="{ key: 'action' }" :record="record" :index="index" />
                </div>
            </div>
        `,
    },
    'a-popconfirm': {
        emits: ['confirm'],
        template: '<span @click="$emit(\'confirm\')"><slot /></span>',
    },
    'i-popconfirm': {
        emits: ['confirm'],
        template: '<span @click="$emit(\'confirm\')"><slot /></span>',
    },
    'a-modal': { template: '<div />' },
    'i-modal': asElementField({ template: '<div />' }, 'a-modal', 'open'),
    'a-form': { template: '<form><slot /></form>' },
    'a-form-item': { template: '<div><slot /></div>' },
    'a-input-password': { template: '<input />' },
    'i-input': asElementField({ template: '<input />' }, 'a-input-password'),
    'router-link': { template: '<a><slot /></a>' },
}

/**
 * Defect D3 (2026-12-29): the users list drew its Create button for every account. The server creates a user only for
 * `user.create` (UserController@store), so the button follows that key; the row actions already follow theirs.
 */
describe('UserManage controls follow the permission contract (D3)', () => {
    const mountPage = async (keys: string[], stubs: Record<string, unknown> = {}) => {
        granted.keys = keys
        localStorage.clear()
        localStorage.setItem('CACHE_KEY_ACCOUNT_DATA', JSON.stringify({ id: 5, level: 99, name: 'Staff' }))
        userRows.value = [
            { id: 2, uuid: 'user-a', name: 'User A', email: 'a@example.test', emailVerifiedAt: null, level: 99, roles: [], tags: [{ uuid: 't-1', name: 'T1' }], isDeleted: false },
        ]
        const { wrapper } = await renderWithApp(UserManage, {
            route: { name: 'user-manage', path: '/user/manage' },
            routes: [
                { path: '/user/create', name: 'user-create', component: { template: '<div />' } },
                { path: '/user/:uuid', name: 'user-detail', component: { template: '<div />' } },
                { path: '/user/:uuid/edit', name: 'user-update', component: { template: '<div />' } },
            ],
            permissions: keys,
            globalStubs: { ...globalStubs, ...stubs },
        })
        return wrapper
    }

    const mountWith = async (keys: string[]) => {
        const wrapper = await mountPage(keys)
        return {
            create: wrapper.find('[data-testid="user-create"]').exists(),
            view: wrapper.find('[data-testid="user-row-view"]').exists(),
            edit: wrapper.find('[data-testid="user-row-edit"]').exists(),
            remove: wrapper.find('[data-testid="user-row-delete"]').exists(),
            resend: wrapper.find('[data-testid="resend-email-verification"]').exists(),
            password: wrapper.find('[icon="security"]').exists(),
            signInAs: wrapper.find('[icon="login"]').exists(),
        }
    }

    it('draws no action for an account that only has user.viewAny', async () => {
        expect(await mountWith(['user.viewAny'])).toEqual({ create: false, view: false, edit: false, remove: false, resend: false, password: false, signInAs: false })
    })

    it('adds only the view button with user.view', async () => {
        expect(await mountWith(['user.viewAny', 'user.view'])).toEqual({ create: false, view: true, edit: false, remove: false, resend: false, password: false, signInAs: false })
    })

    it('adds only the Create button with user.create and user.role together', async () => {
        expect(await mountWith(['user.viewAny', 'user.create', 'user.role'])).toEqual({ create: true, view: false, edit: false, remove: false, resend: false, password: false, signInAs: false })
    })

    it('draws no Create button with only one of the two keys', async () => {
        expect((await mountWith(['user.viewAny', 'user.create'])).create).toBe(false)
        expect((await mountWith(['user.viewAny', 'user.role'])).create).toBe(false)
    })

    it('adds edit and resend with user.update, not delete', async () => {
        expect(await mountWith(['user.viewAny', 'user.update'])).toEqual({ create: false, view: false, edit: true, remove: false, resend: true, password: false, signInAs: false })
    })

    it('adds only delete with user.delete', async () => {
        expect(await mountWith(['user.viewAny', 'user.delete'])).toEqual({ create: false, view: false, edit: false, remove: true, resend: false, password: false, signInAs: false })
    })

    it('adds only set password with user.password', async () => {
        const none = { create: false, view: false, edit: false, remove: false, resend: false, password: false, signInAs: false }
        expect(await mountWith(['user.viewAny'])).toEqual(none)
        expect(await mountWith(['user.viewAny', 'user.password'])).toEqual({ ...none, password: true })
    })

    it('adds only sign in as with user.signInAs', async () => {
        const none = { create: false, view: false, edit: false, remove: false, resend: false, password: false, signInAs: false }
        expect(await mountWith(['user.viewAny'])).toEqual(none)
        expect(await mountWith(['user.viewAny', 'user.signInAs'])).toEqual({ ...none, signInAs: true })
    })

    /** The controls of `user.update`: the row buttons, the name link, the tag chips and, with a row picked, the tag bulk actions. */
    const updateControls = async (keys: string[]) => {
        const wrapper = await mountPage(keys, {
            'a-table': {
                props: ['dataSource'],
                template: `
                    <div v-for="(record, index) in dataSource" :key="record.uuid">
                        <div data-testid="name-cell"><slot name="bodyCell" :column="{ key: 'name' }" :record="record" :index="index" /></div>
                        <slot name="bodyCell" :column="{ key: 'action' }" :record="record" :index="index" />
                    </div>
                `,
            },
            'i-bulk-action': { template: '<div data-testid="bulk-bar"><slot name="extra-actions" :disabled="false" /></div>' },
            'i-button': { template: '<button type="button"><slot /></button>' },
        })
        pickedKeys.ref.value = ['user-a']
        await nextTick()
        // What is drawn for every account, so an absent control is not just an absent row or bar
        expect(wrapper.find('[data-testid="bulk-bar"]').exists()).toBe(true)
        expect(wrapper.get('[data-testid="name-cell"]').text()).toContain('User A')
        expect(wrapper.find('[data-testid="row-tag"]').exists()).toBe(true)
        return {
            nameLink: wrapper.find('[data-testid="name-cell"] a').exists(),
            edit: wrapper.find('[data-testid="user-row-edit"]').exists(),
            resend: wrapper.find('[data-testid="resend-email-verification"]').exists(),
            removeTag: wrapper.find('[data-testid="row-tag-remove"]').exists(),
            attachTags: wrapper.find('[data-testid="tag-attach"]').exists(),
            detachTags: wrapper.find('[data-testid="tag-detach"]').exists(),
        }
    }
    const everyOtherKey = ['user.viewAny', 'user.view', 'user.create', 'user.role', 'user.delete', 'user.password', 'user.signInAs']

    it('draws no edit, tag or resend control without user.update', async () => {
        expect(await updateControls(everyOtherKey)).toEqual({
            nameLink: false, edit: false, resend: false, removeTag: false, attachTags: false, detachTags: false,
        })
    })

    it('draws the edit, tag and resend controls with user.update', async () => {
        expect(await updateControls(['user.viewAny', 'user.update'])).toEqual({
            nameLink: true, edit: true, resend: true, removeTag: true, attachTags: true, detachTags: true,
        })
    })

    it('keeps every control for an account with all user permissions', async () => {
        expect(await mountWith(['user.viewAny', 'user.view', 'user.create', 'user.role', 'user.update', 'user.delete', 'user.password', 'user.signInAs'])).toEqual({
            create: true, view: true, edit: true, remove: true, resend: true, password: true, signInAs: true,
        })
    })
})
