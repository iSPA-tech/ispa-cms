<!--
  Copyright (c) 2025 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <div v-if="rule('province.update')" class="space-y-4">
        <breadcrumbs
            :items="[
                { name: 'province-manage', icon: 'map-marker', title: $t('nav.a.provinces') },
                { text: form.name || $t('nav.b.update'), title: form.name || $t('nav.b.update') },
            ]"
        >
            <i-button :to="{ name: 'province-manage' }" as="router-link" variant="default">
                <template #icon>
                    <i-icon class="size-3.5" icon="arrow-left" />
                </template>
                <span>{{ $t('nav.b.back') }}</span>
            </i-button>
            <i-button
                :disabled="btnState || !loaded"
                :loading="btnState"
                form="province-form"
                native-type="submit"
                variant="primary"
            >
                <template #icon>
                    <i-icon class="size-3.5" icon="content-save" />
                </template>
                <span>{{ $t('nav.b.save') }}</span>
            </i-button>
        </breadcrumbs>

        <i-box>
            <a-form
                id="province-form"
                ref="formRef"
                :model="form"
                :rules="formRules"
                layout="vertical"
                @finish="submitForm"
                @finish-failed="finishFailed"
            >
                <a-tabs v-model:active-key="activeTab">
                    <a-tab-pane key="basic" :tab="$t('text.tab.basic')">
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-x-6">
                            <div>
                                <a-form-item
                                    :label="`${$t('validation.attributes.name')} ${$t('nav.a.provinces')}`"
                                    name="name"
                                >
                                    <a-input
                                        v-model:value="form.name"
                                        :maxlength="255"
                                        :placeholder="$t('validation.attributes.name')"
                                    />
                                </a-form-item>

                                <a-form-item :label="$t('validation.attributes.global_name')" name="global_name">
                                    <a-input
                                        v-model:value="form.global_name"
                                        :maxlength="255"
                                        :placeholder="$t('validation.attributes.global_name')"
                                        @blur="gSlug('global_name')"
                                    />
                                </a-form-item>

                                <a-form-item :label="$t('validation.attributes.slug')" name="slug">
                                    <a-input
                                        v-model:value="form.slug"
                                        :maxlength="255"
                                        :placeholder="$t('validation.attributes.slug')"
                                        @blur="gSlug('slug')"
                                    />
                                </a-form-item>

                                <a-form-item
                                    v-if="rule('province.uid')"
                                    :label="$t('text.language.uid_code')"
                                    name="uid"
                                >
                                    <a-input
                                        v-model:value="form.uid"
                                        :maxlength="50"
                                        :placeholder="$t('text.language.uid_code')"
                                    />
                                </a-form-item>

                                <a-form-item :label="$t('validation.attributes.status')" name="status">
                                    <a-select
                                        v-model:value="form.status"
                                        :options="statusOptions"
                                        :placeholder="$t('text.select')"
                                        class="w-full"
                                    />
                                </a-form-item>
                            </div>
                            <div>
                                <a-form-item :label="$t('validation.attributes.type')" name="type">
                                    <a-select
                                        v-model:value="form.type"
                                        :options="typeOptions"
                                        :placeholder="$t('validation.attributes.type')"
                                        class="w-full"
                                    />
                                </a-form-item>

                                <select-input-province
                                    v-if="form.type > 0"
                                    v-model="form.parent_id"
                                    :label="`${$t('validation.attributes.parent_id')} (${$t('nav.a.provinces')})`"
                                    name="parent_id"
                                />

                                <droppable-map v-model="form" :address-required="false" />

                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-x-4">
                                    <a-form-item :label="$t('validation.attributes.latitude')" name="latitude">
                                        <a-input-number
                                            v-model:value="form.latitude"
                                            :max="90"
                                            :min="-90"
                                            :step="0.000001"
                                            class="w-full!"
                                            string-mode
                                        />
                                    </a-form-item>
                                    <a-form-item :label="$t('validation.attributes.longitude')" name="longitude">
                                        <a-input-number
                                            v-model:value="form.longitude"
                                            :max="180"
                                            :min="-180"
                                            :step="0.000001"
                                            class="w-full!"
                                            string-mode
                                        />
                                    </a-form-item>
                                </div>
                            </div>
                        </div>
                    </a-tab-pane>

                    <a-tab-pane key="custom" :tab="$t('text.tab.config')">
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-x-6">
                            <a-form-item :label="$t('text.config.webDefault')" :name="['config', 'webDefault']">
                                <a-switch
                                    v-model:checked="form.config.webDefault"
                                    :aria-label="$t('text.config.webDefault')"
                                />
                            </a-form-item>
                            <a-form-item :label="$t('text.config.webShow')" :name="['config', 'webShow']">
                                <a-switch
                                    v-model:checked="form.config.webShow"
                                    :aria-label="$t('text.config.webShow')"
                                />
                            </a-form-item>
                            <a-form-item
                                v-if="form.type === 0"
                                :label="$t('text.config.flag')"
                                :name="['config', 'flag']"
                            >
                                <a-input
                                    v-model:value="form.config.flag"
                                    :placeholder="$t('text.config.flag')"
                                    type="url"
                                />
                            </a-form-item>
                            <a-form-item :label="$t('text.config.zipCode')" :name="['config', 'zipCode']">
                                <a-input
                                    v-model:value="form.config.zipCode"
                                    :maxlength="20"
                                    :placeholder="$t('text.config.zipCode')"
                                />
                            </a-form-item>
                            <a-form-item :label="$t('text.config.url')" :name="['config', 'url']">
                                <a-input
                                    v-model:value="form.config.url"
                                    :placeholder="$t('text.config.url')"
                                    type="url"
                                />
                            </a-form-item>
                            <a-form-item
                                :label="$t('text.config.administrative')"
                                :name="['config', 'administrative']"
                            >
                                <a-input
                                    v-model:value="form.config.administrative"
                                    :maxlength="100"
                                    :placeholder="$t('text.config.administrative')"
                                />
                            </a-form-item>
                            <a-form-item :label="$t('text.config.timeZone')" :name="['config', 'timeZone']">
                                <a-select
                                    v-model:value="form.config.timeZone"
                                    :options="timeZoneOptions"
                                    :placeholder="$t('text.config.timeZone')"
                                    allow-clear
                                    show-search
                                />
                            </a-form-item>
                            <a-form-item :label="$t('text.config.phoneCode')" :name="['config', 'phoneCode']">
                                <a-input
                                    v-model:value="form.config.phoneCode"
                                    :maxlength="10"
                                    :placeholder="'+84'"
                                />
                            </a-form-item>
                            <a-form-item :label="$t('text.config.areaCode')" :name="['config', 'areaCode']">
                                <a-input
                                    v-model:value="form.config.areaCode"
                                    :maxlength="10"
                                    :placeholder="$t('text.config.areaCode')"
                                />
                            </a-form-item>
                        </div>
                    </a-tab-pane>

                    <a-tab-pane key="content" :tab="$t('text.tab.content')">
                        <i-contents
                            v-model="form.content"
                            :plugins="['text', 'image', 'video']"
                            :target="'Province'"
                            :target-id="form.id"
                            category="content"
                            no-label
                        />
                    </a-tab-pane>
                </a-tabs>
            </a-form>
        </i-box>
    </div>
    <no-permission-error v-else></no-permission-error>
