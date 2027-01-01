import { beforeEach, describe, expect, it } from 'vitest'
import { nextTick } from 'vue'
import { useStorage } from '@vueuse/core'
import { CACHE_KEY_ACCOUNT_DATA } from '@/config/constants'
import { can, canRecord, hasAccountData, isWebmaster, resetPermissionIndexCache } from '@/hooks/useCan'
import { rule } from '@/mixins'
import { notePermissionRefusal, registerAccountRefresher, resetPermissionSync, syncAccountPermissions } from '@/utils/permissionSync'

/**
 * When a permission change reaches the admin (contract recorded 2026-12-29).
 *
 * The server reads the roles of the account on every request, so a grant or a revoke applies to the next API call
 * (ispa-cms PostPermissionMatrixTest). The admin keeps a copy of the account in the browser (CACHE_KEY_ACCOUNT_DATA),
 * written when the account is fetched: at page load, and again when that answer is older than five minutes
 * (`useAccount`). Menus, screens and buttons follow that copy the moment it changes, with no reload. Until the copy
 * is refreshed, the admin may still draw a control the server already refuses, or hide one it already allows.
 */
const account = (keys: string[], overrides: Record<string, unknown> = {}) => ({
    id: 7,
    roles: [
        {
            id: 1,
            name: 'Role',
            permissions: keys.map((key, index) => {
                const parts = key.split('.')
                const name = parts.pop() as string
                return { id: index + 1, group: parts.join('.'), name }
            }),
        },
    ],
    ...overrides,
})

describe('permission changes in the cached account', () => {
    const stored = useStorage<Record<string, unknown>>(CACHE_KEY_ACCOUNT_DATA, {})
    const write = async (value: Record<string, unknown>) => {
        stored.value = value
        await nextTick()
    }

    beforeEach(async () => {
        window.localStorage.clear()
        resetPermissionIndexCache()
        await write({})
    })

    it('refuses everything while no account is cached', () => {
        expect(hasAccountData()).toBe(false)
        expect(can('post.viewAny')).toBe(false)
        expect(canRecord('post.update', { user_id: 7 })).toBe(false)
    })

    it('applies a granted key as soon as the cached account changes', async () => {
        await write(account(['post.viewAny']))
        expect(can('post.viewAny')).toBe(true)
        expect(can('post.update')).toBe(false)

        await write(account(['post.viewAny', 'post.update']))
        expect(can('post.update')).toBe(true)
        expect(rule('post.update')).toBe(true)
    })

    it('applies a revoked key as soon as the cached account changes', async () => {
        await write(account(['post.viewAny', 'post.delete']))
        expect(can('post.delete')).toBe(true)

        await write(account(['post.viewAny']))
        expect(can('post.delete')).toBe(false)
        expect(rule(['post.delete', 'post.restore'])).toBe(false)
        expect(can('post.viewAny')).toBe(true)
    })

    it('follows a change of role', async () => {
        await write(account(['user.viewAny', 'user.create']))
        await write({ id: 7, roles: [{ id: 2, name: 'Other role', permissions: [{ id: 9, group: 'contact', name: 'viewAny' }] }] })

        expect(can('user.viewAny')).toBe(false)
        expect(can('user.create')).toBe(false)
        expect(can('contact.viewAny')).toBe(true)
    })

    it('adds up the keys of several roles', async () => {
        await write({
            id: 7,
            roles: [
                { id: 1, name: 'A', permissions: [{ id: 1, group: 'post', name: 'viewAny' }] },
                { id: 2, name: 'B', permissions: [{ id: 2, group: 'post', name: 'delete' }] },
            ],
        })

        expect(can('post.viewAny')).toBe(true)
        expect(can('post.delete')).toBe(true)
        expect(can('post.update')).toBe(false)
    })

    it('does not read viewAny as view, nor update as delete', async () => {
        await write(account(['post.viewAny', 'post.update']))

        expect(can('post.view')).toBe(false)
        expect(can('post.delete')).toBe(false)
        expect(can('post.create')).toBe(false)
    })

    it('gives a Webmaster no pass on ordinary keys', async () => {
        await write({ id: 7, roles: [{ id: 1, name: 'Webmaster', custom: { level: 0 }, permissions: [] }] })

        expect(isWebmaster()).toBe(true)
        expect(can('post.viewAny')).toBe(false)
        expect(can('setting.update')).toBe(false)
    })

    it('counts ownership only when the screen asks for it, as its server policy does', async () => {
        await write(account(['post.viewAny']))

        // No general exception: without `owner` this is the plain permission check.
        expect(canRecord('post.update', { user_id: 7 })).toBe(false)
        expect(canRecord('post.forceDelete', { user_id: 7 })).toBe(false)

        expect(canRecord('post.view', { user_id: 7 }, { owner: true })).toBe(true)
        expect(canRecord('post.view', { user_id: '7' }, { owner: true })).toBe(true)
        expect(canRecord('post.view', { user_id: 8 }, { owner: true })).toBe(false)
        expect(canRecord('post.view', { user_id: null }, { owner: true })).toBe(false)
        expect(canRecord('post.view', null, { owner: true })).toBe(false)
        expect(canRecord('post.view', { author_id: 7 }, { owner: true, ownerKey: 'author_id' })).toBe(true)

        // A condition on the record (PostPolicy: the author's own draft).
        const draft = (post: { status?: string }) => post.status === 'status_draft'
        expect(canRecord('post.update', { user_id: 7, status: 'status_draft' }, { owner: draft })).toBe(true)
        expect(canRecord('post.update', { user_id: 7, status: 'status_published' }, { owner: draft })).toBe(false)
        expect(canRecord('post.update', { user_id: 8, status: 'status_draft' }, { owner: draft })).toBe(false)

        await write(account(['post.viewAny', 'post.update']))
        expect(canRecord('post.update', { user_id: 8, status: 'status_published' })).toBe(true)
        expect(canRecord(['post.restore', 'post.update'], { user_id: 8 })).toBe(true)
    })

    // Active session (F12): a key revoked on the server while the person stays signed in. The server refuses the
    // next call; that refusal makes the admin fetch the account again, so the control goes without a page load.
    it('drops a revoked control after the server refused a call, in the same session', async () => {
        resetPermissionSync()
        await write(account(['post.viewAny', 'post.update']))
        expect(can('post.update')).toBe(true)

        // What App.vue registers: fetch the account and store the answer.
        let fetches = 0
        registerAccountRefresher(async () => {
            fetches += 1
            await write(account(['post.viewAny']))
        })

        const refusal = { config: { url: 'post/abc/quick', method: 'put' }, response: { status: 400, data: { status: 'error', error_code: 'no_permission' } } }
        notePermissionRefusal(refusal)
        notePermissionRefusal(refusal)
        await syncAccountPermissions()
        await nextTick()

        expect(fetches).toBe(1)
        expect(can('post.update')).toBe(false)
        expect(can('post.viewAny')).toBe(true)
        // The refused call was not changed and not sent again.
        expect(refusal.response.data.error_code).toBe('no_permission')
        resetPermissionSync()
    })

    it('refuses everything again after sign-out clears the cached account', async () => {
        await write(account(['post.viewAny']))
        await write({})

        expect(hasAccountData()).toBe(false)
        expect(can('post.viewAny')).toBe(false)
    })
})
