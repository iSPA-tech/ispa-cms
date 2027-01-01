import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import ajax from '@/ajax'
import PostCrawl from '../../../../cms/Content/admin/pages/crawl.vue'
import { asElementButton, asElementField } from '@/__tests__/helpers/element-stubs'

vi.mock('@/ajax', () => ({
    default: {
        post: vi.fn(),
    },
}))

const stubs = {
    breadcrumbs: true,
    'i-icon': true,
    IContentsView: true,
    'a-form': {
        props: ['model'],
        emits: ['finish'],
        template: '<form @submit.prevent="$emit(\'finish\', model)"><slot /></form>',
    },
    'a-form-item': { template: '<div><slot /></div>' },
    'a-input': true,
    'i-input': asElementField(true, 'a-input'),
    'a-textarea': true,
    'i-textarea': asElementField(true, 'a-textarea'),
    'a-select': true,
    'i-select': asElementField(true, 'a-select'),
    'a-checkbox': { template: '<label><slot /></label>' },
    'i-checkbox': asElementField({ template: '<label><slot /></label>' }, 'a-checkbox'),
    'a-button': {
        props: ['htmlType', 'disabled', 'loading'],
        template: '<button :type="htmlType || \'button\'" data-button><slot /></button>',
    },
    'i-button': asElementButton({
        props: ['htmlType', 'disabled', 'loading'],
        template: '<button :type="htmlType || \'button\'" data-button><slot /></button>',
    }),
}

// The account's permissions: saving a crawled article creates a post, so Save also needs post.create (2026-12-29).
const granted = vi.hoisted(() => ({ keys: ['post.crawl', 'post.create'] as string[] }))
vi.mock('@/mixins', () => ({ can: (group: string, ability: string) => granted.keys.includes(`${group}.${ability}`) }))

const crawlAnswer = (canSave: boolean) => ({
    data: {
        status: 'success',
        data: {
            thumbnail: '',
            title: 'Sample title',
            description: 'Sample summary',
            contents: [],
            can_save: canSave,
        },
    },
})

const crawl = async (canSave: boolean) => {
    vi.mocked(ajax.post).mockResolvedValueOnce(crawlAnswer(canSave))
    const wrapper = mount(PostCrawl, {
        global: { mocks: { $t: (key: string) => key }, stubs },
    })
    await wrapper.findAll('form')[0].trigger('submit')
    await flushPromises()

    return wrapper
}

const saveButton = (wrapper: Awaited<ReturnType<typeof crawl>>) =>
    wrapper.findAll('[data-button]').find((button) => button.text().includes('nav.b.save'))

describe('crawl post page', () => {
    beforeEach(() => {
        vi.mocked(ajax.post).mockReset()
        granted.keys = ['post.crawl', 'post.create']
    })

    it('shows the crawled article without Save where nobody saves crawled articles', async () => {
        const wrapper = await crawl(false)

        expect(wrapper.findAll('form')).toHaveLength(2)
        expect(wrapper.text()).toContain('Sample title')
        expect(saveButton(wrapper)).toBeUndefined()

        await wrapper.findAll('form')[1].trigger('submit')
        await flushPromises()
        expect(ajax.post).toHaveBeenCalledTimes(1)
    })

    it('shows Save and sends the article where the site saves crawled articles', async () => {
        const wrapper = await crawl(true)

        expect(saveButton(wrapper)).toBeDefined()

        vi.mocked(ajax.post).mockResolvedValueOnce({ data: { status: 'success' } })
        await wrapper.findAll('form')[1].trigger('submit')
        await flushPromises()

        expect(ajax.post).toHaveBeenLastCalledWith(
            'post/crawler/save',
            expect.objectContaining({ title: 'Sample title' })
        )
        expect(vi.mocked(ajax.post).mock.calls[1][1].original).not.toHaveProperty('can_save')
    })

    it('shows no Save to an account without post.create, and sends nothing', async () => {
        granted.keys = ['post.crawl']
        const wrapper = await crawl(true)

        expect(wrapper.text()).toContain('Sample title')
        expect(saveButton(wrapper)).toBeUndefined()

        await wrapper.findAll('form')[1].trigger('submit')
        await flushPromises()
        expect(ajax.post).toHaveBeenCalledTimes(1)
    })
})
