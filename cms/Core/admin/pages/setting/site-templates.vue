<template>
    <div class="mx-auto max-w-6xl space-y-5" data-testid="site-templates-page">
        <header class="space-y-1">
            <h2 class="m-0 text-xl font-semibold">{{ $t('setting.site_templates.title') }}</h2>
            <p class="m-0 text-sm text-ink-muted">{{ $t('setting.site_templates.intro') }}</p>
        </header>

        <p v-if="!allowed" class="m-0" aria-hidden="true" />
        <p v-else-if="loading && !library" class="m-0 text-sm text-ink-muted" role="status" data-testid="templates-loading">{{ $t('setting.site_templates.loading') }}</p>
        <div v-else-if="loadFailed" class="space-y-2" data-testid="templates-load-failed">
            <i-alert variant="error" show-icon :message="$t('setting.site_templates.load_failed')" />
            <i-button variant="info" size="base" @click="load">{{ $t('setting.site_templates.retry') }}</i-button>
        </div>
        <i-alert v-else-if="library && !library.supported" variant="info" show-icon :message="$t('setting.site_templates.unsupported')" data-testid="templates-unsupported" />

        <template v-else-if="library">
            <i-alert v-if="library.hub_error" variant="warning" show-icon :message="hubErrorText" data-testid="templates-hub-error" />

            <section v-if="library.mismatch" class="space-y-2 rounded-lg border border-border bg-warning-soft p-4" data-testid="templates-mismatch">
                <p class="m-0 text-sm text-warning-ink">{{ $t('setting.site_templates.mismatch') }}</p>
                <i-button size="base" variant="primary" :loading="reconciling" :disabled="reconciling" data-testid="templates-reconcile" @click="finishSwitch">
                    {{ $t('setting.site_templates.action.reconcile') }}
                </i-button>
            </section>

            <i-alert v-if="notice" variant="success" show-icon :message="notice" data-testid="templates-notice" />
            <error-note :error="actionError" data-testid="templates-error" />

            <section v-if="done" class="space-y-3 rounded-lg border border-border bg-surface p-4" data-testid="templates-done">
                <h3 class="m-0 text-base font-semibold break-words">{{ $t('setting.site_templates.done.title', { name: done.title }) }}</h3>
                <p class="m-0 text-sm">{{ $t('setting.site_templates.ready_copy') }}</p>
                <div class="flex flex-wrap gap-2">
                    <i-button as="router-link" :to="homeEditTarget" size="base" variant="primary" data-testid="done-edit-home">{{ $t('setting.site_templates.done.edit_home') }}</i-button>
                    <i-button as="router-link" :to="{ name: 'post-create', query: { type: 'page' } }" size="base" data-testid="done-new-page">{{ $t('setting.site_templates.done.new_page') }}</i-button>
                    <i-button as="router-link" :to="{ name: 'setting-theme' }" size="base" data-testid="done-colors">{{ $t('setting.site_templates.done.colors') }}</i-button>
                </div>
            </section>

            <section v-if="kept" class="space-y-2 rounded-lg border border-border bg-surface p-4" data-testid="templates-kept">
                <h3 class="m-0 text-base font-semibold">{{ $t('setting.site_templates.back.done') }}</h3>
                <template v-if="kept.length">
                    <p class="m-0 text-sm font-medium">{{ $t('setting.site_templates.back.kept_title') }}</p>
                    <ul class="m-0 list-disc space-y-1 pl-5 text-sm">
                        <li v-for="(item, index) in kept" :key="index" data-testid="kept-item">{{ keptText(item) }}</li>
                    </ul>
                </template>
            </section>

            <section v-if="library.active" class="flex flex-col gap-3 rounded-lg border border-border bg-surface p-4 sm:flex-row sm:items-center sm:justify-between" data-testid="templates-active">
                <p class="m-0 min-w-0 text-sm break-words">
                    {{ $t('setting.site_templates.active.summary', { name: activeTitle, version: library.active.version }) }}
                </p>
                <i-button v-if="library.active.previous" size="base" :disabled="busyAction" data-testid="templates-back" @click="askBack">
                    {{ $t('setting.site_templates.action.back') }}
                </i-button>
            </section>

            <div v-for="item in runList" :key="item.uuid" data-testid="templates-run">
                <run-progress :uuid="item.uuid" :title="item.title" @ready="runReady(item)" @failed="load" @retry="retryRun(item)" @dismiss="dropRun(item)" />
            </div>

            <div class="flex flex-wrap gap-2" role="group" :aria-label="$t('setting.site_templates.filter.label')" data-testid="templates-filter">
                <button
                    v-for="key in categoryKeys"
                    :key="key"
                    type="button"
                    class="rounded-full border px-3 py-1.5 text-sm"
                    :class="key === category ? 'border-primary bg-primary-soft text-primary-ink' : 'border-border bg-surface text-ink'"
                    :aria-pressed="key === category"
                    :data-testid="'filter-' + key"
                    @click="category = key"
                >
                    {{ key === 'all' ? $t('setting.site_templates.filter.all') : $t('setting.site_templates.category.' + key) }}
                </button>
            </div>

            <p v-if="!visibleCards.length" class="m-0 text-sm text-ink-muted" data-testid="templates-empty">{{ $t('setting.site_templates.empty') }}</p>
            <div v-else class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3" data-testid="templates-grid">
                <template-card
                    v-for="card in visibleCards"
                    :key="card.name"
                    :card="card"
                    @download="download"
                    @update="update"
                    @use="openUse"
                    @preview="openPreview"
                    @remove="askRemove"
                />
            </div>
        </template>

        <use-dialog :open="useState.open" :template="useState.card" :fresh-site="Boolean(useState.card?.freshSite ?? library?.fresh_site)" @close="useState.open = false" @used="used" />
        <preview-frame :open="previewState.open" :name="previewState.card?.name || ''" :title="previewState.card?.title || ''" :pages="previewState.card?.pages || []" @close="previewState.open = false" />

        <i-modal :modelValue="confirm.open" centered :footer="false" :title="confirm.title" width="min(480px, calc(100vw - 32px))" data-testid="templates-confirm" @cancel="confirm.open = false">
            <div class="space-y-3">
                <p class="m-0 text-sm">{{ confirm.text }}</p>
                <div class="flex flex-wrap justify-end gap-2">
                    <i-button size="base" data-testid="confirm-cancel" @click="confirm.open = false">{{ $t('setting.site_templates.action.cancel') }}</i-button>
                    <i-button size="base" variant="primary" :loading="busyAction" :disabled="busyAction" data-testid="confirm-ok" @click="confirmOk">{{ confirm.ok }}</i-button>
                </div>
            </div>
        </i-modal>
    </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { isWebmaster } from '@/hooks/useCan'
