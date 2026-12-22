<template>
    <div class="space-y-1" data-testid="resource-picker">
        <i-select
            mode="multiple"
            class="w-full"
            :modelValue="selected"
            :options="options"
            option-filter-prop="label"
            :loading="loading"
            :disabled="readOnly"
            :placeholder="t('text.workflow.field.resources_placeholder')"
            :aria-label="label || t('text.workflow.field.resources')"
            :not-found-content="loading ? t('text.workflow.field.resources_loading') : t('text.workflow.field.resources_none_found')"
            show-search
            data-testid="resource-picker-select"
            @focus="onFocus"
            @update:modelValue="onChange"
        />
        <p v-if="failed" class="mb-0 break-words text-xs text-warning-ink" role="alert" data-testid="resource-picker-failed">
            {{ t('text.workflow.field.resources_load_failed') }}
        </p>
        <p v-else-if="unavailable" class="mb-0 break-words text-xs text-warning-ink" role="alert" data-testid="resource-picker-unavailable">
            {{ t('text.workflow.field.resources_unavailable') }}
        </p>
        <p v-if="!failed && full" class="mb-0 break-words text-xs text-ink-faint" data-testid="resource-picker-full">
            {{ t('text.workflow.field.resources_full', { max }) }}
        </p>
    </div>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { fetchRecordResources } from '@/services/workflowApi'

/**
 * Admin screens picked by name: the screens a manual trigger is offered on, or (with `loader`) the screens a check
 * before an action guards. The value is a list of resource keys (`<module>/<resource>`); the operator only ever sees
 * the screen names.
 */
defineOptions({ name: 'ResourcePicker' })

const props = defineProps({
    modelValue: { type: null, default: () => [] },
    readOnly: { type: Boolean, default: false },
    max: { type: Number, default: 20 },
    label: { type: String, default: '' },
    /**
     * Where the screens come from: a function that resolves to `[{ key, label, labelKey }]`. Without one the picker
     * lists the screens a manual trigger may be offered on.
     */
    loader: { type: Function, default: null },
})
const emit = defineEmits(['update:modelValue'])

const { t, te } = useI18n()

const selected = computed(() => (Array.isArray(props.modelValue) ? props.modelValue.filter((key) => typeof key === 'string' && key !== '') : []))
const full = computed(() => selected.value.length >= props.max)

const rows = ref([])
const loading = ref(false)
const failed = ref(false)
const loaded = ref(false)

const load = async () => {
    if (loading.value) return
    loading.value = true
    failed.value = false
    try {
        const list = await (props.loader ? props.loader() : fetchRecordResources())
        rows.value = Array.isArray(list) ? list : []
        loaded.value = true
    } catch (error) {
        failed.value = true
    } finally {
        loading.value = false
    }
}

// The list is short and the saved keys need their names at once.
onMounted(load)
// A failed load is tried again when the operator comes back to the field.
const onFocus = () => {
    if (!loaded.value) load()
}

/** The screen's name in the operator's language when the admin pack has it, else the server's wording. */
const nameOf = (row) => (row.labelKey && typeof te === 'function' && te(row.labelKey) ? t(row.labelKey) : row.label)
const known = computed(() => Object.fromEntries(rows.value.map((row) => [row.key, nameOf(row)])))
/** A saved screen the account can no longer pick (its module is off, or the account may not view it): kept, shown by a plain name. */
const missing = computed(() => (loaded.value ? selected.value.filter((key) => !(key in known.value)) : []))
const unavailable = computed(() => missing.value.length > 0)

const options = computed(() => {
    const list = rows.value.map((row) => ({ value: row.key, label: nameOf(row) }))
    selected.value.forEach((key) => {
        if (list.some((row) => row.value === key)) return
        list.push({ value: key, label: loaded.value ? t('text.workflow.field.resources_unknown') : t('text.workflow.field.resources_loading') })
    })
    // At the cap, no other screen can be added; the chosen ones stay removable.
    return list.map((row) => ({ ...row, disabled: full.value && !selected.value.includes(row.value) }))
})

const onChange = (value) => {
    const next = [...new Set((Array.isArray(value) ? value : []).filter((key) => typeof key === 'string' && key !== ''))].slice(0, props.max)
    emit('update:modelValue', next)
}
</script>
