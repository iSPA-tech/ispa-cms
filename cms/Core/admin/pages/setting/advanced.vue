<!--
  Copyright (c) 2025 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <setting-form-sections
        v-model:form="form"
        :ready="initState"
        :saving="btnState"
        :setting-list="settingList"
        @edit="editSetting"
        @save="submit()"
    >
        <template #notice>
            <p class="m-0 rounded-lg border border-danger/20 bg-danger-soft p-4 text-sm text-danger-ink">
                {{ $t('mgs.advanced_setting') }}
            </p>
        </template>
    </setting-form-sections>
</template>

<script setup>
import { defineComponent, inject, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import ajax from '@/ajax'
import { iAlert, initSettingList } from '@/mixins'
import { useSettings } from '@/hooks'
import SettingFormSections from '@/components/setting/setting-form-sections.vue'
import { useAppRuntime } from '@/runtime'

defineComponent({
    name: 'SettingAdvanced',
})

const listGroup = ['advanced', 'api', 'notify']
const { languages } = useAppRuntime()
const settingList = ref({})
const { data: settings, refetch } = useSettings(
    {},
    {
        onSuccess: (res) => {
            settingList.value = initSettingList(
                res?.data || [],
                listGroup,
                languages.value?.data || []
            )
            nextTick(() => {
                form.value = initForm(settingList.value)
            })
        },
    }
)

const editSetting = inject('editSetting')

const formDefault = () => {
    return {}
}
const btnState = ref(false)
const initState = inject('initState')
const updateInitState = inject('updateInitState')
const initForm = inject('initForm')
const form = ref(formDefault())
/** Submit form */
const submit = () => {
    if (btnState.value) {
        return
    }
    btnState.value = true
    ajax.post(`/setting/save`, form.value)
        .then((res) => {
            if (res.data.message) {
                iAlert(res.data)
            }
        })
        .catch((err) => {
            iAlert(err, true)
        })
        .finally(() => {
            btnState.value = false
        })
}

onMounted(() => {
    settingList.value = initSettingList(
        Array.isArray(settings.value) ? settings.value : (settings.value?.data || []),
        listGroup,
        languages.value?.data || []
    )
    nextTick(() => {
        form.value = initForm(settingList.value)
    })
})

onUnmounted(() => {
    updateInitState(false)
    form.value = {}
})

watch(
    () => settings.value,
    (val) => {
        settingList.value = initSettingList(val?.data || [], listGroup, languages.value?.data || [])
        nextTick(() => {
            form.value = initForm(settingList.value)
        })
    }
)
</script>
