<template>
    <div v-if="error" class="space-y-1" data-testid="template-error">
        <i-alert variant="error" show-icon :message="error.text" />
        <router-link v-if="error.layoutBusy" :to="{ name: 'site-layout-placements' }" class="text-sm" data-testid="template-layout-link">
            {{ $t('setting.site_templates.use.layout_link') }}
        </router-link>
    </div>
</template>

<script setup>
defineOptions({ name: 'SiteTemplateErrorNote' })

/** One place that shows a failed template action: plain text, plus the layout editor link when a layout draft is in the way. */
defineProps({
    /** The result of `describeError`, or null. */
    error: { type: Object, default: null },
})
</script>
