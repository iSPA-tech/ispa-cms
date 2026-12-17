<template>
    <i-modal
        :modelValue="open"
        centered
        :footer="false"
        :title="$t('setting.site_templates.use.title', { name: template?.title || '' })"
        width="min(560px, calc(100vw - 32px))"
        :mask-closable="!working"
        :keyboard="!working"
        :closable="!working"
        destroy-on-close
        data-testid="use-dialog"
        @cancel="close"
    >
        <div class="flex max-h-[60vh] flex-col gap-4 overflow-y-auto pr-1">
            <template v-if="freshSite">
                <p class="m-0 text-sm" data-testid="use-fresh">{{ $t('setting.site_templates.use.fresh_text') }}</p>
                <p class="m-0 text-sm font-medium">{{ $t('setting.site_templates.ready_copy') }}</p>
            </template>
            <template v-else>
                <p class="m-0 text-sm" data-testid="use-content">{{ $t('setting.site_templates.use.content_text') }}</p>

                <fieldset class="m-0 space-y-2 border-0 p-0" data-testid="use-pages">
                    <legend class="p-0 text-sm font-semibold">{{ $t('setting.site_templates.use.pages_legend') }}</legend>
                    <p class="m-0 text-xs text-ink-muted">{{ $t('setting.site_templates.use.pages_hint') }}</p>
                    <p v-if="!groups.length" class="m-0 text-sm text-ink-muted">{{ $t('setting.site_templates.use.no_pages') }}</p>
                    <p v-if="replaceMenus && hasMenuPages" class="m-0 text-xs text-ink-muted" data-testid="use-menu-pages-hint">{{ $t('setting.site_templates.use.menu_pages_hint') }}</p>
                    <div v-for="group in groups" :key="group.key" class="space-y-2" :data-testid="'use-group-' + group.key">
                        <p v-if="group.name && groups.length > 1" class="m-0 text-sm font-medium">{{ group.name }}</p>
                        <label v-for="page in group.pages" :key="page.uuid" class="flex cursor-pointer items-start gap-2 text-sm">
                            <input
                                type="checkbox"
                                class="mt-1 size-4 shrink-0"
                                :checked="isTicked(page)"
                                :disabled="byMenu(page)"
                                :data-testid="'use-page-' + page.uuid"
                                @change="toggle(page, $event.target.checked)"
                            />
                            <span class="min-w-0 break-words">
                                {{ page.name }}
                                <i-tag v-if="page.home" class="ml-1">{{ $t('setting.site_templates.use.home_tag') }}</i-tag>
                            </span>
                        </label>
                    </div>
                </fieldset>

                <label class="flex cursor-pointer items-start gap-2 text-sm">
                    <input v-model="replaceHome" type="checkbox" class="mt-1 size-4 shrink-0" data-testid="use-replace-home" />
                    <span class="min-w-0">
                        <span class="block font-medium">{{ $t('setting.site_templates.use.replace_home') }}</span>
                        <span class="block text-xs text-ink-muted">{{ $t('setting.site_templates.use.replace_home_hint') }}</span>
                    </span>
                </label>
                <label class="flex cursor-pointer items-start gap-2 text-sm">
                    <input v-model="replaceMenus" type="checkbox" class="mt-1 size-4 shrink-0" data-testid="use-replace-menus" />
                    <span class="min-w-0">
                        <span class="block font-medium">{{ $t('setting.site_templates.use.replace_menus') }}</span>
                        <span class="block text-xs text-ink-muted">{{ $t('setting.site_templates.use.replace_menus_hint') }}</span>
                    </span>
                </label>

                <p class="m-0 text-sm text-ink-muted" data-testid="use-keep-note">{{ $t('setting.site_templates.use.keep_note') }}</p>
            </template>

            <p class="m-0 text-sm text-ink-muted" data-testid="use-header-note">{{ $t('setting.site_templates.use.header_note') }}</p>

            <error-note :error="failure" data-testid="use-error" />

            <div class="flex flex-wrap justify-end gap-2">
                <i-button size="base" :disabled="working" data-testid="use-cancel" @click="close">{{ $t('setting.site_templates.action.cancel') }}</i-button>
                <i-button size="base" variant="primary" :loading="working" :disabled="working" data-testid="use-confirm" @click="confirm">
                    {{ $t('setting.site_templates.action.use') }}
                </i-button>
            </div>
        </div>
    </i-modal>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAppRuntime } from '@/runtime'
import ErrorNote from './error-note.vue'
import { describeError, pagesByLanguage, useTemplate } from './api'

defineOptions({ name: 'SiteTemplateUseDialog' })

/**
 * Confirms using a downloaded template. On a fresh site the server publishes everything, so one confirmation is
 * enough. On a site with content nothing is chosen at first: the person ticks the pages to publish, in every language,
 * and decides about the home page and the menus. Replacing the menus publishes every page the new menus link to, so
 * those pages show as ticked and cannot be unticked while that choice is on.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    template: { type: Object, default: null },
    freshSite: { type: Boolean, default: false },
})
const emit = defineEmits(['close', 'used'])
const { t } = useI18n()
const { languages } = useAppRuntime()

const chosen = ref([])
const replaceHome = ref(false)
const replaceMenus = ref(false)
const working = ref(false)
const failure = ref(null)

const groups = computed(() => pagesByLanguage(props.template?.pages || [], languages.value?.data))
const hasMenuPages = computed(() => (props.template?.pages || []).some((page) => page.in_menu))

const byMenu = (page) => replaceMenus.value && Boolean(page.in_menu)
const isTicked = (page) => byMenu(page) || chosen.value.includes(page.uuid)
const toggle = (page, on) => {
    chosen.value = on ? [...new Set([...chosen.value, page.uuid])] : chosen.value.filter((uuid) => uuid !== page.uuid)
}

watch(
    () => props.open,
    (open) => {
        if (!open) return
        chosen.value = []
        replaceHome.value = false
        replaceMenus.value = false
        failure.value = null
    },
    { immediate: true }
)

const close = () => {
    if (!working.value) emit('close')
}

const confirm = async () => {
    if (working.value || !props.template) return
    working.value = true
    failure.value = null
    try {
        const choices = props.freshSite ? {} : { pages: [...chosen.value], replace_home: replaceHome.value, replace_menus: replaceMenus.value }
        const answer = await useTemplate(props.template.name, choices)
        emit('used', answer || null)
    } catch (error) {
        failure.value = describeError(error, t)
    } finally {
        working.value = false
    }
}
</script>
