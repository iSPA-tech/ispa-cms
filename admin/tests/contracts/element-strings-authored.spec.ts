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
const dist = path.resolve(root, 'node_modules/@ispa-tech/element-vue/dist')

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
    ...['label', 'google', 'outlook', 'ics'].map((key) => `ispa.add-to-calendar.${key}`),
    ...['previous', 'next', 'today', 'more', 'empty', 'agenda'].map((key) => `ispa.calendar.${key}`),
    ...['app-store', 'google-play', 'scan', 'label', 'label-default'].map((key) => `ispa.app-download.${key}`),
    ...['label', 'more'].map((key) => `ispa.avatar-group.${key}`),
    ...['video', 'map', 'content', 'play', 'show-map', 'show', 'open-map'].map((key) => `ispa.embed.${key}`),
    ...['move', 'instructions', 'picked', 'moved', 'dropped', 'cancelled', 'hint'].map((key) => `ispa.sortable-list.${key}`),
    ...['prev', 'next', 'go', 'slide', 'pause', 'play'].map((key) => `ispa.carousel.${key}`),
    ...['close', 'counter', 'error', 'next', 'prev', 'zoom'].map((key) => `ispa.lightbox.${key}`),
    ...['label', 'plan', 'recommended', 'differences', 'included', 'not-included', 'seats', 'per-seat', 'for-one-seat', 'for-seats', 'total'].map((key) => `ispa.plan-compare.${key}`),
    ...['empty', 'review', 'reviews', 'star', 'stars'].map((key) => `ispa.rating-summary.${key}`),
    // The built-in form rules (`RULE_MESSAGES` in the package core).
    ...['email', 'url', 'number', 'integer', 'date', 'whitespace', 'enum', 'pattern'].map((key) => `ispa.form.${key}`),
    ...['string', 'number', 'array'].flatMap((kind) => ['len', 'min', 'max', 'range'].map((rule) => `ispa.form.${kind}-${rule}`)),
    ...['label', 'pause', 'play'].map((key) => `ispa.ticker.${key}`),
    'ispa.language-switch.label',
    'ispa.checkbox-group.max',
    'ispa.button.done',
]

function packageKeys(): string[] {
    // The English locale of the package lists its strings, also those built from a template (`ispa.${kind}.invalid`).
    const source = ['index.js', 'locale/en.js'].map((file) => readFileSync(path.join(dist, file), 'utf8')).join('\n')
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
