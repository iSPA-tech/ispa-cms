<!-- The two buttons of an approval dialog. The dialog's own footer draws them without icons. -->
<template>
    <i-button data-testid="modal-cancel" @click="$emit('cancel')">
        <template #icon><i-icon icon="close" class="size-4" /></template>
        {{ t('text.agentic.inbox.cancel') }}
    </i-button>
    <i-button :variant="danger ? 'default' : 'primary'" :danger="danger" :loading="loading" data-testid="modal-ok" @click="$emit('ok')">
        <template #icon><i-icon :icon="icon" class="size-4" /></template>
        {{ okText }}
    </i-button>
</template>

<script setup>
import { useI18n } from 'vue-i18n'

defineProps({
    okText: { type: String, required: true },
    icon: { type: String, required: true },
    danger: { type: Boolean, default: false },
    loading: { type: Boolean, default: false },
})
defineEmits(['ok', 'cancel'])

const { t } = useI18n()
</script>
