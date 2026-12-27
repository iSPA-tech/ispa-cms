import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import vm from 'node:vm'

// `window.__captcha.form()` of <x-captcha>: whatever the admin chose, a form gets one token per submit.
const blade = readFileSync(new URL('../../resources/views/components/captcha.blade.php', import.meta.url), 'utf8')
const start = blade.indexOf('window.__captcha = {')
const source = blade.slice(start, blade.indexOf('</script>', start))

const element = () => ({ value: '', hidden: true, textContent: 'unavailable', clientWidth: 400, scrolled: 0, scrollIntoView() { this.scrolled++ } })

function page(provider, { siteKey = 'key', loaded = true } = {}) {
    const elements = { 'recaptcha-token-login': element(), 'captcha-alert-login': element(), 'captcha-widget-login': element() }
    const listeners = {}
    const timers = []
    const log = { resets: 0, actions: [], options: null }
    const turnstile = {
        render(_box, options) { log.options = options; return 'widget-1' },
        reset() { log.resets++ },
    }
    const grecaptcha = {
        ready: (run) => run(),
        execute: (_key, { action }) => { log.actions.push(action); return Promise.resolve(`google-${log.actions.length}`) },
    }
    const window = { setTimeout: (run, ms) => { if (ms) timers.push(run); else run() } }
    const install = () => Object.assign(window, provider === 'google' ? { grecaptcha } : { turnstile })
    if (loaded) install()
    const document = { getElementById: (id) => elements[id] ?? null, addEventListener: (name, run) => { listeners[name] = run } }
    vm.runInNewContext(source
        .replace(/provider: @json\(.*\),/, `provider: '${provider}',`)
        .replace(/verificationProvider: @json\(.*\),/, `verificationProvider: '${provider}',`)
        .replace(/siteKey: @json\(.*\),/, `siteKey: '${siteKey}',`), { window, document, Promise, Error })

    return {
        form: window.__captcha.form('login', 'sign-in'),
        log,
        field: elements['recaptcha-token-login'],
        alert: elements['captcha-alert-login'],
        box: elements['captcha-widget-login'],
        arrive() { install(); listeners['captcha-ready']() },
        tenSecondsLater() { timers.forEach((run) => run()) },
    }
}

test('off: the form is sent without a token', async () => {
    assert.equal(await page('off').form.token(), '')
})

test('cloudflare: the box is drawn on load and an answer given before the submit is used, not asked again', async () => {
    const { form, log, field, box } = page('cloudflare')
    assert.equal(log.options.action, 'sign-in')
    log.options.callback('answered-early')
    assert.equal(log.resets, 0)
    assert.equal(await form.token(), 'answered-early')
    assert.equal(field.value, 'answered-early')
    assert.equal(box.scrolled, 0)
    assert.equal(log.resets, 1, 'a used token is replaced for the next submit')
})

test('cloudflare: a submit before the answer waits for the visitor and shows the box', async () => {
    const { form, log, box } = page('cloudflare')
    const token = form.token()
    assert.equal(box.scrolled, 1)
    log.options.callback('answered-late')
    assert.equal(await token, 'answered-late')
})

test('cloudflare: an expired token is not sent', async () => {
    const { form, log } = page('cloudflare')
    log.options.callback('old')
    log.options['expired-callback']()
    const token = form.token()
    log.options.callback('new')
    assert.equal(await token, 'new')
})

test('cloudflare: a failure releases the form with a message, and the next submit tries again', async () => {
    const { form, log, alert } = page('cloudflare')
    const refused = form.token()
    log.options['error-callback']()
    await assert.rejects(refused, /unavailable/)
    assert.equal(alert.hidden, false)

    const token = form.token()
    assert.equal(log.resets, 1)
    log.options.callback('second')
    assert.equal(await token, 'second')
    assert.equal(alert.hidden, true)
})

test('google: no box, a fresh token at every submit, action names without a hyphen', async () => {
    const { form, log } = page('google')
    assert.equal(log.options, null)
    assert.equal(await form.token(), 'google-1')
    assert.equal(await form.token(), 'google-2')
    assert.deepEqual(log.actions, ['sign_in', 'sign_in'])
})

for (const provider of ['cloudflare', 'google']) {
    test(`${provider}: a submit before the script arrives waits, and a script that never arrives is an error`, async () => {
        const slow = page(provider, { loaded: false })
        const token = slow.form.token()
        slow.arrive()
        slow.log.options?.callback('arrived')
        assert.equal(await token, provider === 'google' ? 'google-1' : 'arrived')

        const blocked = page(provider, { loaded: false })
        const refused = blocked.form.token()
        blocked.tenSecondsLater()
        await assert.rejects(refused, /unavailable/)
        await assert.rejects(blocked.form.token(), /unavailable/)
        assert.equal(blocked.alert.hidden, false)
    })
}

test('a missing site key is an error at once', async () => {
    const { form, alert } = page('cloudflare', { siteKey: '', loaded: false })
    await assert.rejects(form.token(), /unavailable/)
    assert.equal(alert.hidden, false)
})
