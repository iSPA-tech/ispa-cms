import type { Locator } from '@playwright/test'
import { check, ok, refused, type Pilot, type Reply } from './harness'

const json = (v: unknown) => JSON.stringify(v)
const open = (p: Pilot) => p.page.locator('dialog[open]').last()

// ---------------------------------------------------------------- Coupon: modal form with numbers and two date-times
const coupon = {
    id: 7, name: 'Sample coupon', code: 'SAMPLE10', description: '', discount_type: 'percentage', discount_value: 10,
    max_usage: 5, max_usage_per_user: null, min_order_value: null, max_discount_value: null,
    start_date: '2026-07-01 08:00:00', end_date: '2026-08-01 08:00:00', is_stackable: false, apply_to_all_products: true,
    status: 'status_published', times_used: 0,
}
const couponApi = (save: Reply = {}) => ({
    'GET coupon': { body: { data: [coupon], meta: { total: 1 } } },
    'GET coupon/7/edit': { body: ok(coupon) },
    'POST coupon': save,
    'PUT coupon/7': save,
})
const couponEdit = async (p: Pilot, baseURL: string, save?: Reply) => {
    await p.open(baseURL, 'order/coupon', couponApi(save))
    await p.page.getByRole('button', { name: 'Sửa', exact: true }).click()
    await p.field('name').waitFor()
    await p.settle(400)
}
const okButton = (p: Pilot) => open(p).locator('[data-part="body"] ~ [data-part="footer"] [data-part="ok"]')
/** Press a button that an open picker panel can cover: when it does, press beside the panel first, as a person has to. */
const press = async (p: Pilot, button: Locator) => {
    try {
        await button.click({ timeout: 1500 })
    } catch {
        await open(p).locator('[data-part="title"]').first().click()
        await button.click()
    }
}

check('coupon', 'open and edit', 'the record is in the fields, a change is sent once', async (p, url) => {
    await couponEdit(p, url)
    const shown = [await p.field('name').inputValue(), await p.field('discount_value').inputValue(), await p.field('start_date').inputValue()]
    await p.type(p.field('name'), 'Changed name')
    await p.type(p.field('discount_value'), '25')
    await okButton(p).click()
    await p.settle()
    const [w] = p.writes()
    return {
        ok: p.writes().length === 1 && w.body.name === 'Changed name' && w.body.discount_value === 25 && w.body.start_date === '2026-07-01 08:00:00' && w.body.max_usage === 5 && w.body.min_order_value === null,
        saw: { shown, writes: p.writes(), closed: !(await open(p).isVisible().catch(() => false)) },
    }
})
check('coupon', 'required', 'an empty text and an emptied number stop the submit (focus is recorded only: the page calls validate())', async (p, url) => {
    await couponEdit(p, url)
    await p.type(p.field('name'), 'x'); await p.field('name').fill('')
    await p.field('discount_value').fill('')
    await okButton(p).click()
    await p.settle()
    const errors = { name: await p.errorOf(p.item('name')), discount: await p.errorOf(p.item('discount_value')) }
    return { ok: !p.writes().length && !!errors.name.length && !!errors.discount.length, saw: { errors, writes: p.writes().length, focus: await p.focused() } }
})
check('coupon', 'date typed wrongly', 'the submit is refused, the field says why and has the focus', async (p, url) => {
    await couponEdit(p, url)
    await p.type(p.field('start_date'), '2026-02-31 08:00:00')
    await press(p, okButton(p))
    await p.settle()
    return { ok: !p.writes().length, saw: { errors: await p.errorOf(p.item('start_date')), text: await p.field('start_date').inputValue(), sentStart: p.writes().map((w) => w.body.start_date), focus: await p.focused() } }
})
check('coupon', 'date typed, then corrected', 'the corrected date-time is sent', async (p, url) => {
    await couponEdit(p, url)
    await p.type(p.field('start_date'), '2026-02-31 08:00:00')
    await press(p, okButton(p))
    await p.settle()
    const early = p.writes().length
    if (early) return { ok: false, saw: { early } }
    await p.type(p.field('start_date'), '2026-07-15 09:30:00')
    await press(p, okButton(p))
    await p.settle()
    return { ok: p.writes()[0]?.body.start_date === '2026-07-15 09:30:00', saw: { sentStart: p.writes().map((w) => w.body.start_date), errors: await p.errorOf(p.item('start_date')) } }
})
check('coupon', 'date typed, submit without leaving the field', 'the typed date-time is sent, not the old one', async (p, url) => {
    await couponEdit(p, url)
    await p.type(p.field('start_date'), '2026-07-20 10:15:00')
    await press(p, okButton(p))
    await p.settle()
    return { ok: p.writes()[0]?.body.start_date === '2026-07-20 10:15:00', saw: { sentStart: p.writes().map((w) => w.body.start_date) } }
})
check('coupon', 'date typed wrongly, left with Tab', 'the field keeps the text with an error and the submit is refused', async (p, url) => {
    await couponEdit(p, url)
    await p.type(p.field('start_date'), '2026-02-31 08:00:00')
    await p.field('start_date').press('Tab')
    await p.settle(300)
    const errors = await p.errorOf(p.item('start_date'))
    await press(p, okButton(p))
    await p.settle()
    return { ok: !p.writes().length && !!errors.length, saw: { errors, sentStart: p.writes().map((w) => w.body.start_date), focus: await p.focused() } }
})
check('coupon', 'two date rule', 'an end before the start is refused by the rule of the page', async (p, url) => {
    await couponEdit(p, url)
    await p.type(p.field('end_date'), '2026-06-20 08:00:00')
    await p.field('end_date').press('Enter')
    await press(p, okButton(p))
    await p.settle()
    const errors = await p.errorOf(p.item('end_date'))
    return { ok: !p.writes().length && !!errors.length, saw: { errors, writes: p.writes().length } }
})
check('coupon', '422', 'the refusal is told, the dialog stays with the typed values and can be sent again', async (p, url) => {
    await couponEdit(p, url, refused('code', 'The code is taken.'))
    await p.type(p.field('name'), 'Kept name')
    await okButton(p).click()
    await p.settle()
    const toasts = await p.page.getByText('The code is taken.').count()
    const kept = await p.field('name').inputValue()
    p.replies['PUT coupon/7'] = {}
    await okButton(p).click()
    await p.settle()
    return { ok: toasts > 0 && kept === 'Kept name' && p.writes().length === 2, saw: { toasts, kept, writes: p.writes().length } }
})
check('coupon', 'double submit', 'two quick presses send one request', async (p, url) => {
    await couponEdit(p, url, { delay: 600 })
    await okButton(p).evaluate((b: HTMLElement) => { b.click(); b.click() })
    await p.settle(1200)
    return { ok: p.writes().length === 1, saw: { writes: p.writes().length } }
})
check('coupon', 'focus after Escape', 'the dialog closes and the focus is on the Edit button again', async (p, url) => {
    await couponEdit(p, url)
    const first = await p.focused()
    await p.page.keyboard.press('Escape')
    await p.settle()
    const focus = await p.focused()
    return { ok: !!focus?.includes('Sửa'), saw: { inDialog: first, after: focus } }
})

