<!--
  Copyright (c) 2026 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<!--
  "Sign-in security" (Settings > Account and safety, Webmaster only): the staff password rule, the sign-in pause after
  wrong passwords and the admin address list. Three titled cards and one Save button, like the other settings forms.
  The API refuses an address list that would close the admin on the person saving it; the page shows why and offers
  "Add my address".
-->
<template>
    <div class="mx-auto max-w-3xl" data-testid="sign-in-security-page">
        <div v-if="loading" role="status" data-testid="sis-loading">
            <i-skeleton active :paragraph="{ rows: 8 }" />
        </div>
        <i-alert
            v-else-if="loadError"
            :message="loadError"
            data-testid="sis-load-error"
            show-icon
            variant="error"
        >
            <template #action>
                <i-button variant="info" data-testid="sis-retry" size="sm" @click="load">{{ t('text.sign_in_security.retry') }}</i-button>
            </template>
        </i-alert>
        <form v-else-if="draft" autocomplete="off" novalidate @submit.prevent="save">
            <p class="m-0 mb-4 break-words text-sm text-ink-muted">{{ t('text.sign_in_security.page.description') }}</p>

            <div class="space-y-6">
                <!-- Staff passwords -->
                <setting-section-card
                    :description="t('text.sign_in_security.password.description')"
                    :title="t('text.sign_in_security.password.title')"
                    heading-id="sis-password"
                >
                    <div class="flex flex-col gap-x-4 gap-y-1.5 px-4 py-4 sm:px-6 md:flex-row">
                        <label class="w-full min-w-0 break-words text-sm font-medium text-ink md:w-56 md:shrink-0 md:pt-1.5" for="sis-min-length">
                            {{ t('text.sign_in_security.password.min_length') }}
                        </label>
                        <div class="w-full min-w-0 flex-1 space-y-1">
                            <i-input-number
                                id="sis-min-length"
                                v-model="draft.password.min_length"
                                :max="limits.password_min_length.max"
                                :min="limits.password_min_length.min"
                                :precision="0"
                                class="w-28"
                                data-testid="sis-min-length"
                            />
                            <p class="m-0 break-words text-xs text-ink-muted">
                                {{ t('text.sign_in_security.password.min_length_hint', limits.password_min_length) }}
                            </p>
                        </div>
                    </div>
                    <div v-for="flag in PASSWORD_FLAGS" :key="flag" class="flex items-start justify-between gap-4 px-4 py-4 sm:px-6">
                        <span :id="`sis-${flag}-label`" class="min-w-0 break-words text-sm font-medium text-ink">
                            {{ t(`text.sign_in_security.password.${flag}`) }}
                        </span>
                        <i-switch
                            v-model="draft.password[flag]"
                            :aria-labelledby="`sis-${flag}-label`"
                            :data-testid="`sis-${flag}`"
                            class="shrink-0"
                        />
                    </div>
                </setting-section-card>

                <!-- Pause after wrong passwords -->
                <setting-section-card
                    :description="t('text.sign_in_security.lockout.description')"
                    :title="t('text.sign_in_security.lockout.title')"
                    heading-id="sis-lockout"
                >
                    <div class="flex flex-col gap-x-4 gap-y-1.5 px-4 py-4 sm:px-6 md:flex-row">
                        <label class="w-full min-w-0 break-words text-sm font-medium text-ink md:w-56 md:shrink-0 md:pt-1.5" for="sis-max-attempts">
                            {{ t('text.sign_in_security.lockout.max_attempts') }}
                        </label>
                        <div class="w-full min-w-0 flex-1 space-y-1">
                            <i-input-number
                                id="sis-max-attempts"
                                v-model="draft.lockout.max_attempts"
                                :max="limits.lockout_max_attempts.max"
                                :min="limits.lockout_max_attempts.min"
                                :precision="0"
                                class="w-28"
                                data-testid="sis-max-attempts"
                            />
                            <p class="m-0 break-words text-xs text-ink-muted">
                                {{ t('text.sign_in_security.lockout.max_attempts_hint', limits.lockout_max_attempts) }}
                            </p>
                        </div>
                    </div>
                    <div class="flex flex-col gap-x-4 gap-y-1.5 px-4 py-4 sm:px-6 md:flex-row">
                        <label class="w-full min-w-0 break-words text-sm font-medium text-ink md:w-56 md:shrink-0 md:pt-1.5" for="sis-minutes">
                            {{ t('text.sign_in_security.lockout.minutes') }}
                        </label>
                        <div class="w-full min-w-0 flex-1 space-y-1">
                            <i-input-number
                                id="sis-minutes"
                                v-model="draft.lockout.minutes"
                                :max="limits.lockout_minutes.max"
                                :min="limits.lockout_minutes.min"
                                :precision="0"
                                class="w-28"
                                data-testid="sis-minutes"
                            />
                            <p class="m-0 break-words text-xs text-ink-muted">
                                {{ t('text.sign_in_security.lockout.minutes_hint', limits.lockout_minutes) }}
                            </p>
                        </div>
                    </div>
                    <p class="m-0 break-words px-4 py-3 text-xs text-ink-muted sm:px-6" data-testid="sis-address-note">
                        {{ t('text.sign_in_security.lockout.address_note', { count: addressWideAttempts }) }}
                    </p>
                </setting-section-card>

                <!-- Admin address list -->
                <setting-section-card
                    :description="t('text.sign_in_security.ip.description')"
                    :title="t('text.sign_in_security.ip.title')"
                    heading-id="sis-ip"
                >
                    <div v-if="disabledByEnv" class="px-4 py-4 sm:px-6">
                        <i-alert :message="t('text.sign_in_security.ip.disabled_by_env')" data-testid="sis-env-off" show-icon variant="warning" />
                    </div>
                    <div class="flex items-start justify-between gap-4 px-4 py-4 sm:px-6">
                        <span id="sis-ip-enabled-label" class="min-w-0 break-words text-sm font-medium text-ink">
                            {{ t('text.sign_in_security.ip.enabled') }}
                        </span>
                        <i-switch
                            v-model="draft.ip_allow_list.enabled"
                            aria-labelledby="sis-ip-enabled-label"
                            class="shrink-0"
                            data-testid="sis-ip-enabled"
                        />
                    </div>
                    <div class="flex flex-col gap-x-4 gap-y-1.5 px-4 py-4 sm:px-6 md:flex-row">
                        <label class="w-full min-w-0 break-words text-sm font-medium text-ink md:w-56 md:shrink-0 md:pt-1.5" for="sis-ip-entries">
                            {{ t('text.sign_in_security.ip.entries') }}
                        </label>
                        <div class="w-full min-w-0 flex-1 space-y-2">
                            <i-textarea
                                id="sis-ip-entries"
                                v-model="draft.ip_allow_list.entries"
                                :rows="5"
                                aria-describedby="sis-ip-entries-hint"
                                class="font-mono"
                                data-testid="sis-ip-entries"
                                spellcheck="false"
                            />
                            <p id="sis-ip-entries-hint" class="m-0 break-words text-xs text-ink-muted">
                                {{ t('text.sign_in_security.ip.entries_hint', { max: limits.ip_allow_list_entries }) }}
                            </p>
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                                <span class="min-w-0 break-words text-sm text-ink" data-testid="sis-current-ip">
                                    {{ t('text.sign_in_security.ip.current', { ip: currentIp }) }}
                                </span>
                                <span v-if="currentListed" class="text-sm text-success-ink" data-testid="sis-current-listed">
                                    {{ t('text.sign_in_security.ip.current_listed') }}
                                </span>
                                <i-button variant="dashed" v-else data-testid="sis-add-current" size="sm" @click="addCurrent">
                                    {{ t('text.sign_in_security.ip.add_current') }}
                                </i-button>
                            </div>
                        </div>
                    </div>
                    <div v-if="draft.ip_allow_list.enabled" class="space-y-3 px-4 py-4 sm:px-6" data-testid="sis-ip-notes">
                        <i-alert :message="t('text.sign_in_security.ip.proxy_note')" show-icon variant="warning" />
                        <p class="m-0 break-words text-xs text-ink-muted">
                            {{ t('text.sign_in_security.ip.way_out') }}
                            <code class="mt-1 block break-words rounded bg-surface-hover px-2 py-1 text-ink">php artisan cms:admin-ip-allow-list-clear</code>
                        </p>
                    </div>
                </setting-section-card>
            </div>

            <!-- One Save for the page; -bottom-3 covers the padding of the app's scroll area (same as the other settings forms). -->
            <div class="sticky -bottom-3 z-10 mt-6 space-y-3 border-t border-border bg-surface py-3" data-testid="setting-save-bar">
                <div aria-live="polite">
                    <i-alert v-if="saveError" :message="saveError" data-testid="sis-save-error" show-icon variant="error" />
                    <i-alert
                        v-else-if="notice"
                        :message="notice"
                        dismissible
                        data-testid="sis-saved"
                        show-icon
                        variant="success"
                        @close="notice = ''"
                    />
                </div>
                <div class="flex justify-end">
                    <i-button
                        :disabled="saving || !dirty"
                        :loading="saving"
                        data-testid="setting-save"
                        native-type="submit"
                        size="md"
                        variant="primary"
                    >
                        <template #icon><i-icon class="size-4" icon="content-save" /></template>
                        {{ t('nav.b.save') }}
                    </i-button>
                </div>
            </div>
        </form>
    </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import ajax from '@/ajax'
