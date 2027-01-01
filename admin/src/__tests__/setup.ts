import '@testing-library/jest-dom'
import { vi } from 'vitest'

// jsdom has no cookieStore, so universal-cookie asks for the cookies every 300 ms. That timer outlives the page of a test
// file, and on a busy machine the whole run fails with "document is not defined". Browsers have the store and no timer.
if (typeof window !== 'undefined' && !('cookieStore' in window)) {
    Object.defineProperty(window, 'cookieStore', { value: new EventTarget(), configurable: true })
}

const createStorageMock = () => {
    let store = new Map<string, string>()

    return {
        get length() {
            return store.size
        },
        clear: vi.fn(() => {
            store = new Map<string, string>()
        }),
        getItem: vi.fn((key: string) => store.get(key) ?? null),
        key: vi.fn((index: number) => Array.from(store.keys())[index] ?? null),
        removeItem: vi.fn((key: string) => {
            store.delete(key)
        }),
        setItem: vi.fn((key: string, value: string) => {
            store.set(key, String(value))
        }),
    }
}

const ensureLocalStorage = () => {
    try {
        const key = '__vitest_local_storage_probe__'
        window.localStorage.setItem(key, '1')
        window.localStorage.removeItem(key)
        return
    } catch (_error) {
        const storage = createStorageMock()

        Object.defineProperty(window, 'localStorage', {
            value: storage,
            configurable: true,
        })
        Object.defineProperty(globalThis, 'localStorage', {
            value: storage,
            configurable: true,
        })
    }
}

ensureLocalStorage()

// matchMedia polyfill for jsdom
if (!window.matchMedia) {
    window.matchMedia = (query: string) => ({
        matches: false,
        media: query,
        onchange: null,
        addListener: vi.fn(), // deprecated
        removeListener: vi.fn(), // deprecated
        addEventListener: vi.fn(),
        removeEventListener: vi.fn(),
        dispatchEvent: vi.fn(),
    })
}

// jsdom has no showModal() or close() on <dialog>; the element modal and drawer open a native dialog.
if (typeof HTMLDialogElement !== 'undefined' && !HTMLDialogElement.prototype.showModal) {
    HTMLDialogElement.prototype.showModal = function showModal(this: HTMLDialogElement) {
        this.setAttribute('open', '')
    }
    HTMLDialogElement.prototype.close = function close(this: HTMLDialogElement) {
        if (!this.hasAttribute('open')) return
        this.removeAttribute('open')
        this.dispatchEvent(new Event('close'))
    }
}

// ResizeObserver stub
if (!('ResizeObserver' in window)) {
    // @ts-ignore
    window.ResizeObserver = class ResizeObserver {
        observe() {}
        unobserve() {}
        disconnect() {}
    }
}

// IntersectionObserver stub
if (!('IntersectionObserver' in window)) {
    // @ts-ignore
    window.IntersectionObserver = class IntersectionObserver {
        constructor() {}
        observe() {}
        unobserve() {}
        disconnect() {}
        takeRecords() {
            return []
        }
    }
}

// scrollTo stub
if (!window.scrollTo) {
    // @ts-ignore
    window.scrollTo = vi.fn()
}

// Wave A4: pages render i-form, i-form-item and i-table where they rendered a-form, a-form-item and a-table. The
// element components take the antd names of props, events and slots (model, rules, name, columns, dataSource,
// bodyCell...), so a spec's antd stub serves as the stub of its element twin: when a mount stubs `a-table` and not
// `i-table`, the same stub is used for both.
const A4_TWINS: Record<string, string> = { 'a-form': 'i-form', 'a-form-item': 'i-form-item', 'a-table': 'i-table', AForm: 'IForm', AFormItem: 'IFormItem', ATable: 'ITable' }
vi.mock('@vue/test-utils', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@vue/test-utils')>()
    const withTwins = (options?: Record<string, any>) => {
        const stubs = options?.global?.stubs
        if (!stubs || Array.isArray(stubs)) return options
        const added = Object.fromEntries(Object.entries(A4_TWINS).filter(([antd, element]) => antd in stubs && !(element in stubs)).map(([antd, element]) => [element, stubs[antd]]))
        return Object.keys(added).length ? { ...options, global: { ...options!.global, stubs: { ...stubs, ...added } } } : options
    }
    return {
        ...actual,
        mount: ((component: any, options?: any) => actual.mount(component, withTwins(options))) as typeof actual.mount,
        shallowMount: ((component: any, options?: any) => actual.shallowMount(component, withTwins(options))) as typeof actual.shallowMount,
    }
})