// ---------------------------------------------------------------- MailHub tiers: drawer, money, optional date-time, 422 in the form
const tier = {
    uuid: 'tier-1', code: 't1', name: 'Sample tier', price_month_minor: 9900000, sends_month: 5000, storage_gb: 5,
    overage_per_1000_minor: 2000000, attachment_inline_max_mb: 2, attachment_link_max_mb: 20, aliases_included: null,
    max_users_per_mailbox: 3, queue_priority: 'normal', bulk_allowed: true, client_access: false, priority_support: false,
}
const tierEdit = async (p: Pilot, url: string, save: Reply = {}) => {
    await p.open(url, 'mail-hub/tiers', { 'GET mail-hub/tiers': { body: ok({ tiers: [tier], versions: [] }) }, 'GET mail-hub/skus': { body: ok({ skus: [] }) }, 'PUT mail-hub/tiers': save })
    await p.page.getByTestId('tier-t1').getByRole('button').last().click()
    await p.field('name').waitFor()
    await p.settle(500)
}
const publish = (p: Pilot) => open(p).locator('button[type=submit]')
const tierDate = (p: Pilot) => open(p).locator('input[aria-haspopup=dialog]')

check('tiers', 'open and edit', 'grouped money is read as a number, booleans and an empty limit keep their type', async (p, url) => {
    await tierEdit(p, url)
    const shown = await p.field('monthly_price').inputValue()
    await p.type(p.field('monthly_price'), '125000')
    await open(p).getByRole('switch').nth(1).click()
    await publish(p).click()
    await p.settle()
    const b = p.writes()[0]?.body
    return { ok: p.writes().length === 1 && b.price_month_minor === 12500000 && b.client_access === true && b.bulk_allowed === true && b.priority_support === false && b.aliases_included === null && b.storage_gb === 5, saw: { shown, writes: p.writes() } }
})
check('tiers', 'required', 'an emptied number stops the submit and has the focus', async (p, url) => {
    await tierEdit(p, url)
    await p.field('sends_month').fill('')
    await publish(p).click()
    await p.settle()
    const errors = await p.errorOf(p.item('sends_month'))
    return { ok: !p.writes().length && !!errors.length && (await p.focused()) === 'form_item_sends_month', saw: { errors, focus: await p.focused(), writes: p.writes().length } }
})
check('tiers', 'zero is a value', 'a required price of 0 is sent', async (p, url) => {
    await tierEdit(p, url)
    await p.type(p.field('monthly_price'), '0')
    await publish(p).click()
    await p.settle()
    return { ok: p.writes()[0]?.body.price_month_minor === 0, saw: { writes: p.writes().map((w) => w.body.price_month_minor) } }
})
check('tiers', 'date typed wrongly', 'the submit is refused: without it the price would start at once', async (p, url) => {
    await tierEdit(p, url)
    await p.type(tierDate(p), '31/02/2027 08:00')
    await publish(p).click()
    await p.settle()
    return { ok: !p.writes().length, saw: { text: await tierDate(p).inputValue().catch(() => null), picker: await open(p).locator('[data-part="error"]').allInnerTexts().catch(() => []), sentFrom: p.writes().map((w) => w.body.effective_from ?? 'NOT SENT (starts now)'), focus: await p.focused() } }
})
check('tiers', 'date typed', 'a typed date-time in the format of the field is sent', async (p, url) => {
    await tierEdit(p, url)
    await p.type(tierDate(p), '20/07/2026 08:30')
    await publish(p).click()
    await p.settle()
    return { ok: p.writes()[0]?.body.effective_from === '2026-07-20T01:30:00.000Z', saw: { sentFrom: p.writes().map((w) => w.body.effective_from) } }
})
check('tiers', '422', 'the messages are in the form and the values stay', async (p, url) => {
    await tierEdit(p, url, refused('price_month_minor', 'The price is too low.'))
    await p.type(p.field('name'), 'Kept tier')
    await publish(p).click()
    await p.settle()
    const told = await open(p).getByText('The price is too low.').count()
    return { ok: told > 0 && (await p.field('name').inputValue()) === 'Kept tier' && (await publish(p).isEnabled()), saw: { told, name: await p.field('name').inputValue() } }
})
check('tiers', 'double submit', 'two quick presses send one request', async (p, url) => {
    await tierEdit(p, url, { delay: 600 })
    await publish(p).evaluate((b: HTMLElement) => { b.click(); b.click() })
    await p.settle(1200)
    return { ok: p.writes().length === 1, saw: { writes: p.writes().length } }
})
check('tiers', 'focus after Escape', 'the drawer closes and the focus is on the button of the card again', async (p, url) => {
    await tierEdit(p, url)
    await p.page.keyboard.press('Escape')
    await p.settle()
    const inCard = await p.page.evaluate(() => !!document.activeElement?.closest('[data-testid="tier-t1"]'))
    return { ok: inCard, saw: { after: await p.focused() } }
})

