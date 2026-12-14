import { mkdirSync, mkdtempSync, readFileSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import path from 'node:path'
import { describe, expect, it } from 'vitest'
// @ts-expect-error The script is plain JavaScript without type declarations.
import { checkUsage, collectUsage, updateBaseline } from '../../../scripts/antd-usage.mjs'

/** A small admin tree on disk: `files` maps a path under the root to its content. */
function project(files: Record<string, string>) {
    const root = mkdtempSync(path.join(tmpdir(), 'antd-usage-'))
    for (const [name, content] of Object.entries(files)) {
        mkdirSync(path.dirname(path.join(root, name)), { recursive: true })
        writeFileSync(path.join(root, name), content)
    }
    const usage = () => collectUsage({ root, srcDir: path.join(root, 'src'), moduleAdminDirs: [path.join(root, 'cms/Blog/admin')] })
    return { root, usage, baselinePath: path.join(root, 'baseline.json') }
}

const LIST = `<template><a-table /><a-tag>New</a-tag><ATag>Old</ATag></template>\n<script setup>\nimport { message } from 'ant-design-vue'\nmessage.success('ok')\n</script>\n`
const FORM = `<template><a-input /></template>\n`

describe('antd usage ratchet', () => {
    it('passes when counts equal baseline', () => {
        const { usage } = project({ 'src/pages/list.vue': LIST, 'cms/Blog/admin/form.vue': FORM })
        const baseline = usage()
        expect(baseline.scopes['base-admin/src'].tags).toEqual({ 'a-table': 1, 'a-tag': 2 })
        expect(baseline.scopes['base-admin/src'].calls).toEqual({ 'message.success': 1 })
        expect(baseline.scopes['cms/*/admin'].tags).toEqual({ 'a-input': 1 })

        const result = checkUsage(usage(), baseline)
        expect(result.ok).toBe(true)
        expect(result.problems).toEqual([])
        // A count that went down passes too.
        const smaller = project({ 'src/pages/list.vue': LIST.replace('<ATag>Old</ATag>', ''), 'cms/Blog/admin/form.vue': FORM })
        expect(checkUsage(smaller.usage(), baseline)).toMatchObject({ ok: true, decreased: true })
    })

    it('fails on growth with file list', () => {
        const before = project({ 'src/pages/list.vue': LIST, 'cms/Blog/admin/form.vue': FORM })
        const after = project({ 'src/pages/list.vue': LIST, 'src/pages/new.vue': `<template><a-tag>More</a-tag></template>\n`, 'cms/Blog/admin/form.vue': FORM })
        const result = checkUsage(after.usage(), before.usage())
        expect(result.ok).toBe(false)
        expect(result.problems).toEqual([
            {
                scope: 'base-admin/src',
                kind: 'tags',
                name: 'a-tag',
                baseline: 2,
                now: 3,
                files: ['src/pages/list.vue', 'src/pages/new.vue'],
            },
        ])
        expect(result.message).toContain('a-tag: 2 -> 3 in base-admin/src')
        expect(result.message).toContain('src/pages/new.vue')
    })

    it('fails when a zero tag reappears', () => {
        const before = project({ 'src/pages/list.vue': `<template><a-table /></template>\n`, 'cms/Blog/admin/form.vue': FORM })
        const after = project({
            'src/pages/list.vue': `<template><a-table /></template>\n`,
            'cms/Blog/admin/form.vue': FORM,
            'cms/Blog/admin/tags.vue': `<template><a-tag>Back again</a-tag></template>\n<script setup>\nimport { Modal } from 'ant-design-vue'\nModal.confirm({})\n</script>\n`,
        })
        const result = checkUsage(after.usage(), before.usage())
        expect(result.ok).toBe(false)
        expect(result.problems.map((p: { kind: string; name: string; baseline: number; now: number; files: string[] }) => [p.kind, p.name, p.baseline, p.now, p.files])).toEqual([
            ['tags', 'a-tag', 0, 1, ['cms/Blog/admin/tags.vue']],
            ['imports', 'Modal', 0, 1, ['cms/Blog/admin/tags.vue']],
            ['calls', 'Modal.confirm', 0, 1, ['cms/Blog/admin/tags.vue']],
        ])
    })

    it('update rewrites baseline only on decrease', () => {
        const full = project({ 'src/pages/list.vue': LIST, 'cms/Blog/admin/form.vue': FORM })
        const baseline = full.usage()
        writeFileSync(full.baselinePath, JSON.stringify(baseline))
        const stored = () => JSON.parse(readFileSync(full.baselinePath, 'utf8'))

        // Equal counts: the file is left alone.
        expect(updateBaseline(full.usage(), baseline, full.baselinePath)).toMatchObject({ ok: true, written: false })
        expect(readFileSync(full.baselinePath, 'utf8')).toBe(JSON.stringify(baseline))

        // Growth: refused, and nothing is written.
        const grown = project({ 'src/pages/list.vue': LIST + LIST, 'cms/Blog/admin/form.vue': FORM })
        expect(updateBaseline(grown.usage(), baseline, full.baselinePath)).toMatchObject({ ok: false, written: false })
        expect(readFileSync(full.baselinePath, 'utf8')).toBe(JSON.stringify(baseline))

        // A decrease: the new, lower counts become the baseline; a tag that reached zero leaves it.
        const smaller = project({ 'src/pages/list.vue': `<template><a-table /></template>\n`, 'cms/Blog/admin/form.vue': FORM })
        expect(updateBaseline(smaller.usage(), baseline, full.baselinePath)).toMatchObject({ ok: true, written: true })
        expect(stored().scopes['base-admin/src'].tags).toEqual({ 'a-table': 1 })
        expect(stored().scopes['base-admin/src'].calls).toEqual({})
        // File lists are for the messages only; they are never stored.
        expect(JSON.stringify(stored())).not.toContain('list.vue')
    })
})
