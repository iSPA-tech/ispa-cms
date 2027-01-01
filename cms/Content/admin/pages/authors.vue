<!--
  Copyright (c) 2026 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <breadcrumbs
        :items="[
            { name: 'post-dashboard', title: $t('nav.a.posts'), icon: 'text-box-edit-outline' },
            { text: $t('nav.a.authors'), icon: 'account-tie' },
        ]"
    >
        <i-button size="sm" v-if="canEdit" variant="primary" data-author-add @click="openDrawer(null)">
            <template #icon><i-icon class="size-3.5" icon="plus-thick" /></template>
            <span>{{ t('text.authors.add') }}</span>
        </i-button>
    </breadcrumbs>

    <div v-if="rule('content-author.viewAny')" class="i-box space-y-3">
        <div class="flex flex-wrap items-center gap-2">
            <i-input
                v-model="filters.q"
                allow-clear
                :placeholder="t('text.authors.search_placeholder')"
                class="w-full sm:max-w-xs"
                data-authors-search
                @input="onSearchInput"
                @press-enter="reload(1)"
            />
            <i-select
                v-model="filters.status"
                :options="statusOptions"
                class="w-full sm:w-48"
                data-authors-status
                @change="reload(1)"
            />
        </div>

        <i-skeleton v-if="loading" :rows="5" active />

        <div v-else-if="loadError" class="space-y-2" role="alert" data-authors-error>
            <i-alert :message="t('text.authors.load_failed')" variant="error" show-icon />
            <i-button variant="info" size="sm" @click="reload()">{{ t('text.authors.retry') }}</i-button>
        </div>

        <p v-else-if="!rows.length" class="m-0 py-6 text-center text-sm text-ink-faint" data-authors-empty>
            {{ hasFilter ? t('text.authors.empty_search') : t('text.authors.empty') }}
        </p>

        <i-table
            v-else
            :columns="columns"
            :data-source="rows"
            row-key="uuid"
            size="small"
            :pagination="{
                pageSize: meta.per_page || 20,
                current: meta.current_page || 1,
                total: meta.total || 0,
            }"
            @change="(pagination) => reload(pagination.current)"
        >
            <template #bodyCell="{ column: col, record: row }">
                <template v-if="col.key === 'name'">
                    <div class="flex items-center gap-3">
                        <img
                            v-if="row.avatar?.url || row.avatar_url"
                            :src="row.avatar?.url || row.avatar_url"
                            alt=""
                            class="size-9 rounded-full object-cover"
                        />
                        <div class="min-w-0">
                            <button
                                v-if="canEdit"
                                type="button"
                                class="block max-w-full truncate text-left text-cyan-700 dark:text-primary-ink hover:underline"
                                @click="openDrawer(row)"
                            >
                                {{ row.name }}
                            </button>
                            <span v-else>{{ row.name }}</span>
                            <span v-if="row.user" class="block text-xs text-ink-faint">
                                {{ t('text.authors.student_badge') }}
                            </span>
                        </div>
                    </div>
                </template>
                <template v-else-if="col.key === 'posts'">{{ row.posts_count ?? 0 }}</template>
                <template v-else-if="col.key === 'status'">
                    <i-switch
                        :model-value="row.status !== 'hidden'"
                        :disabled="!canEdit || togglingUuid === row.uuid"
                        :aria-label="`${t('text.authors.visible')}: ${row.name}`"
                        @change="(_, checked) => toggleVisible(row, checked)"
                    />
                </template>
                <template v-else-if="col.key === 'action' && canEdit">
                    <i-popconfirm
                        :title="t('text.authors.delete_confirm')"
                        :ok-text="t('nav.b.delete')"
                        :cancel-text="t('nav.b.cancel')"
                        ok-type="danger"
                        @confirm="remove(row)"
                    >
                        <button
                            type="button"
                            class="rounded-sm p-1 text-rose-600 dark:text-danger-ink hover:bg-rose-50 dark:hover:bg-danger-soft"
                            :aria-label="`${t('nav.b.delete')}: ${row.name}`"
                        >
                            <i-icon class="size-4" icon="delete" />
                        </button>
                    </i-popconfirm>
                </template>
            </template>
        </i-table>
    </div>
    <no-permission-error v-else />

    <author-drawer v-model:open="drawerOpen" :author="editing" @saved="reload()" />
</template>

<script setup>
import { computed, defineComponent, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { message } from '@ispa-tech/element-vue'
import { debounce } from 'lodash-es'
import { rule } from '@/mixins'
import AuthorDrawer from '../authors/author-drawer.vue'
import { deleteAuthor, getAuthors, updateAuthor } from '../authors/api'

defineComponent({ name: 'PostAuthors' })

const { t } = useI18n()
const canEdit = computed(() => rule('content-author.update'))

const filters = reactive({ q: '', status: 'all' })
const rows = ref([])
const meta = ref({})
const loading = ref(false)
const loadError = ref(false)
const drawerOpen = ref(false)
const editing = ref(null)
const togglingUuid = ref(null)

const statusOptions = computed(() => [
    { value: 'all', label: t('text.authors.status_all') },
    { value: 'active', label: t('text.authors.status_active') },
    { value: 'hidden', label: t('text.authors.status_hidden') },
])
const columns = computed(() => [
    { key: 'name', title: t('text.authors.col_name') },
    { key: 'posts', title: t('text.authors.col_posts') },
    { key: 'status', title: t('text.authors.col_status') },
    { key: 'action', align: 'right' },
])
const hasFilter = computed(() => !!filters.q.trim() || filters.status !== 'all')

let requestSeq = 0
const reload = async (page = meta.value.current_page || 1) => {
    // Only the newest request may fill the table, so a late answer to an older search never overwrites it.
    const seq = ++requestSeq
    loading.value = true
    loadError.value = false
    try {
        const params = { page }
        if (filters.q.trim()) params.q = filters.q.trim()
        if (filters.status !== 'all') params.status = filters.status
        const result = await getAuthors(params)
        if (seq !== requestSeq) return
        rows.value = result.data
        meta.value = result.meta
    } catch {
        if (seq === requestSeq) loadError.value = true
    } finally {
        if (seq === requestSeq) loading.value = false
    }
}
const onSearchInput = debounce(() => reload(1), 400)

const openDrawer = (author) => {
    editing.value = author
    drawerOpen.value = true
}

const toggleVisible = async (row, checked) => {
    if (togglingUuid.value) return
    togglingUuid.value = row.uuid
    try {
        await updateAuthor(row.uuid, { name: row.name, status: checked ? 'active' : 'hidden' })
        row.status = checked ? 'active' : 'hidden'
    } catch (error) {
        message.error(error?.response?.data?.message || t('text.authors.save_failed'))
    } finally {
        togglingUuid.value = null
    }
}

const remove = async (row) => {
    try {
        await deleteAuthor(row.uuid)
        message.success(t('text.authors.deleted'))
        await reload()
    } catch (error) {
        message.error(error?.response?.data?.message || t('text.authors.delete_failed'))
    }
}

onMounted(() => reload(1))
</script>