// ---------------------------------------------------------------- QuestionBank courses: modal with its own footer
const course = { uuid: 'course-1', name: 'Sample course', code: 'SC1', scope_label: 'B', version_label: '2026', icon: 'shield', color: '#112233', exam_question_count: 30, exam_time_limit_seconds: 1800, description: 'Text', questions_count: 1, assessments_count: 1 }
const courseEdit = async (p: Pilot, url: string, save: Reply = {}) => {
    await p.open(url, 'question-bank/courses', { 'GET question-bank/courses': { body: ok({ data: [course], total: 1, current_page: 1, per_page: 10 }) }, 'PUT question-bank/courses/course-1': save })
    await p.page.getByRole('button', { name: 'Sửa', exact: true }).first().click()
    await p.field('name').waitFor()
    await p.settle(400)
}
const save = (p: Pilot) => open(p).getByRole('button', { name: 'Lưu' })
check('courses', 'open and edit', 'the changed record is sent with numbers as numbers', async (p, url) => {
    await courseEdit(p, url)
    await p.type(p.field('exam_question_count'), '45')
    await save(p).click()
    await p.settle()
    return { ok: p.writes().length === 1 && json(p.writes()[0].body) === json({ name: 'Sample course', code: 'SC1', scope_label: 'B', version_label: '2026', icon: 'shield', color: '#112233', exam_question_count: 45, exam_time_limit_seconds: 1800, description: 'Text' }), saw: p.writes() }
})
check('courses', 'required', 'an emptied required number and a wrong code are refused (focus is recorded only: the page calls validate())', async (p, url) => {
    await courseEdit(p, url)
    await p.type(p.field('code'), 'a b')
    await p.field('exam_question_count').fill('')
    await save(p).click()
    await p.settle()
    const errors = [await p.errorOf(p.item('code')), await p.errorOf(p.item('exam_question_count'))]
    return { ok: !p.writes().length && errors.every((e) => e.length), saw: { errors, focus: await p.focused() } }
})
check('courses', '422', 'the refusal is told and the dialog stays with the values', async (p, url) => {
    await courseEdit(p, url, refused('code', 'The code is taken.'))
    await p.type(p.field('name'), 'Kept course')
    await save(p).click()
    await p.settle()
    return { ok: (await p.page.getByText('The code is taken.').count()) > 0 && (await p.field('name').inputValue()) === 'Kept course', saw: { told: await p.page.getByText('The code is taken.').count() } }
})
check('courses', 'double submit', 'two quick presses send one request', async (p, url) => {
    await courseEdit(p, url, { delay: 600 })
    await save(p).evaluate((b: HTMLElement) => { b.click(); b.click() })
    await p.settle(1200)
    return { ok: p.writes().length === 1, saw: { writes: p.writes().length } }
})
check('courses', 'focus after Cancel', 'the focus is on the Edit button again', async (p, url) => {
    await courseEdit(p, url)
    await open(p).getByRole('button', { name: 'Hủy' }).click()
    await p.settle()
    const after = await p.focused()
    return { ok: !!after?.includes('Sửa'), saw: { after } }
})