import { useAppRuntime } from '@/runtime'
import { describeError, goBack, isNewerVersion, loadLibrary, pagesInLanguage, reconcile, removeTemplate, skippedMenuNames, startDownload, useTemplate } from './site-templates/api'
import ErrorNote from './site-templates/error-note.vue'
import PreviewFrame from './site-templates/preview-frame.vue'
import RunProgress from './site-templates/run-progress.vue'
import TemplateCard from './site-templates/template-card.vue'
import UseDialog from './site-templates/use-dialog.vue'

defineOptions({ name: 'SettingSiteTemplates' })

const { t, locale } = useI18n()
const { languages } = useAppRuntime()

/** Webmaster only: the API refuses everyone else and the route guard sends them away; this keeps the page empty. */
const allowed = computed(() => isWebmaster())

const library = ref(null)
const loading = ref(false)
const loadFailed = ref(false)
const category = ref('all')
const notice = ref('')
const actionError = ref(null)
const busyAction = ref(false)
const reconciling = ref(false)
const done = ref(null)
const kept = ref(null)
/** Open downloads by template name: { uuid, title, version, update }. */
const runs = reactive({})
const useState = reactive({ open: false, card: null })
const previewState = reactive({ open: false, card: null })
const confirm = reactive({ open: false, kind: '', card: null, title: '', text: '', ok: '' })
let disposed = false

const pick = (title, fallback) => {
    if (title && typeof title === 'object') return title[locale.value] || title.vi || title.en || fallback
    return title || fallback
}


const hubErrorText = computed(() =>
    library.value?.hub_error === 'MODULE_HUB_NOT_RECOGNISED'
        ? t('setting.site_templates.hub_error.site_not_recognised')
        : t('setting.site_templates.hub_error.unavailable')
)

/** One card per template: what is downloaded, plus the hub templates not downloaded yet. */
const cards = computed(() => {
    const data = library.value
    if (!data) return []
    const hub = new Map((data.hub || []).map((entry) => [entry.name, entry]))
    const list = []
    for (const entry of data.downloaded || []) {
        const latest = hub.get(entry.name)?.latest_version
        const active = data.active?.template === entry.name
        list.push({
            name: entry.name,
            title: pick(entry.title, entry.name),
            category: entry.category,
            version: entry.version,
            screenshot: entry.screenshots?.[0] || '',
            downloaded: true,
            active,
            pages: entry.pages || [],
            pageCount: (entry.pages || []).length,
            // Whether using this template counts as a fresh site; it depends on whether its content is on the site.
            freshSite: typeof entry.fresh_site === 'boolean' ? entry.fresh_site : null,
            updateVersion: active && latest && isNewerVersion(latest, entry.version) ? latest : '',
            busy: Boolean(runs[entry.name]),
        })
        hub.delete(entry.name)
    }
    for (const entry of hub.values()) {
        list.push({
            name: entry.name,
            title: pick(entry.title, entry.name),
            category: entry.category,
            version: entry.latest_version,
            screenshot: entry.screenshots?.[0] || '',
            downloaded: false,
            active: false,
            pages: [],
            pageCount: 0,
            updateVersion: '',
            busy: Boolean(runs[entry.name]),
        })
    }
    return list
})

const categoryKeys = computed(() => ['all', ...new Set(cards.value.map((card) => card.category).filter(Boolean))])
const visibleCards = computed(() => cards.value.filter((card) => category.value === 'all' || card.category === category.value))
const activeTitle = computed(() => cards.value.find((card) => card.active)?.title || library.value?.active?.template || '')
const runList = computed(() => Object.entries(runs).map(([name, run]) => ({ name, ...run })))

