<!--
  Icon chip of a settings group. Every group uses this one style (brand-50 ground, brand-700 icon); the icon shape,
  not a colour, tells groups apart. Pages pass the icon name only.
-->
<template>
    <span
        class="inline-flex shrink-0 items-center justify-center rounded-lg bg-primary-soft text-primary-ink"
        :class="size === 'sm' ? 'size-8' : 'size-9'"
        aria-hidden="true"
    >
        <i-icon :icon="icon" :class="size === 'sm' ? 'size-4' : 'size-5'" />
    </span>
</template>

<script setup>
defineOptions({ name: 'ISettingChip' })

defineProps({
    /** Icon name from the shared icon map. */
    icon: { type: String, required: true },
    /** `md` in the Settings home, `sm` in the left menu of a settings page. */
    size: { type: String, default: 'md' },
})
</script>
