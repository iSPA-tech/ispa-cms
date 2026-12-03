import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const coreAdmin = resolve(__dirname, '../../../../cms/Core/admin')
const read = (path: string) => readFileSync(resolve(coreAdmin, path), 'utf8')

describe('translation tabs contract', () => {
    it('sends the platform of the current tab and pages within that tab', () => {
        const page = read('pages/language/translate.vue')
        expect(page).toContain("'language-translate-web': 'for_web'")
        expect(page).toContain("'language-translate-app': 'for_app'")
        expect(page).toContain("'language-translate-admin': 'for_adm'")
        expect(page).toContain('type: platform.value')
        expect(page).toMatch(/router\.push\(\{\s*name: route\.name,/)
    })

    it('lists the languages of the tab platform, not always the admin ones', () => {
        const table = read('pages/language/translate-admin.vue')
        expect(table).not.toContain('e.for_adm === true')
        expect(table).toContain('e[platform.value] === true')
    })

    it('loads one table for every platform tab', () => {
        const routes = read('route-config.js')
        for (const name of ['language-translate-web', 'language-translate-app', 'language-translate-admin']) {
            expect(routes).toMatch(new RegExp(`name: '${name}',\\s*load: LanguageTranslateAdmin`))
        }
    })
})
