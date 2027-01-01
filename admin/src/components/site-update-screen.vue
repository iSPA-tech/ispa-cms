<!--
  Copyright (c) 2025 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <!--
        A native modal dialog: it sits above every drawer, modal and toast, keeps focus inside and makes the page behind
        inert without unmounting it, so typed data survives. No display utility on the <dialog> itself: it would show a
        closed dialog.
    -->
    <dialog
        ref="screen"
        :role="view === 'held' || view === 'forbidden' ? 'alertdialog' : 'dialog'"
        aria-modal="true"
        aria-labelledby="site-update-title"
        aria-describedby="site-update-text"
        class="fixed inset-0 m-0 h-dvh max-h-none w-full max-w-none overflow-y-auto border-0 bg-surface p-0 text-ink"
        data-testid="site-update-screen"
        @cancel.prevent
        @close="keepOpen"
    >
        <div v-if="covering" class="flex min-h-full items-center justify-center p-4">
            <div class="flex w-full max-w-xl flex-col gap-4">
                <div class="flex flex-col items-center gap-3 text-center">
                    <span class="flex size-12 shrink-0 items-center justify-center rounded-full bg-primary-soft text-primary-ink" aria-hidden="true">
                        <i-icon :icon="glyph" :class="spinning ? 'size-6 animate-spin motion-reduce:animate-none' : 'size-6'" />
                    </span>
                    <h1 id="site-update-title" ref="heading" tabindex="-1" class="m-0 text-xl font-semibold break-words outline-none">
                        {{ t(title) }}
                    </h1>
                    <p id="site-update-text" class="m-0 break-words" role="status" aria-live="polite">{{ t(lead) }}</p>
                    <p v-if="view === 'updating'" class="m-0 text-sm text-ink-muted break-words">{{ t('text.site_update.repeat_hint') }}</p>
                </div>

                <template v-if="view === 'held'">
                    <dl class="m-0 space-y-3 rounded-xl border border-border p-4">
                        <div>
                            <dt class="text-xs font-normal text-ink-muted">{{ t('text.site_update.label_update') }}</dt>
                            <dd class="m-0 font-semibold break-words" data-testid="site-update-what">{{ what }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs font-normal text-ink-muted">{{ t('text.site_update.label_reason') }}</dt>
                            <dd class="m-0 break-words" data-testid="site-update-reason">{{ t(reason) }}</dd>
                        </div>
                    </dl>

                    <details v-if="info.code || info.migration || info.error" class="rounded-xl border border-border p-4" data-testid="site-update-details">
                        <summary class="cursor-pointer font-medium">{{ t('text.site_update.details') }}</summary>
                        <dl class="m-0 mt-3 space-y-2 text-sm">
                            <div v-for="row in details" :key="row.label">
                                <dt class="text-xs font-normal text-ink-muted">{{ t(row.label) }}</dt>
                                <dd class="m-0 font-mono break-all whitespace-pre-wrap">{{ row.value }}</dd>
                            </div>
                        </dl>
                    </details>

                    <i-alert v-if="failed" variant="error" show-icon :message="t('text.site_update.decide_failed')" data-testid="site-update-failed" />

                    <div class="flex flex-col gap-2">
                        <i-button variant="primary" class="w-full h-auto min-h-10 py-2 whitespace-normal" :disabled="sending" data-testid="site-update-retry" @click="decide('retry')">
                            <i-icon icon="refresh" class="size-4 shrink-0" />
                            {{ t('text.site_update.retry') }}
                        </i-button>
                        <i-button v-if="info.can_reopen" class="w-full h-auto min-h-10 py-2 whitespace-normal" :disabled="sending" data-testid="site-update-reopen" @click="openConfirm">
                            <i-icon icon="lock-open" class="size-4 shrink-0" />
                            {{ t('text.site_update.reopen') }}
                        </i-button>
                    </div>
                </template>
            </div>
        </div>

        <dialog
            ref="confirmDialog"
            role="alertdialog"
            aria-labelledby="site-update-confirm-title"
            aria-describedby="site-update-confirm-text"
            class="m-auto w-[calc(100%-2rem)] max-w-md rounded-xl border border-border bg-surface p-4 text-ink shadow-xl backdrop:bg-black/50"
            data-testid="site-update-confirm"
        >
            <h2 id="site-update-confirm-title" class="m-0 text-base font-semibold break-words">{{ t('text.site_update.reopen_title') }}</h2>
            <p id="site-update-confirm-text" class="mt-2 mb-4 text-sm break-words">{{ t('text.site_update.reopen_text') }}</p>
            <div class="flex flex-col gap-2 sm:flex-row-reverse">
                <i-button variant="primary" class="h-auto min-h-10 py-2 whitespace-normal" data-testid="site-update-confirm-ok" @click="decide('reopen')">
                    <i-icon icon="lock-open" class="size-4 shrink-0" />
                    {{ t('text.site_update.reopen_ok') }}
                </i-button>
                <i-button class="h-auto min-h-10 py-2 whitespace-normal" autofocus data-testid="site-update-confirm-cancel" @click="closeConfirm">
                    <i-icon icon="close" class="size-4 shrink-0" />
                    {{ t('text.site_update.cancel') }}
                </i-button>
            </div>
        </dialog>
    </dialog>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import axios from 'axios'
import ajax from '@/ajax'
import { apiUrl, COOKIE_KEY_TOKEN } from '@/config'
import { cookie } from '@/config/cookies'
import { MODE_HELD, MODE_UPDATING, SITE_UPDATE_HELD, siteUpdate, siteUpdateCodeOf } from '@/runtime/siteUpdate'

/** Milliseconds between checks while the site is closed. */
const POLL_MS = 5000
const quiet = { silent: true }
/** Held codes with their own plain reason; every other code is "a step failed". */
const REASONS = {
    CORE_MIGRATE_FAILED: 'text.site_update.reason_database',
    MODULE_INSTALL_MIGRATE_FAILED: 'text.site_update.reason_database',
    MODULE_INSTALL_INTERRUPTED: 'text.site_update.reason_interrupted',
    CORE_RUNNER_DIED: 'text.site_update.reason_interrupted',
    SITE_UPDATE_NOT_QUIET: 'text.site_update.reason_busy',
}

const { t, te } = useI18n()

/** The `GET site-update` answer of a held update. */
const info = ref(null)
/** '' until a held update was looked at; then `held`, `forbidden` (not a Webmaster) or `signed_out`. */
const answer = ref('')
const sending = ref(false)
const failed = ref(false)
const screen = ref(null)
const confirmDialog = ref(null)
const heading = ref(null)
let timer = null
let disposed = false
/** The element that had focus before the screen covered the page. */
let returnFocus = null

const signedIn = () => !!cookie.get(COOKIE_KEY_TOKEN)

const view = computed(() => {
    if (siteUpdate.mode === MODE_UPDATING) return 'updating'
    if (siteUpdate.mode !== MODE_HELD) return ''
    if (answer.value === 'held') return info.value.decision ? 'deciding' : 'held'
    return answer.value || 'checking'
})
// A person who is not signed in must be able to use the login page while the update waits for a decision.
const covering = computed(() => view.value !== '' && view.value !== 'signed_out' && !(view.value === 'checking' && !signedIn()))
const spinning = computed(() => ['updating', 'checking', 'deciding'].includes(view.value))
const glyph = computed(() => (spinning.value ? 'loading' : 'alert-circle'))
const title = computed(
    () =>
        ({
            updating: 'text.site_update.updating_title',
            deciding: 'text.site_update.updating_title',
            held: 'text.site_update.held_title',
            forbidden: 'text.site_update.forbidden_title',
        })[view.value] || 'text.site_update.forbidden_title',
)
const lead = computed(
    () =>
        ({
            updating: 'text.site_update.updating_text',
            deciding: 'text.site_update.carrying_out',
            held: 'text.site_update.held_visitors',
            forbidden: 'text.site_update.forbidden_text',
        })[view.value] || 'text.site_update.checking',
)
const what = computed(() => {
    const data = info.value || {}
    let name = data.name || ''
    if (data.kind === 'core') {
        name = 'iSPA CMS'
    } else if (name) {
        const key = `nav.module.${name.replace(/([a-z0-9])([A-Z])/g, '$1-$2').toLowerCase()}.name`
        if (te(key)) name = t(key)
    }
    const versions = [data.from, data.to].filter(Boolean).join(' → ')
    return [name, versions].filter(Boolean).join(' ')
})
const reason = computed(() => REASONS[info.value?.code] || 'text.site_update.reason_other')
const details = computed(() =>
    [
        { label: 'text.site_update.details_code', value: info.value?.code },
        { label: 'text.site_update.details_step', value: info.value?.migration },
        { label: 'text.site_update.details_error', value: info.value?.error },
    ].filter((row) => row.value),
)

/** The site is open again. The page is only loaded again when nothing on it can be lost, or after a decision. */
const done = () => {
    if (siteUpdate.reload) {
        window.location.reload()
        return
    }
    siteUpdate.mode = ''
    answer.value = ''
    info.value = null
    failed.value = false
}

/** Read what a held update waits for. Only a signed-in Webmaster gets it. */
const loadHeld = async () => {
    if (!signedIn()) {
        answer.value = 'signed_out'
        return
    }
    try {
        const data = (await ajax.get('site-update', quiet))?.data?.data
        if (data?.state === 'none') return done()
        if (data?.state === 'held') {
            info.value = data
            answer.value = 'held'
        } else if (data?.state) {
            siteUpdate.mode = MODE_UPDATING
        }
    } catch (error) {
        const status = error?.response?.status
        if (status === 403) answer.value = 'forbidden'
        else if (status === 401) answer.value = 'signed_out'
    }
}

/**
 * Ask the one public route every closed state refuses: it works signed in or not. Network errors and other 503
 * answers mean "still working"; any other answer means the gate is open.
 */
const check = async () => {
    let code = ''
    try {
        await axios.get(`${apiUrl}api/v2/public/site-status`)
    } catch (error) {
        code = siteUpdateCodeOf(error)
        if (!code && (!error?.response || error.response.status === 503)) return
    }
    if (disposed || !siteUpdate.mode) return
    if (!code) return done()
    if (code === SITE_UPDATE_HELD) {
        siteUpdate.mode = MODE_HELD
        await loadHeld()
    } else {
        siteUpdate.mode = MODE_UPDATING
        answer.value = ''
    }
}

const poll = () => {
    clearTimeout(timer)
    timer = setTimeout(async () => {
        await check()
        if (!disposed && siteUpdate.mode) poll()
    }, POLL_MS)
}

const openModal = (dialog) => {
    if (!dialog || dialog.open) return
    if (typeof dialog.showModal === 'function') dialog.showModal()
    else dialog.setAttribute('open', '')
}
const closeModal = (dialog) => {
    if (!dialog?.open) return
    if (typeof dialog.close === 'function') dialog.close()
    else dialog.removeAttribute('open')
}
const openConfirm = () => openModal(confirmDialog.value)
const closeConfirm = () => closeModal(confirmDialog.value)
// A browser lets a second Escape close a modal dialog whatever `cancel` says.
const keepOpen = (event) => {
    if (event.target === screen.value && covering.value) openModal(screen.value)
}

const decide = async (decision) => {
    if (sending.value) return
    sending.value = true
    failed.value = false
    closeConfirm()
    try {
        await ajax.post('site-update/decision', decision === 'reopen' ? { decision, confirm: true } : { decision }, quiet)
        // The admin that is open may not be the one of the version that runs afterwards.
        siteUpdate.reload = true
        siteUpdate.mode = MODE_UPDATING
        answer.value = ''
    } catch (error) {
        const status = error?.response?.status
        if (status === 403) answer.value = 'forbidden'
        else if (status === 409) await loadHeld()
        else if (!siteUpdateCodeOf(error)) failed.value = true
    } finally {
        sending.value = false
    }
}

watch(
    () => siteUpdate.mode,
    (mode) => {
        if (!mode) {
            clearTimeout(timer)
            return
        }
        if (mode === MODE_HELD && !answer.value) loadHeld()
        poll()
    },
    { immediate: true },
)

watch(
    covering,
    async (value) => {
        if (value) {
            returnFocus = document.activeElement
            await nextTick()
            openModal(screen.value)
            heading.value?.focus()
        } else {
            closeConfirm()
            closeModal(screen.value)
            returnFocus?.focus?.()
        }
    },
    { flush: 'post' },
)
watch(view, async () => {
    await nextTick()
    if (covering.value) heading.value?.focus()
})

onMounted(async () => {
    if (!covering.value) return
    await nextTick()
    openModal(screen.value)
    heading.value?.focus()
})
onBeforeUnmount(() => {
    disposed = true
    clearTimeout(timer)
})
</script>
