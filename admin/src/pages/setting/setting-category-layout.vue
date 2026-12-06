<!--
  Frame of a settings page: one top bar (back to the Settings home, then the pages of the same group as a tab row),
  the page itself below at full width. The group and its pages come from the shared registry
  (src/config/setting-registry.js), found by the current route name; the group name, the page name and its one-line
  purpose are in the breadcrumb (setting.vue).
-->
<template>
    <!-- overflow-clip keeps the rounded corners without becoming a scroll container (pages use sticky bars). -->
    <div class="i-box !p-0 !space-y-0 overflow-clip" data-testid="setting-wide">
        <nav
            :aria-label="$t(group.text)"
            class="flex flex-col border-b border-border px-2 sm:flex-row sm:items-center sm:gap-x-3 sm:px-4"
            data-testid="setting-tabs-bar"
        >
            <router-link
                :to="{ name: 'setting-hub' }"
                class="inline-flex min-h-11 shrink-0 items-center gap-1.5 self-start whitespace-nowrap px-1 text-sm text-ink-muted transition-colors hover:text-ink sm:self-auto"
            >
                <i-icon icon="arrow-left" class="size-4" aria-hidden="true" />
                {{ $t('setting.back_to_settings') }}
            </router-link>
            <span v-if="visibleItems.length" class="hidden text-border-strong sm:inline" aria-hidden="true">|</span>
            <!-- One row that scrolls sideways: a long group never wraps or pushes the page down. -->
            <div
                v-if="visibleItems.length"
                ref="tabRow"
                class="flex min-w-0 flex-1 gap-1 overflow-x-auto py-1.5 [scrollbar-width:thin]"
                data-testid="setting-tabs"
            >
                <router-link
                    v-for="item in visibleItems"
                    :key="item.name"
                    :to="{ name: item.name }"
                    :aria-current="route.name === item.name ? 'page' : undefined"
                    class="inline-flex min-h-11 shrink-0 items-center whitespace-nowrap rounded-lg px-3 py-1.5 text-sm transition-colors"
                    :class="route.name === item.name ? activeClass : idleClass"
                >
                    {{ $t(item.text) }}
                </router-link>
            </div>
        </nav>
        <div class="min-h-[480px] min-w-0 p-4 md:p-5">
            <router-view />
        </div>
    </div>
</template>

<script setup>
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { isSettingEntryVisible, settingGroupForRoute } from '@/config/setting-registry'

defineOptions({ name: 'SettingCategoryLayout' })

const route = useRoute()

// The page being read: brand-50 ground with brand-800 text (the lighter brand ink on the dark surface).
const activeClass = 'bg-primary-soft font-semibold text-brand-800 dark:text-primary-ink'
const idleClass = 'text-ink-muted hover:bg-surface-hover hover:text-ink'

/** Group of the current page: by route name, else by the older category of the route (meta or URL). */
const group = computed(() => settingGroupForRoute(route))
/** Pages of the group the signed-in person may open. */
const visibleItems = computed(() => group.value.entries.filter(isSettingEntryVisible))

/** Keep the open page's tab in view when the row is wider than the screen. */
const tabRow = ref(null)
const showCurrentTab = () =>
    nextTick(() => {
        const row = tabRow.value
        const current = row?.querySelector('[aria-current="page"]')
        if (!current) return
        // Scroll the row only (never the page): centre the tab inside it.
        row.scrollLeft = current.offsetLeft - row.offsetLeft - (row.clientWidth - current.offsetWidth) / 2
    })
onMounted(showCurrentTab)
watch(() => route.name, showCurrentTab)
</script>
