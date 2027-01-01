<!--
  Copyright (c) 2025 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <div class="max-w-5xl mx-auto space-y-4" data-testid="sitemap-page">
        <section class="i-box space-y-3">
            <div class="space-y-1">
                <h3 class="m-0 text-sm font-semibold">{{ t('text.sitemap.title') }}</h3>
                <p class="m-0 text-sm text-ink-muted">{{ t('text.sitemap.intro') }}</p>
            </div>
            <div v-if="data" class="flex flex-wrap gap-x-4 gap-y-2 text-sm">
                <a :href="data.sitemap_url" target="_blank" rel="noopener" class="underline" data-testid="sitemap-link">
                    {{ t('text.sitemap.view_sitemap') }}
                </a>
                <a :href="data.robots_url" target="_blank" rel="noopener" class="underline" data-testid="robots-link">
                    {{ t('text.sitemap.view_robots') }}
                </a>
            </div>
            <p v-if="data && !canUpdate" class="m-0 rounded-md bg-surface-sunken px-3 py-2 text-xs text-ink-muted" data-testid="sitemap-read-only">
                {{ t('text.sitemap.read_only') }}
            </p>
        </section>

        <i-skeleton v-if="loading && !data" active :paragraph="{ rows: 4 }" data-testid="sitemap-loading" />
        <i-alert v-else-if="loadError" variant="error" show-icon :message="loadError" data-testid="sitemap-load-error">
            <template #action>
                <i-button size="sm" variant="info" @click="load">{{ t('text.sitemap.retry') }}</i-button>
            </template>
        </i-alert>

        <template v-if="data">
            <!-- Groups -->
            <section class="i-box space-y-3">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0 space-y-1">
                        <h3 class="m-0 text-sm font-semibold">{{ t('text.sitemap.groups_title') }}</h3>
                        <p class="m-0 text-sm text-ink-muted">{{ t('text.sitemap.groups_intro') }}</p>
                    </div>
                    <i-button v-if="canUpdate && data.sources.length" variant="primary" :disabled="!!busy" data-testid="sitemap-add-group" @click="openGroup(null)">
                        {{ t('text.sitemap.add_group') }}
                    </i-button>
                </div>

                <p v-if="!data.groups.length" class="m-0 rounded-md bg-surface-sunken px-4 py-6 text-center text-sm text-ink-muted" data-testid="sitemap-groups-empty">
                    {{ t('text.sitemap.empty_groups') }}
                </p>
                <ul v-else class="m-0 list-none space-y-3 p-0">
                    <li
                        v-for="group in data.groups"
                        :key="group.uuid"
                        class="space-y-2 rounded-md border border-solid border-border p-3"
                        :data-testid="`sitemap-group-${group.uuid}`"
                    >
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div class="min-w-0 space-y-1">
                                <div class="break-words text-sm font-medium">{{ group.label }}</div>
                                <div class="text-xs text-ink-muted">
                                    {{ t('text.sitemap.links_count', { count: group.url_count || 0 }) }}
                                    ·
                                    {{ group.last_built_at ? t('text.sitemap.built_at', { time: fromNow(group.last_built_at) }) : t('text.sitemap.never_built') }}
                                </div>
                            </div>
                            <label v-if="canUpdate" class="flex items-center gap-2 text-xs">
                                <i-switch
                                    size="small"
                                    :modelValue="!!group.enabled && group.source_available"
                                    :disabled="!!busy || !group.source_available"
                                    :loading="busy === `toggle:${group.uuid}`"
                                    :data-testid="`sitemap-toggle-${group.uuid}`"
                                    @change="(_, value) => toggle(group, value)"
                                />
                                <span>{{ t('text.sitemap.enabled_label') }}</span>
                            </label>
                            <span v-else class="text-xs" :data-testid="`sitemap-state-${group.uuid}`">
                                {{ t('text.sitemap.enabled_label') }}:
                                {{ t(group.enabled && group.source_available ? 'text.acc.enabled' : 'text.acc.disabled') }}
                            </span>
                        </div>

                        <div class="flex flex-wrap items-center gap-2" data-testid="sitemap-group-status">
                            <!-- A source the site switched off is not an error: the group is simply not used here. -->
                            <i-tag v-if="!group.source_available" class="m-0">{{ t('text.sitemap.status_unavailable') }}</i-tag>
                            <i-tag v-else-if="group.last_error" color="red" class="m-0">{{ t('text.sitemap.status_error') }}</i-tag>
                            <i-tag v-else-if="group.pending" color="orange" class="m-0">{{ t('text.sitemap.status_pending') }}</i-tag>
                            <i-tag v-else color="green" class="m-0">{{ t('text.sitemap.status_ok') }}</i-tag>
                            <span v-if="group.source_available && group.last_error" class="min-w-0 break-words text-xs text-danger-ink">{{ group.last_error }}</span>
                        </div>
                        <p v-if="!group.source_available" class="m-0 text-xs text-ink-muted" data-testid="sitemap-source-missing">
                            {{ t('text.sitemap.source_missing') }}
                        </p>

                        <div v-if="group.files && group.files.length" class="flex flex-wrap gap-x-3 gap-y-1 text-xs">
                            <a v-for="(file, index) in group.files" :key="file" :href="file" target="_blank" rel="noopener" class="underline">
                                {{ t('text.sitemap.file_link', { n: index + 1 }) }}
                            </a>
                        </div>

                        <div v-if="canUpdate && (group.source_available || !group.is_auto)" class="flex flex-wrap gap-2">
                            <i-button
                                v-if="group.source_available"
                                size="sm"
                                variant="default"
                                :disabled="!!busy"
                                :loading="busy === `rebuild:${group.uuid}`"
                                :data-testid="`sitemap-rebuild-${group.uuid}`"
                                @click="rebuild(group)"
                            >
                                {{ t('text.sitemap.rebuild') }}
                            </i-button>
                            <i-button v-if="group.source_available" size="sm" variant="default" :disabled="!!busy" :data-testid="`sitemap-edit-${group.uuid}`" @click="openGroup(group)">
                                {{ t('text.sitemap.edit') }}
                            </i-button>
                            <i-popconfirm v-if="!group.is_auto" :title="t('text.sitemap.delete_confirm')" @confirm="removeGroup(group)">
                                <i-button size="sm" variant="tone-danger" :disabled="!!busy" :data-testid="`sitemap-delete-${group.uuid}`">
                                    {{ t('text.sitemap.delete') }}
                                </i-button>
                            </i-popconfirm>
                        </div>
                    </li>
                </ul>
            </section>

            <!-- Hand-added links and links kept out of the sitemap -->
            <section v-for="action in ACTIONS" :key="action" class="i-box space-y-3" :data-testid="`sitemap-${action}`">
                <div class="space-y-1">
                    <h3 class="m-0 text-sm font-semibold">{{ t(`text.sitemap.${action}_title`) }}</h3>
                    <p class="m-0 text-sm text-ink-muted">{{ t(`text.sitemap.${action}_intro`) }}</p>
                </div>
                <p v-if="!overridesOf(action).length" class="m-0 rounded-md bg-surface-sunken px-4 py-4 text-center text-sm text-ink-muted">
                    {{ t(`text.sitemap.${action}_empty`) }}
                </p>
                <ul v-else class="m-0 list-none space-y-2 p-0">
                    <li
                        v-for="item in overridesOf(action)"
                        :key="item.uuid"
                        class="flex flex-wrap items-start justify-between gap-2 rounded-md border border-solid border-border px-3 py-2"
                    >
                        <div class="min-w-0">
                            <div class="break-all text-sm">{{ item.url }}</div>
                            <div v-if="item.note" class="break-words text-xs text-ink-muted">{{ item.note }}</div>
                        </div>
                        <i-popconfirm v-if="canUpdate" :title="t('text.sitemap.remove_confirm')" @confirm="removeLink(item)">
                            <i-button size="sm" variant="tone-danger" :disabled="!!busy" :data-testid="`sitemap-remove-${item.uuid}`">
                                {{ t('text.sitemap.remove') }}
                            </i-button>
                        </i-popconfirm>
                    </li>
                </ul>
                <form v-if="canUpdate" class="space-y-2" :data-testid="`sitemap-${action}-form`" @submit.prevent="addLink(action)">
                    <div class="grid gap-2 sm:grid-cols-2">
                        <div class="space-y-1">
                            <label :for="`sitemap-${action}-url`" class="block text-sm font-medium">{{ t('text.sitemap.url') }}</label>
                            <i-input :id="`sitemap-${action}-url`" v-model="linkForms[action].url" maxlength="2000" autocomplete="off" />
                        </div>
                        <div class="space-y-1">
                            <label :for="`sitemap-${action}-note`" class="block text-sm font-medium">{{ t('text.sitemap.note') }}</label>
                            <i-input :id="`sitemap-${action}-note`" v-model="linkForms[action].note" maxlength="255" autocomplete="off" />
                        </div>
                    </div>
                    <p class="m-0 text-xs text-ink-muted">{{ t('text.sitemap.url_help') }}</p>
                    <p v-if="linkForms[action].error" class="m-0 text-xs text-danger-ink" role="alert">{{ linkForms[action].error }}</p>
                    <i-button variant="primary" native-type="submit" :disabled="!!busy" :loading="busy === `link:${action}`">
                        {{ t(`text.sitemap.${action}_add`) }}
                    </i-button>
                </form>
            </section>

            <!-- robots.txt: only a technical user needs it, so it stays folded -->
            <details class="i-box" data-testid="sitemap-advanced">
                <summary class="cursor-pointer text-sm font-semibold">{{ t('text.sitemap.advanced') }}</summary>
                <form v-if="canUpdate" class="space-y-2 pt-3" data-testid="sitemap-robots-form" @submit.prevent="saveRobotsLines">
                    <label for="sitemap-robots" class="block text-sm font-medium">{{ t('text.sitemap.robots_title') }}</label>
                    <p class="m-0 text-xs text-ink-muted">{{ t('text.sitemap.robots_help') }}</p>
                    <i-textarea id="sitemap-robots" v-model="robots" :rows="6" maxlength="5000" class="font-mono" />
                    <i-button variant="primary" native-type="submit" :disabled="!!busy" :loading="busy === 'robots'">
                        {{ t('text.sitemap.robots_save') }}
                    </i-button>
                </form>
                <div v-else class="space-y-2 pt-3">
                    <p class="m-0 text-sm font-medium">{{ t('text.sitemap.robots_title') }}</p>
                    <p class="m-0 whitespace-pre-wrap break-all font-mono text-sm" data-testid="sitemap-robots-value">{{ robots || t('text.environment.status_not_set') }}</p>
                </div>
            </details>
        </template>

        <i-drawer
            :modelValue="groupOpen"
            :title="editing ? t('text.sitemap.edit_title') : t('text.sitemap.add_title')"
            :width="drawerWidth"
            destroy-on-close
            @close="closeGroup"
        >
            <form class="space-y-3" data-testid="sitemap-group-form" @submit.prevent="saveGroup">
                <div class="space-y-1">
                    <label for="sitemap-g-name" class="block text-sm font-medium">{{ t('text.sitemap.name') }}</label>
                    <i-input id="sitemap-g-name" v-model="form.label" maxlength="191" :placeholder="editing ? editing.label : ''" />
                    <p class="m-0 text-xs text-ink-muted">{{ t('text.sitemap.name_help') }}</p>
                </div>
                <div v-if="!editing" class="space-y-1">
                    <label for="sitemap-g-source" class="block text-sm font-medium">{{ t('text.sitemap.source') }}</label>
                    <i-select
                        id="sitemap-g-source"
                        v-model="form.source_key"
                        class="w-full"
                        :options="sourceOptions"
                        data-testid="sitemap-g-source"
                        @change="form.filters = {}"
                    />
                    <p v-if="sourceError" class="m-0 text-xs text-danger-ink" role="alert">{{ sourceError }}</p>
                </div>
                <div v-for="filter in formFilters" :key="filter.key" class="space-y-1">
                    <label :for="`sitemap-g-f-${filter.key}`" class="block text-sm font-medium">{{ filter.label }}</label>
                    <i-select
                        :id="`sitemap-g-f-${filter.key}`"
                        v-model="form.filters[filter.key]"
                        class="w-full"
                        allow-clear
                        :mode="filter.multiple ? 'multiple' : undefined"
                        :options="filter.options || []"
                        option-filter-prop="label"
                        :placeholder="t('text.sitemap.filter_all')"
                        :data-testid="`sitemap-g-f-${filter.key}`"
                    />
                </div>
                <div class="space-y-1">
                    <label for="sitemap-g-changefreq" class="block text-sm font-medium">{{ t('text.sitemap.changefreq') }}</label>
                    <i-select
                        id="sitemap-g-changefreq"
                        v-model="form.changefreq"
                        class="w-full"
                        allow-clear
                        :options="changefreqOptions"
                        :placeholder="t('text.sitemap.optional')"
                        data-testid="sitemap-g-changefreq"
                    />
                </div>
                <div class="space-y-1">
                    <label for="sitemap-g-importance" class="block text-sm font-medium">{{ t('text.sitemap.importance') }}</label>
                    <i-select
                        id="sitemap-g-importance"
                        v-model="form.importance"
                        class="w-full"
                        allow-clear
                        :options="importanceOptions"
                        :placeholder="t('text.sitemap.optional')"
                        data-testid="sitemap-g-importance"
                    />
                </div>
                <div class="space-y-1">
                    <label for="sitemap-g-refresh" class="block text-sm font-medium">{{ t('text.sitemap.refresh') }}</label>
                    <i-select id="sitemap-g-refresh" v-model="form.refresh" class="w-full" :options="refreshOptions" data-testid="sitemap-g-refresh" />
                    <p class="m-0 text-xs text-ink-muted">{{ t('text.sitemap.refresh_help') }}</p>
                </div>
                <label class="flex items-center gap-2 text-sm">
                    <i-switch v-model="form.enabled" size="small" />
                    <span>{{ t('text.sitemap.enabled_label') }}</span>
                </label>
                <div class="flex flex-wrap justify-end gap-2 pt-2">
                    <i-button variant="default" :disabled="saving" @click="closeGroup">{{ t('text.sitemap.cancel') }}</i-button>
                    <i-button variant="primary" native-type="submit" :disabled="saving" :loading="saving">{{ t('text.sitemap.save') }}</i-button>
                </div>
            </form>
        </i-drawer>
    </div>
