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
    />
</template>

<script setup>
import { ref, watch, inject, defineComponent, onUnmounted } from 'vue'
import ajax from '@/ajax'
import { iAlert, initSettingList } from '@/mixins'
import { useSettings } from '@/hooks'
import SettingFormSections from '@/components/setting/setting-form-sections.vue'
import { useAppRuntime } from '@/runtime'

defineComponent({
    name: 'SettingSocial',
})

const listGroup = ['tracking', 'social', 'chat', 'html']
const { languages } = useAppRuntime()
const settingList = ref({})
const { data: settings } = useSettings({})

const editSetting = inject('editSetting')

const formDefault = () => {
    return {}
}
const btnState = ref(false)
const initState = inject('initState')
const updateInitState = inject('updateInitState')
const initForm = inject('initForm')
const form = ref(formDefault())
function initializeSettings(list = []) {
    updateInitState(false)
    const nextSettingList = initSettingList(list, listGroup, languages.value?.data || [])
    const nextForm = initForm(nextSettingList)

    form.value = nextForm
    settingList.value = nextSettingList
    updateInitState(true)
}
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

onUnmounted(() => {
    updateInitState(false)
    form.value = {}
})

watch(
    () => settings.value,
    (val) => {
        if (val === undefined) {
            return
        }

        initializeSettings(Array.isArray(val) ? val : val?.data || [])
    },
    { immediate: true }
)
</script>
