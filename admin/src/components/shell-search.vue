<!--
  Header search: typing suggests pages from the sidebar and settings pages from the settings registry (matching in
  utils/shellSearch.js). Focus stays in the field; Arrow keys move the highlight, Enter opens, Escape closes.
  Below `sm` the header has no room for a text field: the field shrinks to a round search button, and covers the
  header row while it has focus, so there is room to type on a phone.
-->
<template>
    <div
        ref="root"
        role="search"
        class="group relative w-full max-w-md max-sm:w-9 max-sm:shrink-0 max-sm:focus-within:fixed max-sm:focus-within:w-auto max-sm:focus-within:inset-x-0 max-sm:focus-within:top-0 max-sm:focus-within:z-30 max-sm:focus-within:flex max-sm:focus-within:h-12 max-sm:focus-within:max-w-none max-sm:focus-within:items-center max-sm:focus-within:bg-surface max-sm:focus-within:px-2"
        data-testid="shell-search"
        @focusout="onFocusOut"
    >
        <label for="shell-search-input" class="sr-only">{{ t('text.ui.shell.search_label') }}</label>
        <input
            id="shell-search-input"
            ref="field"
            :value="query"
            type="search"
            role="combobox"
            aria-autocomplete="list"
            aria-haspopup="listbox"
            :aria-expanded="open ? 'true' : 'false'"
            :aria-controls="open && results.options.length > 0 ? 'shell-search-list' : undefined"
            :aria-activedescendant="activeOption ? optionId(activeOption) : undefined"
            autocomplete="off"
            enterkeyhint="search"
            :placeholder="t('text.ui.shell.search')"
            class="m-0 block w-full min-w-0 text-ellipsis rounded-2xl border border-border-strong bg-surface-sunken px-3 py-0.5 text-base text-ink placeholder:text-xs placeholder:text-ink-faint max-sm:min-h-8 max-sm:cursor-pointer max-sm:text-transparent max-sm:placeholder:text-transparent max-sm:group-focus-within:min-h-10 max-sm:group-focus-within:cursor-text max-sm:group-focus-within:text-ink max-sm:group-focus-within:placeholder:text-ink-faint sm:text-sm max-sm:[&:not(:focus)::-webkit-search-cancel-button]:hidden"
            data-testid="shell-search-input"
            @input="onInput"
            @focus="onFocus"
            @keydown="onKeydown"
        />
        <!-- The search button face of the field below `sm`; the field under it takes the tap. -->
        <i-icon
            icon="magnify"
            class="pointer-events-none absolute left-1/2 top-1/2 size-5 -translate-x-1/2 -translate-y-1/2 text-ink-muted group-focus-within:hidden sm:hidden"
            aria-hidden="true"
        />
        <!-- Clicking inside the panel must not take the focus from the field (the highlight lives there). -->
        <div
            v-if="open"
            class="absolute inset-x-0 top-full z-30 mt-1 max-h-[min(70vh,30rem)] overflow-y-auto overscroll-contain rounded-xl border border-border bg-surface py-1 text-left leading-5 shadow-lg max-sm:inset-x-2"
            data-testid="shell-search-panel"
            @mousedown.prevent
        >
            <div
                v-if="results.options.length > 0"
                id="shell-search-list"
                role="listbox"
                :aria-label="t('text.ui.shell.search_label')"
            >
                <div
                    v-for="section in sections"
                    :key="section.key"
                    role="group"
                    :aria-labelledby="'shell-search-' + section.key"
                    :data-testid="'shell-search-' + section.key"
                >
                    <div
                        :id="'shell-search-' + section.key"
                        role="presentation"
                        class="px-3 pb-1 pt-2 text-xs font-semibold text-ink-muted"
                    >
                        {{ t(section.label) }}
                    </div>
                    <router-link
                        v-for="option in section.options"
                        :id="optionId(option)"
                        :key="option.id"
                        :to="option.to"
                        role="option"
                        tabindex="-1"
                        :aria-selected="activeOption === option ? 'true' : 'false'"
                        class="flex min-h-11 items-center gap-3 px-3 py-2"
                        :class="activeOption === option ? 'bg-primary-soft' : ''"
                        :data-kind="option.kind"
                        :data-name="option.name"
                        @mousemove="activeIndex = results.options.indexOf(option)"
                        @click="reset"
                    >
                        <i-setting-chip :icon="option.icon" size="sm" />
                        <span class="min-w-0 flex-1">
                            <span class="block break-words text-sm font-semibold text-ink">{{ option.title }}</span>
                            <span v-if="option.desc" class="line-clamp-2 break-words text-sm text-ink-muted">{{ option.desc }}</span>
                        </span>
                    </router-link>
                </div>
            </div>
            <!-- Nothing matches: say so, and offer the full settings list to people who may open it. -->
            <div v-else class="px-3 py-2" data-testid="shell-search-empty">
                <p class="m-0 break-words text-sm text-ink">{{ t('text.ui.shell.search_empty', { query: results.query }) }}</p>
                <router-link
                    v-if="results.hub"
                    :to="{ name: SETTING_HUB_ROUTE, query: { q: results.query } }"
                    class="inline-flex min-h-11 items-center text-sm font-semibold text-primary-ink hover:underline"
                    data-testid="shell-search-all-settings"
                    @click="reset"
                >
                    {{ t('text.ui.shell.search_all_settings') }}
                </router-link>
            </div>
        </div>
        <p class="sr-only" aria-live="polite" data-testid="shell-search-count">
            {{ open ? t('text.ui.shell.search_count', { count: results.options.length }) : '' }}
        </p>
    </div>
