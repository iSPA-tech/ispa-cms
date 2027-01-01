<!--
  Copyright (c) 2025 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <i-form-item
        :label="label"
        :name="name"
        :no-style="isEmpty(label)"
        :rules="
            required
                ? [
                      {
                          trigger: 'blur',
                          required: true,
                          message: $t('validation.required', { a: label }),
                      },
                  ]
                : undefined
        "
    >
        <i-select
            v-model="innerValue"
            :filter-option="false"
            :not-found-content="loadingState ? undefined : null"
            :options="
                widgetOptions.map((e) => {
                    return {
                        label: widgetLabel(e),
                        value: parseInt(e.id),
                    }
                })
            "
            :options-for="answered"
            :placeholder="$t('text.f.search')"
            allow-clear
            class="w-full md:min-w-[150px]"
            :show-search="searchable"
            @dropdown-visible-change="onOpenChange"
            @search="onSearch"
            @change="updateModelValue"
        />
    </i-form-item>
</template>

<script setup>
import { defineComponent, onMounted, ref, watch } from 'vue'
import { isEmpty } from 'lodash-es'
import { searchFilterWidgets } from '@/libs'
import { widgetLabel } from '@/libs/widget-names'
import { iAlert } from '@/mixins'
import { useWidgets } from '@/hooks'
import { usePickerRows } from '@/hooks/usePickerRows'

const props = defineProps({
    modelValue: {
        type: [String, Number],
        default: null,
    },
    name: {
        type: [String, Array],
        default: 'widget_id',
    },
    label: {
        default: '',
    },
    searchable: {
        type: Boolean,
        default: true,
    },
    required: {
        type: Boolean,
        default: false,
    },
    isAdmin: {
        type: Boolean,
        default: false,
    },
})
const emits = defineEmits(['update:modelValue', 'change'])
defineComponent({
    name: 'SelectInputWidget',
})

const { data: widgets } = useWidgets({
    isAdmin: props.isAdmin,
})
const innerValue = ref(props.modelValue || null)
const loadingState = ref(false)
//  Ask for widgets by text or by id; no text lists the first ones again
const fetchWidget = async (value, type = 'keywords') => {
    const keywords = String(value ?? '').trim()
    if (type !== 'id' && !keywords) return widgets.value?.data || []

    loadingState.value = true
    try {
        const result = await searchFilterWidgets(
            type === 'id'
                ? { id: Number(value), limit: 1 }
                : { keywords, limit: 50 }
        )
        return Array.isArray(result) ? result : result?.data || []
    } catch (err) {
        iAlert(err, true)
        return []
    } finally {
        loadingState.value = false
    }
}
const {
    rows: widgetOptions,
    answered,
    offerRows,
    onSearch,
    onOpenChange,
} = usePickerRows(innerValue, fetchWidget)

watch(
    () => widgets.value?.data,
    (value) => offerRows(Array.isArray(value) ? value : []),
    { immediate: true }
)
const isExistInList = (value) => {
    return (widgets.value?.data || []).some((e) => Number(e.id) === Number(value))
}

const updateModelValue = (val) => {
    innerValue.value = val
    emits('update:modelValue', val)
    emits('change', val)
}

watch(
    () => innerValue.value,
    (val) => {
        emits('update:modelValue', val)
    }
)
watch(
    () => props.modelValue,
    (val) => {
        if (val > 0 && val !== innerValue.value && !isExistInList(val)) {
            fetchWidget(val, 'id').then(offerRows)
        }
        innerValue.value = val
    }
)
</script>
