<template>
    <div class="space-y-4" data-testid="pre-action-trigger-editor">
        <!-- No bottom-margin reset on the blocks of this column: the column's spacing is that margin. -->
        <p class="break-words text-sm text-ink-muted">{{ t('text.workflow.pre_action.intro') }}</p>

        <i-alert v-if="screens.switchedOff" variant="warning" show-icon data-testid="pre-action-switched-off">
            <template #title>
                <span class="break-words text-sm font-semibold">{{ t('text.workflow.pre_action.switched_off_title') }}</span>
            </template>
            <template #default>
                <span class="break-words text-xs">{{ t('text.workflow.pre_action.switched_off_text') }}</span>
            </template>
        </i-alert>

        <!-- Which records: the screens are picked by name, never typed. -->
        <div class="space-y-1" data-field="resources">
            <p class="mb-1 break-words text-sm font-semibold text-ink-muted">
                {{ t('text.workflow.pre_action.screens') }}
                <span class="text-red-600 dark:text-danger-ink" :title="t('text.workflow.schema_form.required')">*</span>
            </p>
            <ResourcePicker
                :model-value="config.resources"
                :read-only="readOnly"
                :max="maxScreens"
                :label="t('text.workflow.pre_action.screens')"
                :loader="load"
                @update:model-value="(value) => patch({ resources: value })"
            />
            <p v-if="noScreens" class="mb-0 break-words text-xs text-amber-700 dark:text-warning-ink" data-testid="pre-action-no-screens">
                {{ t('text.workflow.pre_action.screens_none') }}
            </p>
            <p class="mb-0 break-words text-xs text-ink-muted">{{ t('text.workflow.pre_action.screens_hint') }}</p>
        </div>

        <!-- Which actions: one tick per action; the last tick cannot be removed (a check of nothing). -->
        <fieldset class="mx-0 mt-0 min-w-0 space-y-1 border-0 p-0" data-field="operations">
            <legend class="mb-1 break-words p-0 text-sm font-semibold text-ink-muted">{{ t('text.workflow.pre_action.operations') }}</legend>
            <label
                v-for="operation in OPERATIONS"
                :key="operation"
                class="flex items-start gap-2 py-1 text-sm text-ink"
                :data-operation="operation"
            >
                <i-checkbox
                    :modelValue="operations.includes(operation)"
                    :disabled="readOnly || isLastTick(operation)"
                    @update:modelValue="(checked) => toggleOperation(operation, checked)"
                />
                <span class="min-w-0 break-words">{{ t(`text.workflow.pre_action.operation_${operation}`) }}</span>
            </label>
            <p v-if="operations.length === 1" class="mb-0 break-words text-xs text-ink-muted" data-testid="pre-action-last-tick">
                {{ t('text.workflow.pre_action.operations_last') }}
            </p>
        </fieldset>

        <!-- What happens when the check itself cannot run. -->
        <div class="space-y-1" data-field="on_error">
            <label class="flex items-start gap-2 text-sm font-semibold text-ink-muted">
                <i-switch
                    class="mt-0.5 shrink-0"
                    size="small"
                    :modelValue="config.on_error === 'refuse'"
                    :disabled="readOnly"
                    @change="(_, checked) => patch({ on_error: checked ? 'refuse' : 'allow' })"
                />
                <span class="min-w-0 break-words">{{ t('text.workflow.pre_action.on_error') }}</span>
            </label>
            <p class="mb-0 break-words text-xs text-ink-muted" data-testid="pre-action-on-error-hint">
                {{ config.on_error === 'refuse' ? t('text.workflow.pre_action.on_error_refuse_hint') : t('text.workflow.pre_action.on_error_allow_hint') }}
            </p>
        </div>

        <!-- In plain words: what this check looks at, and what it never sees. -->
        <div class="space-y-3 rounded-lg border border-solid border-border bg-bg px-3 py-3" data-testid="pre-action-scope">
            <div class="space-y-1">
                <p class="mb-0 flex items-start gap-2 break-words text-sm font-semibold text-success-ink">
                    <i-icon icon="check-circle-outline" class="mt-0.5 h-4 w-4 shrink-0" />
                    <span class="min-w-0">{{ t('text.workflow.pre_action.checked_title') }}</span>
                </p>
                <p class="mb-0 break-words text-xs text-ink-muted">{{ t('text.workflow.pre_action.checked_text') }}</p>
            </div>
            <div class="space-y-1">
                <p class="mb-0 flex items-start gap-2 break-words text-sm font-semibold text-ink-muted">
                    <i-icon icon="close-circle-outline" class="mt-0.5 h-4 w-4 shrink-0" />
                    <span class="min-w-0">{{ t('text.workflow.pre_action.not_checked_title') }}</span>
                </p>
                <ul class="m-0 list-disc space-y-0.5 pl-5 text-xs text-ink-muted">
                    <li v-for="item in NOT_CHECKED" :key="item" class="break-words">{{ t(`text.workflow.pre_action.not_checked_${item}`) }}</li>
                </ul>
            </div>
            <p class="mb-0 break-words text-xs text-ink-muted">{{ t('text.workflow.pre_action.next_step') }}</p>
        </div>
    </div>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import ResourcePicker from '@/components/workflow/inputs/ResourcePicker.vue'
