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
            :options-for="answered"
            :placeholder="$t('text.f.search')"
            allow-clear
            class="w-full md:min-w-[150px]"
            show-search
            @dropdown-visible-change="onOpenChange"
            @search="onSearch"
        >
            <i-select-option
                v-for="(trans, ind) in translates"
                :key="ind"
                :value="
                    isAdmin
                        ? trans.name.replace(`${trans.group_name}.`, `${trans.group_name[0]}.`)
                        : trans.name
                "
            >
                <div class="flex">
                    <span class="flex-1">{{
                        isAdmin
                            ? trans.name.replace(`${trans.group_name}.`, `${trans.group_name[0]}.`)
                            : trans.name
                    }}</span>
                    <span class="text-gray-400 text-ellipsis max-w-[50%]">
                        {{ (isVi ? trans.text.vi : trans.text.en) || '' }}
                    </span>
                </div>
            </i-select-option>
        </i-select>
    </i-form-item>
</template>

<script setup>
import { computed, defineComponent, onMounted, ref, watch } from 'vue'
import { isEmpty } from 'lodash-es'
import { searchFilterTranslates } from '@/libs'
import { iAlert, translateNameHandle } from '@/mixins'
import { usePickerRows } from '@/hooks/usePickerRows'
import { useAppRuntime } from '@/runtime'

const props = defineProps({
    modelValue: {
        type: [String, Number],
        default: null,
    },
    placeId: {
        type: Number,
        default: 0,
    },
    name: {
        type: [String, Array],
        default: undefined,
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
const emit = defineEmits(['update:modelValue'])

defineComponent({
    name: 'SelectInputTranslate',
})

const { locale } = useAppRuntime()
const isVi = computed(() => locale.value === 'vi')
const innerValue = ref(props.modelValue || null)
const loadingState = ref(false)
//  Ask by text, by id or for the first rows
const fetchTranslate = async (value, type = 'keywords') => {
    const params = {
        [type]: value,
    }
    loadingState.value = true
    try {
        //  The answer is a page: its rows are one level deeper
        return (await searchFilterTranslates(params)).data?.data || []
    } catch (err) {
        iAlert(err, true)
        return []
    } finally {
        loadingState.value = false
    }
}
const {
    rows: translates,
    answered,
    offerRows,
    onSearch,
    onOpenChange,
} = usePickerRows(innerValue, fetchTranslate)
const isExistInList = (value) => {
    return translates.value.some((e) => e.id === value)
}

watch(
    () => innerValue.value,
    (val) => {
        if (props.isAdmin) {
            emit('update:modelValue', translateNameHandle(val))
        } else {
            emit('update:modelValue', val)
        }
    }
)
watch(
    () => props.modelValue,
    (val) => {
        if (val > 0 && val !== innerValue && !isExistInList(val)) {
            fetchTranslate(val, 'id').then(offerRows)
        }
        innerValue.value = val
    }
)
onMounted(() => {
    fetchTranslate(10, 'pageSize').then(offerRows)
})
</script>
