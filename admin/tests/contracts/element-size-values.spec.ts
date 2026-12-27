// An iSPA Element component that gets a `size` it does not know renders at its default size, without a warning.
// Ant Design spells sizes `small` / `middle` / `large`, so a tag migrated from Ant Design that keeps its size can
// silently grow: `<i-segmented size="small">` rendered at the medium size and pushed the dashboard down by 16px.
//
// This scans the admin sources of both repositories and checks every literal `size` on these tags against the values
// the element contracts list (ispa-element packages/contracts/components/<name>.md).

import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs'
import path from 'node:path'
import { describe, expect, it } from 'vitest'

const root = path.resolve(__dirname, '../..')
const cms = [path.resolve(root, '../cms'), path.resolve(root, '../cms')].find((dir) => existsSync(dir))

const SIZES: Record<string, string[]> = {
    'i-segmented': ['xs', 'sm', 'base', 'md', 'lg'],
    'i-button': ['xs', 'sm', 'base', 'md', 'lg'],
    'i-badge': ['sm', 'md', 'lg'],
    'i-switch': ['small', 'default', 'big'],
    'i-spin': ['small', 'default', 'large'],
    'i-progress': ['small', 'default'],
    // Wave A2 inputs: one control scale (xs 24, sm 28, base 32, md 36, lg 40). Ant Design's small, middle and large
    // are xs, base and lg there.
    'i-input': ['xs', 'sm', 'base', 'md', 'lg'],
    'i-input-number': ['xs', 'sm', 'base', 'md', 'lg'],
    'i-select': ['xs', 'sm', 'base', 'md', 'lg'],
    'i-auto-complete': ['xs', 'sm', 'base', 'md', 'lg'],
    'i-radio-group': ['xs', 'sm', 'base', 'md', 'lg'],
}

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
const TAG = /<(i-[a-z-]+)(?![\w-])((?:\s+[^\s=>"/]+(?:="[^"]*")?)*)\s*\/?>/g
const SIZE = /(?:^|\s)(:?)size="([^"]*)"/

/** The `size` values these tags do not know, as `file:line <tag size="value">`. */
export function unknownSizes(source: string, file: string): string[] {
    const unknown: string[] = []
    for (const tag of source.matchAll(TAG)) {
        const allowed = SIZES[tag[1]]
        const size = tag[2].match(SIZE)
        if (!allowed || !size) continue
        // A bound size counts only when it is a quoted literal, such as :size="'small'".
        const value = size[1] ? size[2].match(/^\s*'([^']*)'\s*$/)?.[1] : size[2]
        if (value === undefined || allowed.includes(value)) continue
        unknown.push(`${file}:${source.slice(0, tag.index).split('\n').length} <${tag[1]} size="${value}">`)
    }
    return unknown
}

/** Buttons that still use the deprecated look `variant="danger"` (iSPA Element 2026.12.17) in place of the `danger` prop. */
export function deprecatedDanger(source: string, file: string): string[] {
    return [...source.matchAll(TAG)]
        .filter((tag) => tag[1] === 'i-button' && /(?:^|\s):?variant="(?:danger|[^"]*'danger'[^"]*)"/.test(tag[2]))
        .map((tag) => `${file}:${source.slice(0, tag.index).split('\n').length}`)
}

function adminSources(): { file: string; source: string }[] {
    const dirs = [path.join(root, 'src')]
    if (cms) for (const name of readdirSync(cms)) if (existsSync(path.join(cms, name, 'admin'))) dirs.push(path.join(cms, name, 'admin'))
    return dirs.flatMap((dir) => vueFiles(dir)).map((file) => ({ file: path.relative(path.resolve(root, '..'), file), source: readFileSync(file, 'utf8') }))
}

describe('iSPA Element size values', () => {
    it('recognises an Ant Design size on an element tag and lets known and bound sizes pass', () => {
        const page = [
            '<i-segmented v-model="range" :options="options" size="sm" />',
            '<i-segmented\n    v-model="range"\n    size="small"\n/>',
            '<i-button size="sm" :disabled="count > 1">Save</i-button>',
            '<i-button :size="compact ? \'sm\' : \'md\'">Save</i-button>',
            '<i-switch size="large" />',
            '<i-progress :size="\'small\'" />',
            '<i-spin :size="\'middle\'" />',
        ].join('\n')

        expect(unknownSizes(page, 'page.vue')).toEqual([
            'page.vue:2 <i-segmented size="small">',
            'page.vue:8 <i-switch size="large">',
            'page.vue:10 <i-spin size="middle">',
        ])
    })

    it('finds no unknown size in base-admin src or in the module admins', () => {
        const unknown = adminSources().flatMap(({ file, source }) => unknownSizes(source, file))

        expect(unknown).toEqual([])
    })

    it('marks a destructive button with the danger prop, not with the deprecated variant', () => {
        const page = [
            '<i-button size="sm" variant="danger">Delete</i-button>',
            '<i-button\n    :variant="risky ? \'danger\' : \'default\'"\n>Delete</i-button>',
            '<i-button variant="primary" danger>Delete</i-button>',
            '<i-alert variant="danger" />',
        ].join('\n')

        expect(deprecatedDanger(page, 'page.vue')).toEqual(['page.vue:1', 'page.vue:2'])
        expect(adminSources().flatMap(({ file, source }) => deprecatedDanger(source, file))).toEqual([])
    })
})