</template>

<script setup>
import { computed, defineComponent, onMounted, ref } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { finishFailed, iAlert, rule } from '@/mixins'
import ajax from '@/ajax'
import { useEnumerates } from '@/hooks'
import { getProvince } from '@/libs'
import { useAppRuntime } from '@/runtime'

defineComponent({
    name: 'ProvinceUpdate',
})

const { t } = useI18n()
const route = useRoute()
const { locale } = useAppRuntime()
const isVi = computed(() => locale?.value === 'vi')

const CONFIG_DEFAULTS = {
    webDefault: false,
    webShow: false,
    flag: '',
    zipCode: '',
    url: '',
    administrative: '',
    timeZone: undefined,
    phoneCode: '',
    areaCode: '',
}

const formRef = ref()
const form = ref({ config: { ...CONFIG_DEFAULTS } })
const activeTab = ref('basic')
const btnState = ref(false)
/** True once the record loaded, so Save never sends an empty form. */
const loaded = ref(false)

const { data: status } = useEnumerates()
/**
 * Status names only. Sites keep both `published` and `status_published` style keys, so each status is listed
 * once; the key already saved on the record wins, otherwise the first one found.
 */
const statusOptions = computed(() => {
    const byBareKey = new Map()
    for (const s of status.value || []) {
        if (s.type !== 'status') continue
        const bare = String(s.enum_key).replace(/^status_/, '')
        const label = (isVi.value ? s.name : s.name_alias) || s.name
        if (!byBareKey.has(bare) || s.enum_key === form.value.status) {
            byBareKey.set(bare, { value: s.enum_key, label })
        }
    }
    return [...byBareKey.values()]
})