// ---------------------------------------------------------------- Inventory batch: page form, select with a filter, two dates
const batchOpen = async (p: Pilot, url: string, saveReply: Reply = {}) => {
    await p.open(url, 'inventory/batches/batch-1/edit', {
        'GET product-variants': { body: { data: [{ uuid: 'v1', name: 'Sample rice' }, { uuid: 'v2', name: 'Sample tea' }] } },
        'GET inventory/suppliers': { body: { data: [{ uuid: 's1', name: 'Sample supplier', code: 'SUP1' }] } },
        'GET inventory/batches/batch-1': { body: { data: { batch_code: 'B-1', product_variant_uuid: 'v1', supplier_uuid: 's1', manufactured_at: '2026-01-05', expired_at: '2026-12-05', origin: 'VN', certificate_code: '' } } },
        'PATCH inventory/batches/batch-1': saveReply,
    })
    await p.settle(400)
}
const submit = (p: Pilot) => p.page.locator('form button[type=submit]')
check('batch', 'open and edit', 'the record is shown; another product found by typing is sent', async (p, url) => {
    await batchOpen(p, url)
    const shown = [await p.field('batch_code').inputValue(), await p.field('manufactured_at').inputValue()]
    await p.field('product_variant_uuid').click()
    await p.field('product_variant_uuid').pressSequentially('tea')
    await p.page.getByRole('option', { name: 'Sample tea' }).click()
    await submit(p).click()
    await p.settle()
    const b = p.writes()[0]?.body
    return { ok: p.writes().length === 1 && b.product_variant_uuid === 'v2' && b.manufactured_at === '2026-01-05' && b.expired_at === '2026-12-05', saw: { shown, writes: p.writes() } }
})
check('batch', 'date typed wrongly', 'the submit is refused, the old date is not sent as if it were typed', async (p, url) => {
    await batchOpen(p, url)
    await p.type(p.field('expired_at'), '2026-02-31')
    await p.field('expired_at').press('Tab')
    await p.settle(300)
    await submit(p).click()
    await p.settle()
    return { ok: !p.writes().length, saw: { errors: await p.errorOf(p.item('expired_at')).catch(() => 'page left'), sentExpiry: p.writes().map((w) => w.body.expired_at), focus: await p.focused() } }
})
check('batch', 'date emptied', 'an emptied optional date is sent as null', async (p, url) => {
    await batchOpen(p, url)
    await p.type(p.field('expired_at'), ' ')
    await p.field('expired_at').fill('')
    await p.field('expired_at').press('Tab')
    await p.settle(300)
    await submit(p).click()
    await p.settle()
    return { ok: p.writes()[0]?.body.expired_at === null, saw: { sentExpiry: p.writes().map((w) => w.body.expired_at) } }
})
check('batch', 'required', 'an empty required text stops the submit with the focus on it', async (p, url) => {
    await batchOpen(p, url)
    await p.field('batch_code').fill('')
    await submit(p).click()
    await p.settle()
    return { ok: !p.writes().length && (await p.focused()) === 'form_item_batch_code', saw: { errors: await p.errorOf(p.item('batch_code')), focus: await p.focused() } }
})
check('batch', '422', 'the refusal is told and the form can be sent again', async (p, url) => {
    await batchOpen(p, url, refused('batch_code', 'The batch code is taken.'))
    await submit(p).click()
    await p.settle()
    await submit(p).click()
    await p.settle()
    return { ok: p.writes().length === 2 && (await p.page.getByText('The batch code is taken.').count()) > 0, saw: { writes: p.writes().length } }
})
check('batch', 'double submit', 'two quick presses send one request', async (p, url) => {
    await batchOpen(p, url, { delay: 600 })
    await submit(p).evaluate((b: HTMLElement) => { b.click(); b.click() })
    await p.settle(1200)
    return { ok: p.writes().length === 1, saw: { writes: p.writes().length } }
})

