<!--
  Copyright (c) 2026 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <i-drawer
        v-model="drawerOpen"
        :title="author ? t('text.authors.edit') : t('text.authors.add')"
        :width="'min(520px, 96vw)'"
        :destroy-on-close="true"
    >
        <form class="space-y-4" data-author-form @submit.prevent="save">
            <div>
                <label class="mb-1 block text-sm font-medium text-blk-950 dark:text-ink" for="author-name">
                    <span class="text-red-500">* </span>{{ t('text.authors.name') }}
                </label>
                <i-input id="author-name" v-model="form.name" data-author-name maxlength="150" />
                <p v-if="nameError" class="mt-1 text-sm text-red-600 dark:text-danger-ink" role="alert">
                    {{ t('text.authors.name_required') }}
                </p>
            </div>

            <div>
                <span class="mb-1 block text-sm font-medium text-blk-950 dark:text-ink">
                    {{ t('text.authors.photo') }}
                </span>
                <div class="flex items-center gap-3">
                    <img
                        v-if="form.avatar_url"
                        :src="form.avatar_url"
                        :alt="form.name || t('text.authors.photo')"
                        class="size-16 rounded-full border border-blk-200 object-cover"
                    />
                    <div v-else class="size-16 rounded-full border border-dashed border-blk-300 bg-blk-50 dark:bg-bg" />
                    <div class="flex flex-wrap gap-2">
                        <i-button size="sm" data-author-photo-pick @click="mediaOpen = true">
                            {{ form.avatar_url ? t('text.authors.photo_change') : t('text.authors.photo_choose') }}
                        </i-button>
                        <i-button v-if="form.avatar_url" size="sm" variant="ghost" @click="clearPhoto">
                            {{ t('text.authors.photo_remove') }}
                        </i-button>
                    </div>
                </div>
                <modal-media-center
                    :id="pickerId"
                    v-model="pickedFiles"
                    v-model:show="mediaOpen"
                    type="image"
                    :limit="1"
                    folder="Post"
                    @update:model-value="pickPhoto"
                />
            </div>

            <div>
                <label class="mb-1 block text-sm font-medium text-blk-950 dark:text-ink" for="author-bio">
                    {{ t('text.authors.bio') }}
                </label>
                <i-textarea id="author-bio" v-model="form.bio" :rows="4" />
            </div>

            <div>
                <span class="mb-1 block text-sm font-medium text-blk-950 dark:text-ink">
                    {{ t('text.authors.student_link') }}
                </span>
                <i-select
                    v-model="form.user_uuid"
                    allow-clear
                    show-search
                    :filter-option="false"
                    :loading="studentsLoading"
                    :options="studentOptions"
                    :placeholder="t('text.authors.student_search')"
                    :not-found-content="studentsLoading ? undefined : t('text.authors.student_none')"
                    class="w-full"
                    data-author-student
                    @focus="searchStudents('')"
                    @search="searchStudents"
                />
                <p class="mt-1 text-xs text-ink-faint">{{ t('text.authors.student_link_help') }}</p>
            </div>

            <div class="rounded-sm border border-blk-200 p-3">
                <div class="flex items-start gap-3">
                    <i-switch v-model="form.public_consent" data-author-consent />
                    <div class="min-w-0 flex-1">
                        <p class="m-0 text-sm font-medium text-blk-950 dark:text-ink">{{ t('text.authors.consent') }}</p>
                        <p class="m-0 mt-1 text-xs text-ink-faint">{{ t('text.authors.consent_help') }}</p>
                        <p class="m-0 mt-2 text-xs text-ink-muted" data-author-consent-date>
                            {{ t('text.authors.consent_date') }}: {{ consentDateLabel }}
                        </p>
                    </div>
                </div>
            </div>

            <div class="flex items-start gap-3">
                <i-switch v-model="form.visible" data-author-visible />
                <div class="min-w-0 flex-1">
                    <p class="m-0 text-sm font-medium text-blk-950 dark:text-ink">{{ t('text.authors.visible') }}</p>
                    <p class="m-0 mt-1 text-xs text-ink-faint">{{ t('text.authors.visible_help') }}</p>
                </div>
            </div>
        </form>

        <template #footer>
            <div class="flex flex-nowrap items-center justify-end gap-2">
                <i-button :disabled="saving" variant="default" data-author-cancel @click="drawerOpen = false">
                    {{ t('nav.b.cancel') }}
                </i-button>
                <i-button :disabled="saving" :loading="saving" variant="primary" data-author-save @click="save">
                    {{ t('nav.b.save') }}
                </i-button>
            </div>
        </template>
    </i-drawer>
