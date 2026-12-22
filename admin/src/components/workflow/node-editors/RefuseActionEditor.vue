<template>
    <div class="space-y-3" data-testid="refuse-action-editor">
        <i-alert variant="warning" show-icon :message="t('text.workflow.pre_action.refuse_notice')" data-testid="refuse-action-notice" />

        <div class="space-y-1" data-field="message">
            <p class="mb-1 break-words text-sm font-semibold text-ink-muted">{{ t('text.workflow.pre_action.refuse_message') }}</p>
            <DataTokenInput
                :model-value="message"
                multiline
                :disabled="readOnly"
                :placeholder="t('text.workflow.pre_action.refuse_message_placeholder')"
                :aria-label="t('text.workflow.pre_action.refuse_message')"
                @update:model-value="setMessage"
            />
            <p v-if="tooLong" class="mb-0 break-words text-xs text-amber-700 dark:text-warning-ink" role="alert" data-testid="refuse-action-too-long">
                {{ t('text.workflow.pre_action.refuse_message_too_long', { max: MESSAGE_MAX }) }}
            </p>
            <p v-else-if="isEmpty" class="mb-0 break-words text-xs text-ink-muted" data-testid="refuse-action-default">
                {{ t('text.workflow.pre_action.refuse_message_default') }}
            </p>
            <p class="mb-0 break-words text-xs text-ink-muted">{{ t('text.workflow.pre_action.refuse_message_hint') }}</p>
        </div>
    </div>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import DataTokenInput from '@/components/workflow/inputs/DataTokenInput.vue'

/**
 * Settings of the end step "Refuse with a message" (`refuse_action`) of a check before an action: the text the staff
 * member sees when the action is refused. Data of the check (the record, the staff member) can be inserted from the
 * list; the server shows at most MESSAGE_MAX characters as plain text and its own sentence when the text is empty.
 */
defineOptions({ name: 'RefuseActionEditor' })

/** PreActionChecker::MESSAGE_MAX on the server. */
const MESSAGE_MAX = 500

const props = defineProps({
    modelValue: { type: Object, default: () => ({}) },
    readOnly: { type: Boolean, default: false },
})
const emit = defineEmits(['update:modelValue'])

const { t } = useI18n()

const message = ref('')
watch(
    () => props.modelValue?.message,
    (value) => {
        const text = typeof value === 'string' ? value : ''
        if (text !== message.value) message.value = text
    },
    { immediate: true }
)

const isEmpty = computed(() => message.value.trim() === '')
// Inserted data is stored as `{{ … }}` and its length is only known when the check runs: count the typed text.
const tooLong = computed(() => message.value.replace(/\{\{[^}]*\}\}/g, '').length > MESSAGE_MAX)

const setMessage = (value) => {
    if (props.readOnly) return
    const text = typeof value === 'string' ? value : ''
    if (text === message.value) return
    message.value = text
    // Keys the form does not show (`_v`, settings of a newer version) are kept untouched.
    emit('update:modelValue', { ...(props.modelValue || {}), message: text })
}
</script>