// ---------------------------------------------------------------- User: required array, search on the server, e-mail
const roles = [{ id: 1, name: 'Administrator' }, { id: 2, name: 'Editor' }, { id: 3, name: 'Editor in chief' }, { id: 4, name: 'Author' }]
const userOpen = async (p: Pilot, url: string, saveReply: Reply = { body: { status: 'success', message: 'Saved' } }, search?: (q: string) => Reply) => {
    await p.open(url, 'user/create', {
        'GET role/search': (s) => (s.query.keywords !== undefined ? search?.(s.query.keywords) : undefined) ?? { body: ok(roles.filter((r) => r.name.toLowerCase().includes((s.query.keywords || '').toLowerCase()))) },
        'GET users/form-meta': { body: ok({ data: [] }) },
        'GET enumerate': { body: ok([{ type: 'user_status', enum_key: 'user_active', name: 'Active', name_alias: 'Active' }]) },
        'POST users': saveReply,
        'POST user': saveReply,
    })
    await p.settle(400)
}
const userFill = async (p: Pilot) => {
    await p.type(p.field('name'), 'Sample Person')
    await p.type(p.field('username'), 'sample')
    await p.type(p.field('password'), 'secret-sample')
    await p.type(p.field('email'), 'person@example.test')
}
const userSave = (p: Pilot) => p.page.locator('button[form=user-form]')
check('user', 'required array', 'without a role the submit is refused with an error on the roles', async (p, url) => {
    await userOpen(p, url)
    await userFill(p)
    await userSave(p).click()
    await p.settle()
    const errors = await p.errorOf(p.item('roles'))
    return { ok: !p.writes().length && !!errors.length && (await p.focused()) === 'form_item_roles', saw: { errors, focus: await p.focused(), writes: p.writes().length } }
})
check('user', 'submit', 'the roles go as a list of numbers', async (p, url) => {
    await userOpen(p, url)
    await userFill(p)
    await p.field('roles').click()
    await p.page.getByRole('option', { name: 'Author', exact: true }).click()
    await p.page.keyboard.press('Escape')
    await userSave(p).click()
    await p.settle()
    const b = p.writes()[0]?.body
    return { ok: p.writes().length === 1 && json(b.roles) === '[4]' && b.email === 'person@example.test', saw: { roles: b?.roles, type: b?.type, writes: p.writes().length } }
})
check('user', 'search with a late answer', 'the list shows the answer of the last text, not a late older one', async (p, url) => {
    await userOpen(p, url, undefined, (q) => (q === 'ed' ? { delay: 2500, body: ok([roles[1], roles[2]]) } : { delay: 50, body: ok(q === 'au' ? [roles[3]] : roles) }))
    await p.field('roles').click()
    await p.field('roles').pressSequentially('ed')
    await p.settle(800)
    await p.field('roles').fill('au')
    await p.settle(1200)
    const before = await p.page.getByRole('option').allInnerTexts()
    await p.settle(2200)
    const after = await p.page.getByRole('option').allInnerTexts()
    return { ok: json(after.map((s) => s.trim())) === json(['Author']), saw: { before, after, asked: p.sent.filter((s) => s.path === 'role/search').map((s) => s.query) } }
})
check('user', 'search keeps the choice', 'a chosen role keeps its name while another search does not find it', async (p, url) => {
    await userOpen(p, url)
    await p.field('roles').click()
    await p.page.getByRole('option', { name: 'Author', exact: true }).click()
    await p.field('roles').pressSequentially('admin')
    await p.settle(900)
    const row = await p.item('roles').locator('[data-part=selector]').innerText()
    return { ok: row.includes('Author'), saw: { row } }
})
check('user', '422', 'the refusal is told, the values stay and the button works again', async (p, url) => {
    await userOpen(p, url, refused('email', 'The e-mail is taken.'))
    await userFill(p)
    await p.field('roles').click()
    await p.page.getByRole('option', { name: 'Author', exact: true }).click()
    await p.page.keyboard.press('Escape')
    await userSave(p).click()
    await p.settle()
    return { ok: (await p.page.getByText('The e-mail is taken.').count()) > 0 && (await p.field('email').inputValue()) === 'person@example.test' && (await userSave(p).isEnabled()), saw: { writes: p.writes().length } }
})
check('user', 'double submit', 'two quick presses send one request', async (p, url) => {
    await userOpen(p, url, { delay: 600, body: { status: 'success', message: 'Saved' } })
    await userFill(p)
    await p.field('roles').click()
    await p.page.getByRole('option', { name: 'Author', exact: true }).click()
    await p.page.keyboard.press('Escape')
    await userSave(p).evaluate((b: HTMLElement) => { b.click(); b.click() })
    await p.settle(1300)
    return { ok: p.writes().length === 1, saw: { writes: p.writes().length } }
})

