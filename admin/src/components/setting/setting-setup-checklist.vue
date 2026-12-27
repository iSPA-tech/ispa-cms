<!--
  "Set up your website" checklist of the Settings home.

  The server says which basics are filled in (`GET setting/setup-status` → `{ items: [{ key, done }] }`); this
  component owns the wording and where each item is set. Item keys it does not know are ignored, and a failed or
  refused request hides the box without a message: the checklist is a help, never a blocker.
-->
<template>
    <section v-if="items.length" :aria-label="$t('setting.hub.setup.heading')" data-testid="setting-setup">
        <!-- Everything done: one quiet line. -->
        <p
            v-if="allDone"
            class="flex items-center gap-2 px-1 text-sm text-ink-muted"
            data-testid="setting-setup-done"
        >
            <i-icon icon="check-circle" class="size-5 shrink-0 text-success dark:text-success-ink" aria-hidden="true" />
            {{ $t('setting.hub.setup.all_done') }}
        </p>
        <div v-else class="i-box">
            <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                <h2 class="text-base font-semibold text-ink" data-testid="setting-setup-title">
                    {{ $t('setting.hub.setup.title', { done: doneCount, total: items.length }) }}
                </h2>
                <p class="text-sm text-ink-muted">{{ $t('setting.hub.setup.subtitle') }}</p>
            </div>
            <div
                class="h-2 overflow-hidden rounded-full bg-surface-sunken"
                role="progressbar"
                aria-valuemin="0"
                :aria-valuemax="items.length"
                :aria-valuenow="doneCount"
                :aria-label="$t('setting.hub.setup.heading')"
            >
                <div class="h-full rounded-full bg-primary transition-all" :style="{ width: percent + '%' }" />
            </div>
            <ul class="divide-y divide-border">
                <li
                    v-for="(item, index) in items"
                    :key="item.key"
                    class="flex min-h-11 flex-wrap items-center gap-x-3 gap-y-2 py-2.5"
                    :data-testid="'setting-setup-' + item.key"
                    :data-done="item.done ? 'true' : 'false'"
                >
                    <i-icon v-if="item.done" icon="check-circle" class="size-5 shrink-0 text-success dark:text-success-ink" aria-hidden="true" />
                    <span v-else class="size-5 shrink-0 rounded-full border-2 border-border-strong" aria-hidden="true" />
                    <div class="min-w-0 flex-1 basis-40">
                        <p class="break-words text-sm" :class="item.done ? 'text-ink-muted' : 'font-semibold text-ink'">
                            {{ $t(item.label) }}
                            <span class="sr-only">
                                ({{ $t(item.done ? 'setting.hub.setup.state_done' : 'setting.hub.setup.state_todo') }})
                            </span>
                        </p>
                        <p v-if="!item.done" class="mt-0.5 break-words text-sm text-ink-muted">{{ $t(item.why) }}</p>
                    </div>
                    <!-- One filled button (the next thing to do); the other open items get the quiet variant. -->
                    <i-button
                        v-if="!item.done"
                        :to="{ name: item.route }"
                        :variant="index === firstOpenIndex ? 'primary' : 'default'"
                        size="md"
                        class="min-h-11"
                    >
                        {{ $t('setting.hub.setup.action') }}
                    </i-button>
                </li>
            </ul>
        </div>
    </section>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import ajax from '@/ajax'
import { IButton } from '@ispa-tech/element-vue'

defineOptions({ name: 'SettingSetupChecklist' })

/**
 * What each server key means here: label, one line on why it matters, and the page where it is set.
 * Site name, logo and browser-tab icon all live on the first settings page (setting groups `basic` and `image`).
 */
const KNOWN_ITEMS = {
    site_name: { label: 'setting.hub.setup.site_name', why: 'setting.hub.setup.site_name_why', route: 'setting-basic' },
    logo: { label: 'setting.hub.setup.logo', why: 'setting.hub.setup.logo_why', route: 'setting-basic' },
    favicon: { label: 'setting.hub.setup.favicon', why: 'setting.hub.setup.favicon_why', route: 'setting-basic' },
    contact: { label: 'setting.hub.setup.contact', why: 'setting.hub.setup.contact_why', route: 'setting-contact' },
    email: { label: 'setting.hub.setup.email', why: 'setting.hub.setup.email_why', route: 'setting-email' },
    social: { label: 'setting.hub.setup.social', why: 'setting.hub.setup.social_why', route: 'setting-social' },
}

const items = ref([])

const doneCount = computed(() => items.value.filter((item) => item.done).length)
const allDone = computed(() => items.value.length > 0 && doneCount.value === items.value.length)
const percent = computed(() => (items.value.length ? Math.round((doneCount.value / items.value.length) * 100) : 0))
const firstOpenIndex = computed(() => items.value.findIndex((item) => !item.done))

onMounted(async () => {
    try {
        // `silent`: a failure here never raises the shared error alert.
        const res = await ajax.get('/setting/setup-status', { silent: true })
        const list = res?.data?.status === 'success' ? res.data.data?.items : null
        if (!Array.isArray(list)) return
        const seen = new Set()
        items.value = list
            .filter((row) => row && Object.hasOwn(KNOWN_ITEMS, row.key) && !seen.has(row.key) && seen.add(row.key))
            .map((row) => ({ key: row.key, done: row.done === true, ...KNOWN_ITEMS[row.key] }))
    } catch {
        items.value = []
    }
})
</script>
