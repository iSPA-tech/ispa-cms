/**
 * Mounts a module admin page with the real element components and the real `rule()`, for specs that check what a missing
 * permission removes: the control is absent and the list it belongs to is not requested.
 */
import { flushPromises } from '@vue/test-utils'
import { IspaElement } from '@ispa-tech/element-vue'
import { vi } from 'vitest'
import ajax from '@/ajax'
import { renderWithApp } from '@/test-utils/renderWithApp'

let mounted: any = null

export const closePage = () => {
    mounted?.unmount()
    mounted = null
    document.body.innerHTML = ''
}

export const answerWith = (answers: Record<string, unknown>) => {
    vi.mocked(ajax).get.mockReset()
    vi.mocked(ajax).get.mockImplementation((url: any) => Promise.resolve({ data: structuredClone(answers[String(url)] ?? { data: [] }) }) as any)
}

export const openPage = async (component: any, permissions: string[], route: Record<string, any>, stubs: Record<string, any> = {}) => {
    closePage()
    vi.mocked(ajax).get.mockClear()
    const { wrapper } = await renderWithApp(component, {
        withAntd: false,
        attachTo: document.body,
        permissions,
        routes: [{ component: { template: '<i />' }, ...route } as any],
        route: { name: route.name, params: route.params },
        global: { plugins: [IspaElement] },
        globalStubs: { breadcrumbs: { template: '<div><slot /></div>' }, 'i-icon': true, ...stubs },
    } as any)
    mounted = wrapper
    await flushPromises()
    return wrapper
}

const elements = (selector: string) => Array.from(document.body.querySelectorAll<HTMLElement>(selector))

/** How many buttons carry each of these exact texts. */
export const buttons = (...texts: string[]) => texts.map((text) => elements('button').filter((node) => node.textContent?.trim() === text).length)
/** Buttons inside table rows, for controls that only show an icon. */
export const rowButtons = () => elements('tbody button').length
export const tabs = () => elements('[role="tab"]').map((node) => node.textContent?.trim())
export const requested = () => vi.mocked(ajax).get.mock.calls.map(([url]) => String(url)).sort()
export const clickText = async (selector: string, text: string) => {
    const node = elements(selector).find((item) => item.textContent?.trim() === text)
    if (!node) throw new Error(`No ${selector} with the text ${text}`)
    node.click()
    await flushPromises()
}
