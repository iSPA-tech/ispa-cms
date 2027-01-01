<!--
  Copyright (c) 2025 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <div>
        <setting-form-sections
            v-model:form="form"
            :ready="initState"
            :saving="btnState"
            :setting-list="settingList"
            @edit="editSetting"
            @save="submit()"
        />

        <div v-if="rule('setting.update')" class="mx-auto mt-6 max-w-3xl">
            <setting-section-card
                :description="$t('text.cache.runtime.intro')"
                :title="$t('text.cache.runtime.title')"
            >
                <div class="flex flex-wrap gap-3 px-4 py-4 sm:px-6">
                    <i-button size="base"
                        :icon="h(IIcon, { icon: 'delete-outline', class: 'size-4' })"
                        :loading="runtimeAction === 'clear'"
                        danger
                        @click="confirmRuntimeAction('clear')"
                    >
                        {{ $t('text.cache.runtime.clear') }}
                    </i-button>
                    <i-button size="base"
                        :icon="h(IIcon, { icon: 'flash-outline', class: 'size-4' })"
                        :loading="runtimeAction === 'optimize'"
                        variant="primary"
                        @click="confirmRuntimeAction('optimize')"
                    >
                        {{ $t('text.cache.runtime.optimize') }}
                    </i-button>
                </div>
            </setting-section-card>
        </div>
    </div>
</template>

<script setup>
import { IIcon } from '@ispa-tech/element-vue'
import { ref, onMounted, watch, inject, defineComponent, nextTick, onUnmounted, h } from 'vue'
import ajax from '@/ajax'
import { iAlert, initSettingList, rule } from '@/mixins'
import { useSettings } from '@/hooks'
import SettingFormSections from '@/components/setting/setting-form-sections.vue'
import SettingSectionCard from '@/components/setting/setting-section-card.vue'
import { Modal } from '@ispa-tech/element-vue'
import { useI18n } from 'vue-i18n'
import { useAppRuntime } from '@/runtime'
import { clearApplicationCache, optimizeApplication } from '@/libs/cache'

defineComponent({
    name: 'SettingCache',
})

const { t } = useI18n()
const listGroup = ['cache']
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
const runtimeAction = ref('')

const runRuntimeAction = async (action) => {
    if (runtimeAction.value) return

    runtimeAction.value = action
    try {
        const response = action === 'clear'
            ? await clearApplicationCache()
            : await optimizeApplication()
        iAlert(response.data)
    } catch (error) {
        iAlert(error, true)
    } finally {
        runtimeAction.value = ''
    }
}

const confirmRuntimeAction = (action) => {
    const clearing = action === 'clear'
    Modal.confirm({
        title: clearing
            ? t('text.cache.runtime.clear_title')
            : t('text.cache.runtime.optimize_title'),
        content: clearing
            ? t('text.cache.runtime.clear_content')
            : t('text.cache.runtime.optimize_content'),
        okText: clearing ? t('text.cache.runtime.clear_ok') : t('text.cache.runtime.optimize_ok'),
        cancelText: t('nav.b.cancel'),
        okType: clearing ? 'danger' : 'primary',
        onOk: () => runRuntimeAction(action),
    })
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
    runtimeAction.value = ''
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
