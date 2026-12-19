<!--
  Copyright (c) 2025 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <i-popover
        v-model="popoverState"
        placement="bottom"
        :title="t('text.editor.link.set_link')"
        trigger="click"
    >
        <template #content>
            <i-form :model="innerValue" class="max-w-sm" layout="horizontal" @finish="submitForm">
                <i-form-item
                    :label="t('text.menu-url')"
                    :rules="[
                        {
                            required: true,
                            message: t('validation.required', { a: t('text.menu-url') }),
                            trigger: 'blur',
                        },
                    ]"
                    class="mb-2!"
                    name="href"
                >
                    <i-input
                        v-model="innerValue.href"
                        :placeholder="t('text.menu-url')"
                        type="text"
                    />
                </i-form-item>
                <i-form-item class="mb-2!" name="target">
                    <i-radio-group v-model="innerValue.target">
                        <i-radio value="_blank">{{ t('enum.click_blank') }}</i-radio>
                        <i-radio value="_self">{{ t('enum.click_self') }}</i-radio>
                    </i-radio-group>
                </i-form-item>
                <i-form-item class="mb-2!" :label="t('text.editor.link.rel_label')" name="rel">
                    <i-input
                        v-model="innerValue.rel"
                        :placeholder="t('text.editor.link.rel_placeholder')"
                        type="text"
                    />
                </i-form-item>
                <i-form-item class="mb-0!">
                    <div class="flex items-center">
                        <div class="flex-1">
                            <i-button size="base" variant="default" @click="() => clearLink()">
                                {{ t('nav.b.delete') }}
                            </i-button>
                        </div>
                        <i-button size="base"
                            :disabled="linkSubmitting"
                            :loading="linkSubmitting"
                            native-type="submit"
                            variant="primary"
                        >
                            {{ t('nav.b.save') }}
                        </i-button>
                    </div>
                </i-form-item>
            </i-form>
        </template>

        <button
            type="button"
            :class="
                classNames(
                    isActive('link') ? 'bg-cyan-600 text-white' : '',
                    'hover:bg-gray-200 hover:text-gray-900 text-gray-600 text-center text-base rounded-sm',
                    'w-6 h-6 inline-flex items-center justify-center'
                )
            "
        >
            <i-icon icon="link" class="size-4" />
        </button>
    </i-popover>
</template>

<script setup>
import { defineComponent, ref, watch } from 'vue'
import { classNames } from '@/mixins'
import { useI18n } from 'vue-i18n'

defineComponent({
    name: 'TipTapLink',
})

const { t } = useI18n()

const { modelValue, editor, toolbar, isActive } = defineProps({
    modelValue: {
        type: Object,
        default: () => ({
            isIncludeHeader: false,
        }),
    },
    editor: {
        type: Object,
    },
    toolbar: {
        type: Object,
    },
    isActive: {
        type: Function,
    },
})

const emit = defineEmits(['update:modelValue'])

const defaultValue = {
    href: '',
    target: '_blank',
    className: '',
    id: '',
    rel: 'noopener noreferrer nofollow',
    title: '',
}

const innerValue = ref(defaultValue)
const linkSubmitting = ref(false)

//  Popover state
const popoverState = ref(false)
// The popover opens and closes itself on a click of its trigger. A click handler on the trigger that sets the
// open state too toggled it twice: a real click runs Vue's update between the two listeners, so the popover saw
// itself open and closed it again (on one site, 2026-12-19: no toolbar popover could be opened).
const clearLink = () => {
    popoverState.value = false

    editor.chain().focus().unsetLink().run()
}

const submitForm = () => {
    if (linkSubmitting.value) {
        return
    }

    linkSubmitting.value = true
    popoverState.value = false

    editor.chain().focus().setLink(innerValue.value).run()
    linkSubmitting.value = false
    //  Add title into this link
    // editor.getAttributes('link').title = innerValue.value.title
}

// const getCurrentSelectedString = () => {
//     if (editor.state.selection) {
//         const { from, to } = editor.state.selection
//         const stringSelected = editor.getHTML()
//         //  Remove tag
//         const newString = stringSelected.replace(/<[^>]*>/g, '')
//
//         //  Remove a
//         return newString.toString().substring(from - 1, to)
//     }
//
//     return ''
// }

watch(
    () => editor.getAttributes('link'),
    (value) => {
        innerValue.value = { ...defaultValue, ...value }
    }
)

// onMounted(() => {
//     innerValue.value = { ...innerValue.value, title: getCurrentSelectedString() }
// })
</script>
