{{-- Do NOT resolve captcha provider or siteKey outside <x-captcha /> --}}
@if ($invalid)
    <div class="rounded-md bg-yellow-50 border border-yellow-300 p-4">
        <div class="flex">
            <div class="shrink-0">
                <svg class="h-5 w-5 text-yellow-400" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                    <path fill-rule="evenodd"
                          d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.516 2.625H3.72c-1.347 0-2.189-1.458-1.515-2.625L8.485 2.495zM10 5a.75.75 0 01.75.75v3.5a.75.75 0 01-1.5 0v-3.5A.75.75 0 0110 5zm0 9a1 1 0 100-2 1 1 0 000 2z"
                          clip-rule="evenodd" />
                </svg>
            </div>
            <div class="ml-3">
                <h3 class="text-sm font-medium text-yellow-800">@lang('mgs.doesnot-work.title', ['name' => $formName ?? __('web.form.register')])</h3>
                <div class="mt-2 text-sm text-yellow-700">
                    <p>@lang('mgs.doesnot-work.desc', ['name' => $formName ?? __('web.form.register')])</p>
                </div>
            </div>
        </div>
    </div>
@endif

<input type="hidden" name="captcha-response" id="recaptcha-token-{{ $formId }}" x-ref="captchaToken"
       @if ($auto && $provider !== 'off') data-captcha-auto="{{ $formId }}" data-captcha-action="{{ $action }}" @endif>
@if ($renderWidget && in_array($provider, ['cloudflare', 'hcaptcha'], true) && $active)
    {{-- Never hidden: the provider decides whether the visitor has to answer something in this box. --}}
    <div id="captcha-widget-{{ $formId }}" {{ $attributes }}></div>
@endif
@if ($auto && $provider !== 'off')
    @php
        // Some sign-in controllers flash `errors` as a plain array, which replaces the ViewErrorBag.
        $captchaError = $showError && ($errors ?? null) instanceof \Illuminate\Support\ViewErrorBag ? $errors->first('captcha') : '';
    @endphp
    @if ($captchaError !== '')
        <p class="{{ $alertClass }}" role="alert">{{ $captchaError }}</p>
    @endif
@endif
@if ($provider !== 'off')
    {{-- The `hidden` attribute, not the utility: a theme without Tailwind has no `.hidden` rule. --}}
    <p id="captcha-alert-{{ $formId }}" class="{{ $alertClass }}" role="alert" hidden>{{ __('mgs.captcha.unavailable') }}</p>
@endif

@once
    <script>
        window.__captcha = {
            provider: @json($provider === 'hcaptcha' ? 'cloudflare' : $provider),
            verificationProvider: @json($provider),
            siteKey: @json($siteKey),

            // Draws the box of Cloudflare or hCaptcha.
            mount(box, action, options) {
                // The flexible widget needs 300px; a card on a small phone can be narrower than that. A box in a step that
                // is not open yet has no width of its own; a dialog leaves 32px free on each side.
                const width = box.clientWidth || box.closest('form')?.clientWidth || window.innerWidth - 64
                return window.turnstile.render(box, {
                    sitekey: this.siteKey,
                    action,
                    size: width < 300 ? 'compact' : 'flexible',
                    theme: 'light',
                    ...options,
                })
            },

            // Asks Google for a token. Its action names take no hyphen, while the slug of a CMS form may have one.
            google(action) {
                return new Promise((resolve) => window.grecaptcha.ready(resolve))
                    .then(() => window.grecaptcha.execute(this.siteKey, { action: action.replace(/[^\w/]/g, '_') }))
            },

            // For a form that is sent by its own script. It shows what the admin chose (a box, or nothing for Google and
            // `off`), and token() answers one token per submit; it rejects when there is none, after the message under
            // the box is shown. The form never talks to a provider itself.
            form(formId, action) {
                const { provider, siteKey } = this
                const tokenField = document.getElementById(`recaptcha-token-${formId}`)
                const alertBox = document.getElementById(`captcha-alert-${formId}`)
                const box = document.getElementById(`captcha-widget-${formId}`)
                let loaded = false
                let late = false
                let failed = false
                let token = ''
                let waiting = null
                let widgetId = null

                const deliver = (value) => {
                    const { resolve } = waiting
                    waiting = null
                    token = ''
                    tokenField.value = value
                    // A token works once: get the next one now, for a visitor who has to send the form again.
                    if (widgetId !== null) window.setTimeout(() => window.turnstile.reset(widgetId))
                    resolve(value)
                }
                const accept = (value) => {
                    failed = false
                    alertBox.hidden = true
                    if (waiting) deliver(value)
                    else if (provider !== 'google') token = value
                }
                const fail = () => {
                    failed = true
                    token = ''
                    alertBox.hidden = false
                    if (!waiting) return
                    const { reject } = waiting
                    waiting = null
                    reject(new Error(alertBox.textContent))
                }
                const askGoogle = () => this.google(action).then(accept, fail)
                const load = () => {
                    loaded = true
                    if (provider === 'google') {
                        if (waiting) askGoogle()
                        return
                    }
                    widgetId = this.mount(box, action, {
                        callback: accept,
                        'error-callback': fail,
                        'expired-callback': () => { token = '' },
                    }) ?? null
                    if (widgetId === null) fail()
                }

                if (provider !== 'off' && siteKey) {
                    window.setTimeout(() => {
                        late = true
                        if (!loaded) fail()
                    }, 10000)
                    if (window.turnstile || window.grecaptcha) load()
                    else document.addEventListener('captcha-ready', load, { once: true })
                }

                return {
                    token: () => new Promise((resolve, reject) => {
                        if (provider === 'off') {
                            resolve('')
                            return
                        }
                        waiting = { resolve, reject }
                        if (!siteKey || (late && !loaded) || (loaded && provider !== 'google' && widgetId === null)) fail()
                        else if (token) deliver(token)
                        else if (loaded && provider === 'google') askGoogle()
                        else if (loaded) {
                            // The form waits for the answer of the visitor, so the box has to be in sight.
                            if (failed) window.turnstile.reset(widgetId)
                            box.scrollIntoView({ block: 'nearest' })
                        }
                    }),
                }
            },
        }
    </script>
    @if ($provider === 'cloudflare' && $active)
        <script>
            window.onCaptchaLoad = function () {
                document.dispatchEvent(new Event('captcha-ready'))
            }
        </script>
        <script src="https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit&onload=onCaptchaLoad" async defer></script>
    @elseif ($provider === 'google' && $active)
        <script>
            window.onCaptchaLoad = function () {
                document.dispatchEvent(new Event('captcha-ready'))
            }
        </script>
        <script src="https://www.google.com/recaptcha/api.js?render={{ urlencode($siteKey) }}&onload=onCaptchaLoad" async defer></script>
    @elseif ($provider === 'hcaptcha' && $active)
        <script>
            window.onCaptchaLoad = function () {
                const api = window.hcaptcha
                window.turnstile = {
                    render(container, options = {}) {
                        const element = typeof container === 'string'
                            ? document.querySelector(container)
                            : container
                        element?.classList.remove('hidden')

                        return api.render(element ?? container, {
                            sitekey: options.sitekey,
                            size: options.size === 'compact' ? 'compact' : 'normal',
                            theme: options.theme,
                            callback: options.callback,
                            'error-callback': options['error-callback'],
                            'expired-callback': options['expired-callback'],
                            'chalexpired-callback': options['timeout-callback'],
                        })
                    },
                    execute(widgetId) {
                        return api.getResponse(widgetId)
                    },
                    reset(widgetId) {
                        return api.reset(widgetId)
                    },
                    getResponse(widgetId) {
                        return api.getResponse(widgetId)
                    },
                }
                document.dispatchEvent(new Event('captcha-ready'))
            }
        </script>
        <script src="https://js.hcaptcha.com/1/api.js?render=explicit&recaptchacompat=off&onload=onCaptchaLoad" async defer></script>
    @endif
