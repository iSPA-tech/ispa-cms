<!--
  Copyright (c) 2025 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <i-form-item :label="$t(setting.input_setting.title)" :name="name" :no-style="noStyle">
        <i-select
            v-model="innerValue"
            :options="translatedOptions"
            :placeholder="`${$t(setting.input_setting?.title || 'validation.attributes.content')} ${
                setting?.language?.name || ''
            }`"
            class="w-full"
            :disabled="disabled"
            :mode="setting.input_setting?.multiple === true ? 'multiple' : 'default'"
        />
    </i-form-item>
</template>

<script>
import { computed, defineComponent, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'

export default defineComponent({
    name: 'FieldSelect',
    props: {
        modelValue: { type: [String, Number, Boolean, Object, Array], default: null },
        setting: { type: Object, default: {} },
        name: { type: [String, Array], default: '' },
        options: { type: Array, default: () => [] },
        noStyle: { type: Boolean, default: false },
        disabled: { type: Boolean, default: false },
    },
    emits: ['update:modelValue', 'change'],
    setup(props, { emit }) {
        const { t, te } = useI18n()
        const innerValue = ref(props.modelValue)

        // A label that is a translation key renders translated; literal labels such as "SMTP" stay as they are.
        const translatedOptions = computed(() =>
            (props.options || []).map((option) =>
                option && typeof option.label === 'string' && te(option.label) ? { ...option, label: t(option.label) } : option
            )
        )

        watch(
            () => props.modelValue,
            (value) => {
                innerValue.value = value
            },
            { immediate: true, deep: true }
        )

        watch(innerValue, (value) => {
            emit('update:modelValue', value)
            emit('change', value)
        })

        return {
            innerValue,
            translatedOptions,
        }
    },
})
</script>
