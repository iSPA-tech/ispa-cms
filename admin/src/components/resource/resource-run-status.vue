<script setup>
/**
 * A workflow run that has not ended on a record, shown where the start button would be: the short state, who started
 * it and when, that it cannot be started again until it ends, and a link to the approval request when the account
 * may open it. `expanded` prints all of it in place (phone cards, the detail drawer); otherwise only the short state
 * is shown and the rest opens from it (table rows, where the column is narrow).
 */
import { computed } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { approvalRouteOf, runWords } from '@/utils/resource/record-runs'

const props = defineProps({
    /** Open run from the lookup (`state`, `started_by`, `started_at`, `approval_id`). */
    run: { type: Object, required: true },
    /** Name of the workflow as its button shows it. */
    name: { type: String, default: '' },
    expanded: { type: Boolean, default: false },
})
const { t } = useI18n()
const router = useRouter()

const words = computed(() => runWords(props.run, t))
const approvalRoute = computed(() => approvalRouteOf(props.run, router))
</script>

<template>
    <div
        v-if="expanded"
        class="w-full space-y-0.5 rounded-sm border border-border bg-surface-sunken px-2 py-1.5 text-xs text-ink-muted"
        role="status"
        data-test="workflow-open"
        :data-state="run.state"
    >
        <p class="break-words font-medium text-ink">{{ name ? `${name}: ${words.status}` : words.status }}</p>
        <p class="break-words">{{ words.started }} {{ t('text.resource.workflow_no_second') }}</p>
        <router-link v-if="approvalRoute" :to="approvalRoute" class="inline-block py-1 text-info-ink underline" data-test="workflow-open-approval">
            {{ t('text.resource.workflow_open_approval') }}
        </router-link>
    </div>
    <a-popover v-else trigger="click" placement="bottomRight">
        <template #content>
            <div class="max-w-64 space-y-1 text-xs text-ink-muted" data-test="workflow-open-detail">
                <p v-if="name" class="break-words font-medium text-ink">{{ name }}</p>
                <p class="break-words">{{ words.started }} {{ t('text.resource.workflow_no_second') }}</p>
                <router-link v-if="approvalRoute" :to="approvalRoute" class="inline-block py-1 text-info-ink underline" data-test="workflow-open-approval">
                    {{ t('text.resource.workflow_open_approval') }}
                </router-link>
            </div>
        </template>
        <button
            type="button"
            class="inline-flex min-h-6 max-w-full items-center rounded-sm border border-border bg-surface-sunken px-2 py-0.5 text-left text-xs text-ink-muted"
            data-test="workflow-open"
            :data-state="run.state"
            :aria-label="name ? `${name}: ${words.status}` : words.status"
        >
            <span class="break-words">{{ words.status }}</span>
        </button>
    </a-popover>
</template>
