import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const source = readFileSync(
    resolve(__dirname, '../../../../cms/Core/admin/pages/language/province_update.vue'),
    'utf8'
)

describe('province form source contract', () => {
    it('binds every antd input with v-model:value (bare v-model never reaches the form state)', () => {
        const antdTags = source.match(/<a-(input|input-number|select|textarea)\b[^>]*>/gs) || []
        expect(antdTags.length).toBeGreaterThan(5)
        for (const tag of antdTags) {
            expect(tag, tag).not.toMatch(/\sv-model="/)
        }
    })

    it('binds the parent picker and validates before saving', () => {
        expect(source).toContain('v-model="form.parent_id"')
        expect(source).toMatch(/@finish="submitForm"/)
        expect(source).toContain('if (btnState.value || !loaded.value)')
        expect(source).toContain('ajax.put(`province/${form.value.uuid}`')
    })

    it('never shows raw enum keys in the status options', () => {
        expect(source).not.toContain('enum_key})')
    })
})

describe('province list source contract', () => {
    const list = readFileSync(
        resolve(__dirname, '../../../../cms/Core/admin/pages/language/province.vue'),
        'utf8'
    )

    it('navigates, loads and deletes by uuid, never by numeric id', () => {
        expect(list).toContain('params: { id: props.node.uuid }')
        expect(list).toContain('province/${props.node.uuid}')
        expect(list).toContain('fetchLevel(treeNode.dataRef.uuid)')
        expect(list).not.toMatch(/node\.id\b/)
    })
})
