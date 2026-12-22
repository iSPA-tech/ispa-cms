import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join, relative, resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

// The workflow pages (list, editor, sample library, package import) and the proposed article text follow the light/dark theme only through the iSPA Element color
// tokens. A fixed gray or a white ground stays the same in dark mode and leaves dark text on dark (2026-12-22).
const base = resolve(__dirname, '../../..')
const core = resolve(base, '../cms/Core/admin')
const setting = join(core, 'pages/setting')

const vueFiles = (path: string): string[] =>
    statSync(path).isDirectory() ? readdirSync(path).flatMap((name) => vueFiles(join(path, name))) : path.endsWith('.vue') ? [path] : []

const files = [
    ...vueFiles(join(base, 'src/components/workflow')),
    ...vueFiles(join(base, 'src/components/workflows')),
    join(base, 'src/components/workflows/nodeCatalog.js'),
    join(setting, 'workflows-manage.vue'),
    ...vueFiles(join(setting, 'workflows-manage')),
    join(setting, 'workflow-library.vue'),
    join(setting, 'workflow-package-import.vue'),
    ...vueFiles(join(core, 'components/workflow')),
    ...vueFiles(join(core, 'components/workflow-package')),
]

// Solid status dots keep their color in both themes.
const SOLID_DOT = /\bbg-gray-500\b/g
const FIXED_GRAY = /\b(?:text|bg|border|ring|divide|fill|stroke)-(?:slate|gray|zinc|neutral|stone)-\d+|\bbg-white\b/g

describe('Workflow pages and article proposal: dark mode', () => {
    it('uses color tokens instead of fixed grays and white grounds', () => {
        expect(files.length).toBeGreaterThan(50)
        const fixed = files.flatMap((file) => (readFileSync(file, 'utf8').replace(SOLID_DOT, '').match(FIXED_GRAY) || []).map((name) => `${relative(base, file)}: ${name}`))
        expect(fixed).toEqual([])
    })

    it('inverts the typography colors of the rendered article body', () => {
        const source = readFileSync(join(setting, 'agentic/components/AgenticReadableValue.vue'), 'utf8')
        const prose = source.match(/class="[^"]*\bprose\b[^"]*"/g) || []
        expect(prose.length).toBeGreaterThan(0)
        expect(prose.filter((classes) => !classes.includes('dark:prose-invert'))).toEqual([])
    })
})
