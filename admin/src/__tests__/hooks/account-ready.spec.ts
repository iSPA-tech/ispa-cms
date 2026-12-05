import { beforeEach, describe, expect, it } from 'vitest'
import { CACHE_KEY_ACCOUNT_DATA } from '@/config/constants'
import { hasAccountData, resetPermissionIndexCache } from '@/hooks/useCan'

// The router guard lets deep links through until the account is cached (first load after sign-in or after a new
// build changes the cache key); before this, every gated deep link bounced to the dashboard.
describe('hasAccountData', () => {
    beforeEach(() => {
        window.localStorage.clear()
        resetPermissionIndexCache()
    })

    it('is false while no account is cached', () => {
        expect(hasAccountData()).toBe(false)
    })

    it('is true once the cached account carries roles', () => {
        window.localStorage.setItem(CACHE_KEY_ACCOUNT_DATA, JSON.stringify({ id: 'u1', roles: [] }))
        resetPermissionIndexCache()
        expect(hasAccountData()).toBe(true)
    })
})
