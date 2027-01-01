// The same screens, but saved by a real local Laravel server and read back from its database. Needs a scratch server
// with invented records; see playwright.pilot-v44.config.ts. Only the shell (texts, menu counts) stays mocked.
//   PILOT_BACKEND=http://127.0.0.1:8356        the scratch server
//   PILOT_TOKENS=<file>                        {"master": "...", "reader": "..."}: a webmaster and a person who may only read
//   PILOT_SQL="mysql ... -N -B -e"             a command that answers one SQL text from the scratch database
import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import { check, type Pilot, type Sent } from './harness'

const BACKEND = process.env.PILOT_BACKEND!
const tokens = JSON.parse(fs.readFileSync(process.env.PILOT_TOKENS!, 'utf8')) as Record<'master' | 'reader', string>
const [command, ...args] = process.env.PILOT_SQL!.split(' ')
/** The stored rows, one text per row with tabs between the columns. */
const stored = (sql: string) => execFileSync(command, [...args, sql], { encoding: 'utf8' }).trim().split('\n').filter(Boolean)
const same = (a: unknown, b: unknown) => JSON.stringify(a) === JSON.stringify(b)
const unique = () => Math.random().toString(36).slice(2, 8).toUpperCase()

interface Answer { path: string; method: string; status: number; body: any }
const answers = new WeakMap<Pilot, Answer[]>()
const headers = (who: keyof typeof tokens) => ({
    accept: 'application/json', 'content-type': 'application/json', 'ispa-admin-auth-key': 'pilot',
    authorization: `Bearer ${tokens[who]}`, 'accept-language': 'vi',
})

/** Open a screen whose API calls go to the scratch server. `mocked` lists the few answers that need another machine. */
async function open(p: Pilot, baseURL: string, url: string, mocked: Record<string, unknown> = {}, who: keyof typeof tokens = 'master') {
    const seen: Answer[] = []
    answers.set(p, seen)
    await p.open(baseURL, 'user/create', {}).catch(() => {})
    p.sent = []
    await p.page.clock.setSystemTime(new Date())
    await p.page.context().route(/\/api\/v\d+\/admin\//, async (route) => {
        const request = route.request()
        const target = new URL(request.url())
        const path = target.pathname.replace(/^.*\/api\/v\d+\/admin\//, '')
        const method = request.method()
        if (`${method} ${path}` in mocked) return route.fulfill({ json: { status: 'success', data: mocked[`${method} ${path}`] } })
        if (method !== 'GET') p.sent.push({ method, path, query: {}, body: request.postDataJSON?.() ?? null })
        const reply = await fetch(`${BACKEND}/api/v2/admin/${path}${target.search}`, { method, headers: headers(who), body: request.postData() ?? undefined })
        const text = await reply.text()
        if (method !== 'GET') seen.push({ path, method, status: reply.status, body: JSON.parse(text || '{}') })
        await route.fulfill({ status: reply.status, contentType: 'application/json', body: text }).catch(() => {})
    })
    await p.page.goto(`/iPanel/${url}`)
    await p.page.waitForLoadState('networkidle')
    await p.settle(500)
}
/** The CMS answers a refused value with 422, and with 406 where a form request of the Core handles it. */
const REFUSED = [406, 422]
const refusedOnce = (list: number[]) => list.length === 1 && REFUSED.includes(list[0])
const statuses = (p: Pilot) => answers.get(p)!.map((a) => a.status)
/** Wait until the server answered everything that the page sent (the scratch server is slow). */
const answered = async (p: Pilot) => {
    await p.settle(800)
    for (let i = 0; i < 60 && answers.get(p)!.length < p.sent.length; i++) await p.settle(500)
    await p.settle(600)
}
/** The same request again from the person who may only read: `denied`, or what happened instead. Older controllers answer 400 with a code. */
const asReader = async (sent: Sent) => {
    const reply = await fetch(`${BACKEND}/api/v2/admin/${sent.path}`, { method: sent.method, headers: headers('reader'), body: JSON.stringify(sent.body) })
    const body = await reply.json().catch(() => ({}))
    return reply.status === 403 || body.error_code === 'no_permission' ? 'denied' : `${reply.status} ${body.message}`
}
const dialog = (p: Pilot) => p.page.locator('dialog[open]').last()
const twice = (b: { evaluate: (f: (e: any) => void) => Promise<unknown> }) => b.evaluate((e) => { e.click(); e.click() })