// ---------------------------------------------------------------- Banner: modal, submit button outside the form, range with time
const bannerOpen = async (p: Pilot, url: string, saveReply: Reply = { body: { status: 'success', message: 'Saved' } }) => {
    await p.open(url, 'media/banner', {
        'GET banner': { body: ok({ data: [{ id: 5, name: 'Sample banner', type: 'popup', status: 'status_published', view: 0, click: 0, url: '/x' }], total: 1 }) },
        'GET banner/5/edit': { body: ok({ id: 5, name: 'Sample banner', type: 'popup', url: 'https://example.test', language_id: 1, limit_by: 1, limit_date: ['2026-07-01 08:00:00', '2026-07-10 18:00:00'], status: 'status_published', custom: { title: 'T' } }) },
        'GET language': { body: ok({ data: [{ id: 1, name: 'Tiếng Việt', code: 'vi' }] }) },
        'PUT banner/5': saveReply,
    })
    await p.page.locator('tbody [role=button]').first().click()
    await p.field('name').waitFor()
    await p.settle(700)
}
const range = (p: Pilot) => open(p).locator('input[aria-haspopup=dialog]')
const bannerSave = (p: Pilot) => p.page.locator('button[form=bannerForm]')
const sentRange = (p: Pilot) => p.writes().map((w) => (w.body.limit_date || []).map((d: string) => d && new Date(d).toLocaleString('sv-SE', { timeZone: 'Asia/Ho_Chi_Minh' })))
check('banner', 'open and edit', 'the range of the record is shown and sent back unchanged', async (p, url) => {
    await bannerOpen(p, url)
    const shown = [await range(p).nth(0).inputValue(), await range(p).nth(1).inputValue()]
    await p.type(p.field('name'), 'Changed banner')
    await bannerSave(p).click()
    await p.settle()
    return { ok: p.writes().length === 1 && p.writes()[0].body.name === 'Changed banner' && json(sentRange(p)[0]) === json(['2026-07-01 08:00:00', '2026-07-10 18:00:00']), saw: { shown, sent: sentRange(p) } }
})
check('banner', 'range typed wrongly', 'the submit is refused', async (p, url) => {
    await bannerOpen(p, url)
    await p.type(range(p).nth(1), '2026-02-31 18:00:00')
    await bannerSave(p).click()
    await p.settle()
    return { ok: !p.writes().length, saw: { sent: sentRange(p), errors: await open(p).locator('[data-part=live], [data-part=error]').allInnerTexts(), focus: await p.focused() } }
})
check('banner', 'new range typed with Enter', 'both typed ends are sent, also when the new range is after the old one', async (p, url) => {
    await bannerOpen(p, url)
    await p.type(range(p).nth(0), '2026-08-01 08:00:00'); await range(p).nth(0).press('Enter')
    await p.type(range(p).nth(1), '2026-08-05 18:00:00'); await range(p).nth(1).press('Enter')
    await p.settle(300)
    const shown = [await range(p).nth(0).inputValue(), await range(p).nth(1).inputValue()]
    await bannerSave(p).click()
    await p.settle()
    return { ok: json(sentRange(p).at(-1)) === json(['2026-08-01 08:00:00', '2026-08-05 18:00:00']), saw: { shown, sent: sentRange(p) } }
})
check('banner', 'one end emptied', 'half a range is not sent as the old range', async (p, url) => {
    await bannerOpen(p, url)
    await range(p).nth(1).click()
    await range(p).nth(1).fill('')
    await bannerSave(p).click()
    await p.settle()
    return { ok: !p.writes().length, saw: { sent: sentRange(p), shown: [await range(p).nth(0).inputValue(), await range(p).nth(1).inputValue()], errors: await open(p).locator('[data-part=live], [data-part=error]').allInnerTexts() } }
})
check('banner', 'double submit', 'two quick presses send one request', async (p, url) => {
    await bannerOpen(p, url, { delay: 600 })
    await bannerSave(p).evaluate((b: HTMLElement) => { b.click(); b.click() })
    await p.settle(1200)
    return { ok: p.writes().length === 1, saw: { writes: p.writes().length } }
})

// ---------------------------------------------------------------- Inventory transactions: range as a filter, no form
const txOpen = async (p: Pilot, url: string) => {
    await p.open(url, 'inventory/transactions', { 'GET inventory/transactions': { body: { data: [{ uuid: 't1', type: 'import', quantity: 1, change: 1, variant_name: 'Sample rice', created_at: '2026-06-01' }], meta: { pagination: { total: 1 } } } } })
    p.sent = []
}
const txRange = (p: Pilot) => p.page.locator('input[aria-haspopup=dialog]')
const asked = (p: Pilot) => p.sent.map((s) => [s.query.date_from, s.query.date_to])
check('transactions', 'range typed', 'the list is asked once with both dates', async (p, url) => {
    await txOpen(p, url)
    await p.type(txRange(p).nth(0), '2026-05-01'); await txRange(p).nth(0).press('Enter')
    await p.type(txRange(p).nth(1), '2026-05-31'); await txRange(p).nth(1).press('Enter')
    await p.settle()
    return { ok: json(asked(p)) === json([['2026-05-01 00:00:00', '2026-05-31 23:59:59']]), saw: { asked: asked(p) } }
})
check('transactions', 'range typed wrongly', 'the field shows an error and nothing is asked', async (p, url) => {
    await txOpen(p, url)
    await p.type(txRange(p).nth(0), '2026-02-31'); await txRange(p).nth(0).press('Tab')
    await p.settle()
    const errors = (await p.page.locator('main [data-part=error]').allInnerTexts()).filter((s) => s.trim())
    return { ok: !p.sent.length && !!errors.length, saw: { asked: asked(p), errors } }
})
check('transactions', 'range cleared', 'both ends emptied: the list is asked without dates and no error', async (p, url) => {
    await txOpen(p, url)
    await p.type(txRange(p).nth(0), '2026-05-01'); await txRange(p).nth(0).press('Enter')
    await p.type(txRange(p).nth(1), '2026-05-31'); await txRange(p).nth(1).press('Enter')
    await p.settle(400)
    await txRange(p).nth(0).fill(''); await txRange(p).nth(0).press('Tab'); await txRange(p).nth(1).fill(''); await txRange(p).nth(1).press('Tab')
    await p.settle()
    return { ok: json(asked(p).at(-1)) === json([null, null]) && !p.console.some((c) => c.startsWith('pageerror')), saw: { asked: asked(p), errors: p.console.filter((c) => c.startsWith('pageerror')) } }
})

