// iSPA Element asks for its own strings as `ispa.<rest>`; the admin answers from `text.element.<rest>`
// (src/config/element-i18n.js). A key with no admin wording falls back to the package's English, so a Vietnamese
// admin showed "Cancel" in every modal footer and "/ page" in every pagination after the move off Ant Design.
//
// This reads the keys the installed package asks for and checks that the Core translation seeder authors each one,
// so a package upgrade that adds a string cannot ship without its Vietnamese wording.

import { existsSync, readFileSync } from 'node:fs'
import path from 'node:path'
import { describe, expect, it } from 'vitest'

const root = path.resolve(__dirname, '../..')
const cms = [path.resolve(root, '../cms'), path.resolve(root, '../cms')].find((dir) => existsSync(dir))
const bundle = path.resolve(root, 'node_modules/@ispa-tech/element-vue/dist/index.js')

// Pricing toggles appear only on public sites, never in the admin.
const PUBLIC_ONLY = /^ispa\.pricing\./

// The package builds pagination and table keys from a template (`ispa.pagination.${key}`), so they are not literal
// in the bundle.
const TEMPLATE_KEYS = [
    ...['label', 'prev', 'next', 'prev5', 'next5', 'prev3', 'next3', 'perPage', 'pageSize'].map((key) => `ispa.pagination.${key}`),
    ...['selectAll', 'selectRow', 'expand', 'collapse', 'sortAsc', 'sortDesc', 'cancelSort'].map((key) => `ispa.table.${key}`),
    ...['previous_year', 'previous_month', 'next_month', 'next_year', 'previous_decade', 'next_decade', 'choose_month', 'choose_year'].map((key) => `ispa.datepicker.${key}`),
    ...['hour', 'minute', 'second', 'period'].map((key) => `ispa.timepicker.${key}`),
]

function packageKeys(): string[] {
    const source = readFileSync(bundle, 'utf8')
    const literal = [...source.matchAll(/['"`](ispa\.[a-z-]+\.[A-Za-z0-9_]+)['"`]/g)].map((match) => match[1])
    return [...new Set([...literal, ...TEMPLATE_KEYS])].filter((key) => !PUBLIC_ONLY.test(key)).sort()
}

describe.skipIf(!cms)('iSPA Element strings in the admin', () => {
    it('authors Vietnamese and English wording for every string the package asks for', () => {
        const seeder = readFileSync(path.join(cms!, 'Core/database/seeders/sql/translate-admin-authored.php'), 'utf8')
        const keys = packageKeys()
        expect(keys.length).toBeGreaterThan(20)

        const missing = keys
            .map((key) => key.replace(/^ispa\./, 'text.element.'))
            .filter((key) => !seeder.includes(`'${key}'`))

        expect(missing).toEqual([])
    })
})