// ---------------------------------------------------------------- Coupon
const couponNew = async (p: Pilot, url: string, code: string) => {
    await open(p, url, 'order/coupon')
    await p.page.getByRole('button', { name: /mã giảm giá|coupon|Tạo/i }).first().click()
    await p.field('name').waitFor()
    await p.type(p.field('name'), 'Backend coupon')
    await p.type(p.field('code'), code)
    await p.type(p.field('discount_value'), '15')
}
const couponOk = (p: Pilot) => dialog(p).locator('[data-part="body"] ~ [data-part="footer"] [data-part="ok"]')
const couponRow = (code: string) => stored(`select name, discount_value, start_date, end_date, is_stackable, apply_to_all_products from coupons where code='${code}'`)
check('backend coupon', 'save', 'typed dates are stored as typed, two presses store one row, a reader is refused', async (p, url) => {
    const code = unique()
    await couponNew(p, url, code)
    await p.type(p.field('start_date'), '2027-07-15 09:30:00'); await p.field('start_date').press('Enter')
    await p.type(p.field('end_date'), '2027-08-15 21:45:00'); await p.field('end_date').press('Enter')
    await twice(couponOk(p))
    await answered(p)
    const rows = couponRow(code)
    const reader = p.sent[0] && (await asReader({ ...p.sent[0], body: { ...p.sent[0].body, code: unique() } }))
    return { ok: same(rows, ['Backend coupon\t15.00\t2027-07-15 09:30:00\t2027-08-15 21:45:00\t0\t1']) && p.sent.length === 1 && reader === 'denied', saw: { rows, statuses: statuses(p), reader, sent: p.sent[0]?.body } }
})
check('backend coupon', 'refused', 'a wrong date stores nothing; a code in use is refused with 422 and told', async (p, url) => {
    const code = unique()
    await couponNew(p, url, code)
    await p.type(p.field('start_date'), '2027-02-31 08:00:00'); await p.field('start_date').press('Tab')
    await couponOk(p).click()
    await answered(p)
    const wrong = { rows: couponRow(code).length, sent: p.sent.length, error: await p.errorOf(p.item('start_date')) }
    await p.field('start_date').fill(''); await p.field('start_date').press('Tab')
    await p.field('discount_value').fill('')
    await couponOk(p).click(); await p.settle()
    const number = { sent: p.sent.length, error: await p.errorOf(p.item('discount_value')) }
    await p.type(p.field('discount_value'), '15')
    await couponOk(p).click(); await answered(p)
    const first = couponRow(code).length
    const again = await fetch(`${BACKEND}/api/v2/admin/coupon`, { method: 'POST', headers: headers('master'), body: JSON.stringify(p.sent[0]?.body) })
    await couponNew(p, url, code)
    await couponOk(p).click(); await answered(p)
    const told = await p.toasts()
    return { ok: !wrong.rows && !wrong.sent && wrong.error.length > 0 && !number.sent && number.error.length > 0 && first === 1 && REFUSED.includes(again.status) && REFUSED.includes(statuses(p).at(-1)!) && couponRow(code).length === 1 && (await p.field('code').inputValue()) === code, saw: { wrong, number, first, again: again.status, statuses: statuses(p), told } }
})

