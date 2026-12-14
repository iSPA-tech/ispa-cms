<script setup>
/**
 * Boolean input widget: an a-switch. v-model via `modelValue`.
 */
defineProps({
    modelValue: { type: Boolean, default: false },
    field: { type: Object, default: () => ({}) },
    record: { type: Object, default: () => ({}) },
    disabled: { type: Boolean, default: false },
})
const emit = defineEmits(['update:modelValue'])
</script>

<template>
    <i-switch :modelValue="modelValue" :disabled="disabled" @change="(_, checked) => emit('update:modelValue', checked)" />
</template>