// ---------------------------------------------------------------- ClassOnline enrolment: search on the server without a delay
const enrollOpen = async (p: Pilot, url: string) => {
    const people = [{ uuid: 'l1', label: 'An Sample' }, { uuid: 'l2', label: 'Anh Sample' }, { uuid: 'l3', label: 'Binh Sample' }]
    await p.open(url, 'class-online/enrollments', {
        'GET class-online/enrollments': { body: { data: [], meta: {} } },
        'GET class-online/enrollments/courses/options': { body: ok([{ uuid: 'c1', label: 'Sample course' }]) },
        'GET class-online/enrollments/learners/options': (s) => ({ delay: s.query.search === 'b' ? 1800 : 40, body: ok(people.filter((x) => x.label.toLowerCase().includes((s.query.search || '').toLowerCase()))) }),
        'POST class-online/enrollments/manual': {},
    })
    await p.page.getByRole('button', { name: 'Ghi danh thủ công' }).click()
    await p.settle(600)
}
const learner = (p: Pilot) => open(p).getByRole('combobox').nth(1)
check('enrolment', 'search with a late answer', 'the list shows the answer of the last text', async (p, url) => {
    await enrollOpen(p, url)
    await learner(p).click()
    await learner(p).pressSequentially('b')
    await p.settle(200)
    await learner(p).fill('anh')
    await p.settle(500)
    const before = await p.page.getByRole('option').allInnerTexts()
    await p.settle(2000)
    const after = await p.page.getByRole('option').allInnerTexts()
    return { ok: after.length === 1 && after[0].includes('Anh Sample'), saw: { before, after } }
})
check('enrolment', 'search and submit', 'the person found by the search is sent', async (p, url) => {
    await enrollOpen(p, url)
    await open(p).getByRole('combobox').nth(0).click()
    await p.page.getByRole('option', { name: 'Sample course' }).click()
    await learner(p).click()
    await learner(p).pressSequentially('anh')
    await p.settle(400)
    await p.page.getByRole('option', { name: 'Anh Sample' }).click()
    await p.settle(300)
    const shown = await open(p).locator('[data-part=selector]').nth(1).innerText()
    await okButton(p).click()
    await p.settle()
    const b = p.writes()[0]?.body
    return { ok: shown.includes('Anh Sample') && b?.learner_uuid === 'l2' && b?.course_uuid === 'c1', saw: { shown, writes: p.writes() } }
})

// ---------------------------------------------------------------- Custom ads: strings as dates (value-format), long modal
const ad = { uuid: 'ad-1', placement_uuid: 'p1', title: 'Sample ad', body: '', advertiser: '', label: 'L', icon: '', image: null, starts_at: '2026-07-01 08:00:00', ends_at: null, priority: 0, weight: 1, cta: [], geo_scopes: [], time_windows: [], status: 'active' }
const adEdit = async (p: Pilot, url: string, saveReply: Reply = {}) => {
    await p.open(url, 'custom-ads/ads', { 'GET custom-ads/ads': { body: { data: [ad], meta: { total: 1 } } }, 'GET custom-ads/placements': { body: { data: [{ uuid: 'p1', name: 'Home' }] } }, 'PUT custom-ads/ads/ad-1': saveReply })
    await p.page.getByRole('button', { name: 'Sửa', exact: true }).first().click()
    await p.field('title').waitFor()
    await p.settle(500)
}
check('ads', 'open and edit', 'a date written as text stays the same text; a typed end is sent in the same format', async (p, url) => {
    await adEdit(p, url)
    await p.type(p.field('ends_at'), '2026-07-31 20:00:00')
    await save(p).click()
    await p.settle()
    const b = p.writes()[0]?.body
    return { ok: b?.starts_at === '2026-07-01 08:00:00' && b?.ends_at === '2026-07-31 20:00:00', saw: { starts: b?.starts_at, ends: b?.ends_at, writes: p.writes().length } }
})
check('ads', 'date typed wrongly', 'the submit is refused', async (p, url) => {
    await adEdit(p, url)
    await p.type(p.field('ends_at'), '2026-02-31 20:00:00')
    await save(p).click()
    await p.settle()
    return { ok: !p.writes().length, saw: { sentEnd: p.writes().map((w) => w.body.ends_at), focus: await p.focused() } }
})
check('ads', 'double submit', 'two quick presses send one request', async (p, url) => {
    await adEdit(p, url, { delay: 600 })
    await save(p).evaluate((b: HTMLElement) => { b.click(); b.click() })
    await p.settle(1300)
    return { ok: p.writes().length === 1, saw: { writes: p.writes().length } }
})