// ---------------------------------------------------------------- MailHub tier
const tierOpen = async (p: Pilot, url: string) => {
    await open(p, url, 'mail-hub/tiers')
    await p.page.getByTestId('tier-t2').getByRole('button').last().click()
    await p.field('name').waitFor()
    await p.settle(400)
}
const tierDate = (p: Pilot) => dialog(p).locator('input[aria-haspopup=dialog]')
const publish = (p: Pilot) => dialog(p).locator('button[type=submit]')
const tierRows = (name: string) => stored(`select price_month_minor, bulk_allowed, client_access, sends_month, effective_from from mh_tiers where name='${name}'`)
check('backend tier', 'save', 'a planned start is stored and shown at the typed time of the site, two presses store one version', async (p, url) => {
    const name = `Tier ${unique()}`
    await tierOpen(p, url)
    await p.type(p.field('name'), name)
    await p.type(p.field('monthly_price'), '125000')
    await p.type(tierDate(p), '20/07/2027 08:30')
    await twice(publish(p))
    await answered(p)
    const rows = tierRows(name)
    await p.page.locator('[aria-expanded=false]').last().click()
    await p.settle(500)
    const shown = await p.page.locator('tr').filter({ hasText: name }).first().innerText().catch(() => '')
    const reader = p.sent[0] && (await asReader(p.sent[0]))
    return { ok: rows.length === 1 && rows[0].startsWith('12500000\t') && rows[0].endsWith('2027-07-20 08:30:00') && /08:30/.test(shown) && p.sent.length === 1 && reader === 'denied', saw: { rows, shown: shown.replace(/\s+/g, ' '), sentFrom: p.sent[0]?.body.effective_from, statuses: statuses(p), reader } }
})
check('backend tier', 'refused', 'a wrong date and an empty number store nothing; a price above the limit is refused with 422 in the form', async (p, url) => {
    const name = `Tier ${unique()}`
    await tierOpen(p, url)
    await p.type(p.field('name'), name)
    await p.type(tierDate(p), '31/02/2027 08:00')
    await publish(p).click(); await p.settle(1000)
    const wrong = { rows: tierRows(name).length, sent: p.sent.length }
    await p.type(tierDate(p), '20/07/2027 08:30')
    await p.field('sends_month').fill('')
    await publish(p).click(); await p.settle(1000)
    const number = { sent: p.sent.length, error: await p.errorOf(p.item('sends_month')) }
    await p.type(p.field('sends_month'), '0')
    await p.type(p.field('monthly_price'), '2000000000')
    await publish(p).click(); await answered(p)
    const alert = await dialog(p).locator('[role=alert]').allInnerTexts()
    const fields = [await tierDate(p).inputValue(), await p.field('sends_month').inputValue(), await p.field('monthly_price').inputValue(), await dialog(p).locator('[data-part=live], [data-part=error]').allInnerTexts()]
    return { ok: !wrong.rows && !wrong.sent && !number.sent && number.error.length > 0 && same(statuses(p), [422]) && !tierRows(name).length && alert.some(Boolean) && (await p.field('name').inputValue()) === name, saw: { wrong, number, fields, statuses: statuses(p), alert } }
})

// ---------------------------------------------------------------- PlatformHub grant
const grantOpen = async (p: Pilot, url: string) => {
    await open(p, url, 'platform-hub/modules')
    await p.page.locator('tbody tr').filter({ hasText: 'Sample module' }).getByRole('button').last().click()
    await p.page.getByTestId('platform-grant-open').click()
    await p.settle(400)
    const site = p.page.getByTestId('platform-grant-form').getByRole('combobox').first()
    await site.click(); await site.pressSequentially('be')
    await p.page.getByRole('option', { name: /beta/ }).click()
}
const grants = () => stored('select kind, starts_at, expires_at from platform_module_entitlements')
check('backend grant', 'refused, then saved', 'a wrong end stores nothing; a typed end is the end of that day at the site', async (p, url) => {
    stored('delete from platform_module_entitlements')
    await grantOpen(p, url)
    const end = p.page.getByTestId('platform-grant-form').locator('input[aria-haspopup=dialog]').nth(1)
    await p.type(end, '31/02/2027'); await end.press('Tab')
    await p.page.getByTestId('platform-grant-submit').click(); await p.settle(1000)
    const wrong = { rows: grants().length, sent: p.sent.length }
    await p.type(end, '31/12/2027'); await end.press('Tab')
    await twice(p.page.getByTestId('platform-grant-submit'))
    await answered(p)
    const rows = grants()
    const again = p.sent[0] && (await fetch(`${BACKEND}/api/v2/admin/${p.sent[0].path}`, { method: 'POST', headers: headers('master'), body: JSON.stringify({ ...p.sent[0].body, expires_at: 'x' }) })).status
    const reader = p.sent[0] && (await asReader(p.sent[0]))
    const shown = await p.page.getByText('31/12/2027').first().waitFor({ timeout: 20000 }).then(() => true, () => false)
    return { ok: !wrong.rows && !wrong.sent && rows.length === 1 && rows[0].endsWith('2027-12-31 23:59:59') && p.sent.length === 1 && shown && again === 422 && reader === 'denied', saw: { wrong, rows, sent: p.sent[0]?.body, statuses: statuses(p), shown, again, reader } }
})

