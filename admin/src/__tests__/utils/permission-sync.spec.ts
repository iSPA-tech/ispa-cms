import { beforeEach, describe, expect, it, vi } from 'vitest'
import {
    PERMISSION_SYNC_COOLDOWN_MS,
    isPermissionRefusal,
    notePermissionChange,
    notePermissionRefusal,
    registerAccountRefresher,
    resetPermissionSync,
    syncAccountPermissions,
} from '@/utils/permissionSync'

/**
 * F12 of the admin permission pass: the cached account follows the server after a permission refusal or after a role
 * or permission was saved here, without retrying anything, without loops and without parallel refreshes.
 */
const refusal = (url: string, status = 400, data: Record<string, unknown> = { error_code: 'no_permission' }, method = 'put') => ({
    config: { url, method },
    response: { status, data },
})

describe('account refresh after a permission signal', () => {
    let refresher: ReturnType<typeof vi.fn>

    beforeEach(() => {
        resetPermissionSync()
        refresher = vi.fn(() => Promise.resolve())
        registerAccountRefresher(refresher)
    })

    it('recognises a refusal by the 403 status or by the server mark, not by the sentence', () => {
        expect(isPermissionRefusal({ status: 403, data: {} })).toBe(true)
        expect(isPermissionRefusal({ status: 400, data: { error_code: 'no_permission' } })).toBe(true)
        expect(isPermissionRefusal({ status: 400, data: { message: 'You do not have permission' } })).toBe(false)
        expect(isPermissionRefusal({ status: 422, data: { errors: {} } })).toBe(false)
        expect(isPermissionRefusal({ status: 500, data: {} })).toBe(false)
        expect(isPermissionRefusal(undefined)).toBe(false)
    })

    it('fetches the account once after a refused call and leaves the error alone', async () => {
        const err = refusal('post/abc/quick')
        const before = JSON.stringify(err)

        expect(notePermissionRefusal(err)).toBeUndefined()
        await Promise.resolve()

        expect(refresher).toHaveBeenCalledTimes(1)
        // The rejection is only observed: same config, same response, nothing sent again.
        expect(JSON.stringify(err)).toBe(before)
    })

    it('does nothing for errors that are not a permission refusal', async () => {
        notePermissionRefusal(refusal('post', 422, { errors: { name: ['required'] } }))
        notePermissionRefusal(refusal('post', 500, {}))
        notePermissionRefusal({ config: { url: 'post' } })
        await Promise.resolve()

        expect(refresher).not.toHaveBeenCalled()
    })

    it('starts one refresh for a burst of refusals, never several at the same time', async () => {
        let release = () => {}
        refresher.mockImplementation(() => new Promise<void>((resolve) => (release = resolve)))

        for (let i = 0; i < 5; i++) notePermissionRefusal(refusal(`post/${i}`, 403, {}))
        await Promise.resolve()
        expect(refresher).toHaveBeenCalledTimes(1)

        const running = syncAccountPermissions()
        expect(running).not.toBeNull()
        release()
        await running
        expect(refresher).toHaveBeenCalledTimes(1)
    })

    it('does not refresh again inside the cooldown window, and does after it', async () => {
        const start = 1_000_000
        await syncAccountPermissions(start)
        expect(syncAccountPermissions(start + PERMISSION_SYNC_COOLDOWN_MS - 1)).toBeNull()
        expect(refresher).toHaveBeenCalledTimes(1)

        await syncAccountPermissions(start + PERMISSION_SYNC_COOLDOWN_MS)
        expect(refresher).toHaveBeenCalledTimes(2)
    })

    it('never refreshes because the account request itself was refused', async () => {
        notePermissionRefusal(refusal('account/info', 403, {}, 'get'))
        notePermissionRefusal(refusal('/account/info?x=1', 400))
        await Promise.resolve()

        expect(refresher).not.toHaveBeenCalled()
    })

    it('a failing refresh is not repeated and does not throw', async () => {
        refresher.mockImplementation(() => Promise.reject(new Error('offline')))

        await expect(syncAccountPermissions(5_000_000)).resolves.toBeUndefined()
        expect(syncAccountPermissions(5_000_001)).toBeNull()
        expect(refresher).toHaveBeenCalledTimes(1)
    })

    it('refreshes after a role, a permission or a user was saved here, not after reads or other writes', async () => {
        const ok = (url: string, method: string) => ({ config: { url, method }, status: 200 })

        notePermissionChange(ok('/role', 'get'))
        notePermissionChange(ok('user', 'get'))
        notePermissionChange(ok('post/abc', 'put'))
        notePermissionChange(ok('user', 'post'))
        await Promise.resolve()
        expect(refresher).not.toHaveBeenCalled()

        notePermissionChange(ok('/role/12', 'put'))
        await Promise.resolve()
        expect(refresher).toHaveBeenCalledTimes(1)

        resetPermissionSync()
        registerAccountRefresher(refresher)
        notePermissionChange(ok('user/3f2a', 'put'))
        await Promise.resolve()
        expect(refresher).toHaveBeenCalledTimes(2)

        resetPermissionSync()
        registerAccountRefresher(refresher)
        notePermissionChange(ok('/permission/9', 'delete'))
        await Promise.resolve()
        expect(refresher).toHaveBeenCalledTimes(3)
    })

    it('does nothing while no refresher is registered (signed out)', () => {
        resetPermissionSync()
        expect(syncAccountPermissions()).toBeNull()
    })
})