import SettingSectionCard from '@/components/setting/setting-section-card.vue'

defineOptions({ name: 'SettingSignInSecurity' })

const ENDPOINT = 'security/sign-in-settings'
/** Background-style requests: the page shows its own messages, so the shared error toast stays quiet. */
const QUIET = { silent: true }
const PASSWORD_FLAGS = ['mixed_case', 'numbers', 'symbols']

const { t } = useI18n()

const loading = ref(false)
/** Why the settings could not be loaded; empty when they were. */
const loadError = ref('')
const saving = ref(false)
const saveError = ref('')
const notice = ref('')
/** Form state: the settings with the address list as text, one address per line. */
const draft = ref(null)
/** The same shape as saved on the server, to know whether anything changed. */
const saved = ref(null)
const limits = ref({})
const currentIp = ref('')
const disabledByEnv = ref(false)
let disposed = false

/** Turn the API settings into form state. */
const toForm = (settings) => ({
    password: { ...settings.password },
    lockout: { ...settings.lockout },
    ip_allow_list: { enabled: !!settings.ip_allow_list.enabled, entries: (settings.ip_allow_list.entries || []).join('\n') },
})

/** The typed address lines: trimmed, lower-cased, no empties. */
const entryLines = (text) =>
    String(text || '')
        .split(/[\s,]+/)
        .map((line) => line.trim().toLowerCase())
        .filter(Boolean)