const homeEditTarget = computed(() => {
    const list = pagesInLanguage(done.value?.pages || [], languages.value?.data, locale.value)
    const page = list.find((item) => item.home) || list[0]
    return page ? { name: 'post-update', params: { uuid: page.uuid } } : { name: 'post-page' }
})

const keptText = (item) => {
    const kind = ['home', 'menu', 'category'].includes(item?.type) ? item.type : 'other'
    return t('setting.site_templates.back.kept_' + kind)
}

const load = async () => {
    loading.value = true
    loadFailed.value = false
    try {
        const data = await loadLibrary()
        if (disposed) return
        library.value = data
        // A download still running (for example after a reload) shows its progress again.
        for (const entry of data?.downloaded || []) {
            const run = entry.run
            if (run && ['queued', 'running'].includes(run.status) && !runs[entry.name]) {
                // A run of the template in use is an update; this survives a reload because it is derived, not stored.
                runs[entry.name] = { uuid: run.uuid, title: pick(entry.title, entry.name), version: run.version, update: data.active?.template === entry.name }
            }
        }
    } catch {
        if (!disposed) loadFailed.value = true
    } finally {
        loading.value = false
    }
}

const begin = async (card, version, update) => {
    actionError.value = null
    notice.value = ''
    try {
        const answer = await startDownload(card.name, version)
        if (answer?.uuid) runs[card.name] = { uuid: answer.uuid, title: card.title, version, update }
    } catch (error) {
        actionError.value = describeError(error, t)
    }
}

const download = (card) => begin(card, card.version, false)
const update = (card) => begin(card, card.updateVersion, true)
const retryRun = (item) => {
    delete runs[item.name]
    begin({ name: item.name, title: item.title }, item.version, item.update)
}
const dropRun = (item) => {
    delete runs[item.name]
}

const runReady = async (item) => {
    if (item.update) {
        // An update replaces the look and the widget designs only; no page is chosen or changed.
        try {
            await useTemplate(item.name, {})
            notice.value = t('setting.site_templates.done.updated')
        } catch (error) {
            actionError.value = describeError(error, t)
        }
    } else {
        notice.value = t('setting.site_templates.progress.done')
    }
    delete runs[item.name]
    await load()
}

const openUse = (card) => {
    useState.card = card
    useState.open = true
}
const openPreview = (card) => {
    previewState.card = card
    previewState.open = true
}

const used = async (answer) => {
    const card = useState.card
    useState.open = false
    kept.value = null
    const skipped = Array.isArray(answer?.skipped_menus) ? answer.skipped_menus : []
    notice.value = skipped.length ? t('setting.site_templates.use.skipped_menus', { menus: skippedMenuNames(skipped, languages.value?.data, t) }) : ''
    await load()
    done.value = { title: card.title, pages: card.pages }
}

const askBack = () => {
    const previous = library.value?.active?.previous
    // Going back from the first template returns the site to the look it had before any template.
    const none = !previous?.template || previous.version === 'none'
    const name = previous?.template
    const title = cards.value.find((card) => card.name === name)?.title || name
    Object.assign(confirm, {
        open: true,
        kind: 'back',
        card: null,
        title: none ? t('setting.site_templates.back.title_none') : t('setting.site_templates.back.title', { name: title }),
        text: none ? t('setting.site_templates.back.text_none') : t('setting.site_templates.back.text'),
        ok: t('setting.site_templates.action.back'),
    })
}
const askRemove = (card) => {
    Object.assign(confirm, {
        open: true,
        kind: 'remove',
        card,
        title: t('setting.site_templates.remove.title', { name: card.title }),
        text: t('setting.site_templates.remove.text'),
        ok: t('setting.site_templates.action.remove'),
    })
}

const confirmOk = async () => {
    if (busyAction.value) return
    busyAction.value = true
    actionError.value = null
    notice.value = ''
    try {
        if (confirm.kind === 'back') {
            const answer = await goBack()
            done.value = null
            kept.value = Array.isArray(answer?.kept) ? answer.kept : []
        } else if (confirm.kind === 'remove') {
            await removeTemplate(confirm.card.name)
            notice.value = t('setting.site_templates.remove.done')
        }
        confirm.open = false
        await load()
    } catch (error) {
        confirm.open = false
        actionError.value = describeError(error, t)
    } finally {
        busyAction.value = false
    }
}

const finishSwitch = async () => {
    if (reconciling.value) return
    reconciling.value = true
    actionError.value = null
    try {
        const answer = await reconcile()
        notice.value = answer?.mismatch ? '' : t('setting.site_templates.reconcile.done')
        if (answer?.mismatch) actionError.value = { text: t('setting.site_templates.reconcile.still'), layoutBusy: false }
        await load()
    } catch (error) {
        actionError.value = describeError(error, t)
    } finally {
        reconciling.value = false
    }
}

onMounted(() => {
    if (allowed.value) load()
})
onBeforeUnmount(() => {
    disposed = true
})
</script>
