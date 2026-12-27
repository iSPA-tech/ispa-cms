<!--
  Copyright (c) 2025 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <div v-if="visible" data-testid="admin-rebuild-card" :data-state="state">
        <i-alert
            :variant="state === 'failed' ? 'error' : state === 'done' ? 'success' : 'warning'"
            show-icon
            :message="$t(titleKey)"
        >
            <template #default>
                <p class="m-0 text-sm">{{ $t(descriptionKey) }}</p>
                <i-button
                    v-if="state === 'needed' || state === 'failed'"
                    size="sm"
                    class="mt-2"
                    :loading="starting"
                    :disabled="starting"
                    data-testid="admin-rebuild-start"
                    @click="start"
                >
                    {{ $t('text.modules.admin_rebuild.action') }}
                </i-button>
                <p v-if="error" class="m-0 mt-2 text-sm text-danger dark:text-danger-ink" data-testid="admin-rebuild-error">{{ error }}</p>
            </template>
        </i-alert>
    </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import ajax from '@/ajax'
import { reloadAdminBuild } from './admin-reload'

/**
 * "Rebuild admin" for a Webmaster: shown only when the last module install could not rebuild the admin (its new
 * screens are missing until it does). Starts the rebuild, follows it, and reloads the page on the new build.
 */
const props = defineProps({
    /** Replaces the page reload once the build is done (specs). */
    reload: { type: Function, default: null },
})

/** Milliseconds between state reads while a build runs. */
const POLL_MS = 5000
const OPEN = ['queued', 'running']

const { t } = useI18n()
const needed = ref(false)
const task = ref(null)
const starting = ref(false)
const error = ref('')
let timer = null
let disposed = false

/** needed | running | failed | done | idle */
const state = computed(() => {
    const status = task.value?.status
    if (OPEN.includes(status)) return 'running'
    if (status === 'succeeded' && !needed.value && followed.value) return 'done'
    if (!needed.value) return 'idle'
    return status === 'failed' && followed.value ? 'failed' : 'needed'
})

/** True once this page started or followed a build, so an old result is not reported as news. */
const followed = ref(false)

const visible = computed(() => state.value !== 'idle')
const titleKey = computed(() => `text.modules.admin_rebuild.${state.value}_title`)
const descriptionKey = computed(() => `text.modules.admin_rebuild.${state.value}_text`)

/**
 * Read the state. While a build runs it is read again every few seconds; when it ends on success the page reloads.
 */
const load = async () => {
    clearTimeout(timer)
    timer = null
    try {
        const answer = await ajax.get('utilities/modules/admin-rebuild', { silent: true })
        const data = answer.data?.data || {}
        needed.value = data.needed === true
        task.value = data.task || null
    } catch {
        // Quiet: the card simply stays as it was.
    }
    if (disposed) return
    if (OPEN.includes(task.value?.status)) {
        followed.value = true
        timer = setTimeout(load, POLL_MS)
    } else if (followed.value && task.value?.status === 'succeeded') {
        if (props.reload) props.reload()
        else reloadAdminBuild()
    }
}

/**
 * Queue the rebuild. A press during the 10-minute limit says to wait.
 */
const start = async () => {
    if (starting.value) return
    starting.value = true
    error.value = ''
    try {
        await ajax.post('utilities/modules/admin-rebuild', {}, { silent: true })
        followed.value = true
        task.value = { status: 'queued' }
        await load()
    } catch (e) {
        const status = e?.response?.status
        error.value = t(status === 429 ? 'text.modules.admin_rebuild.wait' : status === 409 ? 'text.modules.admin_rebuild.busy' : 'text.modules.admin_rebuild.start_failed')
    } finally {
        starting.value = false
    }
}

onMounted(load)
onBeforeUnmount(() => {
    disposed = true
    clearTimeout(timer)
})

defineExpose({ load })
</script>