// Vietnam uses two levels since 2025 (province -> ward), so the
// district level is only offered for a record that already has it.
const typeOptions = computed(() =>
    [
        { value: 0, key: 'text.province-nation' },
        { value: 1, key: 'text.province-country' },
        { value: 2, key: 'text.province-city' },
        { value: 3, key: 'text.province-district' },
        { value: 4, key: 'text.province-ward' },
    ]
        .filter((o) => o.value !== 3 || form.value.type === 3)
        .map((o) => ({ value: o.value, label: t(o.key) }))
)

const required = (key) => ({
    required: true,
    trigger: ['blur', 'change'],
    message: t('validation.required', { a: t(`validation.attributes.${key}`) }),
})
const formRules = computed(() => ({
    name: [required('name')],
    global_name: [required('global_name')],
    status: [required('status')],
}))

const FALLBACK_TIME_ZONES = ['Asia/Ho_Chi_Minh', 'Asia/Bangkok', 'Asia/Singapore', 'UTC']
const timeZoneOptions = computed(() => {
    const zones =
        typeof Intl !== 'undefined' && typeof Intl.supportedValuesOf === 'function'
            ? [...Intl.supportedValuesOf('timeZone')]
            : [...FALLBACK_TIME_ZONES]
    if (!zones.includes('UTC')) zones.push('UTC')
    // Keep a saved legacy value visible.
    const saved = form.value.config?.timeZone
    if (saved && !zones.includes(saved)) zones.push(saved)
    return zones.map((zone) => ({ value: zone, label: zone }))
})

const loadProvince = async () => {
    try {
        const res = await getProvince(route.params.id, true)
        if (res?.status === 'success') {
            const data = res.data || {}
            const config = data.config && typeof data.config === 'object' ? data.config : {}
            form.value = {
                ...data,
                config: { ...CONFIG_DEFAULTS, ...config, timeZone: config.timeZone || undefined },
                content: data.content,
            }
            loaded.value = true
        } else if (res?.message) {
            iAlert(res)
        }
    } catch (err) {
        iAlert(err, true)
    }
}

onMounted(loadProvince)

/** Runs after the form validated (a-form @finish); guarded against double submit. */
const submitForm = async () => {
    if (btnState.value || !loaded.value) {
        return
    }
    btnState.value = true
    try {
        const call =
            form.value.uuid
                ? ajax.put(`province/${form.value.uuid}`, form.value)
                : ajax.post('province', form.value)
        const res = await call
        if (res.data?.message) {
            iAlert(res.data, res.data.status !== 'success')
        }
    } catch (err) {
        iAlert(err, true)
    } finally {
        btnState.value = false
    }
}

/** Ask the server for a unique slug built from the given field. */
const gSlug = async (col) => {
    const slug = form.value[col]
    if (!slug) {
        return
    }
    try {
        const res = await ajax.post('slug/check', { table: 'Province', slug, id: form.value.id })
        if (res.data?.status === 'success') {
            form.value.slug = res.data.data
        }
    } catch (err) {
        iAlert(err, true)
    }
}
</script>
