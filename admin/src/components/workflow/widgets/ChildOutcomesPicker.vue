<template>
    <div ref="root" class="space-y-2" data-testid="child-outcomes-picker">
        <p class="mb-0 break-words text-xs text-ink-muted">{{ t('text.workflow.outcomes.hint') }}</p>
        <p
            v-if="!rows.length"
            class="mb-0 break-words rounded-lg border border-solid border-border bg-bg px-3 py-2 text-sm text-ink-muted"
            data-testid="child-outcomes-empty"
        >
            {{ t('text.workflow.outcomes.none') }}
        </p>
        <div v-for="(row, index) in rows" :key="row.id" class="flex items-center gap-1 rounded-md border border-solid border-border p-2" data-testid="child-outcome-row">
            <i-input
                class="min-w-0 flex-1"
                :modelValue="row.label"
                :disabled="readOnly"
                :maxlength="80"
                :placeholder="t('text.workflow.outcomes.placeholder')"
                :aria-label="t('text.workflow.outcomes.row_label', { n: index + 1 })"
                data-testid="child-outcome-label"
                @update:modelValue="(value) => setLabel(row, value)"
                @blur="commit(row)"
                @keydown.enter.prevent="commit(row)"
            />
            <i-button
                v-if="!readOnly"
                size="xs"
                variant="text"
                danger
                :aria-label="t('text.workflow.outcomes.remove')"
                :title="t('text.workflow.outcomes.remove')"
                data-testid="child-outcome-remove"
                @click="remove(row)"
            >
                <i-icon icon="trash-can-outline" class="h-4 w-4" />
            </i-button>
        </div>
        <i-button v-if="!readOnly && !full" size="xs" variant="dashed" block data-testid="child-outcome-add" @click="add">
            <template #icon><i-icon icon="plus" class="size-3.5" /></template>
            {{ t('text.workflow.outcomes.add') }}
        </i-button>
    </div>
</template>

<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { readOutcomes, uniqueOutcomeKey, focusLastRow } from './widgetRules.js'

/**
 * The ways a workflow that another workflow calls can end ("Kết quả"). The person types a name for each result; its
 * key (what the calling workflow's links use) is built from that name once, when the result is first named, and never
 * changes afterwards, so renaming a result does not detach its links. The key is never shown or typed. Stored as
 * `outcomes: [{ key, label }]`. A new result is shown at once and stored when it has a name (on leaving the field).
 */
defineOptions({ name: 'ChildOutcomesPicker' })

const props = defineProps({
    modelValue: { type: null, default: () => [] },
    readOnly: { type: Boolean, default: false },
})
const emit = defineEmits(['update:modelValue'])

const { t } = useI18n()

/** Most results a workflow may declare (the server accepts 20). */
const MAX_ROWS = 20
/** A name the engine keeps for itself (`error` is the failure output of every step). */
const RESERVED = ['error']

let counter = 0
const rows = ref([])
let written = null
watch(
    () => props.modelValue,
    (value) => {
        const stored = JSON.stringify(value ?? null)
        if (stored === written) return
        written = stored
        rows.value = readOutcomes(value).map((row) => ({ id: ++counter, key: row.key, label: row.label, saved: row.label, raw: row }))
    },
    { immediate: true, deep: true }
)

const full = computed(() => rows.value.length >= MAX_ROWS)

const publish = () => {
    const value = rows.value.filter((row) => row.key).map((row) => ({ ...row.raw, key: row.key, label: row.saved }))
    written = JSON.stringify(value)
    emit('update:modelValue', value)
}

// A named result follows what is typed; a new one waits for the end of the field, so its key is built from the whole name.
const setLabel = (row, value) => {
    row.label = String(value ?? '')
    if (!row.key || row.label.trim() === '') return
    row.saved = row.label.trim()
    publish()
}

const commit = (row) => {
    const label = row.label.trim()
    if (label === '') {
        // An empty name is not a result: a named one gets its name back, a new one stays empty and is not stored.
        if (row.key) row.label = row.saved
        return
    }
    row.label = label
    row.saved = label
    if (!row.key) {
        row.key = uniqueOutcomeKey(
            label,
            [...RESERVED, ...rows.value.filter((other) => other !== row && other.key).map((other) => other.key)]
        )
    }
    publish()
}

const root = ref(null)
const add = async () => {
    rows.value.push({ id: ++counter, key: '', label: '', saved: '', raw: {} })
    await nextTick()
    focusLastRow(root.value, 'child-outcome-label')
}
const remove = (row) => {
    rows.value = rows.value.filter((other) => other !== row)
    publish()
}
</script>
