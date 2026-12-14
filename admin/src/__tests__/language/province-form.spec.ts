import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const source = readFileSync(
    resolve(__dirname, '../../../../cms/Core/admin/pages/language/province_update.vue'),
    'utf8'
)

describe('province form source contract', () => {
    it('binds every input to the form state: v-model on an element tag, v-model:value on an Ant Design one', () => {
        const tags = source.match(/<[ai]-(input|input-number|select|textarea)\b[^>]*>/gs) || []
        expect(tags.length).toBeGreaterThan(5)
        for (const tag of tags) {
            // A bare v-model never reaches the form state on an Ant Design tag; v-model:value is no model of an element tag.
            if (tag.startsWith('<a-')) expect(tag, tag).not.toMatch(/\sv-model="/)
            else expect(tag, tag).not.toMatch(/\sv-model:value="/)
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
