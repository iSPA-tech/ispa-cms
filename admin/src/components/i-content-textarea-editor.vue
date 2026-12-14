<!--
  Copyright (c) 2025 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <div class="relative">
        <div class="flex flex-col">
            <label for="" class="pb-1.5">{{ label || $t('validation.attributes.content') }}</label>
            <iframe
                :srcdoc="innerForm.value || defaultContent"
                class="border p-2 shadow-sm rounded-sm w-full h-[106px]"
            />
        </div>
        <div class="absolute z-10 top-0 right-0">
            <i-button variant="outline-cyan"
                :icon="h(IIcon, { icon: 'pencil-outline', class: 'size-4' })"
                class="text-xs"
                size="xs"
                @click="openModal"
            >
                {{ $t('nav.b.edit') }}
            </i-button>
        </div>
    </div>

    <i-modal
        :modelValue="modalState"
        :title="`${$t('nav.b.edit')} ${label || $t('validation.attributes.content')}`"
        class="w-full lg:w-3/4"
        width="75%"
        @cancel="closeModal"
    >
        <tip-tap-editor v-model="innerForm.value" :original="innerForm" />

        <template #footer>
            <div class="flex flex-nowrap items-center justify-end space-x-3 pt-4">
                <i-button size="base" @click="closeModal" :icon="h(IIcon, { icon: 'close-circle-outline', class: 'size-4' })">
                    {{ $t('nav.b.cancel') }}
                </i-button>
                <i-button size="base"
                    danger
                    :icon="h(IIcon, { icon: 'content-save-outline', class: 'size-4' })"
                    @click="submitForm"
                >
                    {{ $t('nav.b.save') }}
                </i-button>
            </div>
        </template>
    </i-modal>
</template>

<script setup>
import { IIcon } from '@ispa-tech/element-vue'
import { defineComponent, h, ref } from 'vue'
import TipTapEditor from '@/components/tiptap-editor.vue'
import { useI18n } from 'vue-i18n'

defineComponent({
    name: 'IContentTextareaEditor',
})

const { t } = useI18n()

const defaultContent = `<p style="color: #888">${t('text.form.click-button-to-edit')}</p>`

const props = defineProps({
    modelValue: {
        type: String,
        default: '',
    },
    label: {
        type: String,
        default: '',
    },
})
const emits = defineEmits(['update:modelValue', 'change'])
const modalState = ref(false)

const innerForm = ref({
    value: props.modelValue,
})

const openModal = () => {
    modalState.value = true
}

const closeModal = () => {
    modalState.value = false
}

const submitForm = () => {
    modalState.value = false
    emits('update:modelValue', innerForm.value.value)
    emits('change', innerForm.value.value)
}
</script>
