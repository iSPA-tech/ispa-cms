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
            :model-value="chosen"
            :filter-option="false"
            :not-found-content="loadingState ? undefined : null"
            :options="
                (users || []).map((e) => ({
                    label: e.name,
                    value: parseInt(e.id),
                }))
            "
            :options-for="answered"
            :placeholder="$t('text.f.search')"
            allow-clear
            class="w-full min-w-[150px]"
            show-search
            @dropdown-visible-change="onOpenChange"
            @update:model-value="(value) => (innerValue = value)"
            @search="onSearch"
            :size="{ small: 'xs', large: 'lg' }[size] || 'base'"
        />
    </i-form-item>
</template>

<script setup>
import { defineComponent, onMounted, ref, watch } from 'vue'
import { isEmpty } from 'lodash-es'
import { searchFilterUsers } from '@/libs'
import { iAlert } from '@/mixins'
import { usePickerRows } from '@/hooks/usePickerRows'

const props = defineProps({
    modelValue: {
        type: [String, Number],
        default: null,
    },
    name: {
        type: String,
        default: 'user_id',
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
    /** Ant Design size names from callers (small, middle, large); the select gets the element size for it. */
    size: {
        type: String,
        default: 'default',
    },
})
const emit = defineEmits(['update:modelValue', 'change'])

defineComponent({
    name: 'SelectInputUser',
})

const innerValue = ref(props.modelValue)
const loadingState = ref(false)
//  Ask for users by text, by id or the first ones
const fetchUser = async (value, type = 'keywords') => {
    const params = {
        [type]: value,
    }
    loadingState.value = true
    try {
        const res = await searchFilterUsers(params)
        if (res.status === 'success') return res.data || []
        iAlert(res.message, true)
    } catch (err) {
        iAlert(err, true)
    } finally {
        loadingState.value = false
    }
    return []
}
const {
    rows: users,
    answered,
    offerRows,
    onSearch,
    onOpenChange,
    chosen,
} = usePickerRows(innerValue, fetchUser)
const isExistInList = (value) => {
    return users.value.some((e) => e.id === value)
}

watch(
    () => innerValue.value,
    (val) => {
        emit('update:modelValue', val)
        emit('change', val)
    }
)
watch(
    () => props.modelValue,
    (val) => {
        if (val > 0 && val !== innerValue.value && !isExistInList(val)) {
            fetchUser(val, 'id').then(offerRows)
        }

        innerValue.value = val
    }
)

onMounted(() => {
    fetchUser(10, 'pageSize').then(offerRows)
})
</script>
