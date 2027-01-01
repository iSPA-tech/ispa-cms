<template>
    <i-drawer :modelValue="open" width="min(1100px, 100vw)" destroy-on-close data-testid="preview-drawer" @close="$emit('close')">
        <div class="space-y-4 p-1">
            <header class="space-y-1">
                <h3 class="m-0 text-lg font-semibold break-words">{{ $t('setting.site_templates.preview.title', { name: title }) }}</h3>
                <p class="m-0 text-sm text-ink-muted">{{ $t('setting.site_templates.preview.note') }}</p>
            </header>

            <p v-if="!pages.length" class="m-0 text-sm text-ink-muted" data-testid="preview-no-pages">{{ $t('setting.site_templates.preview.no_pages') }}</p>
            <template v-else>
                <nav class="space-y-1" :aria-label="$t('setting.site_templates.preview.pages')">
                    <h4 class="m-0 text-sm font-semibold">{{ $t('setting.site_templates.preview.pages') }}</h4>
                    <ul class="m-0 flex list-none flex-wrap gap-2 p-0" data-testid="preview-pages">
                        <li v-for="page in pages" :key="page.uuid" class="max-w-full">
                            <button
                                type="button"
                                class="max-w-full rounded-md border px-3 py-2 text-left text-sm break-words"
                                :class="page.uuid === pageUuid ? 'border-primary bg-primary-soft text-primary-ink' : 'border-border bg-surface text-ink'"
                                :aria-pressed="page.uuid === pageUuid"
                                :data-testid="'preview-page-' + page.uuid"
                                @click="selectPage(page.uuid)"
                            >
                                {{ page.name }}
                            </button>
                        </li>
                    </ul>
                </nav>

                <div class="flex flex-wrap items-center gap-2" role="group" :aria-label="$t('setting.site_templates.preview.devices')">
                    <button
                        v-for="item in devices"
                        :key="item.key"
                        type="button"
                        class="rounded-md border px-3 py-2 text-sm"
                        :class="item.key === device ? 'border-primary bg-primary-soft text-primary-ink' : 'border-border bg-surface text-ink'"
                        :aria-pressed="item.key === device"
                        :data-testid="'preview-device-' + item.key"
                        @click="device = item.key"
                    >
                        {{ $t('setting.site_templates.preview.' + item.key) }}
                    </button>
                    <i-button variant="info" size="base" :disabled="loading" data-testid="preview-reload" @click="mint">{{ $t('setting.site_templates.preview.reload') }}</i-button>
                </div>

                <div v-if="errorText" class="space-y-2">
                    <i-alert variant="error" show-icon :message="errorText" data-testid="preview-error" />
                    <i-button variant="info" size="base" data-testid="preview-retry" @click="mint">{{ $t('setting.site_templates.retry') }}</i-button>
                </div>
                <p v-else-if="loading" class="m-0 text-sm text-ink-muted" role="status" data-testid="preview-loading">{{ $t('setting.site_templates.preview.loading') }}</p>

                <div class="overflow-x-auto">
                    <iframe
                        v-if="url && !errorText"
                        :key="frameKey"
                        :src="url"
                        :title="$t('setting.site_templates.preview.frame_title', { page: currentName })"
                        :style="{ width: widthOf(device) }"
                        class="mx-auto block h-[70vh] min-h-[420px] max-w-full rounded-lg border border-border bg-surface"
                        sandbox="allow-scripts"
                        referrerpolicy="no-referrer"
                        data-testid="preview-iframe"
                        :data-device="device"
                    />
                </div>
            </template>
        </div>
    </i-drawer>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { errorCodeOf, errorKey, issuePreview } from './api'

defineOptions({ name: 'SiteTemplatePreviewFrame' })

/**
 * Preview of a downloaded template. A preview address works once, so the frame asks for a new one on every page
 * switch and every reload, and never sets the same address twice. Changing the screen size only resizes the frame.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    name: { type: String, default: '' },
    title: { type: String, default: '' },
    pages: { type: Array, default: () => [] },
})
defineEmits(['close'])
const { t } = useI18n()

const devices = [{ key: 'phone' }, { key: 'tablet' }, { key: 'desktop' }]
const widthOf = (key) => ({ phone: '375px', tablet: '768px', desktop: '100%' })[key]

const device = ref('desktop')
const pageUuid = ref('')
const url = ref('')
const frameKey = ref(0)
const loading = ref(false)
const errorText = ref('')
let sequence = 0

const currentName = computed(() => props.pages.find((page) => page.uuid === pageUuid.value)?.name || '')

const firstPage = () => (props.pages.find((page) => page.home) || props.pages[0])?.uuid || ''

/** Asks for a new one-time address of the current page; an older answer that arrives late is dropped. */
const mint = async () => {
    if (!props.name || !pageUuid.value) return
    const mine = ++sequence
    loading.value = true
    errorText.value = ''
    url.value = ''
    try {
        const answer = await issuePreview(props.name, pageUuid.value)
        if (mine !== sequence) return
        url.value = answer?.url || ''
        frameKey.value++
        if (!url.value) errorText.value = t('setting.site_templates.error.generic', { code: 'PREVIEW' })
    } catch (error) {
        if (mine !== sequence) return
        const code = errorCodeOf(error)
        const key = errorKey(code)
        errorText.value = key ? t(key) : t('setting.site_templates.error.generic', { code: code || '-' })
    } finally {
        if (mine === sequence) loading.value = false
    }
}

const selectPage = (uuid) => {
    pageUuid.value = uuid
    mint()
}

watch(
    () => props.open,
    (open) => {
        if (!open) {
            sequence++
            url.value = ''
            return
        }
        pageUuid.value = firstPage()
        mint()
    },
    { immediate: true }
)
</script>
