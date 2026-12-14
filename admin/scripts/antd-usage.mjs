/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

/**
 * Counts how much of the admin still uses Ant Design Vue, and keeps that number from growing while the admin moves
 * to iSPA Element component by component.
 *
 *   node scripts/antd-usage.mjs            print the totals and the change against the baseline
 *   node scripts/antd-usage.mjs --check    fail when any count is above the baseline (the ratchet; `pnpm antd:check`)
 *   node scripts/antd-usage.mjs --update   lower the baseline to the current counts; refused when a count grew (`pnpm antd:update`)
 *   node scripts/antd-usage.mjs --write    write the counts to the baseline, whatever they are
 *
 * The baseline is the workspace file ../docs/element-v2/antd-usage-baseline.json: a planning record, so it lives
 * in the workspace repository and not in this released app. Commit it there after `--update`.
 *
 * It reads `src` and every module admin folder (`../ispa-cms/cms/<Module>/admin`, or `../cms/<Module>/admin` in the
 * release layout), tests excluded, and counts per scope:
 *   tags     `<a-button`, `<AButton` ... in templates
 *   imports  names imported from `ant-design-vue` (and the module path for deep imports)
 *   calls    `message.x(`, `Modal.x(`, `notification.x(` in files that import that name from `ant-design-vue`
 *
 * A count that is missing from the baseline is zero. So once a tag has been migrated away and the baseline updated,
 * one new use of it fails the check.
 */

import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath, pathToFileURL } from 'node:url'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const baselinePath = path.join(root, '../docs/element-v2/antd-usage-baseline.json')

const SKIP_DIRS = new Set(['node_modules', '__tests__', 'tests', 'mocks', 'dist'])
const EXTENSIONS = new Set(['.vue', '.js', '.ts', '.jsx', '.tsx'])
const IMPERATIVE = ['message', 'Modal', 'notification']
const KINDS = ['tags', 'imports', 'calls']
/**
 * The compat bridge (see the Compat bridge section of docs/element-v2/antd-retirement-result.md): the three files that
 * give the antd components of hub module versions published before wave A5 their locale and theme. They are not
 * counted, so a new use anywhere else still fails the check. Remove the entries with the bridge.
 */
const BRIDGE_FILES = new Set(['src/App.vue', 'src/runtime/appRuntime.js', 'src/config/antd-theme.js'])

/** Most files named per problem in a message. */
const MAX_FILES_SHOWN = 10

/** Every source file under `dir`, tests and dependencies excluded. */
function* walk(dir) {
    for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
        if (entry.isDirectory()) {
            if (!SKIP_DIRS.has(entry.name)) yield* walk(path.join(dir, entry.name))
        } else if (EXTENSIONS.has(path.extname(entry.name)) && !/\.(spec|test)\./.test(entry.name)) {
            yield path.join(dir, entry.name)
        }
    }
}

// `ATag` is `a-tag`: every capital after the first starts a new word.
const kebab = (name) => name.replace(/\B([A-Z])/g, '-$1').toLowerCase()
const sorted = (counts) => Object.fromEntries(Object.entries(counts).sort(([a], [b]) => a.localeCompare(b)))
const total = (counts) => Object.values(counts).reduce((sum, n) => sum + n, 0)

/**
 * Count the antd usage of a list of files.
 *
 * @param {string[]} files Absolute paths.
 * @param {string} base Folder the file names in `where` are relative to.
 * @returns Counts per tag, import and call, plus `where`: for each counted name, the files that use it.
 */
