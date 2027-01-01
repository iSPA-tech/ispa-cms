<!--
  Copyright (c) 2026 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<!--
  "System logs" (Settings > Technical, Webmaster only): read the application's own log files without server access.
  The page never sends a path: it picks a file by the name the server listed. One load reads a bounded tail of the
  file; "Load older entries" reads the window before it. Level filter and text search run on the server over the
  window read, and every entry arrives already masked. Read-only: no delete, no download, no auto-refresh.
-->
<template>
    <div class="mx-auto max-w-5xl space-y-4" data-testid="system-logs-page">
        <p class="m-0 break-words text-sm text-ink-muted">{{ t('text.system_logs.page.description') }}</p>

        <div v-if="listLoading && !files.length" role="status" data-testid="sl-loading">
            <i-skeleton active :paragraph="{ rows: 6 }" />
        </div>
        <i-alert v-else-if="listError" :message="listError" data-testid="sl-list-error" show-icon variant="error">
            <template #action>
                <i-button variant="info" data-testid="sl-list-retry" size="sm" @click="refresh">{{ t('text.system_logs.retry') }}</i-button>
            </template>
        </i-alert>
        <div
            v-else-if="!files.length"
            class="rounded-md border border-border bg-surface-sunken px-3 py-2 text-sm text-ink-muted"
            data-testid="sl-no-files"
        >
            {{ t('text.system_logs.no_files') }}
        </div>
        <template v-else>
            <i-box>
                <form class="grid gap-3 md:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_minmax(0,2fr)_auto] md:items-end" @submit.prevent="reload">
                    <div class="min-w-0 space-y-1">
                        <label class="block text-xs font-medium text-ink" for="sl-file">{{ t('text.system_logs.file') }}</label>
                        <i-select
                            id="sl-file"
                            v-model="fileName"
                            :disabled="busy"
                            :options="fileOptions"
                            class="w-full"
                            data-testid="sl-file"
                            @change="reload"
                        >
                            <template #option="{ value, meta }">
                                <span class="block break-all font-medium">{{ value }}</span>
                                <span class="block whitespace-normal text-xs text-ink-muted">{{ meta }}</span>
                            </template>
                        </i-select>
                    </div>
                    <div class="min-w-0 space-y-1">
                        <label class="block text-xs font-medium text-ink" for="sl-level">{{ t('text.system_logs.level') }}</label>
                        <i-select
                            id="sl-level"
                            v-model="level"
                            :disabled="busy"
                            :options="levelOptions"
                            class="w-full"
                            data-testid="sl-level"
                            @change="reload"
                        />
                    </div>
                    <div class="min-w-0 space-y-1">
                        <label class="block text-xs font-medium text-ink" for="sl-search">{{ t('text.system_logs.search') }}</label>
                        <i-input
                            id="sl-search"
                            v-model="search"
                            :maxlength="200"
                            :placeholder="t('text.system_logs.search_placeholder')"
                            allow-clear
                            data-testid="sl-search"
                        />
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <i-button :disabled="busy" data-testid="sl-apply" native-type="submit" size="sm" variant="primary">
                            {{ t('text.system_logs.apply') }}
                        </i-button>
                        <i-button variant="info" :disabled="busy" :loading="listLoading" data-testid="sl-refresh" size="sm" @click="refresh">
                            {{ t('text.system_logs.refresh') }}
                        </i-button>
                    </div>
                </form>
                <p v-if="selectedFile" class="m-0 mt-2 break-words text-xs text-ink-muted tabular-nums" data-testid="sl-file-meta">
                    {{ fileMeta(selectedFile) }}
                </p>
                <p class="m-0 mt-1 break-words text-xs text-ink-muted">
                    {{ t('text.system_logs.search_hint') }}
                    {{ t('text.system_logs.limit_note', { bytes: formatSize(limits.bytes), lines: formatInt(limits.lines) }) }}
                </p>
            </i-box>

            <div v-if="loading && !loaded" role="status" data-testid="sl-entries-loading">
                <i-skeleton active :paragraph="{ rows: 6 }" />
            </div>
            <i-alert v-else-if="error" :message="error" data-testid="sl-error" show-icon variant="error">
                <template #action>
                    <i-button variant="info" data-testid="sl-retry" size="sm" @click="refresh">{{ t('text.system_logs.retry') }}</i-button>
                </template>
            </i-alert>
            <template v-else-if="loaded">
                <p class="m-0 break-words text-xs text-ink-muted tabular-nums" data-testid="sl-window" aria-live="polite">
                    {{
                        t('text.system_logs.window', {
                            read: formatSize(windowTo - windowFrom),
                            size: formatSize(fileSize),
                            shown: formatInt(entries.length),
                            scanned: formatInt(scanned),
                        })
                    }}
                </p>

                <div
                    v-if="!entries.length"
                    class="rounded-md border border-border bg-surface-sunken px-3 py-2 text-sm text-ink-muted"
                    data-testid="sl-empty"
                >
                    {{ t(scanned ? 'text.system_logs.no_match' : 'text.system_logs.empty_file') }}
                </div>
                <ul v-else class="m-0 list-none divide-y divide-border overflow-hidden rounded-lg border border-border bg-surface p-0" data-testid="sl-entries">
                    <li v-for="entry in entries" :key="entry.offset" class="px-3 py-2" data-testid="sl-entry">
                        <div class="mb-1 flex flex-wrap items-center gap-x-2 gap-y-1">
                            <i-tag v-if="entry.level" :color="levelColor(entry.level)" class="m-0" data-testid="sl-entry-level">
                                {{ entry.level.toUpperCase() }}
                            </i-tag>
                            <span v-if="entry.lines > 1" class="text-xs text-ink-faint tabular-nums">
                                {{ t('text.system_logs.lines', { count: formatInt(entry.lines) }) }}
                            </span>
                            <span class="ml-auto flex flex-wrap gap-1">
                                <i-button
                                    v-if="isLong(entry)"
                                    :aria-expanded="expanded.has(entry.offset)"
                                    data-testid="sl-entry-toggle"
                                    size="sm"
                                    variant="ghost"
                                    @click="toggle(entry.offset)"
                                >
                                    {{ t(expanded.has(entry.offset) ? 'text.system_logs.collapse' : 'text.system_logs.expand') }}
                                </i-button>
                                <i-button data-testid="sl-entry-copy" size="sm" variant="ghost" @click="copy(entry)">
                                    {{ t('text.system_logs.copy') }}
                                </i-button>
                            </span>
                        </div>
                        <pre
                            :ref="(el) => setTextEl(entry.offset, el)"
                            :class="expanded.has(entry.offset) ? '' : 'line-clamp-3'"
                            class="m-0 whitespace-pre-wrap wrap-anywhere bg-transparent p-0 font-mono text-xs leading-5 text-ink"
                            data-testid="sl-entry-text"
                            >{{ entry.text }}</pre
                        >
                    </li>
                </ul>

                <div class="flex flex-wrap items-center gap-2">
                    <i-button
                        v-if="hasOlder"
                        :disabled="busy"
                        :loading="loadingOlder"
                        data-testid="sl-older"
                        size="sm"
                        @click="loadOlder"
                    >
                        {{ t('text.system_logs.load_older') }}
                    </i-button>
                    <span v-else class="text-xs text-ink-muted" data-testid="sl-start">{{ t('text.system_logs.start_reached') }}</span>
                    <span v-if="olderError" class="break-words text-xs text-red-600 dark:text-danger-ink" role="alert" data-testid="sl-older-error">{{ olderError }}</span>
                </div>
            </template>
        </template>
    </div>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { message } from '@ispa-tech/element-vue'
