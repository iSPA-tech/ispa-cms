<!--
  Copyright (c) 2026 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <i-modal v-model="modalOpen" :title="t('text.authors.bulk_title')" :destroy-on-close="true">
        <div class="space-y-4" data-bulk-authors>
            <p class="m-0 text-sm text-ink-muted">
                {{ t('text.authors.bulk_selected', { count: postUuids.length }) }}
            </p>

            <fieldset class="m-0 border-0 p-0">
                <legend class="mb-1 text-sm font-medium text-blk-950 dark:text-ink">{{ t('text.authors.bulk_role') }}</legend>
                <div class="flex flex-wrap gap-4 text-sm">
                    <label class="inline-flex items-center gap-2">
                        <input v-model="role" type="radio" value="author" data-bulk-role="author" />
                        {{ t('text.authors.role_author') }}
                    </label>
                    <label class="inline-flex items-center gap-2">
                        <input v-model="role" type="radio" value="translator" data-bulk-role="translator" />
                        {{ t('text.authors.role_translator') }}
                    </label>
                </div>
            </fieldset>

            <author-picker v-model="chosen" :role="role" />
            <p v-if="pickError" class="m-0 text-sm text-red-600 dark:text-danger-ink" role="alert">
                {{ t('text.authors.bulk_pick_required') }}
            </p>

            <fieldset class="m-0 border-0 p-0">
                <legend class="mb-1 text-sm font-medium text-blk-950 dark:text-ink">{{ t('text.authors.bulk_mode') }}</legend>
                <div class="space-y-1 text-sm">
                    <label class="flex items-center gap-2">
                        <input v-model="mode" type="radio" value="add" data-bulk-mode="add" />
                        {{ t('text.authors.mode_add') }}
                    </label>
                    <label class="flex items-center gap-2">
                        <input v-model="mode" type="radio" value="replace" data-bulk-mode="replace" />
                        {{ t('text.authors.mode_replace') }}
                    </label>
                </div>
                <p v-if="mode === 'replace'" class="m-0 mt-1 text-xs text-amber-700 dark:text-warning-ink" data-bulk-replace-warning>
                    {{ t('text.authors.mode_replace_warning') }}
                </p>
            </fieldset>
        </div>

        <template #footer>
            <div class="flex flex-nowrap items-center justify-end gap-2">
                <i-button :disabled="saving" variant="default" @click="modalOpen = false">
                    {{ t('nav.b.cancel') }}
                </i-button>
                <i-button
                    :disabled="saving"
                    :loading="saving"
                    variant="primary"
                    data-bulk-apply
                    @click="apply"
                >
                    {{ t('text.authors.bulk_apply') }}
                </i-button>
            </div>
        </template>
    </i-modal>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { message } from '@ispa-tech/element-vue'
import AuthorPicker from './author-picker.vue'
import { bulkAssignAuthors } from './api'
import { authorUuidOf, itemsOfRole } from './model'

const props = defineProps({
    open: { type: Boolean, default: false },
    postUuids: { type: Array, default: () => [] },
})
const emit = defineEmits(['update:open', 'done'])

const { t } = useI18n()
const modalOpen = computed({
    get: () => props.open,
    set: (value) => emit('update:open', value),
})

const role = ref('author')
const mode = ref('add')
// Picker rows (the picker edits one role at a time; the rows of a role the operator switched away from stay chosen).
const chosen = ref([])
const saving = ref(false)
const pickError = ref(false)

// Request shape: every chosen author with its own role, in the order shown.
const authorsForRequest = () =>
    ['author', 'translator'].flatMap((r) =>
        itemsOfRole(chosen.value, r).map((item) => ({ author_uuid: authorUuidOf(item), role: r }))
    )

const apply = async () => {
    if (saving.value) return
    const authors = authorsForRequest()
    pickError.value = authors.length === 0
    if (pickError.value || props.postUuids.length === 0) return
    saving.value = true
    try {
        await bulkAssignAuthors({
            post_uuids: [...props.postUuids],
            authors,
            mode: mode.value,
        })
        message.success(t('text.authors.bulk_done', { count: props.postUuids.length }))
        emit('done')
        modalOpen.value = false
    } catch (error) {
        message.error(error?.response?.data?.message || t('text.authors.bulk_failed'))
    } finally {
        saving.value = false
    }
}

watch(
    () => props.open,
    (value) => {
        if (value) {
            role.value = 'author'
            mode.value = 'add'
            chosen.value = []
            pickError.value = false
        }
    }
)
</script>
