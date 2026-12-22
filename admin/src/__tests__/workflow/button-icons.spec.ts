import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join, relative, resolve } from 'node:path'
import { describe, expect, it } from 'vitest'
import { iconMaps } from '@/config/icon-maps'

// Every action button of the approvals and workflow screens carries an icon. A button
// that is one choice of a set (a chip, a level) is not an action and is listed here with the text that finds it.
const CHOICES = [
    'v-for="question in questions"',
    'v-for="row in chips"',
    'v-for="level in STRICTNESS"',
    'v-for="row in AUTO_LEVELS"',
    'v-for="name in mentions"',
]

const base = resolve(__dirname, '../../..')
const core = resolve(base, '../cms/Core/admin')
const roots = [
    join(base, 'src/components/workflow'),
    join(base, 'src/components/workflows'),
    join(core, 'components/workflow'),
    join(core, 'components/workflow-package'),
    join(core, 'pages/setting/workflows-manage'),
    ...['workflow-credentials', 'workflow-library', 'workflow-package-import', 'workflow-setup', 'workflows-manage'].map((name) => join(core, `pages/setting/${name}.vue`)),
    join(core, 'pages/setting/agentic/components/ApprovalDialogFooter.vue'),
    ...['Inbox', 'Page', 'Detail', 'Sla'].map((name) => join(core, `pages/setting/agentic/AgenticApproval${name}.vue`)),
]

const vueFiles = (path: string): string[] =>
    statSync(path).isDirectory() ? readdirSync(path).flatMap((name) => vueFiles(join(path, name))) : path.endsWith('.vue') ? [path] : []

/** Source of each `<i-button>` of a file, its tag and its content. */
const buttonsOf = (source: string) => source.match(/<i-button\b(?:"[^"]*"|'[^']*'|[^>"'])*(?:\/>|>[\s\S]*?<\/i-button\s*>)/g) || []

const files = roots.flatMap(vueFiles)
const buttons = files.flatMap((file) => buttonsOf(readFileSync(file, 'utf8')).map((source) => ({ file: relative(base, file), source })))

describe('Approvals and workflow screens: buttons', () => {
    it('gives every action button an icon', () => {
        expect(buttons.length).toBeGreaterThan(150)
        const bare = buttons.filter(({ source }) => !/<i-icon\b|:icon="/.test(source) && !CHOICES.some((choice) => source.includes(choice)))
        expect(bare.map(({ file, source }) => `${file}: ${source.slice(0, 120)}`)).toEqual([])
    })

    it('uses only registered icon names, so none falls back to the "missing" icon', () => {
        const names = buttons.flatMap(({ source }) => [...source.matchAll(/<i-icon icon="([^"]+)"|IIcon, \{ icon: '([^']+)'/g)].map((match) => match[1] || match[2]))
        expect(names.length).toBeGreaterThan(100)
        expect([...new Set(names)].filter((name) => !(name in iconMaps))).toEqual([])
    })
})

describe('Approval list: one control height', () => {
    it('draws the tabs, the filter and every button in the same size', () => {
        const source = readFileSync(join(core, 'pages/setting/agentic/AgenticApprovalInbox.vue'), 'utf8')
        const controls = [...buttonsOf(source), ...(source.match(/<i-(?:segmented|select)\b(?:"[^"]*"|[^>"])*>/g) || [])]
        expect(controls).toHaveLength(5)
        expect(controls.filter((control) => !/\ssize="sm"/.test(control))).toEqual([])
    })
})
