// `<i-switch>` emits `update:modelValue` once on mount when its value is neither `valueOn` nor `valueOff` (null,
// undefined, 1, 0): it normalises the value to "off". A listener on that event that runs code, such as a save,
// would therefore run when the page opens. Only a plain assignment (`x = $event`) belongs there; a handler goes on
// `change`, which fires only when a person toggles and passes (event, value).
//
// This scans the admin sources of both repositories, so a codemod run or a hand edit cannot bring the listener back.

import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs'
import path from 'node:path'
import { describe, expect, it } from 'vitest'

const root = path.resolve(__dirname, '../..')
const cms = [path.resolve(root, '../cms'), path.resolve(root, '../cms')].find((dir) => existsSync(dir))

function vueFiles(dir: string, found: string[] = []): string[] {
    for (const name of readdirSync(dir)) {
        if (name === 'node_modules' || name === '__tests__') continue
        const file = path.join(dir, name)
        if (statSync(file).isDirectory()) vueFiles(file, found)
        else if (name.endsWith('.vue')) found.push(file)
    }
    return found
}

// One opening tag with its attributes; a quoted value may hold `>`.
const SWITCH_TAG = /<(?:i-switch|ISwitch)(?![\w-])(?:\s+[^\s=>"/]+(?:="[^"]*")?)*\s*\/?>/g
const UPDATE_LISTENER = /(?:@|v-on:)update:model-?[vV]alue="([^"]*)"/g
const PLAIN_ASSIGNMENT = /^\s*[\w.$[\]'`{}]+\s*=\s*\$event\s*$/

/** The `update:modelValue` listeners on switches that do more than store the value, as `file:line handler`. */
export function riskySwitchListeners(source: string, file: string): string[] {
    const risky: string[] = []
    for (const tag of source.matchAll(SWITCH_TAG)) {
        for (const listener of tag[0].matchAll(UPDATE_LISTENER)) {
            if (PLAIN_ASSIGNMENT.test(listener[1])) continue
            risky.push(`${file}:${source.slice(0, tag.index).split('\n').length} ${listener[1].trim()}`)
        }
    }
    return risky
}

describe('i-switch listeners', () => {
    it('recognises a handler on update:modelValue and lets a plain assignment and a change listener pass', () => {
        const page = [
            '<i-switch v-model="form.active" />',
            '<i-switch :modelValue="row.on" @update:modelValue="row.on = $event" />',
            '<i-switch :modelValue="row.on" @change="(_, checked) => save(row, checked)" />',
            '<i-switch :modelValue="row.on" :disabled="count > 1" @update:modelValue="save" />',
            '<ISwitch :model-value="row.on" @update:model-value="(checked) => save(row, checked)" />',
        ].join('\n')

        expect(riskySwitchListeners(page, 'page.vue')).toEqual(['page.vue:4 save', 'page.vue:5 (checked) => save(row, checked)'])
    })

    it('finds no handler on update:modelValue in base-admin src or in the module admins', () => {
        const dirs = [path.join(root, 'src')]
        if (cms) for (const name of readdirSync(cms)) if (existsSync(path.join(cms, name, 'admin'))) dirs.push(path.join(cms, name, 'admin'))

        const risky = dirs.flatMap((dir) => vueFiles(dir).flatMap((file) => riskySwitchListeners(readFileSync(file, 'utf8'), path.relative(path.resolve(root, '..'), file))))

        expect(risky).toEqual([])
    })
})
