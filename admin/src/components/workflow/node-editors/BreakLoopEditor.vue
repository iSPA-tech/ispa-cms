<template>
    <div class="break-loop-editor rounded-lg border border-solid border-border bg-surface p-2.5 space-y-2">
        <i-alert
            variant="info"
            show-icon
            :message="$t('text.workflow.editor.break_loop.info')"
        />
    </div>
</template>

<script setup>
defineProps({
    modelValue: {
        type: Object,
        default: () => ({}),
    },
})
defineEmits(['update:modelValue'])
</script>
