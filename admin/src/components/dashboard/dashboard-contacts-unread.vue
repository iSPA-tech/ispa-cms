<template>
    <!-- Unread contact-form messages, so none is forgotten after the switch to Webmail. Hidden when nothing is unread. -->
    <section
        v-if="card && card.count > 0"
        id="contacts-unread"
        class="overflow-hidden rounded-xl border border-border bg-surface"
        data-testid="contacts-unread"
    >
        <header class="flex flex-wrap items-center gap-2 border-b border-border px-4 py-2.5">
            <h2 class="m-0 text-sm font-semibold text-ink">
                {{ card.handed_over ? $t('text.dashboard.contacts_unread.webmail_title') : $t('text.dashboard.contacts_unread.title') }}
            </h2>
            <span class="rounded-full bg-warning-soft px-2 text-xs font-medium tabular-nums text-warning-ink">{{ card.count }}</span>
            <router-link
                v-if="!card.handed_over && card.count > card.items.length"
                :to="{ name: 'email-unread' }"
                class="ml-auto text-xs font-semibold text-primary dark:text-primary-ink no-underline hover:underline"
                data-testid="contacts-unread-all"
            >
                {{ $t('text.dashboard.contacts_unread.view_all', { n: card.count }) }}
            </router-link>
        </header>

        <div v-if="card.handed_over" class="flex flex-wrap items-center gap-3 border-b border-border bg-surface-sunken px-4 py-3">
            <p class="m-0 min-w-0 flex-1 basis-64 text-xs leading-5 text-ink-muted">
                {{ $t('text.dashboard.contacts_unread.webmail_hint') }}
                <template v-if="!card.can_import">{{ $t('text.dashboard.contacts_unread.import_ask') }}</template>
            </p>
            <i-button
                v-if="card.can_import"
                variant="primary"
                size="sm"
                :loading="importing"
                :disabled="importing"
                data-testid="contacts-unread-import"
                @click="moveIntoWebmail"
            >
                {{ $t('text.dashboard.contacts_unread.import') }}
            </i-button>
        </div>

        <ul class="m-0 list-none divide-y divide-border p-0" role="list">
            <li v-for="item in card.items" :key="item.uuid">
                <component
                    :is="card.handed_over ? 'div' : 'router-link'"
                    v-bind="card.handed_over ? {} : { to: { name: 'email-view', params: { uuid: item.uuid } } }"
                    class="flex min-h-11 items-start gap-3 px-4 py-2.5 text-ink no-underline"
                    :class="card.handed_over ? '' : 'hover:bg-surface-hover'"
                    data-testid="contacts-unread-item"
                >
                    <span class="min-w-0 flex-1">
                        <span class="block truncate text-sm font-medium">
                            {{ item.subject || $t('text.dashboard.contacts_unread.no_subject') }}
                        </span>
                        <span class="block truncate text-xs text-ink-muted">
                            {{ item.name }}<template v-if="item.email"> &lt;{{ item.email }}&gt;</template>
                        </span>
                        <span v-if="item.excerpt" class="mt-0.5 line-clamp-2 break-words text-xs leading-5 text-ink-muted">
                            {{ item.excerpt }}
                        </span>
                    </span>
                    <time v-if="item.at" :datetime="item.at" class="shrink-0 text-xs tabular-nums text-ink-muted">{{ formatAt(item.at) }}</time>
                </component>
            </li>
        </ul>
    </section>
</template>

<script setup>
/**
 * DashboardContactsUnread - the newest unread contact-form messages of the legacy inbox. While the legacy Contact -> Email screens are
 * in use each row opens its message; once Webmail receives contact-form mail it lists only the messages with no Webmail copy (no screen
 * shows them) and offers to move them into Webmail. Secondary widget: a failed load renders nothing.
 */
import { defineComponent, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { message } from '@ispa-tech/element-vue'
import { getContactsUnread, importContactsUnread } from '@/libs/dashboard'

defineComponent({ name: 'DashboardContactsUnread' })

const { t, locale } = useI18n()

/** @type {import('vue').Ref<{handed_over: boolean, count: number, items: Array<object>, can_import: boolean}|null>} */
const card = ref(null)
const importing = ref(false)

/** Short local date and time in the admin language. */
const formatAt = (value) => {
    const date = new Date(value)
    return Number.isNaN(date.getTime()) ? '' : date.toLocaleString(locale.value, { dateStyle: 'short', timeStyle: 'short' })
}

const load = async () => {
    try {
        card.value = await getContactsUnread()
    } catch {
        card.value = null
    }
}

const moveIntoWebmail = async () => {
    if (importing.value) return
    importing.value = true
    try {
        card.value = await importContactsUnread()
        message.success(t('text.dashboard.contacts_unread.import_done'))
    } catch {
        message.error(t('text.dashboard.contacts_unread.import_failed'))
    } finally {
        importing.value = false
    }
}

onMounted(load)

defineExpose({ load })
</script>
