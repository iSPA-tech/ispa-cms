import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { reactive } from 'vue'
import { DRAFT_TTL_MS } from '@/utils/resource/form-drafts'
import { asElementAlert, asElementField } from '@/__tests__/helpers/element-stubs'

const nav = vi.hoisted(() => ({ route: { query: {} } as { query: Record<string, any> } }))
vi.mock('vue-router', () => ({
    useRoute: () => nav.route,
    useRouter: () => ({
        push: () => {},
        replace: (to: { query: Record<string, any> }) => {
            nav.route.query = to.query
        },
    }),
}))
const getSchema = vi.hoisted(() => vi.fn())
vi.mock('@/libs/resource', () => ({ getResourceSchema: getSchema }))
vi.mock('vue-i18n', () => ({
    useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => (params ? `${key}:${JSON.stringify(params)}` : key) }),
}))
vi.mock('@/components/resource/resource-list.vue', () => ({
    default: { emits: ['open'], template: '<div class="list"><button class="row" @click="$emit(\'open\', { uuid: \'0d6f4c1e-8a3b-4f6e-9d2a-1b7c5e9a3f40\' })" /></div>' },
}))
vi.mock('@/components/saved-views-bar.vue', () => ({ default: { template: '<div class="views" />' } }))

const UUID = '0d6f4c1e-8a3b-4f6e-9d2a-1b7c5e9a3f40'
const record = vi.hoisted(() => ({
    value: { uuid: '0d6f4c1e-8a3b-4f6e-9d2a-1b7c5e9a3f40', name: 'Lot A', code: 'LOT-1', note: null, meta: { colour: 'red' }, updated_at: 't1' } as Record<string, unknown>,
}))
vi.mock('@/components/resource/resource-detail.vue', () => ({
    default: {
        emits: ['edit', 'duplicate'],
        setup: (_: unknown, { emit }: any) => ({ copy: () => emit('duplicate', record.value), edit: () => emit('edit', record.value) }),
        template: '<div class="detail"><button class="duplicate" @click="copy" /><button class="edit" @click="edit" /></div>',
    },
}))
vi.mock('@/components/resource/resource-form.vue', () => ({
    default: {
        props: ['fields', 'endpoint', 'record', 'initialValues', 'sourceRecord', 'draftKey'],
        emits: ['saved', 'cancel'],
        template:
            '<form class="form" :data-method="endpoint.method" :data-draft="draftKey" :data-initial="JSON.stringify(initialValues)" :data-source="JSON.stringify(sourceRecord)"><button class="saved" type="button" @click="$emit(\'saved\', {})" /></form>',
    },
}))

const stubs = {
    breadcrumbs: { template: '<div class="bc"><slot /></div>' },
    'i-box': { template: '<div><slot /></div>' },
    'i-button': { emits: ['click'], template: '<button type="button" :data-test="$attrs[\'data-test\']" @click="$emit(\'click\')"><slot /></button>' },
    'a-skeleton': { template: '<div class="skeleton" />' },
    'i-skeleton': { template: '<div class="skeleton" />' },
    'a-alert': { props: ['message'], template: '<div role="status">{{ message }}</div>' },
    'i-alert': asElementAlert({ props: ['message'], template: '<div role="status">{{ message }}</div>' }),
    'a-drawer': { props: ['open'], template: '<div v-if="open" class="drawer"><slot /></div>' },
    'i-drawer': asElementField({ props: ['open'], template: '<div v-if="open" class="drawer"><slot /></div>' }, 'a-drawer', 'open'),
}

const field = (name: string) => ({ field: name, type: 'text', label: `text.x.${name}`, rules: {} })
const schema = (form: Record<string, unknown> = {}, over: Record<string, unknown> = {}) => ({
    schema_version: 1,
    list: { columns: [] },
    form: {
        create: { endpoint: { method: 'POST', path: '/api/v2/admin/x/items' }, fields: [field('name'), field('code'), field('note'), field('meta.colour'), field('extra')] },
        update: { endpoint: { method: 'PUT', path: '/api/v2/admin/x/items/:uuid' }, fields: [field('name')] },
        duplicate: { except: ['code'] },
        ...form,
    },
    ...over,
})
const mountPage = async () => {
    const { default: Page } = await import('@/components/resource/resource-page.vue')
    const w = mount<any>(Page, { props: { resource: 'inventory/batches', title: 'nav.x' }, global: { stubs } })
    await flushPromises()
    await w.find('.row').trigger('click')
    return w
}
const createFormOf = (w: any) => w.find('.form[data-method="POST"]')

