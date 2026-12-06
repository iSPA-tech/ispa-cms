<!--
  One titled card of a settings form: a heading with a one-line purpose, then the rows of that group separated by
  hairlines (grouped-list look). Rows (setting-item / setting-items) bring their own padding.
-->
<template>
    <section
        class="rounded-xl border border-border bg-surface shadow-xs"
        data-testid="setting-section"
        :aria-labelledby="headingId || undefined"
    >
        <header class="rounded-t-xl border-b border-border bg-surface-hover px-4 py-3 sm:px-6">
            <h2 :id="headingId || undefined" class="m-0 break-words text-base font-semibold text-ink">
                {{ title }}
            </h2>
            <p v-if="description" class="m-0 mt-0.5 break-words text-sm text-ink-muted">{{ description }}</p>
        </header>
        <div class="divide-y divide-border">
            <slot />
        </div>
    </section>
</template>

<script setup>
defineOptions({ name: 'SettingSectionCard' })

defineProps({
    title: { type: String, required: true },
    description: { type: String, default: '' },
    /** Id of the heading, for links that jump to this card. */
    headingId: { type: String, default: '' },
})
</script>