// ---------------------------------------------------------------- User with roles
const userSave = (p: Pilot) => p.page.locator('button[form=user-form]')
const userRow = (name: string) => stored(`select u.username, u.email, group_concat(r.name) from users u left join role_user ru on ru.user_id=u.id left join roles r on r.id=ru.role_id where u.username='${name}' group by u.id`)
check('backend user', 'refused, then saved', 'without a role nothing is stored; an e-mail in use is refused with 422; then one person with the role is stored', async (p, url) => {
    const name = `person${unique().toLowerCase()}`
    await open(p, url, 'user/create')
    await p.type(p.field('name'), 'Backend Person')
    await p.type(p.field('username'), name)
    await p.type(p.field('password'), `Pw-${unique()}-${unique()}-9a`)
    await p.type(p.field('email'), 'master@example.test')
    await userSave(p).click(); await p.settle(1000)
    const array = { sent: p.sent.length, error: await p.errorOf(p.item('roles')) }
    await p.field('roles').click()
    await p.field('roles').pressSequentially('auth')
    await answered(p)
    const found = await p.page.getByRole('option').allInnerTexts()
    await p.page.getByRole('option', { name: 'Author', exact: true }).click()
    await p.page.keyboard.press('Escape')
    await userSave(p).click(); await answered(p)
    const taken = { statuses: [...statuses(p)], rows: userRow(name).length, kept: await p.field('username').inputValue() }
    await p.type(p.field('email'), `${name}@example.test`)
    await twice(userSave(p)); await answered(p)
    const rows = userRow(name)
    const last = p.sent.at(-1)
    const reader = last && (await asReader({ ...last, body: { ...last.body, username: `${name}r`, email: `${name}r@example.test` } }))
    return { ok: !array.sent && array.error.length > 0 && same({ rows: taken.rows, kept: taken.kept }, { rows: 0, kept: name }) && refusedOnce(taken.statuses) && same(rows, [`${name}\t${name}@example.test\tAuthor`]) && p.sent.length === 2 && reader === 'denied', saw: { array, found, taken, rows, statuses: statuses(p), sent: p.sent.length, reader } }
})

// ---------------------------------------------------------------- Inventory batch
check('backend batch', 'refused, then saved', 'a wrong date stores nothing, an end before the start is refused with 422, then the two dates are stored as typed', async (p, url) => {
    const code = `B-${unique()}`
    const row = () => stored(`select manufactured_at, expired_at, product_variant_id is not null from inventory_batches where batch_code='${code}'`)
    await open(p, url, 'inventory/batches/create')
    const submit = p.page.locator('form button[type=submit]')
    await p.type(p.field('batch_code'), code)
    await submit.click(); await p.settle(600)
    const required = { sent: p.sent.length, error: await p.errorOf(p.item('product_variant_uuid')) }
    await p.field('product_variant_uuid').click()
    await p.page.getByRole('option').first().click()
    await p.type(p.field('manufactured_at'), '2027-03-05'); await p.field('manufactured_at').press('Tab')
    await p.type(p.field('expired_at'), '2027-02-31'); await p.field('expired_at').press('Tab')
    await submit.click(); await p.settle(1000)
    const wrong = { rows: row().length, sent: p.sent.length }
    await p.type(p.field('expired_at'), '2027-01-05'); await p.field('expired_at').press('Tab')
    await submit.click(); await answered(p)
    const early = { statuses: [...statuses(p)], rows: row().length }
    await p.type(p.field('expired_at'), '2027-12-05'); await p.field('expired_at').press('Tab')
    await twice(submit); await answered(p)
    const rows = row()
    const reader = p.sent.at(-1) && (await asReader(p.sent.at(-1)!))
    return { ok: !required.sent && required.error.length > 0 && !wrong.rows && !wrong.sent && !early.rows && refusedOnce(early.statuses) && rows.length === 1 && rows[0].startsWith('2027-03-05') && rows[0].includes('\t2027-12-05') && p.sent.length === 2 && reader === 'denied', saw: { required, wrong, early, rows, statuses: statuses(p), sent: p.sent.at(-1)?.body, reader } }
})

