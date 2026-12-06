<!--
  One settings page in a list: the title and one plain line saying what the page changes. The whole row is the link
  (at least 44px tall), so there is one target per page and nothing to aim for.
-->
<template>
    <router-link
        :to="to"
        class="group flex min-h-11 items-center gap-3 px-4 py-3 transition-colors hover:bg-surface-hover focus-visible:-outline-offset-2"
    >
        <span class="min-w-0 flex-1">
            <span class="block break-words text-sm font-semibold text-primary-ink group-hover:underline">{{ title }}</span>
            <span v-if="desc" class="mt-0.5 block break-words text-sm text-ink-muted">{{ desc }}</span>
        </span>
        <i-icon icon="chevron-right" class="size-5 shrink-0 text-ink-faint" aria-hidden="true" />
    </router-link>
</template>

<script setup>
defineOptions({ name: 'ISettingEntry' })

defineProps({
    /** Route location of the page. */
    to: { type: [Object, String], required: true },
    /** Translated page title. */
    title: { type: String, required: true },
    /** Translated one-line purpose of the page. */
    desc: { type: String, default: '' },
})
</script>