</template>

<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { onClickOutside } from '@vueuse/core'
import { visibleSettingGroups } from '@/config/setting-registry'
import { visibleNavLinks } from '@/utils/navVisibility'
import { searchShell, SETTING_HUB_ROUTE } from '@/utils/shellSearch'
import ISettingChip from '@/components/setting/i-setting-chip.vue'

defineOptions({ name: 'ShellSearch' })

const props = defineProps({
    /** Sidebar navigation as the sidebar renders it (active modules and the Webmaster flag already applied). */
    nav: { type: Array, default: () => [] },
})

const route = useRoute()
const router = useRouter()
const { t } = useI18n()

const root = ref(null)
const field = ref(null)
const query = ref('')
const open = ref(false)
/** Index of the highlighted suggestion in `results.options`; -1 while none is highlighted. */
const activeIndex = ref(-1)

const hasQuery = computed(() => query.value.trim() !== '')
const results = computed(() =>
    searchShell({
        query: query.value,
        navLinks: hasQuery.value ? visibleNavLinks(props.nav) : [],
        settingGroups: hasQuery.value ? visibleSettingGroups() : [],
        t,
    })
)
const sections = computed(() =>
    [
        { key: 'pages', label: 'text.ui.shell.search_pages', options: results.value.pages },
        { key: 'settings', label: 'text.ui.shell.search_settings', options: results.value.settings },
    ].filter((section) => section.options.length > 0)
)
const activeOption = computed(() => results.value.options[activeIndex.value] || null)
const optionId = (option) => `shell-search-option-${option.id}`

const close = () => {
    open.value = false
    activeIndex.value = -1
}
/** After a suggestion is opened: empty field, closed panel, focus back to the page. */
const reset = () => {
    query.value = ''
    close()
    field.value?.blur()
}
const go = (to) => {
    if (!to) return
    router.push(to)
    reset()
}

// The field is bound by hand (not v-model) so suggestions follow every keystroke of a Vietnamese input method too.
const onInput = (event) => {
    query.value = event.target.value
    activeIndex.value = -1
    open.value = hasQuery.value
}
const onFocus = () => {
    if (hasQuery.value) open.value = true
}
const onFocusOut = (event) => {
    if (!root.value?.contains(event.relatedTarget)) close()
}
const move = (step) => {
    const count = results.value.options.length
    if (count === 0) return
    activeIndex.value = activeIndex.value < 0 ? (step > 0 ? 0 : count - 1) : (activeIndex.value + step + count) % count
    nextTick(() => {
        if (activeOption.value) document.getElementById(optionId(activeOption.value))?.scrollIntoView?.({ block: 'nearest' })
    })
}
const onKeydown = (event) => {
    // Keys pressed while an input method is composing a letter belong to it.
    if (event.isComposing) return
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        if (!hasQuery.value) return
        event.preventDefault()
        if (!open.value) open.value = true
        else move(event.key === 'ArrowDown' ? 1 : -1)
    } else if (event.key === 'Enter') {
        if (!open.value) return
        event.preventDefault()
        go(activeOption.value ? activeOption.value.to : results.value.enter)
    } else if (event.key === 'Escape' && open.value) {
        // Close only; a second Escape clears the field (the browser's own behaviour for a search field).
        event.preventDefault()
        close()
    }
}

onClickOutside(root, close)
watch(() => route.fullPath, close)
</script>
