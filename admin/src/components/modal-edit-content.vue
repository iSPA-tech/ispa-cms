<!--
  Copyright (c) 2025 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <i-button class="plain" size="xs" variant="default" @click="editContent">
        <span class="text-xs"><i-icon class="size-4" icon="edit" /></span>
        <span>{{ $t('nav.b.edit') }}</span>
    </i-button>

    <i-modal fullscreen
        v-model="visible"
        :maskClosable="false"
        class="modal-fullscreen"
        wrap-class-name="is-fullscreen"
    >
        <template #title>
            <div class="flex items-start">
                <img v-if="form.language" :src="form.language.flag_url" alt="" class="mr-2 w-6" />
                <span>{{ $t('nav.b.update') }} {{ $t('validation.attributes.content') }}</span>
                <span class="pl-2">{{ form.name }}</span>
            </div>
        </template>

        <i-spin :spinning="isLoading">
            <i-form
                id="content-edit-form"
                :model="form"
                layout="vertical"
                @finish="submitForm"
                @finish-failed="finishFailed"
            >
                <div class="grid grid-cols-1 md:grid-cols-2 md:gap-x-4">
                    <div>
                        <i-form-item
                            :label="$t('validation.attributes.title')"
                            :rules="[
                                {
                                    required: true,
                                    trigger: 'blur',
                                    message: $t('validation.required', {
                                        a: $t('validation.attributes.title'),
                                    }),
                                },
                            ]"
                            name="name"
                        >
                            <i-input
                                v-model="form.name"
                                :maxlength="255"
                                :placeholder="$t('validation.attributes.title')"
                                show-count
                            />
                        </i-form-item>

                        <i-form-item
                            :label="$t('validation.attributes.video_url')"
                            :rules="[
                                {
                                    type: 'url',
                                    message: $t('validation.url', {
                                        a: $t('validation.attributes.video_url'),
                                    }),
                                },
                            ]"
                            name="video_url"
                        >
                            <i-input
                                v-model="form.video_url"
                                :maxlength="500"
                                :placeholder="$t('validation.attributes.video_url')"
                                show-count
                                type="url"
                            >
                                <template #suffix>
                                    <i-tooltip :title="$t('text.video_url')">
                                        <span class="relative">
                                            <i-icon class="size-4" icon="help-circle-outline" />
                                        </span>
                                    </i-tooltip>
                                </template>
                            </i-input>
                        </i-form-item>

                        <i-form-item :label="$t('validation.attributes.description')" name="description">
                            <i-textarea
                                v-model="form.description"
                                :maxlength="500"
                                :placeholder="$t('validation.attributes.description')"
                                :rows="5"
                                show-count
                            />
                        </i-form-item>
                    </div>

                    <div>
                        <media-selection
                            v-model="form.audios"
                            :limit="1"
                            folder="Content"
                            type="audio"
                        />

                        <i-form-item :label="$t('validation.attributes.status')" class="mt-3!" name="status">
                            <i-select
                                v-model="form.status"
                                :options="statusOptions"
                                :placeholder="$t('text.select')"
                                class="w-full"
                            >
                            </i-select>
                        </i-form-item>

                        <div v-if="rule('content.confirm')" class="is_confirmed">
                            <i-form-item v-if="rule('content.confirm')" class="mt-3!" name="is_confirmed">
                                <template #label>
                                    <span class="font-semibold text-rose-800 dark:text-danger-ink">{{ $t('validation.attributes.is_confirmed', { a: $t('nav.a.contents') }) }}</span>
                                </template>
                                <i-switch
                                    v-model="form.is_confirmed"
                                    :text-on="$t('text.confirm.yes')"
                                    :text-off="$t('text.confirm.no')"
                                />
                            </i-form-item>
                        </div>
                    </div>
                </div>

                <div class="pt-4">
                    <i-contents
                        v-model="form.content"
                        :plugins="['text', 'image', 'video']"
                        :target-id="form.id"
                        category="content"
                        no-label
                        target="Content"
                    ></i-contents>
                </div>
            </i-form>
        </i-spin>

        <template #footer>
            <div class="flex flex-nowrap items-center justify-end gap-2">
                <i-button size="base" :icon="h(IIcon, { icon: 'ban', class: 'size-4' })" @click="visible = false">
                    {{ $t('nav.b.cancel') }}
                </i-button>

                <i-button size="base"
                    :icon="h(IIcon, { icon: 'content-save-outline', class: 'size-4' })"
                    :loading="btnState || isLoading"
                    :disabled="btnState || isLoading"
                    danger
                    form="content-edit-form"
                    native-type="submit"
                    variant="primary"
                >
                    {{ $t('nav.b.save') }}
                </i-button>
            </div>
        </template>
    </i-modal>
</template>

<script setup>
import { IIcon } from '@ispa-tech/element-vue'
import { computed, defineComponent, h, onMounted, ref } from 'vue'
import { isEmpty } from 'lodash-es'
import { getContent, storeContent, updateContent } from '@/libs'
import { finishFailed, iAlert, objectAssignOnlyByKeyHasValue, rule } from '@/mixins'
import { useEnumerates } from '@/hooks'
import { personContentStatuses } from '@/utils/content-status'
import { useI18n } from 'vue-i18n'

const { t } = useI18n()
const props = defineProps({
    uuid: { type: String, default: null },
})
const emit = defineEmits(['finish', 'update:visible'])
defineComponent({
    name: 'ModalEditContent',
})

//  Always get Enumerate status
const { data: statuses } = useEnumerates()
/** Status the record had when it was loaded: a status the system set stays listed only while the record is in it. */
const loadedStatus = ref(null)
/** Statuses a person may pick: the translation pipeline's own statuses are not offered (the server refuses them). */
const statusOptions = computed(() =>
    personContentStatuses(statuses.value, loadedStatus.value).map((s) => ({ value: s.enum_key, label: `${s.name} (${s.enum_key})` })),
)
const visible = ref(false)
const isLoading = ref(false)
const formDefault = () => {
    return {
        id: 0,
        uuid: null,
        name: null,
        target_id: 0,
        target_type: null,
        language_id: 1,
        description: null,
        content: [{ type: 'text', value: null }],
        custom: {
            name: 'pending',
            description: 'pending',
            content: 'pending',
        },
        status: 'status_draft',
    }
}
const form = ref({})
const editContent = async () => {
    if (isEmpty(props.uuid)) return

    visible.value = true
    isLoading.value = true
    getContent(props.uuid, true)
        .then((res) => {
            if (isEmpty(res)) return

            form.value = objectAssignOnlyByKeyHasValue(formDefault(), res)
            loadedStatus.value = form.value.status ?? null
        })
        .catch((err) => {
            iAlert(err, true)
        })
        .finally(() => {
            isLoading.value = false
        })
}
//  Submit button loading state
const btnState = ref(false)
//  Submit form
const submitForm = (data) => {
    const value = objectAssignOnlyByKeyHasValue(form.value, data)

    if (btnState.value) {
        return
    }
    btnState.value = true
    const called = value.id > 0 ? updateContent(value.uuid, value) : storeContent(value)
    called
        .then((res) => {
            if (res?.status === 'success') {
                emit('finish')
            }
            if (res?.message) {
                iAlert(res)
            }
        })
        .catch((err) => {
            iAlert({ ...err, title: t('mgs.title.error') }, true)
        })
        .finally(() => {
            btnState.value = false
        })
}

onMounted(() => {
    form.value = formDefault()
})
</script>