/** A form state reduced to what is compared and sent. */
const snapshot = (form) =>
    JSON.stringify({ ...form, ip_allow_list: { enabled: form.ip_allow_list.enabled, entries: entryLines(form.ip_allow_list.entries) } })

const dirty = computed(() => !!draft.value && !!saved.value && snapshot(draft.value) !== snapshot(saved.value))
/** Shown beside the pause numbers: the wider limit per address follows the number typed. */
const addressWideAttempts = computed(() => (Number(draft.value?.lockout?.max_attempts) || 0) * 4)
/** Whether the own address is typed as a line of its own (a range that covers it is checked by the server). */
const currentListed = computed(() => !!currentIp.value && entryLines(draft.value?.ip_allow_list?.entries).includes(currentIp.value.toLowerCase()))

/** Put an API answer on the page. */
const apply = (body) => {
    saved.value = toForm(body.settings)
    draft.value = toForm(body.settings)
    limits.value = body.limits || {}
    currentIp.value = String(body.current_ip || '')
    disabledByEnv.value = !!body.ip_allow_list_disabled_by_env
}

/** Load the settings. */
const load = async () => {
    if (loading.value) return
    loading.value = true
    loadError.value = ''
    try {
        const body = (await ajax.get(ENDPOINT, QUIET))?.data?.data
        if (disposed) return
        if (!body?.settings) throw new Error('empty')
        apply(body)
    } catch (err) {
        // The address list answers with its own sentence (it names the address in use): show that one.
        const data = err?.response?.data || {}
        const blocked = String(data.error_code || data.errorCode || '') === 'ADMIN_IP_NOT_ALLOWED' && data.message
        if (!disposed) loadError.value = blocked ? String(data.message) : t('text.sign_in_security.load_failed')
    } finally {
        if (!disposed) loading.value = false
    }
}

/** Add the own address as a new line. */
const addCurrent = () => {
    if (!currentIp.value || currentListed.value) return
    const text = String(draft.value.ip_allow_list.entries || '').trimEnd()
    draft.value.ip_allow_list.entries = text ? `${text}\n${currentIp.value}` : currentIp.value
}

/** The message for a refused save, in the words of the page. */
const refusal = (err) => {
    const data = err?.response?.data || {}
    const code = String(data.error_code || data.errorCode || '')
    if (code === 'CURRENT_IP_NOT_IN_LIST') {
        return t('text.sign_in_security.error.current_ip_missing', { ip: data.data?.current_ip || currentIp.value })
    }
    if (code === 'IP_ALLOW_LIST_EMPTY') return t('text.sign_in_security.error.list_empty')
    if (code === 'IP_ALLOW_LIST_INVALID') {
        return t('text.sign_in_security.error.invalid_entries', { entries: (data.data?.invalid || []).join(', ') })
    }
    if (err?.response?.status === 422) return t('text.sign_in_security.error.out_of_range')
    return t('text.sign_in_security.save_failed')
}

/** Save the whole form. */
const save = async () => {
    if (saving.value || !dirty.value) return
    saving.value = true
    saveError.value = ''
    notice.value = ''
    try {
        const body = (await ajax.put(ENDPOINT, draft.value, QUIET))?.data?.data
        if (disposed) return
        if (!body?.settings) throw new Error('empty')
        apply(body)
        notice.value = t('text.sign_in_security.saved')
    } catch (err) {
        if (!disposed) saveError.value = refusal(err)
    } finally {
        if (!disposed) saving.value = false
    }
}

onMounted(load)
onBeforeUnmount(() => {
    disposed = true
})
</script>
