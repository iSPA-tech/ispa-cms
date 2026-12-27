<!--
  Copyright (c) 2026 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <section class="space-y-2" :data-author-picker="role">
        <h4 :id="headingId" class="m-0 text-sm font-medium text-blk-950 dark:text-ink">{{ title }}</h4>

        <ol v-if="items.length" class="m-0 list-none space-y-1 p-0" :aria-labelledby="headingId">
            <li
                v-for="(item, index) in items"
                :key="uuidOf(item)"
                class="flex flex-wrap items-center gap-x-2 gap-y-1 rounded-sm border border-blk-200 bg-surface text-ink px-2 py-1"
                data-author-row
            >
                <!-- Name on its own line so a narrow sidebar never squeezes it away; the buttons wrap below. -->
                <div class="flex min-w-0 basis-full items-center gap-2">
                    <img
                        v-if="item.avatar_url"
                        :src="item.avatar_url"
                        alt=""
                        class="size-7 shrink-0 rounded-full object-cover"
                    />
                    <div class="min-w-0 flex-1">
                        <span class="block text-sm break-words" data-author-name>{{ item.name }}</span>
                        <span v-if="item.is_student" class="block text-xs text-ink-faint">
                            {{ t('text.authors.student_badge') }}
                        </span>
                    </div>
                </div>
                <button
                    type="button"
                    class="ml-auto rounded-sm p-1 text-ink-muted hover:bg-blk-100 dark:hover:bg-surface-hover focus-visible:outline-2 disabled:opacity-30"
                    :disabled="index === 0"
                    :aria-label="`${t('text.authors.move_up')}: ${item.name}`"
                    data-author-up
                    @click="move(index, -1)"
                >
                    <i-icon class="size-4" icon="arrow-up" />
                </button>
                <button
                    type="button"
                    class="rounded-sm p-1 text-ink-muted hover:bg-blk-100 dark:hover:bg-surface-hover focus-visible:outline-2 disabled:opacity-30"
                    :disabled="index === items.length - 1"
                    :aria-label="`${t('text.authors.move_down')}: ${item.name}`"
                    data-author-down
                    @click="move(index, 1)"
                >
                    <i-icon class="size-4" icon="arrow-down" />
                </button>
                <button
                    type="button"
                    class="rounded-sm p-1 text-rose-600 dark:text-danger-ink hover:bg-rose-50 dark:hover:bg-danger-soft focus-visible:outline-2"
                    :aria-label="`${t('text.authors.remove')}: ${item.name}`"
                    data-author-remove
                    @click="remove(index)"
                >
                    <i-icon class="size-4" icon="close" />
                </button>
            </li>
        </ol>
        <p v-else class="m-0 text-sm text-ink-faint" data-author-empty>{{ emptyText }}</p>

        <p class="sr-only" role="status" aria-live="polite" data-author-live>{{ liveMessage }}</p>

        <i-select
            v-model="pending"
            show-search
            allow-clear
            :filter-option="false"
            :loading="searching"
            :options="options"
            :placeholder="t('text.authors.picker_search')"
            :not-found-content="searching ? t('text.authors.picker_loading') : t('text.authors.picker_no_results')"
            class="w-full"
            data-author-search
            @focus="search('')"
            @search="search"
            @change="pick"
        />
        <p v-if="searchError" class="m-0 text-sm text-red-600 dark:text-danger-ink" role="alert" data-author-search-error>
            {{ t('text.authors.picker_load_failed') }}
            <button type="button" class="underline" @click="search(lastQuery)">
                {{ t('text.authors.retry') }}
            </button>
        </p>

        <button
            v-if="canCreate"
            type="button"
            class="text-sm text-cyan-700 dark:text-primary-ink hover:underline focus-visible:outline-2"
            data-author-add-new
            @click="drawerOpen = true"
        >
            {{ t('text.authors.add_new') }}
        </button>

        <author-drawer v-if="canCreate && drawerOpen" v-model:open="drawerOpen" @saved="created" />
    </section>
</template>

<script setup>
import { computed, ref, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import { debounce } from 'lodash-es'
import { can } from '@/mixins'
import AuthorDrawer from './author-drawer.vue'
import { lookupAuthors } from './api'
import {
    ROLE_AUTHOR,
    addItem,
    authorUuidOf,
    itemsOfRole,
    moveItem,
    removeItem,
    withRoleItems,
} from './model'

const props = defineProps({
    // Every author row of the post, both roles; this picker edits only its own role.
    modelValue: { type: Array, default: () => [] },
    role: { type: String, default: ROLE_AUTHOR },
})
const emit = defineEmits(['update:modelValue'])

const { t } = useI18n()
const headingId = `author-picker-${useId()}`

const title = computed(() =>
    props.role === ROLE_AUTHOR ? t('text.authors.picker_authors') : t('text.authors.picker_translators')
)
const emptyText = computed(() =>
    props.role === ROLE_AUTHOR
        ? t('text.authors.picker_empty_author')
        : t('text.authors.picker_empty_translator')
)
const canCreate = computed(() => can('post', 'update') || can('post', 'create'))

const items = computed(() => itemsOfRole(props.modelValue, props.role))
const uuidOf = authorUuidOf

const pending = ref(null)
const results = ref([])
const searching = ref(false)
const searchError = ref(false)
const lastQuery = ref('')
const drawerOpen = ref(false)
const liveMessage = ref('')

// Authors already chosen for this role are not offered again.
const options = computed(() =>
    results.value
        .filter((author) => !items.value.some((item) => authorUuidOf(item) === author.uuid))
        .map((author) => ({
            value: author.uuid,
            label: author.is_student ? `${author.name} (${t('text.authors.student_badge')})` : author.name,
        }))
)

const runSearch = async (q = '') => {
    lastQuery.value = q
    searching.value = true
    searchError.value = false
    try {
        results.value = await lookupAuthors(q)
    } catch {
        results.value = []
        searchError.value = true
    } finally {
        searching.value = false
    }
}
const search = debounce(runSearch, 300)

const commit = (next) => emit('update:modelValue', withRoleItems(props.modelValue, props.role, next))

const pick = (uuid) => {
    if (!uuid) return
    const author = results.value.find((entry) => entry.uuid === uuid)
    pending.value = null
    if (!author) return
    commit(addItem(items.value, author))
}

const created = (author) => {
    if (!author?.uuid) return
    commit(
        addItem(items.value, {
            uuid: author.uuid,
            name: author.name,
            avatar_url: author.avatar?.url || author.avatar_url || null,
            is_student: !!author.user,
        })
    )
}

const move = (index, delta) => {
    const next = moveItem(items.value, index, delta)
    if (next === items.value) return
    commit(next)
    liveMessage.value = t('text.authors.moved', {
        name: items.value[index].name,
        position: index + delta + 1,
    })
}

const remove = (index) => {
    const name = items.value[index].name
    commit(removeItem(items.value, index))
    liveMessage.value = t('text.authors.removed', { name })
}
</script>