// ---------------------------------------------------------------- PlatformHub grant: a plain <form novalidate>, not an i-form
const grantOpen = async (p: Pilot, url: string) => {
    const module = { uuid: 'm1', name: 'Sample', display_name: 'Sample module', visibility: 'private', counts: {}, expiring: 0 }
    const site = (uuid: string, host: string) => ({ uuid, host, customer_name: '', licence_ok: true })
    await p.open(url, 'platform-hub/modules', {
        'GET platform/modules': { body: ok([module]) },
        'GET platform/modules/m1/entitlements': { body: ok([]) },
        'GET platform/domains/search': (s) => ({ delay: s.query.q === 'al' ? 1800 : 40, body: ok(s.query.q === 'al' ? [site('d1', 'alpha.test')] : [site('d2', 'beta.test')]) }),
        'GET platform/domains/d2/payments': { body: ok([]) },
        'POST platform/modules/m1/entitlements': {},
    })
    await p.page.getByTestId('platform-module-row').waitFor()
    await p.page.locator('tbody tr').filter({ hasText: 'Sample module' }).getByRole('button').last().click()
    await p.page.getByTestId('platform-grant-open').click()
    await p.settle(400)
}
const grantDomain = (p: Pilot) => p.page.getByTestId('platform-grant-form').getByRole('combobox').first()
check('grant', 'search with a late answer', 'the list shows the answer of the last text', async (p, url) => {
    await grantOpen(p, url)
    await grantDomain(p).click()
    await grantDomain(p).pressSequentially('al')
    await p.settle(200)
    await grantDomain(p).fill('be')
    await p.settle(2400)
    const after = await p.page.getByRole('option').allInnerTexts()
    return { ok: after.length === 1 && after[0].includes('beta.test'), saw: { after } }
})
check('grant', 'date typed wrongly', 'an end date that cannot be read is not saved as "no end"', async (p, url) => {
    await grantOpen(p, url)
    await grantDomain(p).click()
    await grantDomain(p).pressSequentially('be')
    await p.settle(400)
    await p.page.getByRole('option', { name: /beta/ }).click()
    const end = p.page.getByTestId('platform-grant-form').locator('input[aria-haspopup=dialog]').nth(1)
    await p.type(end, '31/02/2027')
    await end.press('Tab')
    await p.settle(300)
    const shown = { text: await end.inputValue(), errors: (await p.page.getByTestId('platform-grant-form').locator('[data-part=error]').allInnerTexts()).filter(Boolean) }
    await p.page.getByTestId('platform-grant-submit').click()
    await p.settle()
    return { ok: !p.writes().length, saw: { shown, sent: p.writes().map((w) => w.body) } }
})

// ---------------------------------------------------------------- Webmail app password: an i-form, saved by a button without validate()
check('app password', 'date typed wrongly after a good one', 'the end date that is no longer on the screen is not sent', async (p, url) => {
    await p.open(url, 'webmail/mailboxes', {
        'GET webmail/onboarding': { body: ok({ connected: true, domain_ready: true, plans_enabled: true, can_manage: true, can_send: true, mailboxes: 1, planned_mailboxes: 1, my_mailboxes: 1, my_planned_mailboxes: 1, sent_count: 1, admins: [], steps: [], setup: { complete: true } }) },
        'GET webmail/connection': { body: ok({ connected: true, status: 'connected' }) },
        'GET webmail/mailboxes': { body: ok([{ uuid: 'box-1', address: 'hello@example.test', display_name: 'Sample', kind: 'mailbox', state: 'ready', enabled: true, client_access_enabled: true, aliases: [], tier: { code: 'b', name: 'B' }, grants: [] }]) },
        'GET webmail/client-access': { body: ok({ enabled: true, host: 'mail.example.test', ports: {} }) },
        'GET webmail/mailboxes/box-1/app-passwords': { body: ok([]) },
        'POST webmail/mailboxes/box-1/app-passwords': { body: ok({ password: 'sample' }) },
    })
    await p.page.getByTestId('client-access-open').first().click()
    await p.page.getByTestId('app-password-create').click()
    await p.settle(400)
    const label = p.page.getByTestId('app-password-label')
    await ((await label.evaluate((e) => e.tagName)) === 'INPUT' ? label : label.locator('input')).fill('Phone')
    await open(p).getByRole('combobox').first().click()
    await p.page.getByRole('option').last().click()
    const date = open(p).locator('input[aria-haspopup=dialog]')
    await p.type(date, '2026-07-31'); await date.press('Tab')
    await p.settle(200)
    await p.type(date, '2026-02-31'); await date.press('Tab')
    await p.settle(200)
    const shown = { text: await date.inputValue(), errors: (await open(p).locator('[data-part=error]').allInnerTexts()).filter(Boolean) }
    await p.page.getByTestId('app-password-save').click()
    await p.settle()
    const after = { text: await date.inputValue(), errors: (await open(p).locator('[data-part=error]').allInnerTexts()).filter(Boolean) }
    await p.page.getByTestId('app-password-save').click()
    await p.settle()
    return { ok: !p.writes().length && after.text === '2026-02-31' && after.errors.length > 0, saw: { shown, after, sentExpiry: p.writes().map((w) => w.body.expires_at) } }
})

// ---------------------------------------------------------------- Post: the publish date has its own dialog
check('post', 'publish date typed wrongly', 'the dialog stays open and says why; the corrected date is taken', async (p, url) => {
    await p.open(url, 'post/create', {})
    const box = p.page.locator('.i-box').filter({ hasText: 'Trạng thái' }).last()
    await box.getByRole('button').first().click()
    const date = open(p).locator('input[aria-haspopup=dialog]')
    const set = open(p).getByRole('button', { name: 'Đặt ngày công khai' })
    await p.type(date, '2027-02-31 07:45:00')
    await press(p, set)
    await p.settle(400)
    const refused = { text: await date.inputValue(), errors: (await open(p).locator('[data-part=error]').allInnerTexts()).filter(Boolean), box: (await box.innerText()).trim() }
    await p.type(date, '2027-05-20 07:45:00')
    await press(p, set)
    await p.settle(400)
    const taken = await box.innerText()
    return { ok: refused.text === '2027-02-31 07:45:00' && refused.errors.length > 0 && !/\d{4}/.test(refused.box) && taken.includes('07:45') && taken.includes('2027'), saw: { refused, taken } }
})
