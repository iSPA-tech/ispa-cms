<!--
  Settings home: a search over every settings page, the "frequently used" shortcuts, the "set up your website"
  checklist, then the pages grouped by task. Groups, wording and permissions come from the shared registry (src/config/setting-registry.js); colours come
  from the shared setting components, never from this page.
-->
<template>
    <div class="mx-auto w-full max-w-3xl space-y-5">
        <!-- Search: filters the lists below while typing and keeps the words in the address (?q=). -->
        <div role="search" class="relative">
            <label for="setting-hub-search" class="sr-only">{{ $t('setting.hub.search_label') }}</label>
            <i-icon
                icon="magnify"
                class="pointer-events-none absolute left-3.5 top-1/2 size-5 -translate-y-1/2 text-ink-muted"
                aria-hidden="true"
            />
            <input
                id="setting-hub-search"
                v-model="query"
                type="search"
                autocomplete="off"
                enterkeyhint="search"
                :placeholder="$t('setting.hub.search_placeholder')"
                class="min-h-12 w-full text-ellipsis rounded-xl border border-border-strong bg-surface py-2.5 pl-11 pr-4 text-base text-ink shadow-xs placeholder:text-ink-faint"
                data-testid="setting-hub-search"
            />
            <p class="sr-only" aria-live="polite" data-testid="setting-hub-search-count">
                {{ searching ? $t('setting.hub.search_count', { count: matchCount }) : '' }}
            </p>
        </div>

        <!-- "Frequently used": shortcuts to the pages people open most (list in the registry); away while searching. -->
        <nav
            v-if="!searching && quickEntries.length > 0"
            :aria-label="$t('setting.hub.quick')"
            data-testid="setting-quick"
        >
            <h2 class="mb-2 text-sm font-semibold text-ink-muted">{{ $t('setting.hub.quick') }}</h2>
            <ul class="flex flex-wrap gap-2">
                <li v-for="entry in quickEntries" :key="entry.name" class="max-w-full">
                    <i-setting-shortcut :to="{ name: entry.name }" :icon="entry.icon" :title="$t(entry.text)" />
                </li>
            </ul>
        </nav>

        <!-- Kept mounted while searching (no second request); the wrapper takes no room while the box has nothing to show. -->
        <div v-if="showChecklist" v-show="!searching" class="empty:hidden">
            <setting-setup-checklist />
        </div>

        <!-- Nothing matches: say so, and offer the way back to the full list. -->
        <div v-if="searching && matchCount === 0" class="i-box" data-testid="setting-hub-empty">
            <p class="break-words text-base font-semibold text-ink">{{ $t('setting.hub.search_empty', { query: query.trim() }) }}</p>
            <p class="text-sm text-ink-muted">{{ $t('setting.hub.search_empty_hint') }}</p>
            <div>
                <i-button variant="default" size="md" class="min-h-11" @click="query = ''">
                    {{ $t('setting.hub.search_clear') }}
                </i-button>
            </div>
        </div>

        <template v-for="group in shownGroups" :key="group.key">
            <!-- A folded group (pages for the people who build the site) opens on demand, and while searching. -->
            <component
                :is="group.folded ? 'details' : 'section'"
                class="group/fold i-box !space-y-0 overflow-hidden !p-0"
                :open="group.folded && searching ? true : undefined"
                :data-testid="'setting-hub-' + group.key"
            >
                <component
                    :is="group.folded ? 'summary' : 'div'"
                    class="flex min-h-11 items-center gap-3 px-4 py-3"
                    :class="group.folded ? 'cursor-pointer select-none list-none hover:bg-surface-hover focus-visible:-outline-offset-2 [&::-webkit-details-marker]:hidden' : ''"
                >
                    <i-setting-chip :icon="group.icon" />
                    <span class="min-w-0 flex-1">
                        <h2 class="break-words text-base font-semibold text-ink">{{ $t(group.text) }}</h2>
                        <span v-if="group.hint" class="block break-words text-sm text-ink-muted">{{ $t(group.hint) }}</span>
                    </span>
                    <i-icon
                        v-if="group.folded"
                        icon="chevron-down"
                        class="size-5 shrink-0 text-ink-muted transition-transform group-open/fold:rotate-180"
                        aria-hidden="true"
                    />
                </component>
                <ul class="divide-y divide-border border-t border-border">
                    <li v-for="entry in group.entries" :key="entry.name">
                        <i-setting-entry
                            :to="{ name: entry.name }"
                            :title="$t(entry.text)"
                            :desc="entry.desc ? $t(entry.desc) : ''"
                        />
                    </li>
                </ul>
                <!-- A pointer line sits beside the list, never inside a row (links cannot nest). -->
                <p v-if="group.pointer && !searching" class="border-t border-border px-4 py-3 text-sm text-ink-muted">
                    {{ $t(group.pointer.text) }}
                    <router-link
                        :to="{ name: group.pointer.name }"
                        class="inline-flex min-h-11 items-center whitespace-nowrap font-semibold text-primary-ink hover:underline"
                    >
                        {{ $t(group.pointer.link) }}
                    </router-link>
                </p>
            </component>
        </template>
    </div>
</template>

<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { rule } from '@/mixins'
import { filterSettingGroups, quickSettingEntries, visibleSettingGroups } from '@/config/setting-registry'
import { IButton } from '@ispa-tech/element-vue'
import ISettingChip from '@/components/setting/i-setting-chip.vue'
import ISettingEntry from '@/components/setting/i-setting-entry.vue'
import ISettingShortcut from '@/components/setting/i-setting-shortcut.vue'
import SettingSetupChecklist from '@/components/setting/setting-setup-checklist.vue'

defineOptions({ name: 'SettingHub' })

const route = useRoute()
const router = useRouter()
const { t } = useI18n()

/** Words in the address (`?q=`), as text. */
const queryFromRoute = () => {
    const value = route.query?.q
    return typeof value === 'string' ? value : ''
}

const query = ref(queryFromRoute())
const searching = computed(() => query.value.trim() !== '')

const groups = computed(() => visibleSettingGroups())
const quickEntries = computed(() => quickSettingEntries(groups.value))
const shownGroups = computed(() => filterSettingGroups(groups.value, query.value, t))
const matchCount = computed(() => shownGroups.value.reduce((sum, group) => sum + group.entries.length, 0))

/** The checklist reads settings, so it shows only to people who may open them. */
const showChecklist = computed(() => rule('setting.viewAny'))

// Keep the address in step with the field (after a short pause, so typing does not navigate on every key).
let syncTimer = null
watch(query, (value) => {
    clearTimeout(syncTimer)
    syncTimer = setTimeout(() => {
        const q = value.trim()
        if (q === queryFromRoute()) return
        const { q: _dropped, ...rest } = route.query || {}
        router.replace({ query: q ? { ...rest, q } : rest })
    }, 250)
})
// Back / forward, or a link that carries `?q=`, fills the field.
watch(queryFromRoute, (value) => {
    if (value !== query.value.trim()) query.value = value
})
onBeforeUnmount(() => clearTimeout(syncTimer))
</script>