function scan(files, base) {
    const counts = { tags: {}, imports: {}, calls: {} }
    const where = { tags: {}, imports: {}, calls: {} }
    let filesWithTags = 0

    for (const file of files) {
        const source = fs.readFileSync(file, 'utf8')
        const name = path.relative(base, file).split(path.sep).join('/')
        if (BRIDGE_FILES.has(name) || BRIDGE_FILES.has(name.replace(/^base-admin\//, ''))) continue
        const add = (kind, key) => {
            counts[kind][key] = (counts[kind][key] || 0) + 1
            const list = (where[kind][key] ||= [])
            if (list[list.length - 1] !== name) list.push(name)
        }

        // Tags: kebab-case `<a-table` and PascalCase `<ATable` name the same component.
        let hasTag = false
        for (const [, tag] of source.matchAll(/<(a-[a-z][a-z0-9-]*|A[A-Z][A-Za-z0-9]*)(?=[\s/>])/g)) {
            add('tags', tag.startsWith('a-') ? tag : kebab(tag))
            hasTag = true
        }
        if (hasTag) filesWithTags++

        // Imports: `import { message, Modal as M } from 'ant-design-vue'` and deep paths such as `ant-design-vue/es/locale/vi_VN`.
        const imported = new Set()
        for (const [, clause, from] of source.matchAll(/import\s+([^'"]*?)\s+from\s+['"](ant-design-vue[^'"]*)['"]/g)) {
            if (from !== 'ant-design-vue') {
                add('imports', from)
                continue
            }
            const named = clause.match(/\{([^}]*)\}/)
            if (!named) add('imports', 'default')
            for (const part of named ? named[1].split(',') : []) {
                const importedName = part.trim().split(/\s+as\s+/)[0].replace(/^type\s+/, '')
                if (!importedName) continue
                add('imports', importedName)
                imported.add(importedName)
            }
        }

        // Imperative calls, only where the name really comes from Ant Design.
        for (const api of IMPERATIVE) {
            if (!imported.has(api)) continue
            for (const [, method] of source.matchAll(new RegExp(`\\b${api}\\.([a-zA-Z]+)\\(`, 'g'))) add('calls', `${api}.${method}`)
        }
    }

    return {
        files: files.length,
        files_with_tags: filesWithTags,
        totals: { tags: total(counts.tags), imports: total(counts.imports), calls: total(counts.calls) },
        tags: sorted(counts.tags),
        imports: sorted(counts.imports),
        calls: sorted(counts.calls),
        where,
    }
}

/**
 * The antd usage of an admin tree.
 *
 * @param {{ root: string, srcDir: string, moduleAdminDirs: string[] }} layout `root` is the folder file names are shown relative to.
 * @returns The baseline shape (`note`, `scopes`, `totals`); each scope also carries `where`, which is never stored.
 */
export function collectUsage({ root: base, srcDir, moduleAdminDirs }) {
    const usage = {
        note: 'Ant Design Vue usage in the admin. Lowered by scripts/antd-usage.mjs --update; scripts/antd-usage.mjs --check fails when a count rises above it.',
        scopes: {
            'base-admin/src': scan([...walk(srcDir)], base),
            'cms/*/admin': scan(moduleAdminDirs.flatMap((dir) => [...walk(dir)]), base),
        },
    }
    usage.totals = Object.fromEntries(KINDS.map((kind) => [kind, Object.values(usage.scopes).reduce((sum, scope) => sum + scope.totals[kind], 0)]))
    return usage
}

/** The usage as it is stored: without the file lists. */
const storable = (usage) => ({
    ...usage,
    scopes: Object.fromEntries(Object.entries(usage.scopes).map(([name, { where, ...scope }]) => [name, scope])),
})

/**
 * Compare the current usage with the baseline.
 *
 * @returns {{ ok: boolean, decreased: boolean, problems: Array<{ scope: string, kind: string, name: string, baseline: number, now: number, files: string[] }>, message: string }}
 *   `problems` lists every count above its baseline, with the files that use that name now.
 */
export function checkUsage(usage, baseline) {
    const problems = []
    let decreased = false
    for (const [scopeName, scope] of Object.entries(usage.scopes)) {
        const before = baseline?.scopes?.[scopeName] ?? {}
        for (const kind of KINDS) {
            const names = new Set([...Object.keys(scope[kind]), ...Object.keys(before[kind] ?? {})])
            for (const name of [...names].sort()) {
                const now = scope[kind][name] ?? 0
                const was = before[kind]?.[name] ?? 0
                if (now < was) decreased = true
                if (now > was) problems.push({ scope: scopeName, kind, name, baseline: was, now, files: scope.where?.[kind]?.[name] ?? [] })
            }
        }
    }
    const lines = problems.flatMap((p) => {
        const shown = p.files.slice(0, MAX_FILES_SHOWN).map((file) => `      ${file}`)
        const more = p.files.length > MAX_FILES_SHOWN ? [`      ... and ${p.files.length - MAX_FILES_SHOWN} more file(s)`] : []
        return [`  ${p.name}: ${p.baseline} -> ${p.now} in ${p.scope} (${p.kind})`, ...shown, ...more]
    })
    const message = problems.length
        ? `Ant Design Vue usage grew. Use the iSPA Element component instead, or talk to the team before adding antd.\n${lines.join('\n')}`
        : 'Ant Design Vue usage is within the baseline.'
    return { ok: problems.length === 0, decreased, problems, message }
}

/**
 * Lower the baseline to the current counts. Refused when any count grew; left alone when nothing went down.
 *
 * @returns {{ ok: boolean, written: boolean, message: string }}
 */
export function updateBaseline(usage, baseline, file) {
    const result = checkUsage(usage, baseline)
    if (!result.ok) return { ok: false, written: false, message: `${result.message}\nThe baseline was not changed.` }
    if (!result.decreased) return { ok: true, written: false, message: 'No count went down: the baseline was not changed.' }
    fs.writeFileSync(file, JSON.stringify(storable(usage), null, 4) + '\n')
    return { ok: true, written: true, message: `Baseline lowered: ${file}` }
}

function main(argv) {
    const modulesRoot = [path.join(root, '../ispa-cms/cms'), path.join(root, '../cms')].find((dir) => fs.existsSync(dir))
    const moduleAdminDirs = modulesRoot
        ? fs
              .readdirSync(modulesRoot)
              .map((name) => path.join(modulesRoot, name, 'admin'))
              .filter((dir) => fs.existsSync(dir))
              .sort()
        : []
    // File names in messages are relative to the workspace, so both scopes read naturally.
    const usage = collectUsage({ root: path.resolve(root, '..'), srcDir: path.join(root, 'src'), moduleAdminDirs })
    const baseline = fs.existsSync(baselinePath) ? JSON.parse(fs.readFileSync(baselinePath, 'utf8')) : null

    if (argv.includes('--write')) {
        fs.writeFileSync(baselinePath, JSON.stringify(storable(usage), null, 4) + '\n')
        console.log(`Wrote ${path.relative(root, baselinePath)}`)
        return 0
    }
    if (argv.includes('--check') || argv.includes('--update')) {
        if (!baseline) {
            // A release tree has no workspace docs folder: there is nothing to compare with, and nothing to enforce.
            console.log(`No baseline at ${path.relative(root, baselinePath)}: the antd usage check is skipped.`)
            return 0
        }
        const result = argv.includes('--update') ? updateBaseline(usage, baseline, baselinePath) : checkUsage(usage, baseline)
        console[result.ok ? 'log' : 'error'](result.message)
        return result.ok ? 0 : 1
    }

    for (const kind of KINDS) {
        const now = usage.totals[kind]
        const before = baseline?.totals?.[kind]
        const change = before === undefined ? '' : ` (baseline ${before}, ${now - before >= 0 ? '+' : ''}${now - before})`
        console.log(`${kind.padEnd(8)}${String(now).padStart(7)}${change}`)
    }
    return 0
}

// Run only as a script: the tests import the functions above.
if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    process.exit(main(process.argv.slice(2)))
}
