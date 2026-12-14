import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { message } from '@ispa-tech/element-vue'
import ajax from '@/ajax'
import SystemLogs from '../../../../cms/Core/admin/pages/setting/system-logs.vue'
import { asElementAlert, asElementField } from '@/__tests__/helpers/element-stubs'

// Renders a key with its params so assertions see both: "text.system_logs.x(a=1, b=2)".
const translate = vi.hoisted(
    () => (key: string, params?: Record<string, unknown>) =>
        params ? `${key}(${Object.entries(params).map(([name, value]) => `${name}=${value}`).join(', ')})` : key
)
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: translate, locale: { value: 'vi' } }) }))
vi.mock('@/ajax', () => ({ default: { get: vi.fn() } }))
vi.mock('@ispa-tech/element-vue', async (importOriginal) => ({ ...(await importOriginal<object>()), message: { success: vi.fn(), error: vi.fn() } }))

const k = (name: string, params?: Record<string, unknown>) => translate(`text.system_logs.${name}`, params)

const listing = (over: Record<string, unknown> = {}) => ({
    files: [
        { name: 'laravel.log', size: 1536 * 1024, modified_at: '2026-12-06T10:15:00+00:00' },
        { name: 'worker.log', size: 300, modified_at: '2026-12-05T08:00:00+00:00' },
    ],
    levels: ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'],
    limits: { bytes: 524288, lines: 2000 },
    ...over,
})

const trace = '[2026-12-06 10:15:00] production.ERROR: Boom {"token":"[REDACTED]"}\n[stacktrace]\n#0 app/Foo.php(12): bar()\n#1 app/Baz.php(7): foo()\n#2 {main}'
const windowOf = (over: Record<string, unknown> = {}) => ({
    file: { name: 'laravel.log', size: 1536 * 1024, modified_at: '2026-12-06T10:15:00+00:00' },
    from: 1048576,
    to: 1572864,
    has_older: true,
    scanned: 3,
    entries: [
        { offset: 1572000, level: 'error', lines: 5, text: trace },
        { offset: 1571000, level: 'info', lines: 1, text: '[2026-12-06 10:14:00] production.INFO: Short one' },
        { offset: 1570000, level: null, lines: 1, text: 'plain text without a header' },
    ],
    ...over,
})

const stubs = {
    'i-box': { template: '<div><slot /></div>' },
    'i-button': {
        props: ['disabled', 'loading', 'nativeType'],
        emits: ['click'],
        template: '<button :disabled="disabled" :type="nativeType || \'button\'" @click="$emit(\'click\')"><slot /></button>',
    },
    'a-skeleton': { template: '<div data-skeleton></div>' },
    'i-skeleton': { template: '<div data-skeleton></div>' },
    'a-tag': { template: '<span><slot /></span>' },
    'i-tag': { template: '<span><slot /></span>' },
    'a-alert': { props: ['message'], template: '<div role="alert">{{ message }}<slot name="action" /></div>' },
    'i-alert': asElementAlert({ props: ['message'], template: '<div role="alert">{{ message }}<slot name="action" /></div>' }),
    'a-input': {
        props: ['value'],
        emits: ['update:value'],
        template: '<input :value="value" @input="$emit(\'update:value\', $event.target.value)" />',
    },
    'i-input': asElementField({
        props: ['value'],
        emits: ['update:value'],
        template: '<input :value="value" @input="$emit(\'update:value\', $event.target.value)" />',
    }, 'a-input'),
    'a-select': {
        props: ['value', 'options', 'disabled'],
        emits: ['update:value', 'change'],
        template:
            '<select :disabled="disabled" :value="value" @change="$emit(\'update:value\', $event.target.value); $emit(\'change\', $event.target.value)">' +
            '<option v-for="o in options" :key="o.value" :value="o.value">{{ o.label }}|{{ o.meta }}</option></select>',
    },
    'i-select': asElementField({
        props: ['value', 'options', 'disabled'],
        emits: ['update:value', 'change'],
        template:
            '<select :disabled="disabled" :value="value" @change="$emit(\'update:value\', $event.target.value); $emit(\'change\', $event.target.value)">' +
            '<option v-for="o in options" :key="o.value" :value="o.value">{{ o.label }}|{{ o.meta }}</option></select>',
    }, 'a-select'),
}

/** Answer the list call and the entries call from two queues of bodies (or errors). */
const serve = (lists: unknown[], windows: unknown[]) => {
    vi.mocked(ajax.get).mockImplementation((url: string) => {
        const next = url === 'system/logs' ? lists.shift() : windows.shift()
        return next instanceof Error || (next as any)?.response ? Promise.reject(next) : Promise.resolve({ data: { data: next } })
    })
}

