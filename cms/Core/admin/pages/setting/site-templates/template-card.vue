<template>
    <article class="flex h-full min-w-0 flex-col overflow-hidden rounded-lg border border-border bg-surface shadow-sm" :data-testid="'template-card-' + card.name">
        <div class="aspect-[4/3] w-full overflow-hidden bg-surface-sunken">
            <img v-if="card.screenshot" :src="card.screenshot" :alt="card.title" loading="lazy" class="size-full object-cover object-top" />
            <div v-else class="flex size-full items-center justify-center text-sm text-ink-muted">{{ $t('setting.site_templates.card.no_picture') }}</div>
        </div>

        <div class="flex flex-1 flex-col gap-3 p-4">
            <div class="space-y-1">
                <h3 class="m-0 text-base font-semibold break-words">{{ card.title }}</h3>
                <p class="m-0 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-ink-muted">
                    <span data-testid="card-category">{{ $t('setting.site_templates.category.' + card.category) }}</span>
                    <span v-if="card.downloaded" data-testid="card-pages">{{ $t('setting.site_templates.card.pages', { count: card.pageCount }) }}</span>
                    <span>{{ $t('setting.site_templates.card.version', { version: card.version }) }}</span>
                </p>
            </div>

            <p v-if="card.updateVersion" class="m-0 text-xs text-ink-muted" data-testid="card-update-note">
                {{ $t('setting.site_templates.update.available', { version: card.updateVersion }) }}
                {{ $t('setting.site_templates.update.note') }}
            </p>

            <div class="mt-auto flex flex-col gap-2">
                <i-button v-if="primary === 'active'" size="base" disabled block data-testid="card-primary" data-action="active">{{ $t('setting.site_templates.action.active') }}</i-button>
                <i-button v-else size="base" variant="primary" block :loading="card.busy" :disabled="card.busy" data-testid="card-primary" :data-action="primary" @click="$emit(primary, card)">
                    {{ $t('setting.site_templates.action.' + primary) }}
                </i-button>

                <div v-if="card.downloaded" class="flex flex-wrap gap-2">
                    <i-button variant="info" size="base" data-testid="card-preview" @click="$emit('preview', card)">{{ $t('setting.site_templates.action.preview') }}</i-button>
                    <i-button v-if="!card.active" size="base" variant="link" data-testid="card-remove" @click="$emit('remove', card)">{{ $t('setting.site_templates.action.remove') }}</i-button>
                </div>
            </div>
        </div>
    </article>
</template>

<script setup>
import { computed } from 'vue'

defineOptions({ name: 'SiteTemplateCard' })

/**
 * One template in the library. Exactly one primary action: download, use, update, or the inactive "in use" label.
 * Preview and delete are quieter secondary actions of a downloaded template.
 */
const props = defineProps({
    card: { type: Object, required: true },
})
defineEmits(['download', 'use', 'update', 'preview', 'remove'])

const primary = computed(() => {
    if (!props.card.downloaded) return 'download'
    if (props.card.updateVersion) return 'update'
    return props.card.active ? 'active' : 'use'
})
</script>