import dayjs from 'dayjs'
import ajax from '@/ajax'

defineOptions({ name: 'SettingSystemLogs' })

const LIST_ENDPOINT = 'system/logs'
const ENTRIES_ENDPOINT = 'system/logs/entries'
/** The page shows its own messages, so the shared error toast stays quiet. */
const QUIET = { silent: true }
/** Lines of an entry shown while it is collapsed (the `line-clamp-3` class on the entry text). */
const COLLAPSED_LINES = 3

const { t } = useI18n()

const files = ref([])
const levels = ref([])
const limits = ref({ bytes: 0, lines: 0 })
const listLoading = ref(false)
const listError = ref('')

const fileName = ref('')
/** '' keeps every level. */
const level = ref('')
const search = ref('')

const entries = ref([])
/** True once a window of the chosen file has been read. */
const loaded = ref(false)
const loading = ref(false)
const loadingOlder = ref(false)
const error = ref('')
const olderError = ref('')
/** Byte range of the file covered by the entries on screen, and the file size at the last read. */
const windowFrom = ref(0)
const windowTo = ref(0)
const fileSize = ref(0)
const hasOlder = ref(false)
/** Entries read before the level filter and the search. */
const scanned = ref(0)
/** Offsets of the entries shown in full. */
const expanded = ref(new Set())
/** Offsets of the entries whose text does not fit the collapsed height at the current width. */
const overflowing = ref(new Set())
/** Entry offset -> its text element, to measure what the collapsed height cuts. */
const textEls = new Map()

const busy = computed(() => listLoading.value || loading.value || loadingOlder.value)
const selectedFile = computed(() => files.value.find((file) => file.name === fileName.value) || null)

const formatInt = (value) => Number(value || 0).toLocaleString('vi-VN')
const formatSize = (bytes) => {
    const size = Number(bytes) || 0
    if (size < 1024) return `${size} B`
    if (size < 1024 * 1024) return `${(size / 1024).toFixed(1)} KB`
    return `${(size / 1024 / 1024).toFixed(1)} MB`
}
// "07/12/2026 09:27", the day-first form with a full year the rest of the admin shows (a short "7/12/26" reads two ways).
const formatTime = (iso) => {
    const date = dayjs(iso)
    return date.isValid() ? date.format('DD/MM/YYYY HH:mm') : String(iso || '')
}
const fileMeta = (file) => t('text.system_logs.file_meta', { size: formatSize(file.size), time: formatTime(file.modified_at) })