@endonce

@if ($auto && $provider !== 'off')
    @once
        {{-- Runs every `auto` captcha of the page. A form with its own captcha script is never touched. --}}
        <script>
            (() => {
                const captcha = window.__captcha || { provider: 'off', siteKey: '' };

                const start = (tokenField) => {
                    const form = tokenField.closest('form');
                    if (!form) return;

                    const alertBox = document.getElementById(`captcha-alert-${tokenField.dataset.captchaAuto}`);
                    const widget = document.getElementById(`captcha-widget-${tokenField.dataset.captchaAuto}`);
                    const action = tokenField.dataset.captchaAction;
                    let loaded = false;
                    let ready = false;
                    let sending = false;
                    let widgetId = null;

                    const setReady = (value) => {
                        ready = value;
                        form.querySelectorAll('[type="submit"]').forEach((button) => { button.disabled = !value; });
                    };
                    const waitForToken = () => {
                        tokenField.value = '';
                        setReady(false);
                    };
                    const fail = () => {
                        waitForToken();
                        alertBox.hidden = false;
                    };
                    const accept = (token) => {
                        tokenField.value = token;
                        alertBox.hidden = true;
                        setReady(true);
                    };
                    const load = () => {
                        if (loaded) return;
                        loaded = true;
                        if (captcha.siteKey && captcha.provider === 'cloudflare' && window.turnstile && widget) {
                            widgetId = captcha.mount(widget, action, {
                                callback: accept,
                                'error-callback': fail,
                                // Turnstile asks for a new token by itself; the button stays locked until it comes.
                                'expired-callback': waitForToken,
                            });
                            return;
                        }
                        if (captcha.siteKey && captcha.provider === 'google' && window.grecaptcha) {
                            window.grecaptcha.ready(() => setReady(true));
                            return;
                        }
                        fail();
                    };

                    setReady(false);
                    // Only a provider script that never arrives is an error: a visitor may take longer than this to answer.
                    window.setTimeout(() => { if (!loaded) fail(); }, 10000);
                    if (window.turnstile || window.grecaptcha) {
                        load();
                    } else {
                        document.addEventListener('captcha-ready', load, { once: true });
                    }

                    form.addEventListener('submit', (event) => {
                        if (!ready || sending) {
                            // Capture phase: the submit handlers of the page (loading state) must not run either.
                            // `sending`: a second click while Google still answers would post the form without a token.
                            event.preventDefault();
                            event.stopImmediatePropagation();
                            return;
                        }
                        if (captcha.provider !== 'google') return;

                        event.preventDefault();
                        sending = true;
                        captcha.google(action)
                            .then((token) => {
                                tokenField.value = token;
                                HTMLFormElement.prototype.submit.call(form);
                            })
                            .catch(() => {
                                sending = false;
                                fail();
                            });
                    }, true);

                    // Back button: the page returns from memory with a token that was already used.
                    window.addEventListener('pageshow', (event) => {
                        if (!event.persisted || !loaded) return;
                        sending = false;
                        if (widgetId !== null) {
                            waitForToken();
                            window.turnstile.reset(widgetId);
                        } else if (captcha.provider === 'google') {
                            setReady(true);
                        }
                    });
                };
                const boot = () => document.querySelectorAll('input[data-captcha-auto]').forEach(start);

                if (document.readyState === 'loading') {
                    document.addEventListener('DOMContentLoaded', boot);
                } else {
                    boot();
                }
            })();
        </script>
    @endonce
@endif
