<!--
  A shortcut to one settings page ("Frequently used" on the Settings home): the icon chip of the page's group and the
  page title. The whole pill is the link (at least 44px tall) and the title wraps on a narrow screen.
-->
<template>
    <router-link
        :to="to"
        class="inline-flex min-h-11 max-w-full items-center gap-2 rounded-xl border border-border bg-surface py-1.5 pl-1.5 pr-3 text-sm font-semibold text-ink transition-colors hover:border-border-strong hover:bg-surface-hover"
    >
        <i-setting-chip :icon="icon" size="sm" />
        <span class="min-w-0 break-words">{{ title }}</span>
    </router-link>
</template>

<script setup>
import ISettingChip from '@/components/setting/i-setting-chip.vue'

defineOptions({ name: 'ISettingShortcut' })

defineProps({
    /** Route location of the page. */
    to: { type: [Object, String], required: true },
    /** Icon name of the page's group, from the shared icon map. */
    icon: { type: String, required: true },
    /** Translated page title. */
    title: { type: String, required: true },
})
</script>