const mountPage = async (lists: unknown[] = [listing()], windows: unknown[] = [windowOf()]) => {
    serve(lists, windows)
    const wrapper = mount(SystemLogs, { global: { stubs, mocks: { $t: translate } } })
    await flushPromises()
    return wrapper
}

const entryCalls = () => vi.mocked(ajax.get).mock.calls.filter(([url]) => url === 'system/logs/entries').map(([, config]) => (config as any).params)
const texts = (wrapper: ReturnType<typeof mount>) => wrapper.findAll('[data-testid="sl-entry-text"]').map((node) => node.text())

describe('System logs page', () => {
    beforeEach(() => {
        vi.clearAllMocks()
    })

    it('lists the files with size and time and reads the end of the newest one, by name only', async () => {
        const wrapper = await mountPage()

        const options = wrapper.find('[data-testid="sl-file"]').findAll('option').map((option) => option.text())
        expect(options).toHaveLength(2)
        expect(options[0]).toContain('laravel.log|text.system_logs.file_meta(size=1.5 MB, time=')
        expect(options[1]).toContain('worker.log|text.system_logs.file_meta(size=300 B, time=')
        expect(wrapper.find('[data-testid="sl-file-meta"]').text()).toContain('size=1.5 MB')
        expect(entryCalls()).toEqual([{ file: 'laravel.log' }])
        expect(wrapper.text()).toContain(k('limit_note', { bytes: '512.0 KB', lines: '2.000' }))
    })

    it('shows the masked entries newest first with their level, and how much of the file was read', async () => {
        const wrapper = await mountPage()

        expect(texts(wrapper)).toEqual([trace, '[2026-12-06 10:14:00] production.INFO: Short one', 'plain text without a header'])
        expect(wrapper.findAll('[data-testid="sl-entry-level"]').map((node) => node.text())).toEqual(['ERROR', 'INFO'])
        expect(wrapper.find('[data-testid="sl-window"]').text()).toBe(k('window', { read: '512.0 KB', size: '1.5 MB', shown: '3', scanned: '3' }))
        expect(wrapper.text()).toContain(k('lines', { count: '5' }))
    })

    it('keeps long entries collapsed until asked, and wraps every entry', async () => {
        const wrapper = await mountPage()
        const entries = wrapper.findAll('[data-testid="sl-entry"]')
        const first = entries[0].find('[data-testid="sl-entry-text"]')

        expect(first.classes()).toContain('line-clamp-3')
        expect(first.classes()).toEqual(expect.arrayContaining(['whitespace-pre-wrap', 'wrap-anywhere', 'font-mono']))
        // A one-line entry that fits has nothing to open.
        expect(entries[1].find('[data-testid="sl-entry-toggle"]').exists()).toBe(false)

        const toggle = entries[0].find('[data-testid="sl-entry-toggle"]')
        expect(toggle.text()).toBe(k('expand'))
        await toggle.trigger('click')
        expect(first.classes()).not.toContain('line-clamp-3')
        expect(toggle.text()).toBe(k('collapse'))
    })

    it('offers to open a short entry once its lines wrap past the collapsed height (narrow screens)', async () => {
        const wrapper = await mountPage()
        const second = wrapper.findAll('[data-testid="sl-entry"]')[1]
        const text = second.find('[data-testid="sl-entry-text"]').element
        Object.defineProperty(text, 'scrollHeight', { value: 120, configurable: true })
        Object.defineProperty(text, 'clientHeight', { value: 60, configurable: true })

        window.dispatchEvent(new Event('resize'))
        await flushPromises()

        const toggle = second.find('[data-testid="sl-entry-toggle"]')
        expect(toggle.exists()).toBe(true)
        await toggle.trigger('click')
        expect(second.find('[data-testid="sl-entry-text"]').classes()).not.toContain('line-clamp-3')
        // Shown in full it no longer overflows, and the way back stays.
        window.dispatchEvent(new Event('resize'))
        await flushPromises()
        expect(second.find('[data-testid="sl-entry-toggle"]').text()).toBe(k('collapse'))
    })

    it('copies the masked text of one entry', async () => {
        const writeText = vi.fn().mockResolvedValue(undefined)
        Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true })
        const wrapper = await mountPage()

        await wrapper.findAll('[data-testid="sl-entry-copy"]')[0].trigger('click')
        await flushPromises()

        expect(writeText).toHaveBeenCalledWith(trace)
        expect(message.success).toHaveBeenCalledWith(k('copied'))
    })

    it('loads older entries from the byte offset of the oldest window and puts them below', async () => {
        const older = windowOf({
            from: 524288,
            to: 1048576,
            has_older: false,
            scanned: 2,
            entries: [{ offset: 1048000, level: 'warning', lines: 1, text: '[2026-12-06 09:00:00] production.WARNING: Older' }],
        })
        const wrapper = await mountPage([listing()], [windowOf(), older])

        await wrapper.find('[data-testid="sl-older"]').trigger('click')
        await flushPromises()

        expect(entryCalls()[1]).toEqual({ file: 'laravel.log', before: 1048576 })
        expect(texts(wrapper)).toHaveLength(4)
        expect(texts(wrapper)[3]).toContain('Older')
        expect(wrapper.find('[data-testid="sl-window"]').text()).toBe(k('window', { read: '1.0 MB', size: '1.5 MB', shown: '4', scanned: '5' }))
        expect(wrapper.find('[data-testid="sl-older"]').exists()).toBe(false)
        expect(wrapper.find('[data-testid="sl-start"]').text()).toBe(k('start_reached'))
    })

    it('sends the level and the search with the file name and starts again from the end of the file', async () => {
        const wrapper = await mountPage([listing()], [windowOf(), windowOf(), windowOf({ entries: [], scanned: 3 }), windowOf()])

        await wrapper.find('[data-testid="sl-level"]').setValue('error')
        await flushPromises()
        expect(entryCalls()[1]).toEqual({ file: 'laravel.log', level: 'error' })

        await wrapper.find('[data-testid="sl-search"]').setValue('  Boom  ')
        await wrapper.find('form').trigger('submit')
        await flushPromises()
        expect(entryCalls()[2]).toEqual({ file: 'laravel.log', level: 'error', search: 'Boom' })
        expect(wrapper.find('[data-testid="sl-empty"]').text()).toBe(k('no_match'))

        await wrapper.find('[data-testid="sl-file"]').setValue('worker.log')
        await flushPromises()
        expect(entryCalls()[3]).toEqual({ file: 'worker.log', level: 'error', search: 'Boom' })
    })

    it('reads the list and the file again on Refresh, and never on its own', async () => {
        vi.useFakeTimers()
        try {
            const wrapper = await mountPage([listing(), listing({ files: [{ name: 'worker.log', size: 300, modified_at: '2026-12-05T08:00:00+00:00' }] })], [windowOf(), windowOf({ entries: [], scanned: 0, has_older: false })])
            await vi.advanceTimersByTimeAsync(10 * 60 * 1000)
            expect(ajax.get).toHaveBeenCalledTimes(2)

            await wrapper.find('[data-testid="sl-refresh"]').trigger('click')
            await flushPromises()

            // The file that was open is gone from the list: the newest listed one is read instead.
            expect(entryCalls()[1]).toEqual({ file: 'worker.log' })
            expect(wrapper.find('[data-testid="sl-empty"]').text()).toBe(k('empty_file'))
        } finally {
            vi.useRealTimers()
        }
    })

    it('says so when there is no log file', async () => {
        const wrapper = await mountPage([listing({ files: [] })], [])

        expect(wrapper.find('[data-testid="sl-no-files"]').text()).toBe(k('no_files'))
        expect(entryCalls()).toEqual([])
    })

    it('shows why the list or a file could not be read, with a retry', async () => {
        const wrapper = await mountPage([new Error('down'), listing()], [{ response: { data: { error_code: 'LOG_FILE_NOT_FOUND' } } }, windowOf()])
        expect(wrapper.find('[data-testid="sl-list-error"]').text()).toContain(k('load_failed'))

        await wrapper.find('[data-testid="sl-list-retry"]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-testid="sl-error"]').text()).toContain(k('file_gone'))

        serve([listing()], [windowOf()])
        await wrapper.find('[data-testid="sl-retry"]').trigger('click')
        await flushPromises()
        expect(texts(wrapper)).toHaveLength(3)
    })

    it('ignores a second click while a load is running', async () => {
        const wrapper = await mountPage()
        let release: (value: unknown) => void = () => {}
        vi.mocked(ajax.get).mockImplementation(() => new Promise((resolve) => { release = resolve }))

        const older = wrapper.find('[data-testid="sl-older"]')
        await older.trigger('click')
        await older.trigger('click')
        expect(entryCalls()).toHaveLength(2) // the first window + one "load older"
        expect(older.attributes('disabled')).toBeDefined()
        expect(wrapper.find('[data-testid="sl-refresh"]').attributes('disabled')).toBeDefined()

        release({ data: { data: windowOf({ from: 0, to: 1048576, has_older: false, entries: [] }) } })
        await flushPromises()
        expect(wrapper.find('[data-testid="sl-start"]').exists()).toBe(true)
    })
})