// ---------------------------------------------------------------- Webmail app password. The hub is another machine: its state is mocked, the password is not.
check('backend app password', 'refused, then saved', 'a wrong end stores nothing; the typed day ends at midnight of the site, one password for two presses', async (p, url) => {
    const label = `Phone ${unique()}`
    const row = () => stored(`select scopes, expires_at from wm_app_passwords where label='${label}'`)
    await open(p, url, 'webmail/mailboxes', {
        'GET webmail/onboarding': { connected: true, domain_ready: true, plans_enabled: true, can_manage: true, can_send: true, mailboxes: 1, planned_mailboxes: 1, my_mailboxes: 1, my_planned_mailboxes: 1, sent_count: 1, admins: [], steps: [], setup: { complete: true } },
        'GET webmail/connection': { connected: true, status: 'connected' },
        'GET webmail/client-access': { enabled: true, host: 'mail.example.test', ports: {} },
    })
    await p.page.getByTestId('client-access-open').first().click()
    await p.page.getByTestId('app-password-create').click()
    await p.settle(400)
    const text = p.page.getByTestId('app-password-label')
    await ((await text.evaluate((e) => e.tagName)) === 'INPUT' ? text : text.locator('input')).fill(label)
    await dialog(p).getByRole('combobox').first().click()
    await p.page.getByRole('option').last().click()
    const date = dialog(p).locator('input[aria-haspopup=dialog]')
    await p.type(date, '2027-02-31'); await date.press('Tab')
    await p.page.getByTestId('app-password-save').click(); await p.settle(1000)
    const wrong = { rows: row().length, sent: p.sent.length }
    await p.type(date, '2020-07-31'); await date.press('Tab')
    await p.page.getByTestId('app-password-save').click(); await answered(p)
    const past = { statuses: [...statuses(p)], rows: row().length }
    await p.type(date, '2027-07-31'); await date.press('Tab')
    await twice(p.page.getByTestId('app-password-save')); await answered(p)
    const rows = row()
    const last = p.sent.at(-1)
    const reader = last && (await asReader(last))
    // The generated password is on the screen now: leave the page before the harness takes its picture.
    await p.page.goto('about:blank')
    return { ok: !wrong.rows && !wrong.sent && !past.rows && rows.length === 1 && rows[0].endsWith('\t2027-07-31 23:59:59') && reader === 'denied', saw: { wrong, past, rows, sentExpiry: last?.body.expires_at, statuses: statuses(p), sent: p.sent.length, reader } }
})

// ---------------------------------------------------------------- Post
check('backend post', 'refused, then saved', 'without a text nothing is stored; then one post with the typed publish time of the site', async (p, url) => {
    const name = `Backend post ${unique()}`
    const posts = () => p.sent.filter((s) => s.path === 'post')
    const row = () => stored(`select name, status, published_at from posts where name='${name}'`)
    await open(p, url, 'post/create')
    const title = p.page.locator('form input[type=text], form textarea').first()
    await title.fill(name); await title.press('Tab')
    await answered(p)
    const save = p.page.locator('form button[type=submit]').last()
    await save.click(); await answered(p)
    const empty = { rows: row().length, status: statuses(p).at(-1)! }
    await p.page.locator('form [contenteditable=true]').first().click()
    await p.page.keyboard.type('A text for the backend check.')
    await p.page.locator('.i-box').filter({ has: p.page.getByRole('radio') }).last().getByRole('button').first().click()
    await p.type(dialog(p).locator('input[aria-haspopup=dialog]'), '2027-05-20 07:45:00')
    await dialog(p).locator('input[aria-haspopup=dialog]').press('Tab')
    await dialog(p).locator('[data-part=footer] button').last().click()
    await p.settle(500)
    await twice(save); await answered(p)
    const rows = row()
    const last = posts().at(-1)
    const reader = last && (await asReader({ ...last, body: { ...last.body, slugs: { ...last.body.slugs, slug: unique().toLowerCase() } } }))
    return { ok: !empty.rows && REFUSED.includes(empty.status) && same(rows, [`${name}\tstatus_published\t2027-05-20 07:45:00`]) && posts().length === 2 && reader === 'denied', saw: { empty, rows, sent: p.sent.map((s) => `${s.method} ${s.path}`), sentPublished: last?.body.published_at, statuses: statuses(p), told: answers.get(p)!.at(-1)?.body?.message, reader } }
})

