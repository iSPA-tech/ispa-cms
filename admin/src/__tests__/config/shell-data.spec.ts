import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

import { SHELL_DATA_RULES, mayLoadShellData, shellDataFallbacks } from '@/config/shell-data'

const granted = (...keys: string[]) => (rule: string) => keys.includes(rule)

// Defect D6 (2026-12-29): with real permission checks, an account without `setting.viewAny` or `language.viewAny` got
// four "no permission" messages on every screen, because the shell asked the API for both lists on its own.
describe('shell data the admin loads for every screen', () => {
    it('uses the permission keys the API checks', () => {
        expect(SHELL_DATA_RULES).toEqual({ settings: 'setting.viewAny', languages: 'language.viewAny' })
    })

    it.each([
        ['settings', [], false],
        ['languages', [], false],
        ['settings', ['setting.viewAny'], true],
        ['languages', ['language.viewAny'], true],
        // Each list has its own key: one never opens the other, and a write key does not include reading.
        ['settings', ['language.viewAny', 'setting.update'], false],
        ['languages', ['setting.viewAny', 'language.update'], false],
    ])('%s with %j: asked %s', (kind, keys, expected) => {
        expect(mayLoadShellData(kind as 'settings', { accountReady: true, allowed: granted(...(keys as string[])) })).toBe(expected)
    })

    it('asks for nothing while the account is unknown, and nothing for an unknown kind', () => {
        const everything = () => true

        expect(mayLoadShellData('settings', { accountReady: false, allowed: everything })).toBe(false)
        expect(mayLoadShellData('languages', { accountReady: false, allowed: everything })).toBe(false)
        expect(mayLoadShellData('enumerates' as 'settings', { accountReady: true, allowed: everything })).toBe(false)
    })

    // 2026-12-30: the token is a session cookie, the account stays in localStorage. After the browser was closed, or the
    // sign-ins of a restored site were emptied, the shell asked without a token, got 401 and reloaded the page for ever.
    it('counts an account as known only together with its sign-in', () => {
        const app = readFileSync(resolve(__dirname, '../..', 'App.vue'), 'utf8')

        expect(app).toContain('const signedInAccountReady = () => !isEmpty(token) && hasAccountData()')
        expect(app).toContain('mayLoadShellData(kind, { accountReady: signedInAccountReady(), allowed: rule })')
        expect(app).not.toMatch(/accountReady: hasAccountData\(\)/)
    })

    it('is the only way the shell reaches the settings list and the language list', () => {
        const app = readFileSync(resolve(__dirname, '../..', 'App.vue'), 'utf8')
        const fetcher = app.slice(app.indexOf('async function fetchAndCacheGlobalSettings()'), app.indexOf("provide('fetchAndCacheGlobalSettings'"))

        expect(fetcher).toMatch(/if \(!canLoadShellData\('settings'\)\) return\s+try \{\s+globalSettings\.value = await getSettings\(\)/)
        // Every direct language load of the shell sits behind the same check.
        const calls = [...app.matchAll(/^.*languageRefetch\(\).*$/gm)].map((m) => m[0])
        const context = (line: string) => app.slice(Math.max(0, app.indexOf(line) - 160), app.indexOf(line) + line.length)
        expect(calls.length).toBeGreaterThan(0)
        for (const line of calls) {
            expect(context(line)).toMatch(/canLoadShellData\('languages'\)|languagesAllowed/)
        }
    })

    // the shell does need languages, image limits and the site title for ordinary staff,
    // so the lists the account may not read in full come from the allow-listed `shell-data` endpoint instead.
    it.each([
        [[], ['settings', 'languages']],
        [['setting.viewAny'], ['languages']],
        [['language.viewAny'], ['settings']],
        [['setting.viewAny', 'language.viewAny'], []],
    ])('with %j the allow-listed copy stands in for %j', (keys, expected) => {
        expect(shellDataFallbacks({ accountReady: true, allowed: granted(...(keys as string[])) })).toEqual(expected)
    })

    it('takes no allow-listed copy while the account is unknown', () => {
        expect(shellDataFallbacks({ accountReady: false, allowed: () => false })).toEqual([])
    })

    it('fills only the lists the account may not read, from shell-data, and never asks the full lists for them', () => {
        const app = readFileSync(resolve(__dirname, '../..', 'App.vue'), 'utf8')
        const fallback = app.slice(app.indexOf('function ensureShellFallback()'), app.indexOf("provide('fetchAndCacheGlobalSettings'"))

        expect(fallback).toContain('shellDataFallbacks({ accountReady: signedInAccountReady(), allowed: rule })')
        expect(fallback).toContain('getShellData()')
        expect(fallback).toContain("if (kinds.includes('settings')) globalSettings.value = data.settings || {}")
        expect(fallback).toContain("if (kinds.includes('languages')) languages.value = data.languages || {}")
        expect(fallback).not.toMatch(/getSettings\(|languageRefetch\(/)
    })
})
