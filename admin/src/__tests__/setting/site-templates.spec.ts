import { flushPromises, mount } from '@vue/test-utils'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createI18n } from 'vue-i18n'
import { AdminElement } from '@/__tests__/helpers/element-plugin'
import { asElementField } from '@/__tests__/helpers/element-stubs'

// Settings > Website templates: library cards, download progress, preview, use, go back and finish.
const state = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), del: vi.fn(), webmaster: true }))

vi.mock('vue-i18n', async () => await vi.importActual('vue-i18n'))
vi.mock('@/ajax', () => ({ default: { get: state.get, post: state.post, delete: state.del } }))
vi.mock('@/hooks/useCan', () => ({ isWebmaster: () => state.webmaster }))
vi.mock('@/runtime', () => ({ useAppRuntime: () => ({ languages: { value: { data: [{ id: 1, path: 'vi', name: 'Tiếng Việt' }, { id: 2, path: 'en', name: 'English' }] } } }) }))

// The wording is read from the Core sidecar itself, so a key the screen uses and the sidecar lacks shows up here.
const sidecar = readFileSync(resolve(__dirname, '../../../../cms/Core/database/seeders/sql/translate-admin-authored.php'), 'utf8')
const wording: Record<string, string> = {}
const rowPattern = /\$entry\(null, '(?:setting|nav)', '((?:setting\.site_templates\.|nav\.a\.setting-site-templates)[^']*)', '((?:[^'\\]|\\.)*)', '((?:[^'\\]|\\.)*)'/g
for (const match of sidecar.matchAll(rowPattern)) wording[match[1]] = match[3].replace(/\\'/g, "'")

const nest = (flat: Record<string, string>) => {
    const tree: Record<string, any> = {}
    for (const [key, value] of Object.entries(flat)) {
        const parts = key.split('.')
        let node = tree
        for (const part of parts.slice(0, -1)) node = typeof node[part] === 'object' ? node[part] : (node[part] = {})
        node[parts[parts.length - 1]] = value
    }
    return tree
}

const Modal = { props: ['open'], template: '<div v-if="open"><slot /></div>' }
const Link = { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' }

const shot = 'https://site.example/shot.webp'
const downloaded = (extra: Record<string, unknown> = {}) => ({
    name: 'Alpha',
    title: { vi: 'Mẫu Alpha', en: 'Alpha' },
    version: '2026.12.01',
    category: 'events',
    screenshots: [shot],
    pages: [
        { uuid: 'p-home', name: 'Trang chủ mẫu', language_id: 1, status: 'draft', home: true },
        { uuid: 'p-about', name: 'Giới thiệu', language_id: 1, status: 'draft', home: false, in_menu: true },
        { uuid: 'p-home-en', name: 'Home (English)', language_id: 2, status: 'draft', home: true },
    ],
    run: { uuid: 'r1', template: 'Alpha', version: '2026.12.01', status: 'ready', step: 'ready', error_code: null },
    ...extra,
})
const hubEntry = { name: 'Beta', title: { vi: 'Mẫu Beta', en: 'Beta' }, category: 'business', latest_version: '2026.12.05', screenshots: [shot] }

const library = (extra: Record<string, unknown> = {}) => ({
    active: null,
    supported: true,
    fresh_site: true,
    mismatch: null,
    downloaded: [downloaded()],
    hub: [{ ...hubEntry, name: 'Alpha', category: 'events', latest_version: '2026.12.01' }, hubEntry],
    hub_error: null,
    ...extra,
})

let missing: string[] = []
const mountPage = async (data = library()) => {
    state.get.mockImplementation(async (url: string) => {
        if (url === 'utilities/site-templates') return { data: { data } }
        throw new Error('unexpected GET ' + url)
    })
    const i18n = createI18n({ legacy: false, locale: 'vi', messages: { vi: nest(wording) }, missingWarn: false, fallbackWarn: false, missing: (_l, key) => { missing.push(String(key)); return String(key) } })
    const Page = (await import('../../../../cms/Core/admin/pages/setting/site-templates.vue')).default
    const wrapper = mount(Page, {
        global: {
            plugins: [AdminElement, i18n],
            // The shared setup replaces `$t` with a key echo; the screen is checked against the real wording.
            mocks: { $t: (key: string, params?: Record<string, unknown>) => i18n.global.t(key, params ?? {}) },
            stubs: {
                'a-modal': Modal,
                'i-modal': asElementField(Modal, 'a-modal', 'open'),
                'a-drawer': Modal,
                'i-drawer': asElementField(Modal, 'a-drawer', 'open'),
                'router-link': Link,
            },
        },
    })
    await flushPromises()
    return wrapper
}

const failure = (code: string, status = 409) => Object.assign(new Error(code), { response: { status, data: { errorCode: code } } })

beforeEach(() => {
    missing = []
    state.get.mockReset()
    state.post.mockReset()
    state.del.mockReset()
    state.webmaster = true
})
afterEach(() => {
    vi.useRealTimers()
})

describe('website template library', () => {
    it('carries every key of the screen in the sidecar with Vietnamese and English wording', () => {
        expect(Object.keys(wording).length).toBeGreaterThan(100)
        for (const label of ['Tải về', 'Xem thử', 'Dùng mẫu này', 'Đang dùng', 'Cập nhật', 'Quay lại mẫu trước', 'Hoàn tất', 'Thay trang chủ', 'Thay menu chính và menu chân trang', 'Sửa trang chủ', 'Tạo trang mới', 'Đổi màu và phông chữ', 'Dùng được ngay, chỉ cần thay chữ và hình ảnh.']) {
            expect(Object.values(wording)).toContain(label)
        }
    })

    it('shows a screenshot, title, category, page count and one primary action per card', async () => {
        const wrapper = await mountPage()
        const alpha = wrapper.get('[data-testid="template-card-Alpha"]')
        expect(alpha.get('img').attributes('src')).toBe(shot)
        expect(alpha.text()).toContain('Mẫu Alpha')
        expect(alpha.get('[data-testid="card-category"]').text()).toBe('Cưới hỏi và sự kiện')
        expect(alpha.get('[data-testid="card-pages"]').text()).toBe('3 trang')
        expect(alpha.findAll('[data-testid="card-primary"]')).toHaveLength(1)
        expect(alpha.get('[data-testid="card-primary"]').text()).toBe('Dùng mẫu này')
        expect(alpha.get('[data-testid="card-preview"]').text()).toBe('Xem thử')

        const beta = wrapper.get('[data-testid="template-card-Beta"]')
        expect(beta.get('[data-testid="card-primary"]').text()).toBe('Tải về')
        expect(beta.find('[data-testid="card-preview"]').exists()).toBe(false)
        expect(missing).toEqual([])
    })

    it('marks the active template as in use and offers an update when the hub has a newer version', async () => {
        const wrapper = await mountPage(library({ active: { template: 'Alpha', version: '2026.12.01', previous: null }, fresh_site: false, hub: [{ ...hubEntry, name: 'Alpha', category: 'events', latest_version: '2026.12.01' }] }))
        expect(wrapper.get('[data-testid="template-card-Alpha"] [data-testid="card-primary"]').text()).toBe('Đang dùng')

        const newer = await mountPage(library({ active: { template: 'Alpha', version: '2026.12.01', previous: null }, fresh_site: false, hub: [{ ...hubEntry, name: 'Alpha', category: 'events', latest_version: '2026.12.09' }] }))
        const card = newer.get('[data-testid="template-card-Alpha"]')
        expect(card.get('[data-testid="card-primary"]').text()).toBe('Cập nhật')
        expect(card.find('[data-testid="card-remove"]').exists()).toBe(false)
    })

    it('filters the list by category', async () => {
        const wrapper = await mountPage()
        expect(wrapper.findAll('[data-testid^="template-card-"]')).toHaveLength(2)
        await wrapper.get('[data-testid="filter-business"]').trigger('click')
        const cards = wrapper.findAll('[data-testid^="template-card-"]')
        expect(cards).toHaveLength(1)
        expect(cards[0].attributes('data-testid')).toBe('template-card-Beta')
    })

    it('says in one sentence that templates are not supported, and shows no cards', async () => {
        const wrapper = await mountPage(library({ supported: false }))
        expect(wrapper.get('[data-testid="templates-unsupported"]').text()).toContain('Website này chưa dùng được mẫu website')
        expect(wrapper.find('[data-testid="templates-grid"]').exists()).toBe(false)
    })

    it('shows "Quay lại mẫu trước" only with a previous template and "Hoàn tất" only with a mismatch', async () => {
        const plain = await mountPage()
        expect(plain.find('[data-testid="templates-back"]').exists()).toBe(false)
        expect(plain.find('[data-testid="templates-reconcile"]').exists()).toBe(false)

        const wrapper = await mountPage(library({ active: { template: 'Alpha', version: '2026.12.01', previous: { template: 'Beta', version: '2026.11.01' } }, mismatch: 'active.json differs', fresh_site: false }))
        expect(wrapper.get('[data-testid="templates-back"]').text()).toBe('Quay lại mẫu trước')
        expect(wrapper.get('[data-testid="templates-reconcile"]').text()).toBe('Hoàn tất')
        expect(wrapper.text()).not.toContain('active.json differs')
    })

    it('offers going back from the first template to the original look', async () => {
        const wrapper = await mountPage(library({ active: { template: 'Alpha', version: '2026.12.01', previous: { template: 'Default', version: 'none' } }, fresh_site: false }))
        await wrapper.get('[data-testid="templates-back"]').trigger('click')
        const box = wrapper.get('[data-testid="templates-confirm"]').text()
        expect(box).toContain('Website trở về giao diện trước khi dùng mẫu.')
        expect(missing).toEqual([])
    })

    it('lists in plain words what going back kept', async () => {
        const wrapper = await mountPage(library({ active: { template: 'Alpha', version: '2026.12.01', previous: { template: 'Beta', version: '2026.11.01' } }, fresh_site: false }))
        state.post.mockResolvedValue({ data: { data: { active: null, kept: [{ type: 'home', reason: 'edited' }, { type: 'menu', reason: 'edited', group: 'main_menu' }] } } })
        await wrapper.get('[data-testid="templates-back"]').trigger('click')
        await wrapper.get('[data-testid="confirm-ok"]').trigger('click')
        await flushPromises()
        expect(state.post).toHaveBeenCalledWith('utilities/site-templates/back', {}, expect.anything())
        const items = wrapper.findAll('[data-testid="kept-item"]').map((item) => item.text())
        expect(items).toEqual(['Trang chủ đã sửa', 'Menu đã sửa'])
    })
})

describe('download progress', () => {
    it('names each step, keeps polling past the first minute and ends ready', async () => {
        vi.useFakeTimers()
        const wrapper = await mountPage(library({ downloaded: [], hub: [hubEntry] }))
        state.post.mockResolvedValue({ data: { data: { uuid: 'run-1' } } })
        const runs = [
            { uuid: 'run-1', status: 'queued', step: null },
            { uuid: 'run-1', status: 'running', step: 'modules' },
            { uuid: 'run-1', status: 'ready', step: 'ready' },
        ]
        state.get.mockImplementation(async (url: string) => {
            if (url === 'utilities/site-templates/runs/run-1') return { data: { data: runs.length > 1 ? runs.shift() : runs[0] } }
            return { data: { data: library({ downloaded: [], hub: [hubEntry] }) } }
        })
        await wrapper.get('[data-testid="template-card-Beta"] [data-testid="card-primary"]').trigger('click')
        await flushPromises()
        expect(state.post).toHaveBeenCalledWith('utilities/site-templates/download', { name: 'Beta', version: '2026.12.05' }, expect.anything())
        const steps = wrapper.findAll('[data-testid="run-steps"] li').map((li) => li.text().replace(/^[\d✓]+/, ''))
        expect(steps).toEqual(['Tải gói mẫu về', 'Kiểm tra gói mẫu', 'Cài các tính năng mẫu cần', 'Thêm các kiểu widget của mẫu', 'Đặt các tệp giao diện và hình ảnh', 'Chuẩn bị các trang mẫu ở trạng thái nháp', 'Sẵn sàng'])

        await vi.advanceTimersByTimeAsync(2000)
        await flushPromises()
        expect(wrapper.get('[data-step="modules"]').attributes('data-state')).toBe('current')
        // A slow run is explained, never dropped.
        await vi.advanceTimersByTimeAsync(20000)
        await flushPromises()
        expect(state.get.mock.calls.filter((call) => String(call[0]).includes('runs/run-1')).length).toBeGreaterThanOrEqual(3)
        expect(wrapper.find('[data-testid="templates-run"]').exists()).toBe(false)
    })

    it('names the item and the reason when a run fails', async () => {
        vi.useFakeTimers()
        const wrapper = await mountPage(library({ downloaded: [], hub: [hubEntry] }))
        state.post.mockResolvedValue({ data: { data: { uuid: 'run-2' } } })
        state.get.mockImplementation(async (url: string) => {
            if (url.includes('runs/run-2')) return { data: { data: { uuid: 'run-2', status: 'failed', step: 'modules', error_code: 'TEMPLATE_MODULE_FAILED', error_detail: { module: 'Content', reason: 'x' } } } }
            return { data: { data: library({ downloaded: [], hub: [hubEntry] }) } }
        })
        await wrapper.get('[data-testid="template-card-Beta"] [data-testid="card-primary"]').trigger('click')
        await flushPromises()
        const text = wrapper.get('[data-testid="run-failed"]').text()
        expect(text).toContain('Tải mẫu không thành công.')
        expect(text).toContain('Chưa cài được tính năng Content.')
        expect(wrapper.find('[data-testid="run-retry"]').exists()).toBe(true)
    })

    it('answers a busy download with plain words', async () => {
        const wrapper = await mountPage(library({ downloaded: [], hub: [hubEntry] }))
        state.post.mockRejectedValue(failure('TEMPLATE_BUSY'))
        await wrapper.get('[data-testid="template-card-Beta"] [data-testid="card-primary"]').trigger('click')
        await flushPromises()
        expect(wrapper.get('[data-testid="templates-error"]').text()).toContain('Mẫu này đang được tải về')
    })
})

describe('preview', () => {
    it('lists the pages, offers three widths and asks for a new address per page and per reload', async () => {
        const wrapper = await mountPage()
        let count = 0
        state.post.mockImplementation(async () => ({ data: { data: { url: `https://site.example/preview/${++count}`, expires_at: '2026-12-16T10:00:00Z' } } }))
        await wrapper.get('[data-testid="card-preview"]').trigger('click')
        await flushPromises()

        expect(state.post).toHaveBeenLastCalledWith('utilities/site-templates/Alpha/preview', { page: 'p-home' }, expect.anything())
        expect(wrapper.get('[data-testid="preview-iframe"]').attributes('src')).toBe('https://site.example/preview/1')
        expect(wrapper.findAll('[data-testid="preview-pages"] button')).toHaveLength(3)
        expect(['phone', 'tablet', 'desktop'].every((key) => wrapper.find(`[data-testid="preview-device-${key}"]`).exists())).toBe(true)

        await wrapper.get('[data-testid="preview-page-p-about"]').trigger('click')
        await flushPromises()
        expect(state.post).toHaveBeenLastCalledWith('utilities/site-templates/Alpha/preview', { page: 'p-about' }, expect.anything())
        expect(wrapper.get('[data-testid="preview-iframe"]').attributes('src')).toBe('https://site.example/preview/2')

        await wrapper.get('[data-testid="preview-device-phone"]').trigger('click')
        expect(wrapper.get('[data-testid="preview-iframe"]').attributes('style')).toContain('375px')
        expect(wrapper.get('[data-testid="preview-iframe"]').attributes('src')).toBe('https://site.example/preview/2')

        await wrapper.get('[data-testid="preview-reload"]').trigger('click')
        await flushPromises()
        expect(wrapper.get('[data-testid="preview-iframe"]').attributes('src')).toBe('https://site.example/preview/3')
        expect(count).toBe(3)
    })
})

describe('use dialog', () => {
    it('asks for one confirmation on a fresh site', async () => {
        const wrapper = await mountPage()
        state.post.mockResolvedValue({ data: { data: { active: { template: 'Alpha', version: '2026.12.01', previous: null } } } })
        await wrapper.get('[data-testid="template-card-Alpha"] [data-testid="card-primary"]').trigger('click')
        const dialog = wrapper.get('[data-testid="use-dialog"]')
        expect(dialog.find('[data-testid="use-pages"]').exists()).toBe(false)
        expect(dialog.text()).toContain('Dùng được ngay, chỉ cần thay chữ và hình ảnh.')
        await wrapper.get('[data-testid="use-confirm"]').trigger('click')
        await flushPromises()
        expect(state.post).toHaveBeenCalledWith('utilities/site-templates/Alpha/use', {}, expect.anything())

        // Afterwards: the three next steps.
        expect(wrapper.get('[data-testid="done-edit-home"]').text()).toBe('Sửa trang chủ')
        expect(wrapper.get('[data-testid="done-new-page"]').text()).toBe('Tạo trang mới')
        expect(wrapper.get('[data-testid="done-colors"]').text()).toBe('Đổi màu và phông chữ')
    })

    it('on a site with content lists the pages unticked and keeps home and menu off', async () => {
        const wrapper = await mountPage(library({ fresh_site: false }))
        await wrapper.get('[data-testid="template-card-Alpha"] [data-testid="card-primary"]').trigger('click')
        const boxes = wrapper.findAll('[data-testid="use-pages"] input[type="checkbox"]')
        // The pages of every language are listed, under the name of their language.
        expect(boxes).toHaveLength(3)
        expect(wrapper.get('[data-testid="use-group-1"]').text()).toContain('Tiếng Việt')
        expect(wrapper.get('[data-testid="use-group-1"]').findAll('input')).toHaveLength(2)
        expect(wrapper.get('[data-testid="use-group-2"]').text()).toContain('English')
        expect(wrapper.get('[data-testid="use-group-2"]').text()).toContain('Home (English)')
        expect(boxes.every((box) => !(box.element as HTMLInputElement).checked)).toBe(true)
        expect((wrapper.get('[data-testid="use-replace-home"]').element as HTMLInputElement).checked).toBe(false)
        expect((wrapper.get('[data-testid="use-replace-menus"]').element as HTMLInputElement).checked).toBe(false)
        expect(wrapper.get('[data-testid="use-dialog"]').text()).toContain('Thay trang chủ')
        expect(wrapper.get('[data-testid="use-dialog"]').text()).toContain('Thay menu chính và menu chân trang')
        expect(wrapper.get('[data-testid="use-keep-note"]').text()).toContain('giữ nguyên')
        expect(wrapper.get('[data-testid="use-header-note"]').text()).toContain('Đầu trang và chân trang sẽ dùng widget của mẫu.')

        state.post.mockResolvedValue({ data: { data: { active: {} } } })
        await wrapper.get('[data-testid="use-page-p-about"]').setValue(true)
        await wrapper.get('[data-testid="use-replace-home"]').setValue(true)
        await wrapper.get('[data-testid="use-confirm"]').trigger('click')
        await flushPromises()
        expect(state.post).toHaveBeenCalledWith('utilities/site-templates/Alpha/use', { pages: ['p-about'], replace_home: true, replace_menus: false }, expect.anything())
    })

    it('ticks and locks the pages of the new menus when the menus are replaced, and names a menu left as it was', async () => {
        const withNotes = downloaded()
        withNotes.pages.push({ uuid: 'p-notes', name: 'Ghi chú', language_id: 1, status: 'draft', home: false, in_menu: false })
        const wrapper = await mountPage(library({ fresh_site: false, downloaded: [withNotes] }))
        await wrapper.get('[data-testid="template-card-Alpha"] [data-testid="card-primary"]').trigger('click')
        const about = () => wrapper.get('[data-testid="use-page-p-about"]').element as HTMLInputElement
        const notes = () => wrapper.get('[data-testid="use-page-p-notes"]').element as HTMLInputElement
        expect(about().checked).toBe(false)
        expect(about().disabled).toBe(false)
        expect(wrapper.find('[data-testid="use-menu-pages-hint"]').exists()).toBe(false)

        await wrapper.get('[data-testid="use-replace-menus"]').setValue(true)
        expect(about().checked).toBe(true)
        expect(about().disabled).toBe(true)
        expect(notes().checked).toBe(false)
        expect(notes().disabled).toBe(false)
        expect(wrapper.get('[data-testid="use-menu-pages-hint"]').text()).toBe('Các trang có trong menu mới sẽ được đăng.')
        expect(wrapper.get('[data-testid="use-dialog"]').text()).toContain('Áp dụng cho mọi ngôn ngữ. Các trang có trong menu mẫu sẽ được đăng.')

        state.post.mockResolvedValue({ data: { data: { active: {}, skipped_menus: [{ group: 'footer_menu', language_id: 2 }] } } })
        await wrapper.get('[data-testid="use-confirm"]').trigger('click')
        await flushPromises()
        // The server publishes the pages of the new menus itself; only the pages the person ticked are sent.
        expect(state.post).toHaveBeenCalledWith('utilities/site-templates/Alpha/use', { pages: [], replace_home: false, replace_menus: true }, expect.anything())
        expect(wrapper.get('[data-testid="templates-notice"]').text()).toContain('menu chân trang (English)')
    })

    it('treats a template as a fresh site when the server says so for that template', async () => {
        const wrapper = await mountPage(library({ fresh_site: false, downloaded: [downloaded({ fresh_site: true })] }))
        await wrapper.get('[data-testid="template-card-Alpha"] [data-testid="card-primary"]').trigger('click')
        expect(wrapper.find('[data-testid="use-fresh"]').exists()).toBe(true)
        expect(wrapper.find('[data-testid="use-pages"]').exists()).toBe(false)
    })

    it('shows the layout draft message with a link to the layout editor', async () => {
        const wrapper = await mountPage(library({ fresh_site: false }))
        await wrapper.get('[data-testid="template-card-Alpha"] [data-testid="card-primary"]').trigger('click')
        state.post.mockRejectedValue(failure('TEMPLATE_LAYOUT_DRAFT_BUSY'))
        await wrapper.get('[data-testid="use-confirm"]').trigger('click')
        await flushPromises()
        expect(wrapper.get('[data-testid="use-error"]').text()).toContain('đang có bản nháp trong trình chỉnh bố cục')
        expect(wrapper.get('[data-testid="template-layout-link"]').attributes('data-to')).toContain('site-layout-placements')
    })
})

const activeAlpha = { template: 'Alpha', version: '2026.12.01', previous: null }
const hubAlpha = (latest: string) => [{ ...hubEntry, name: 'Alpha', category: 'events', latest_version: latest }]

describe('update, finish, errors', () => {
    it('compares versions number by number', async () => {
        const older = await mountPage(library({ active: activeAlpha, fresh_site: false, hub: hubAlpha('2026.9.01') }))
        expect(older.get('[data-testid="template-card-Alpha"] [data-testid="card-primary"]').text()).toBe('Đang dùng')
        const newer = await mountPage(library({ active: activeAlpha, fresh_site: false, hub: hubAlpha('2026.12.10') }))
        expect(newer.get('[data-testid="template-card-Alpha"] [data-testid="card-primary"]').text()).toBe('Cập nhật')
    })

    it('updates by downloading the new version and then using the template with no pages', async () => {
        vi.useFakeTimers()
        const data = library({ active: activeAlpha, fresh_site: false, hub: hubAlpha('2026.12.09') })
        const wrapper = await mountPage(data)
        state.get.mockImplementation(async (url: string) => {
            if (url.includes('runs/run-u')) return { data: { data: { uuid: 'run-u', status: 'ready', step: 'ready' } } }
            return { data: { data } }
        })
        state.post.mockImplementation(async (url: string) => (url.endsWith('/download') ? { data: { data: { uuid: 'run-u' } } } : { data: { data: { active: {} } } }))
        await wrapper.get('[data-testid="template-card-Alpha"] [data-testid="card-primary"]').trigger('click')
        await flushPromises()
        expect(state.post).toHaveBeenNthCalledWith(1, 'utilities/site-templates/download', { name: 'Alpha', version: '2026.12.09' }, expect.anything())
        expect(state.post).toHaveBeenNthCalledWith(2, 'utilities/site-templates/Alpha/use', {}, expect.anything())
        expect(wrapper.get('[data-testid="templates-notice"]').text()).toBe('Đã cập nhật mẫu.')
    })

    it('still applies the update when the running download is picked up after a reload', async () => {
        vi.useFakeTimers()
        const running = downloaded({ run: { uuid: 'run-r', template: 'Alpha', version: '2026.12.09', status: 'running', step: 'files', error_code: null } })
        const data = library({ active: activeAlpha, fresh_site: false, downloaded: [running], hub: hubAlpha('2026.12.09') })
        const wrapper = await mountPage(data)
        state.get.mockImplementation(async (url: string) => {
            if (url.includes('runs/run-r')) {
                // From now on the library reports the run as finished, as the server does.
                running.run.status = 'ready'
                return { data: { data: { uuid: 'run-r', status: 'ready', step: 'ready' } } }
            }
            return { data: { data } }
        })
        state.post.mockResolvedValue({ data: { data: { active: {} } } })
        await vi.advanceTimersByTimeAsync(2000)
        await flushPromises()
        expect(wrapper.exists()).toBe(true)
        expect(state.post).toHaveBeenCalledWith('utilities/site-templates/Alpha/use', {}, expect.anything())
    })

    it('keeps polling past a minute without any failure message', async () => {
        vi.useFakeTimers()
        const data = library({ downloaded: [], hub: [hubEntry] })
        const wrapper = await mountPage(data)
        state.post.mockResolvedValue({ data: { data: { uuid: 'run-s' } } })
        state.get.mockImplementation(async (url: string) => (url.includes('runs/run-s') ? { data: { data: { uuid: 'run-s', status: 'running', step: 'modules' } } } : { data: { data } }))
        await wrapper.get('[data-testid="template-card-Beta"] [data-testid="card-primary"]').trigger('click')
        await flushPromises()
        await vi.advanceTimersByTimeAsync(70000)
        await flushPromises()
        const polls = () => state.get.mock.calls.filter((call) => String(call[0]).includes('runs/run-s')).length
        const before = polls()
        expect(before).toBeGreaterThan(4)
        await vi.advanceTimersByTimeAsync(30000)
        expect(polls()).toBeGreaterThan(before)
        expect(wrapper.find('[data-testid="run-failed"]').exists()).toBe(false)
        expect(wrapper.find('[data-testid="run-poll-error"]').exists()).toBe(false)
        const slow = wrapper.get('[data-testid="run-slow"]').text()
        expect(slow).toContain('vài phút')
        expect(slow).not.toContain('một phút một lần')
    })

    it('calls reconcile when "Hoàn tất" is pressed and refreshes the list', async () => {
        const data = library({ active: activeAlpha, mismatch: 'differs', fresh_site: false })
        const wrapper = await mountPage(data)
        const loads = () => state.get.mock.calls.filter((call) => call[0] === 'utilities/site-templates').length
        const before = loads()
        state.post.mockResolvedValue({ data: { data: { repaired: true, mismatch: null } } })
        await wrapper.get('[data-testid="templates-reconcile"]').trigger('click')
        await flushPromises()
        expect(state.post).toHaveBeenCalledWith('utilities/site-templates/reconcile', {}, expect.anything())
        expect(loads()).toBe(before + 1)
        expect(wrapper.get('[data-testid="templates-notice"]').text()).toBe('Đã hoàn tất việc chuyển mẫu.')
    })

    it('shows mapped text when going back fails, with the layout link for a layout draft', async () => {
        const wrapper = await mountPage(library({ active: { ...activeAlpha, previous: { template: 'Beta', version: '2026.11.01' } }, fresh_site: false }))
        state.post.mockRejectedValue(failure('TEMPLATE_LAYOUT_DRAFT_BUSY'))
        await wrapper.get('[data-testid="templates-back"]').trigger('click')
        await wrapper.get('[data-testid="confirm-ok"]').trigger('click')
        await flushPromises()
        expect(wrapper.get('[data-testid="templates-error"]').text()).toContain('đang có bản nháp trong trình chỉnh bố cục')
        expect(wrapper.get('[data-testid="templates-error"] [data-testid="template-layout-link"]').exists()).toBe(true)
    })

    it('shows the layout link when an update is blocked by a layout draft', async () => {
        vi.useFakeTimers()
        const data = library({ active: activeAlpha, fresh_site: false, hub: hubAlpha('2026.12.09') })
        const wrapper = await mountPage(data)
        state.get.mockImplementation(async (url: string) => (url.includes('runs/run-b') ? { data: { data: { uuid: 'run-b', status: 'ready', step: 'ready' } } } : { data: { data } }))
        state.post.mockImplementation(async (url: string) => {
            if (url.endsWith('/download')) return { data: { data: { uuid: 'run-b' } } }
            throw failure('TEMPLATE_LAYOUT_DRAFT_BUSY')
        })
        await wrapper.get('[data-testid="template-card-Alpha"] [data-testid="card-primary"]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-testid="template-layout-link"]').exists()).toBe(true)
    })

    it('shows the generic line with the code for an unknown error code', async () => {
        const wrapper = await mountPage(library({ downloaded: [], hub: [hubEntry] }))
        state.post.mockRejectedValue(failure('TEMPLATE_SOMETHING_NEW', 422))
        await wrapper.get('[data-testid="template-card-Beta"] [data-testid="card-primary"]').trigger('click')
        await flushPromises()
        expect(wrapper.get('[data-testid="templates-error"]').text()).toBe('Có lỗi xảy ra (mã TEMPLATE_SOMETHING_NEW). Hãy thử lại.')
    })
})
