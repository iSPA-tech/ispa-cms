<script setup>
/**
 * Names the record a workflow run was started on (a workflow run by hand on a record), for the approval list and the
 * approval detail: the screen it belongs to, the record's name, and a link to it when the reviewer may open it.
 * A record that was deleted since, or that the reviewer may not open, comes without `uuid`: it is named without a
 * link, with a short reason. No id or technical name is shown.
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { recordRoute, resourceScreen } from '@/components/resource/load-resource-page'

const props = defineProps({
    /** `record` of the approval payload: `{resource, label, uuid}`. */
    record: { type: Object, required: true },
})
const { t, te } = useI18n()
const router = useRouter()

const screenName = computed(() => {
    const title = resourceScreen(router, props.record.resource)?.title
    return title && te(title) ? t(title) : t('text.agentic.record.label')
})
const name = computed(() => props.record.label || t('text.agentic.record.unnamed'))
const to = computed(() => recordRoute(router, props.record.resource, props.record.uuid))
</script>

<template>
    <span class="inline-flex min-w-0 max-w-full flex-wrap items-baseline gap-x-1" data-testid="approval-record">
        <span class="text-ink-muted">{{ screenName }}:</span>
        <router-link v-if="to" :to="to" class="min-w-0 break-words font-medium text-info-ink underline" data-testid="approval-record-link">{{ name }}</router-link>
        <span v-else class="min-w-0 break-words font-medium text-ink" data-testid="approval-record-name">{{ name }}</span>
        <span v-if="!record.uuid" class="text-ink-faint" data-testid="approval-record-closed">({{ t('text.agentic.record.no_link') }})</span>
    </span>
</template>
