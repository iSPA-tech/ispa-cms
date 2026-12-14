import { describe, expect, it, vi } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'

vi.mock('@/config', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    CATEGORY_TYPE_STR_POST: 'article',
}))

// The schema-driven filter select fills the box its widthClass sets, as the antd select did. The element select
// otherwise falls back to a 120px minimum and leaves a gap (translate admin "Select" filter: 159px before wave A2,
// 119px after).
describe('filter bar select width', () => {
    const mountFilter = async (schema: Record<string, unknown>[]) => {
        const { renderWithApp } = await import('@/test-utils/renderWithApp')
        const Filter = (await import('@/components/filter.vue')).default
        const { wrapper } = await renderWithApp(Filter, {
            props: { schema, allowedFields: [], module: 'translate' },
            globalStubs: {
                'i-select': { template: '<select data-testid="schema-select" />' },
                'select-input-status': { template: '<select />' },
            },
            global: { plugins: [[VueQueryPlugin, { queryClient: new QueryClient() }]] },
        })
        await flushPromises()
        return wrapper
    }

    it('fills the widthClass box', async () => {
        const wrapper = await mountFilter([
            { key: 'is_used', type: 'select', placeholderKey: 'text.select', options: [], widthClass: 'w-40' },
        ])
        const select = wrapper.get('[data-testid="schema-select"]')
        expect(select.classes()).toContain('w-full')
        expect(select.element.closest('.w-40')).not.toBeNull()
    })

    it('keeps its own width when the field sets no box', async () => {
        const wrapper = await mountFilter([{ key: 'is_used', type: 'select', placeholderKey: 'text.select', options: [] }])
        expect(wrapper.get('[data-testid="schema-select"]').classes()).not.toContain('w-full')
    })
})
