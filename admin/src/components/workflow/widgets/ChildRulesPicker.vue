<template>
    <div ref="root" class="space-y-2" data-testid="child-rules-picker">
        <p class="mb-0 break-words text-xs text-ink-muted">{{ t('text.workflow.child_rules.hint') }}</p>
        <div v-for="(row, index) in rows" :key="row.id" class="space-y-2 rounded-md border border-solid border-border p-2" data-testid="child-rule-row">
            <div class="flex items-center gap-1">
                <i-input
                    class="min-w-0 flex-1"
                    :modelValue="row.label"
                    :disabled="readOnly"
                    :maxlength="80"
                    :placeholder="t('text.workflow.child_rules.placeholder')"
                    :aria-label="t('text.workflow.child_rules.row_label', { n: index + 1 })"
                    data-testid="child-rule-label"
                    @update:modelValue="(value) => setLabel(row, value)"
                    @blur="commit(row)"
                    @keydown.enter.prevent="commit(row)"
                />
                <i-button
                    v-if="!readOnly"
                    size="xs"
                    variant="text"
                    danger
                    :aria-label="t('text.workflow.child_rules.remove')"
                    :title="t('text.workflow.child_rules.remove')"
                    data-testid="child-rule-remove"
                    @click="remove(row)"
                >
                    <i-icon icon="trash-can-outline" class="h-4 w-4" />
                </i-button>
            </div>
            <i-select
                class="w-full"
                :modelValue="row.when"
                :options="whenOptions"
                :disabled="readOnly"
                :aria-label="t('text.workflow.child_rules.when')"
                data-testid="child-rule-when"
                @update:modelValue="(value) => setWhen(row, value)"
            />
            <i-select
                v-if="outcomes.length"
                class="w-full"
                :modelValue="row.child || undefined"
                :options="outcomeOptions(row)"
                :disabled="readOnly"
                :placeholder="t('text.workflow.child_rules.pick_result')"
                :aria-label="t('text.workflow.child_rules.result')"
                data-testid="child-rule-result"
                @update:modelValue="(value) => setChild(row, value)"
            />
            <i-input
                v-else
                class="w-full"
                :modelValue="row.child"
                :disabled="readOnly"
                :maxlength="80"
                :placeholder="t('text.workflow.child_rules.type_result')"
                :aria-label="t('text.workflow.child_rules.result')"
                data-testid="child-rule-result-text"
                @update:modelValue="(value) => (row.child = String(value ?? ''))"
                @blur="commitChild(row)"
                @keydown.enter.prevent="commitChild(row)"
            />
            <p v-if="!row.key" class="mb-0 break-words text-xs text-amber-700 dark:text-warning-ink" data-testid="child-rule-needs-name">{{ t('text.workflow.child_rules.name_needed') }}</p>
            <p v-else-if="!row.child" class="mb-0 break-words text-xs text-amber-700 dark:text-warning-ink" data-testid="child-rule-needs-result">{{ t('text.workflow.child_rules.result_needed') }}</p>
        </div>
        <i-button v-if="!readOnly && !full" size="xs" variant="dashed" block data-testid="child-rule-add" @click="add">
            <template #icon><i-icon icon="plus" class="size-3.5" /></template>
            {{ t('text.workflow.child_rules.add') }}
        </i-button>
    </div>
</template>

<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RESERVED_RULE_KEYS, deriveOutcomeKey, readRules, uniqueOutcomeKey, focusLastRow } from './widgetRules.js'

/**
 * The results of a "check the other workflows" step ("Kết quả"). Each result has a name the person types, a choice of
 * "at least one" or "all" of the started workflows, and the result those workflows must have ended with. The result
 * is picked from the ones the other workflow declares when they are known (`outcomes`), and typed otherwise.
 * The key of a result (what the step's links use) is built from its name once, when it is first named, and never
 * changes afterwards; it is never shown. Stored as `rules: [{ outcome: { key, label }, when, child_outcome }]`.
 */
defineOptions({ name: 'ChildRulesPicker' })

const props = defineProps({
    modelValue: { type: null, default: () => [] },
    readOnly: { type: Boolean, default: false },
    /** `[{ key, label }]` the started workflow declares; empty while they are not known. */
    outcomes: { type: Array, default: () => [] },
})
const emit = defineEmits(['update:modelValue'])

const { t } = useI18n()

const MAX_ROWS = 20

let counter = 0
const rows = ref([])
let written = null
watch(
    () => props.modelValue,
    (value) => {
        const stored = JSON.stringify(value ?? null)
        if (stored === written) return
        written = stored
        rows.value = readRules(value).map((row) => ({
            id: ++counter,
            key: row.outcome.key,
            label: row.outcome.label,
            saved: row.outcome.label,
            when: row.when,
            child: row.child_outcome,
            raw: row,
        }))
    },
    { immediate: true, deep: true }
)

const full = computed(() => rows.value.length >= MAX_ROWS)
const whenOptions = computed(() => [
    { value: 'any', label: t('text.workflow.child_rules.when_any') },
    { value: 'all', label: t('text.workflow.child_rules.when_all') },
])
// A stored result the other workflow no longer declares stays visible, so it can be changed on purpose.
const outcomeOptions = (row) => {
    const options = props.outcomes.map((outcome) => ({ value: outcome.key, label: outcome.label || outcome.key }))
    if (row.child && !options.some((option) => option.value === row.child)) options.push({ value: row.child, label: row.child })
    return options
}

const publish = () => {
    const value = rows.value
        .filter((row) => row.key)
        .map((row) => ({ ...row.raw, outcome: { ...row.raw.outcome, key: row.key, label: row.saved }, when: row.when, child_outcome: row.child }))
    written = JSON.stringify(value)
    emit('update:modelValue', value)
}

const setLabel = (row, value) => {
    row.label = String(value ?? '')
    if (!row.key || row.label.trim() === '') return
    row.saved = row.label.trim()
    publish()
}

const commit = (row) => {
    const label = row.label.trim()
    if (label === '') {
        if (row.key) row.label = row.saved
        return
    }
    row.label = label
    row.saved = label
    if (!row.key) {
        row.key = uniqueOutcomeKey(
            label,
            [...RESERVED_RULE_KEYS, ...rows.value.filter((other) => other !== row && other.key).map((other) => other.key)]
        )
    }
    publish()
}

const setWhen = (row, value) => {
    row.when = value === 'all' ? 'all' : 'any'
    if (row.key) publish()
}
const setChild = (row, value) => {
    row.child = String(value ?? '')
    if (row.key) publish()
}
// A typed result is turned into the plain name the other workflow uses (letters and digits only).
const commitChild = (row) => {
    row.child = deriveOutcomeKey(row.child)
    if (row.key) publish()
}

const root = ref(null)
const add = async () => {
    rows.value.push({ id: ++counter, key: '', label: '', saved: '', when: 'any', child: '', raw: { outcome: {} } })
    await nextTick()
    focusLastRow(root.value, 'child-rule-label')
}
const remove = (row) => {
    rows.value = rows.value.filter((other) => other !== row)
    publish()
}
</script>
