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

// The package builds pagination, table, picker, password strength and usage meter keys from a template
// (`ispa.pagination.${key}`), so they are not literal in the bundle.
const TEMPLATE_KEYS = [
    ...['label', 'prev', 'next', 'prev5', 'next5', 'prev3', 'next3', 'perPage', 'pageSize'].map((key) => `ispa.pagination.${key}`),
    ...['selectAll', 'selectRow', 'expand', 'collapse', 'sortAsc', 'sortDesc', 'cancelSort'].map((key) => `ispa.table.${key}`),
    ...['previous_year', 'previous_month', 'next_month', 'next_year', 'previous_decade', 'next_decade', 'choose_month', 'choose_year'].map((key) => `ispa.datepicker.${key}`),
    ...['hour', 'minute', 'second', 'period'].map((key) => `ispa.timepicker.${key}`),
    ...['label', 'weak', 'fair', 'good', 'strong', 'length', 'lower', 'upper', 'number', 'symbol', 'met', 'unmet'].map((key) => `ispa.password-strength.${key}`),
    ...['used', 'warning', 'full'].map((key) => `ispa.usage-meter.${key}`),
    ...['label', 'days', 'hours', 'minutes', 'seconds', 'ended', 'left'].map((key) => `ispa.countdown.${key}`),
    ...['label', 'light', 'dark', 'system'].map((key) => `ispa.theme-switch.${key}`),
    ...['saving', 'saved', 'saved-at', 'error', 'retry'].map((key) => `ispa.save-status.${key}`),
    ...['label', 'download', 'error'].map((key) => `ispa.qr-code.${key}`),
    ...['pause', 'play', 'previous', 'next'].map((key) => `ispa.banner.${key}`),
    ...['edit', 'save', 'cancel', 'required', 'saving'].map((key) => `ispa.editable-text.${key}`),
    ...['label', 'close'].map((key) => `ispa.float-button.${key}`),
    ...['offline', 'online'].map((key) => `ispa.network-status.${key}`),
    ...['more', 'less'].map((key) => `ispa.read-more.${key}`),
    ...['label', 'copy', 'copied', 'email'].map((key) => `ispa.share-button.${key}`),
    'ispa.checkbox-group.max',
    'ispa.button.done',
]

function packageKeys(): string[] {
    const source = readFileSync(bundle, 'utf8')
    const literal = [...source.matchAll(/['"`](ispa\.[a-z-]+\.[A-Za-z0-9_-]+)['"`]/g)].map((match) => match[1])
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