// ---------------------------------------------------------------- Pickers that search on the server: what the real endpoint answers is offered, chosen, stored and shown again
/** Open a picker: the rows offered at first, then those that a text finds. `pick` chooses the first one that was found. */
const pickerOf = (p: Pilot, field: string, input = p.field(field), row = p.item(field)) => {
    const offered = () => p.page.getByRole('option').allInnerTexts().then((list) => list.map((s) => s.trim().split('\n')[0]).filter(Boolean))
    return {
        first: async () => { await input.click(); await p.settle(1500); return offered() },
        find: async (text: string) => { await input.pressSequentially(text); await p.settle(2500); return offered() },
        pick: async () => { await p.page.getByRole('option').first().click(); await p.settle(400) },
        shown: () => row.innerText().then((s) => s.replace(/\s+/g, ' ')),
    }
}
check('backend pickers', 'post', 'a part of the name finds an old page outside the newest rows; it is stored and shown by name after a reload', async (p, url) => {
    const name = `Harvest page ${unique()}`
    stored(`insert into posts(uuid,name,type,status,created_at,updated_at) values (uuid(),'${name}','page','status_published','2019-01-01',now())`)
    for (let i = 0; i < 22; i++) stored(`insert into posts(uuid,name,type,status,created_at,updated_at) values (uuid(),'Newer page ${i}','page','status_published',date_add('2028-01-01', interval ${i} day),now())`)
    const id = stored(`select id from posts where name='${name}'`)[0]
    await fetch(`${BACKEND}/api/v2/admin/setting/homepage`, { method: 'PUT', headers: headers('master'), body: JSON.stringify({ homepage: 'default', static_id: null }) })
    await open(p, url, 'setting/homepage')
    await p.page.getByRole('radio').last().check()
    // The post picker has no name of its own on this screen.
    const box = p.page.locator('form').filter({ has: p.page.getByRole('radio') })
    const picker = pickerOf(p, '', box.getByRole('combobox'), box)
    const empty = await picker.shown()
    const first = await picker.first()
    const found = await picker.find(name.slice(8, 19))
    await picker.pick()
    await p.page.locator('button[type=submit]').last().click(); await answered(p)
    const saved = (await (await fetch(`${BACKEND}/api/v2/admin/setting/homepage`, { headers: headers('master') })).json()).data
    await open(p, url, 'setting/homepage')
    const shown = await picker.shown()
    return { ok: !empty.includes('NaN') && first.length === 20 && !first.includes(name) && same(found, [name]) && String(saved.static_id) === id && shown.includes(name), saw: { empty, first: first.length, found, saved, statuses: statuses(p), shown } }
})
check('backend pickers', 'translation and meta attribute', 'both offer rows, find one by a text, and the class is stored with them', async (p, url) => {
    stored(`delete from meta_classes where name='text.account_web.common.sign_in'`)
    await open(p, url, 'setting/meta-class')
    await p.page.getByRole('button', { name: /Tạo|Create/i }).last().click()
    await p.settle(800)
    const text = pickerOf(p, 'name')
    const first = (await text.first()).length
    const found = await text.find('account_web.common.sign_in')
    await p.page.getByRole('option', { name: 'text.account_web.common.sign_in' }).first().click(); await p.settle(400)
    const attribute = pickerOf(p, 'options')
    const firstAttributes = (await attribute.first()).length
    const foundAttributes = await attribute.find('Size sam')
    await attribute.pick(); await p.page.keyboard.press('Escape')
    await dialog(p).locator('button[type=submit], button[form=metaClassForm]').last().click().catch(() => {}); await answered(p)
    const rows = stored(`select name from meta_classes where name='text.account_web.common.sign_in'`)
    return { ok: first > 50 && found.includes('text.account_web.common.sign_in') && firstAttributes > 0 && foundAttributes.length === 1 && rows.length === 1, saw: { first, found: found.slice(0, 5), firstAttributes, foundAttributes, rows, sent: p.sent[0]?.body, statuses: statuses(p) } }
})
check('backend pickers', 'province', 'the stored parent is shown by name, a text finds another one, and that one is stored', async (p, url) => {
    const [uuid, before] = stored(`select uuid, parent_id from provinces where id=3000`)[0].split('\t')
    const parent = stored(`select name from provinces where id=${before}`)[0]
    await open(p, url, `language/province/update/${uuid}`)
    const picker = pickerOf(p, 'parent_id')
    const shown = await picker.shown()
    const first = (await picker.first()).length
    const found = await picker.find('Hà Nội')
    await picker.pick()
    const chosen = await picker.shown()
    await p.page.locator('button[form=province-form]').click(); await answered(p)
    const after = stored(`select p.name from provinces w join provinces p on p.id=w.parent_id where w.id=3000`)
    stored(`update provinces set parent_id=${before} where id=3000`)
    return { ok: shown.includes(parent) && first >= 20 && same(found, ['Thành phố Hà Nội']) && chosen.includes('Hà Nội') && same(after, ['Thành phố Hà Nội']), saw: { parent, shown, first, found, chosen, after, statuses: statuses(p) } }
})
