<!-- The content was edited after the proposal: what each part was then, what it is now and what is proposed. -->
<template>
    <section class="min-w-0 space-y-3 rounded-xl border border-border-strong bg-surface p-4" data-testid="approval-conflict">
        <div class="space-y-1" role="alert">
            <h3 class="m-0 flex items-start gap-2 text-base font-semibold text-ink">
                <i-icon icon="alert-outline" class="mt-0.5 size-5 shrink-0" />
                <span class="min-w-0 break-words">{{ t('text.agentic.conflict.title') }}</span>
            </h3>
            <p class="m-0 break-words text-sm text-ink-muted">{{ t('text.agentic.conflict.intro') }}</p>
        </div>

        <i-alert v-if="changedAgain" variant="warning" show-icon data-testid="conflict-changed-again" :message="t('text.agentic.conflict.changed_again')" />

        <p v-if="!rows.length" class="m-0 break-words text-sm text-ink">{{ t('text.agentic.conflict.no_details') }}</p>

        <section v-for="row in rows" :key="row.field" class="min-w-0 border-t border-border pt-3" data-testid="conflict-row">
            <h4 class="m-0 mb-1.5 break-words text-sm font-semibold text-ink">{{ row.label }}</h4>
            <div class="grid min-w-0 grid-cols-1 gap-2" :class="conflict.can_apply ? 'lg:grid-cols-3' : 'lg:grid-cols-2'">
                <div class="min-w-0 rounded-lg border border-border bg-surface-sunken p-3" data-testid="conflict-base">
                    <div class="mb-1 text-xs font-medium text-ink-muted">{{ t('text.agentic.conflict.when_proposed') }}</div>
                    <AgenticReadableValue v-if="row.base" :value="row.base" />
                    <span v-else class="text-sm text-ink-faint">{{ t('text.agentic.conflict.not_known') }}</span>
                </div>
                <div class="min-w-0 rounded-lg border border-border-strong bg-info-soft p-3" data-testid="conflict-current">
                    <div class="mb-1 text-xs font-medium text-ink-muted">{{ t('text.agentic.approval.current_value') }}</div>
                    <AgenticReadableValue :value="row.current" />
                </div>
                <!-- A proposal that can no longer be written has no new value to compare. -->
                <div v-if="conflict.can_apply" class="min-w-0 rounded-lg border border-border bg-surface p-3" data-testid="conflict-proposed">
                    <div class="mb-1 text-xs font-medium text-ink-muted">{{ t('text.agentic.approval.proposed_value') }}</div>
                    <AgenticReadableValue :value="row.proposed" />
                </div>
            </div>
        </section>
    </section>
</template>

<script setup>
import { useI18n } from 'vue-i18n'
import AgenticReadableValue from './AgenticReadableValue.vue'

defineOptions({ name: 'ApprovalConflictBlock' })

defineProps({
    conflict: { type: Object, required: true },
    /** From `conflictRows()`. */
    rows: { type: Array, required: true },
    /** The content was edited once more while the reviewer was deciding. */
    changedAgain: { type: Boolean, default: false },
})

const { t } = useI18n()
</script>