</template>

<script setup>
/**
 * "Sitemap" (Settings > General). The list of links search engines read: groups of links per kind of content, links
 * added by hand, links kept out, and extra robots.txt lines. Reading needs `setting.viewAny` (route rule and API);
 * changing needs `setting.update` (the API refuses otherwise, and the page hides the controls).
 * The operator never types a source key, id, JSON or file path: sources and filters are choices the API lists.
 */
import { computed, defineComponent, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import dayjs from 'dayjs'
import relativeTime from 'dayjs/plugin/relativeTime'
import 'dayjs/locale/vi'
import { iAlert as notifyAlert, rule } from '@/mixins'
import {
    CHANGEFREQ_VALUES,
    PRIORITY_LEVELS,
    REFRESH_VALUES,
    addOverride,
    createGroup,
    deleteGroup,
    fetchSitemap,
    groupForm,
    groupPayload,
    isSitemapUrl,
    rebuildGroup,
    removeOverride,
    saveRobots,
    updateGroup,
} from '@/libs/sitemapApi'

dayjs.extend(relativeTime)

defineComponent({ name: 'SettingSitemap' })

const { t, locale } = useI18n()
const ACTIONS = ['include', 'exclude']
const canUpdate = computed(() => rule('setting.update'))

const data = ref(null)
const loading = ref(false)
const loadError = ref('')
/** Name of the request in flight (`rebuild:<uuid>`, `link:include`, `robots`...); empty when idle. */
const busy = ref('')
const robots = ref('')

const groupOpen = ref(false)
const editing = ref(null)
const saving = ref(false)
const sourceError = ref('')
const form = reactive(groupForm())
const linkForms = reactive({
    include: { url: '', note: '', error: '' },
    exclude: { url: '', note: '', error: '' },
})

const drawerWidth = computed(() => (typeof window !== 'undefined' && window.innerWidth < 520 ? '100%' : 480))
const fromNow = (iso) => {
    const parsed = dayjs(iso)
    return parsed.isValid() ? parsed.locale(locale.value === 'vi' ? 'vi' : 'en').fromNow() : ''
}
const overridesOf = (action) => (data.value?.overrides || []).filter((item) => item.action === action)
const sourceOptions = computed(() => (data.value?.sources || []).map((source) => ({ value: source.key, label: source.label })))
const formFilters = computed(() => (data.value?.sources || []).find((source) => source.key === form.source_key)?.filters || [])
const changefreqOptions = computed(() => CHANGEFREQ_VALUES.map((value) => ({ value, label: t(`text.sitemap.changefreq_${value}`) })))
const importanceOptions = computed(() => Object.keys(PRIORITY_LEVELS).map((value) => ({ value, label: t(`text.sitemap.importance_${value}`) })))
const refreshOptions = computed(() => REFRESH_VALUES.map((value) => ({ value, label: t(`text.sitemap.refresh_${value}`) })))

async function load() {
    if (loading.value) return
    loading.value = true
    loadError.value = ''
    try {
        const body = await fetchSitemap()
        data.value = {
            ...body,
            groups: Array.isArray(body.groups) ? body.groups : [],
            sources: Array.isArray(body.sources) ? body.sources : [],
            overrides: Array.isArray(body.overrides) ? body.overrides : [],
        }
        robots.value = body.robots_extra || ''
    } catch (e) {
        // A refusal (no permission) carries the server's own sentence; anything else gets the general one.
        loadError.value = (e?.response?.status === 403 && e.response.data?.message) || t('text.sitemap.load_failed')
    } finally {
        loading.value = false
    }
}

/**
 * Run one change: one request at a time, a toast when done, then the list is read again.
 * A failed request is reported by the shared ajax client (the server's message).
 * @returns {Promise<boolean>} True when the change was saved.
 */
async function run(name, request, doneKey) {
    if (busy.value) return false
    busy.value = name
    try {
        await request()
        notifyAlert({ message: t(doneKey) })
        busy.value = ''
        await load()
        return true
    } catch (e) {
        notifyAlert(e, true)
        busy.value = ''
        return false
    }
}

const rebuild = (group) => run(`rebuild:${group.uuid}`, () => rebuildGroup(group.uuid), 'text.sitemap.rebuilt')
const toggle = (group, enabled) => run(`toggle:${group.uuid}`, () => updateGroup(group.uuid, { enabled: !!enabled }), 'text.sitemap.saved')
const removeGroup = (group) => run(`delete:${group.uuid}`, () => deleteGroup(group.uuid), 'text.sitemap.deleted')
const removeLink = (item) => run(`remove:${item.uuid}`, () => removeOverride(item.uuid), 'text.sitemap.link_removed')
const saveRobotsLines = () => run('robots', () => saveRobots(robots.value), 'text.sitemap.robots_saved')

async function addLink(action) {
    const entry = linkForms[action]
    if (busy.value) return
    entry.error = ''
    if (!isSitemapUrl(entry.url)) {
        entry.error = t('text.sitemap.url_invalid')
        return
    }
    if (await run(`link:${action}`, () => addOverride({ url: entry.url, action, note: entry.note }), 'text.sitemap.link_added')) {
        entry.url = ''
        entry.note = ''
    }
}

function openGroup(group) {
    editing.value = group
    sourceError.value = ''
    Object.assign(form, groupForm(group))
    groupOpen.value = true
}

function closeGroup() {
    groupOpen.value = false
}

async function saveGroup() {
    if (saving.value) return
    sourceError.value = ''
    if (!editing.value && !form.source_key) {
        sourceError.value = t('text.sitemap.source_required')
        return
    }
    saving.value = true
    const target = editing.value
    const body = groupPayload(form, { creating: !target, filters: formFilters.value })
    try {
        if (target) await updateGroup(target.uuid, body)
        else await createGroup(body)
        notifyAlert({ message: t('text.sitemap.saved') })
        closeGroup()
        saving.value = false
        await load()
    } catch (e) {
        notifyAlert(e, true)
        saving.value = false
    }
}

onMounted(load)
</script>