</template>

<script setup>
import { computed, reactive, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { message } from '@ispa-tech/element-vue'
import { debounce } from 'lodash-es'
import { useAppRuntime } from '@/runtime'
import { createAuthor, lookupStudentAccounts, updateAuthor } from './api'

const props = defineProps({
    open: { type: Boolean, default: false },
    // The author resource to edit, or null to add one.
    author: { type: Object, default: null },
})
const emit = defineEmits(['update:open', 'saved'])

const { t } = useI18n()
const runtime = useAppRuntime?.() || {}
const pickerId = `content-author-photo-${useId()}`

const drawerOpen = computed({
    get: () => props.open,
    set: (value) => emit('update:open', value),
})

const blank = () => ({
    name: '',
    bio: '',
    avatar_upload_id: null,
    avatar_url: null,
    user_uuid: null,
    public_consent: false,
    visible: true,
})
const form = reactive(blank())
const consentAt = ref(null)
const saving = ref(false)
const nameError = ref(false)
const mediaOpen = ref(false)
const pickedFiles = ref([])
const studentOptions = ref([])
const studentsLoading = ref(false)

const consentDateLabel = computed(() => {
    if (!consentAt.value) {
        return t('text.authors.consent_none')
    }
    try {
        return runtime.formatLocalizedDateTime?.(consentAt.value) || consentAt.value
    } catch {
        return consentAt.value
    }
})

const fill = () => {
    Object.assign(form, blank())
    consentAt.value = null
    nameError.value = false
    studentOptions.value = []
    const author = props.author
    if (!author) {
        return
    }
    Object.assign(form, {
        name: author.name || '',
        bio: author.bio || '',
        avatar_upload_id: author.avatar_upload_id ?? null,
        avatar_url: author.avatar?.url || author.avatar_url || null,
        user_uuid: author.user?.uuid || null,
        public_consent: !!author.public_consent_at,
        visible: author.status !== 'hidden',
    })
    consentAt.value = author.public_consent_at || null
    if (author.user?.uuid) {
        studentOptions.value = [studentOption(author.user)]
    }
}

const studentOption = (user) => ({
    value: user.uuid,
    label: user.email ? `${user.name} (${user.email})` : user.name,
})

const searchStudents = debounce(async (q = '') => {
    studentsLoading.value = true
    try {
        const found = await lookupStudentAccounts(q)
        studentOptions.value = found.map(studentOption)
    } catch {
        studentOptions.value = []
    } finally {
        studentsLoading.value = false
    }
}, 300)

const pickPhoto = (files = []) => {
    const file = files[0]
    // "Deselect" in the media center reports an empty list: that is not a request to drop the photo.
    if (!file) {
        return
    }
    form.avatar_upload_id = file.id
    form.avatar_url = file.url || file.thumbnail_url || file.thumbnail || null
    pickedFiles.value = []
}

const clearPhoto = () => {
    form.avatar_upload_id = null
    form.avatar_url = null
}

const payload = () => ({
    name: form.name.trim(),
    bio: form.bio?.trim() || null,
    avatar_upload_id: form.avatar_upload_id,
    user_uuid: form.user_uuid || null,
    public_consent: !!form.public_consent,
    status: form.visible ? 'active' : 'hidden',
})

const save = async () => {
    if (saving.value) return
    nameError.value = !form.name.trim()
    if (nameError.value) return
    saving.value = true
    try {
        const body = payload()
        const saved = props.author?.uuid
            ? await updateAuthor(props.author.uuid, body)
            : await createAuthor(body)
        message.success(t('text.authors.saved'))
        emit('saved', saved)
        drawerOpen.value = false
    } catch (error) {
        message.error(error?.response?.data?.message || t('text.authors.save_failed'))
    } finally {
        saving.value = false
    }
}

watch(
    () => props.open,
    (value) => {
        if (value) fill()
    },
    { immediate: true }
)
</script>