describe('ResourcePage drafts and duplicate', () => {
    beforeEach(() => {
        vi.resetAllMocks()
        window.localStorage.clear()
        nav.route = reactive({ query: {} })
        getSchema.mockResolvedValue(schema())
        record.value = { uuid: UUID, name: 'Lot A', code: 'LOT-1', note: null, meta: { colour: 'red' }, updated_at: 't1' }
    })

    it('gives the create and edit forms their own draft scope', async () => {
        const w = await mountPage()
        await w.find('[data-test="create"]').trigger('click')
        expect(createFormOf(w).attributes('data-draft')).toBe('inventory/batches:new')
        expect(createFormOf(w).attributes('data-initial')).toBe('null')

        await w.find('.detail .edit').trigger('click')
        expect(w.find('.form[data-method="PUT"]').attributes('data-draft')).toBe(`inventory/batches:${UUID}`)
    })

    it('opens the create form as a copy: create fields minus the excepted and the empty ones', async () => {
        const w = await mountPage()
        await w.find('.detail .duplicate').trigger('click')

        const form = createFormOf(w)
        expect(JSON.parse(form.attributes('data-initial') as string)).toEqual({ name: 'Lot A', meta: { colour: 'red' } })
        expect(form.attributes('data-draft')).toBe(`inventory/batches:copy:${UUID}`)
        expect(w.find('[data-test="duplicate-hint"]').text()).toContain('text.resource.duplicate_hint')
        expect(w.find('[data-test="duplicate-hint"]').text()).toContain('Lot A')
    })

    it('names a copied record without a name by the text of the list link column', async () => {
        getSchema.mockResolvedValue(schema({}, { list: { columns: [{ field: 'origin' }, { field: 'code', link: 'detail' }] } }))
        record.value = { uuid: UUID, code: 'LOT-1', origin: 'VN' }
        const w = await mountPage()
        await w.find('.detail .duplicate').trigger('click')

        expect(w.find('[data-test="duplicate-hint"]').text()).toContain('LOT-1')
    })

    it('copies a relation from the record key its API uses and hands the widgets the record without identity or excepted values', async () => {
        const relation = (name: string, value: string, label: string) => ({ field: name, type: 'relation', label: `text.x.${name}`, rules: {}, from_record: { value, label } })
        getSchema.mockResolvedValue(
            schema({
                create: { endpoint: { method: 'POST', path: '/api/v2/admin/x/items' }, fields: [field('name'), relation('product_variant_uuid', 'variant_uuid', 'variant_name'), relation('owner_uuid', 'holder_uuid', 'holder_name')] },
                duplicate: { except: ['owner_uuid'] },
            }),
        )
        record.value = { uuid: UUID, id: 7, name: 'Lot A', variant_uuid: 'v-1', variant_name: 'Tea 100g', holder_uuid: 'h-1', holder_name: 'Lan' }
        const w = await mountPage()
        await w.find('.detail .duplicate').trigger('click')

        const form = createFormOf(w)
        expect(JSON.parse(form.attributes('data-initial') as string)).toEqual({ name: 'Lot A', product_variant_uuid: 'v-1' })
        expect(JSON.parse(form.attributes('data-source') as string)).toEqual({ name: 'Lot A', variant_uuid: 'v-1', variant_name: 'Tea 100g' })
    })

    it('titles the copy drawer and the edit drawer by what they do, not like the detail drawer under them', async () => {
        const w = await mountPage()
        const titles = () => w.findAll('.drawer').map((drawer: any) => drawer.attributes('title'))
        expect(titles()).toEqual(['nav.x'])

        await w.find('.detail .duplicate').trigger('click')
        expect(titles()).toEqual(['nav.x', 'text.resource.duplicate'])

        await createFormOf(w).find('.saved').trigger('click')
        await w.find('.detail .edit').trigger('click')
        expect(titles()).toEqual(['nav.x', 'action.update: Lot A'])

        await w.find('[data-test="create"]').trigger('click')
        expect(titles()).toContain('text.resource.create')
    })

    it('starts blank again when create is pressed after a copy', async () => {
        const w = await mountPage()
        await w.find('.detail .duplicate').trigger('click')
        await createFormOf(w).find('.saved').trigger('click')
        await w.find('[data-test="create"]').trigger('click')

        expect(createFormOf(w).attributes('data-initial')).toBe('null')
        expect(createFormOf(w).attributes('data-draft')).toBe('inventory/batches:new')
        expect(w.find('[data-test="duplicate-hint"]').exists()).toBe(false)
    })

    it('ignores a duplicate request when the schema does not allow copies or the user may not manage', async () => {
        getSchema.mockResolvedValue(schema({ duplicate: undefined }))
        const plain = await mountPage()
        await plain.find('.detail .duplicate').trigger('click')
        expect(createFormOf(plain).exists()).toBe(false)

        getSchema.mockResolvedValue(schema({}, { abilities: { view: true, manage: false } }))
        const readOnly = await mountPage()
        await readOnly.find('.detail .duplicate').trigger('click')
        expect(createFormOf(readOnly).exists()).toBe(false)
    })

    it('removes expired drafts when the page opens', async () => {
        window.localStorage.setItem('ispa.resource.draft.9.x:new', JSON.stringify({ values: {}, base: null, at: Date.now() - DRAFT_TTL_MS - 1 }))
        await mountPage()
        expect(window.localStorage.getItem('ispa.resource.draft.9.x:new')).toBeNull()
    })
})
