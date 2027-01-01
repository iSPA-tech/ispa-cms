// The same checks on real admin screens for every iSPA Element version. The API is mocked; no server is contacted.
// A check records what it saw and whether the expectation held; a failed expectation does not stop the other checks.
import fs from 'node:fs'
import path from 'node:path'
import { test, type Locator, type Page } from '@playwright/test'
import permissions from '../e2e/element-visual/fixtures/permissions.json'
import { ok, setupAdmin } from '../e2e/element-visual/mock'

export { ok }
export const STAGE = process.env.PILOT_STAGE || 'A'
const OUT = path.resolve(process.env.PILOT_OUT || '../out/runtime', STAGE)

const grant = (group: string, ...names: string[]) =>
    names.forEach((name) => (permissions as { group: string; name: string }[]).push({ group, name }))
const crud = ['viewAny', 'view', 'create', 'update', 'delete']
for (const group of [
    'coupon', 'mh_tier', 'mh_sku', 'questionbank.qb_course', 'user', 'banner', 'customads.cust_ad',
    'customads.cust_ad_placement', 'inventory.batches', 'inventory.transactions', 'class-online.enrollment',
]) grant(group, ...crud)
grant('user', 'role', 'type')
grant('class-online.enrollment', 'approve')
grant('post', 'viewAny', 'create', 'update') // without `update` an account only writes drafts
grant('setting', 'viewAny', 'update')
grant('meta_class', ...crud)
grant('province', ...crud)

export interface Sent { method: string; path: string; query: Record<string, string>; body: any }
export interface Reply { status?: number; body?: unknown; delay?: number }
type Handler = Reply | ((sent: Sent) => Reply | undefined)
interface Seen { screen: string; check: string; ok: boolean; saw: unknown }

export class Pilot {
    sent: Sent[] = []
    console: string[] = []
    replies: Record<string, Handler> = {}
    constructor(readonly page: Page, readonly screen: string) {}

    /** Open a screen. `replies` is keyed by `METHOD path` (the path after `/api/v2/admin/`). */
    async open(baseURL: string, url: string, replies: Record<string, Handler>) {
        this.replies = replies
        this.page.on('console', (m) => {
            if (m.type() === 'error' || m.type() === 'warning') this.console.push(`${m.type()}: ${m.text().slice(0, 400)}`)
        })
        this.page.on('pageerror', (e) => this.console.push(`pageerror: ${e.message.slice(0, 400)}`))
        await setupAdmin(this.page, baseURL, {})
        await this.page.context().route(/\/api\/v\d+\/admin\//, async (route) => {
            const request = route.request()
            const target = new URL(request.url())
            const sent: Sent = {
                method: request.method(),
                path: target.pathname.replace(/^.*\/api\/v\d+\/admin\//, ''),
                query: Object.fromEntries(target.searchParams),
                body: request.postDataJSON?.() ?? null,
            }
            const handler = this.replies[`${sent.method} ${sent.path}`]
            if (handler || sent.method !== 'GET') this.sent.push(sent)
            const reply = typeof handler === 'function' ? handler(sent) : handler
            if (!reply) return sent.method === 'GET' ? route.fallback() : route.fulfill({ json: ok({}) })
            if (reply.delay) await new Promise((done) => setTimeout(done, reply.delay))
            await route.fulfill({ status: reply.status ?? 200, json: reply.body ?? ok({}) }).catch(() => {})
        })
        await this.page.goto(`/iPanel/${url}`)
        await this.page.waitForLoadState('networkidle')
    }

    writes = () => this.sent.filter((s) => s.method !== 'GET')
    field = (name: string) => this.page.locator(`#form_item_${name}`)
    item = (name: string) => this.page.locator('[data-part="row"]').filter({ has: this.field(name) }).last()
    /** The texts that a field shows as its error, from the form item and from the picker itself. */
    errorOf = async (row: Locator) =>
        (await row.locator('[data-part="live"], [data-part="error"]').allInnerTexts()).map((s) => s.trim()).filter(Boolean)
    focused = () =>
        this.page.evaluate(() => {
            const el = document.activeElement as HTMLElement | null
            return el ? el.id || el.getAttribute('data-testid') || `${el.tagName} ${(el.innerText || '').trim().slice(0, 40)}` : null
        })
    toasts = async () =>
        (await this.page.locator('[data-part="message"], [role="status"], [role="alert"]').allInnerTexts()).map((s) => s.trim()).filter(Boolean)
    settle = (ms = 700) => this.page.waitForTimeout(ms)
    async type(input: Locator, text: string) {
        await input.click()
        await input.press('ControlOrMeta+a')
        await input.pressSequentially(text)
    }
}

export function check(screen: string, name: string, expected: string, run: (p: Pilot, baseURL: string) => Promise<{ ok: boolean; saw: unknown }>) {
    test(`${screen} | ${name}`, async ({ page, baseURL }) => {
        const pilot = new Pilot(page, screen)
        let result: { ok: boolean; saw: unknown }
        try {
            result = await run(pilot, baseURL!)
        } catch (e) {
            result = { ok: false, saw: { scriptError: String((e as Error).message).slice(0, 600) } }
        }
        const file = `${screen}-${name}`.replace(/[^a-z0-9]+/gi, '-').toLowerCase()
        fs.mkdirSync(OUT, { recursive: true })
        await page.screenshot({ path: path.join(OUT, `${file}.png`) }).catch(() => {})
        fs.writeFileSync(
            path.join(OUT, `${file}.json`),
            JSON.stringify({ screen, check: name, expected, ...result, console: [...new Set(pilot.console)] } satisfies Seen & Record<string, unknown>, null, 2)
        )
        console.log(`${result.ok ? 'ok  ' : 'NOT '} ${screen} | ${name} | ${JSON.stringify(result.saw).slice(0, 500)}`)
    })
}

/** A Laravel refusal. */
export const refused = (field: string, message: string): Reply => ({
    status: 422,
    body: { status: 'error', message: [message], errors: { [field]: [message] } },
})
