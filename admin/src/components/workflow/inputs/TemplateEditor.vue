<template>
    <div class="w-full space-y-2">
        <label v-if="label" class="text-sm font-semibold text-ink-muted">{{ label }}</label>
        <DataTokenInput
            :model-value="localValue"
            :placeholder="placeholder"
            :aria-label="label || placeholder"
            :disabled="disabled || loading"
            multiline
            @update:model-value="onEdit"
        />
        <div class="flex items-center gap-2">
            <i-button size="xs" variant="default" :loading="loading" @click="preview">
                <template #icon><i-icon icon="eye-outline" class="size-3.5" /></template>
                {{ t('nav.b.preview') }}
            </i-button>
            <span v-if="status === 'ok'" class="text-xs text-success-ink">{{ t('text.workflow.editor.template.rendered_status') }}</span>
            <span v-if="status === 'error'" class="text-xs text-red-600 dark:text-danger-ink">{{ t('text.agentic.label.failed') }}</span>
        </div>

        <div v-if="errors.length" class="space-y-1">
            <div v-for="(err, idx) in errors" :key="idx" class="text-xs text-red-600 dark:text-danger-ink flex gap-1">
                <span>•</span>
                <span>{{ err.message }}</span>
            </div>
        </div>

        <div v-if="previewValue !== null" class="p-2 border rounded bg-bg text-sm text-ink">
            {{ previewValue }}
        </div>
    </div>
</template>

<script setup>
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { previewTemplate } from '@/services/workflowApi'
import { iAlert } from '@/mixins'
import DataTokenInput from './DataTokenInput.vue'

const props = defineProps({
    modelValue: {
        type: String,
        default: '',
    },
    label: {
        type: String,
        default: '',
    },
    placeholder: {
        type: String,
        default: '',
    },
    disabled: {
        type: Boolean,
        default: false,
    },
})

const emit = defineEmits(['update:modelValue'])

const { t } = useI18n()
const localValue = ref(props.modelValue || '')
const loading = ref(false)
const status = ref('idle')
const errors = ref([])
const previewValue = ref(null)

watch(
    () => props.modelValue,
    (val) => {
        localValue.value = val || ''
    }
)

const onEdit = (value) => {
    localValue.value = value
    emit('update:modelValue', value)
}

const preview = async () => {
    if (!localValue.value?.trim()) {
        errors.value = [{ message: t('text.workflow.editor.template.required') }]
        status.value = 'error'
        return
    }
    loading.value = true
    try {
        const res = await previewTemplate(localValue.value)
        const ok = res?.ok ?? false
        const rendered = res?.rendered ?? null
        const errs = res?.errors || []
        previewValue.value = rendered
        errors.value = errs
        status.value = ok && (!errs || errs.length === 0) ? 'ok' : 'error'
        if (status.value === 'ok') {
            iAlert({ status: 'success', message: t('text.workflow.editor.template.rendered') })
        }
    } catch (error) {
        status.value = 'error'
        errors.value = [{ message: error?.message || t('text.workflow.editor.preview_failed') }]
    } finally {
        loading.value = false
    }
}
</script>
