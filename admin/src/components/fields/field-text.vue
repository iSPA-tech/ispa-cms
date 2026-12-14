<!--
  Copyright (c) 2025 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <i-form-item
        :label="$t(setting.input_setting.title)"
        :name="name"
        :no-style="noStyle"
        :required="required"
    >
        <i-textarea
            v-model="innerValue"
            :placeholder="`${$t(
                setting.input_setting?.description || setting.input_setting?.title || 'validation.attributes.content'
            )} ${setting?.language?.name || ''}`"
            :rows="rows"
        >
        </i-textarea>
    </i-form-item>
</template>

<script setup>
import { ref, watch } from 'vue'

const props = defineProps({
    modelValue: { type: [String, Number, Boolean, Object, Array], default: null },
    setting: { type: Object, default: {} },
    name: { type: [String, Array], default: '' },
    noStyle: { type: Boolean, default: false },
    required: { type: Boolean, default: false },
    rows: { type: Number, default: 2 },
})
const emit = defineEmits(['update:modelValue', 'change'])

const innerValue = ref(props.modelValue)

watch(
    () => props.modelValue,
    (value) => {
        innerValue.value = value
    },
    { immediate: true, deep: true }
)

watch(
    () => innerValue.value,
    (value) => {
        emit('update:modelValue', value)
        emit('change', value)
    }
)
</script>