import { usePreActionScreens } from '@/components/workflow/inputs/preActionScreens.js'

/**
 * Settings of the start node "before a record is saved or deleted" (`trigger_pre_action`): the screens whose records
 * are checked, the actions that are checked, and what happens when the check itself cannot run. The form also says in
 * plain words what is and is not checked. Stored as `{ resources: [keys], operations: [create|update|delete],
 * on_error: allow|refuse, storeAs }`; every other key is kept as it was.
 */
defineOptions({ name: 'PreActionTriggerEditor' })

const OPERATIONS = ['create', 'update', 'delete']
/** What the check never sees, one line each (PreActionGate on the server). */
const NOT_CHECKED = ['imports', 'background', 'public', 'apps', 'bulk']
/** Where the start node keeps what it read, so the conditions after it can pick the record and the staff member. */
const STORE_AS = 'vars.check'

const props = defineProps({
    modelValue: { type: Object, default: () => ({}) },
    readOnly: { type: Boolean, default: false },
    /** Most screens one check may guard (the schema's `maxItems`). */
    maxScreens: { type: Number, default: 20 },
})
const emit = defineEmits(['update:modelValue'])

const { t } = useI18n()
const { screens, load } = usePreActionScreens()

const config = ref({})
watch(
    () => props.modelValue,
    (value) => {
        const next = value && typeof value === 'object' && !Array.isArray(value) ? value : {}
        if (JSON.stringify(next) !== JSON.stringify(config.value)) config.value = JSON.parse(JSON.stringify(next))
    },
    { immediate: true, deep: true }
)

const patch = (values) => {
    if (props.readOnly) return
    const next = { ...config.value, ...values }
    if (JSON.stringify(next) === JSON.stringify(config.value)) return
    config.value = next
    emit('update:modelValue', JSON.parse(JSON.stringify(next)))
}

// The conditions after this node read the record from the name it is stored under; a start node without one gets it.
watch(
    () => [props.readOnly, config.value.storeAs],
    ([readOnly, storeAs]) => {
        if (!readOnly && (typeof storeAs !== 'string' || storeAs.trim() === '')) patch({ storeAs: STORE_AS })
    },
    { immediate: true }
)

const noScreens = computed(() => !Array.isArray(config.value.resources) || config.value.resources.length === 0)

/** The ticked actions; nothing stored means every action (PreActionTargets::operations). */
const operations = computed(() => {
    const stored = Array.isArray(config.value.operations) ? config.value.operations.filter((name) => OPERATIONS.includes(name)) : []
    return stored.length ? OPERATIONS.filter((name) => stored.includes(name)) : [...OPERATIONS]
})
const isLastTick = (operation) => operations.value.length === 1 && operations.value[0] === operation
const toggleOperation = (operation, checked) => {
    if (!checked && isLastTick(operation)) return
    patch({ operations: OPERATIONS.filter((name) => (name === operation ? !!checked : operations.value.includes(name))) })
}
</script>