const fileOptions = computed(() => files.value.map((file) => ({ value: file.name, label: file.name, meta: fileMeta(file) })))
const levelOptions = computed(() => [
    { value: '', label: t('text.system_logs.level_all') },
    ...levels.value.map((name) => ({ value: name, label: t('text.system_logs.level_from', { level: name.toUpperCase() }) })),
])

const levelColor = (name) => {
    if (['error', 'critical', 'alert', 'emergency'].includes(name)) return 'red'
    if (name === 'warning') return 'orange'
    if (name === 'debug') return 'default'
    return 'blue'
}

const setTextEl = (offset, el) => {
    if (el) textEls.set(offset, el)
    else textEls.delete(offset)
}
/** Find the collapsed entries that are cut; an entry shown in full keeps its "Show less" button. */
const measure = () => {
    const next = new Set([...overflowing.value].filter((offset) => expanded.value.has(offset)))
    for (const [offset, el] of textEls) {
        if (!expanded.value.has(offset) && el.scrollHeight > el.clientHeight + 1) next.add(offset)
    }
    overflowing.value = next
}
// More lines than the collapsed height holds is always cut; a shorter entry is cut only when its lines wrap (narrow screens).
const isLong = (entry) => Number(entry.lines) > COLLAPSED_LINES || overflowing.value.has(entry.offset)
const toggle = (offset) => {
    const next = new Set(expanded.value)
    if (!next.delete(offset)) next.add(offset)
    expanded.value = next
}

const failure = (err) =>
    String(err?.response?.data?.error_code || err?.response?.data?.errorCode || '') === 'LOG_FILE_NOT_FOUND'
        ? t('text.system_logs.file_gone')
        : t('text.system_logs.load_failed')

const fetchWindow = async (before) => {
    const params = { file: fileName.value }
    if (before !== null) params.before = before
    if (level.value) params.level = level.value
    if (search.value.trim()) params.search = search.value.trim()
    const body = (await ajax.get(ENTRIES_ENDPOINT, { ...QUIET, params }))?.data?.data
    if (!body?.file) throw new Error('empty')
    return body
}

/** Read the end of the chosen file with the filters in the form. */
const reload = async () => {
    if (loading.value || loadingOlder.value || !fileName.value) return
    loading.value = true
    error.value = ''
    olderError.value = ''
    try {
        const body = await fetchWindow(null)
        entries.value = body.entries || []
        windowFrom.value = Number(body.from) || 0
        windowTo.value = Number(body.to) || 0
        fileSize.value = Number(body.file.size) || 0
        hasOlder.value = Boolean(body.has_older)
        scanned.value = Number(body.scanned) || 0
        expanded.value = new Set()
        loaded.value = true
    } catch (err) {
        loaded.value = false
        entries.value = []
        error.value = failure(err)
    } finally {
        loading.value = false
    }
}

/** Read the window before the oldest one on screen and put its entries below. */
const loadOlder = async () => {
    if (loading.value || loadingOlder.value || !hasOlder.value) return
    loadingOlder.value = true
    olderError.value = ''
    try {
        const body = await fetchWindow(windowFrom.value)
        const known = new Set(entries.value.map((entry) => entry.offset))
        entries.value = [...entries.value, ...(body.entries || []).filter((entry) => !known.has(entry.offset))]
        windowFrom.value = Number(body.from) || 0
        hasOlder.value = Boolean(body.has_older)
        scanned.value += Number(body.scanned) || 0
    } catch (err) {
        olderError.value = failure(err)
    } finally {
        loadingOlder.value = false
    }
}

/** Read the file list again (files rotate), then the end of the chosen file. */
const refresh = async () => {
    if (busy.value) return
    listLoading.value = true
    listError.value = ''
    try {
        const body = (await ajax.get(LIST_ENDPOINT, QUIET))?.data?.data
        if (!Array.isArray(body?.files)) throw new Error('empty')
        files.value = body.files
        levels.value = body.levels || []
        limits.value = { bytes: Number(body.limits?.bytes) || 0, lines: Number(body.limits?.lines) || 0 }
        if (!files.value.some((file) => file.name === fileName.value)) fileName.value = files.value[0]?.name || ''
    } catch {
        files.value = []
        listError.value = t('text.system_logs.load_failed')
    } finally {
        listLoading.value = false
    }
    if (!listError.value && fileName.value) await reload()
}

const copy = async (entry) => {
    try {
        await navigator.clipboard.writeText(String(entry.text || ''))
        message.success(t('text.system_logs.copied'))
    } catch {
        message.error(t('text.system_logs.copy_failed'))
    }
}

watch(entries, () => nextTick(measure), { flush: 'post' })

onMounted(() => {
    window.addEventListener('resize', measure)
    refresh()
})
onBeforeUnmount(() => window.removeEventListener('resize', measure))
</script>
