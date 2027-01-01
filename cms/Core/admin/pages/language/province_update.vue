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
            <i-button size="sm" :to="{ name: 'province-manage' }" as="router-link" variant="default">
                <template #icon>
                    <i-icon class="size-3.5" icon="arrow-left" />
                </template>
                <span>{{ $t('nav.b.back') }}</span>
            </i-button>
            <i-button size="sm"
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
            <i-form
                id="province-form"
                ref="formRef"
                :model="form"
                :rules="formRules"
                layout="vertical"
                @finish="submitForm"
                @finish-failed="finishFailed"
            >
                <i-tabs v-model="activeTab">
                    <i-tab-panel key="basic" :tab="$t('text.tab.basic')">
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-x-6">
                            <div>
                                <i-form-item
                                    :label="`${$t('validation.attributes.name')} ${$t('nav.a.provinces')}`"
                                    name="name"
                                >
                                    <i-input
                                        v-model="form.name"
                                        :maxlength="255"
                                        :placeholder="$t('validation.attributes.name')"
                                    />
                                </i-form-item>

                                <i-form-item :label="$t('validation.attributes.global_name')" name="global_name">
                                    <i-input
                                        v-model="form.global_name"
                                        :maxlength="255"
                                        :placeholder="$t('validation.attributes.global_name')"
                                        @blur="gSlug('global_name')"
                                    />
                                </i-form-item>

                                <i-form-item :label="$t('validation.attributes.slug')" name="slug">
                                    <i-input
                                        v-model="form.slug"
                                        :maxlength="255"
                                        :placeholder="$t('validation.attributes.slug')"
                                        @blur="gSlug('slug')"
                                    />
                                </i-form-item>

                                <i-form-item
                                    v-if="rule('province.uid')"
                                    :label="$t('text.language.uid_code')"
                                    name="uid"
                                >
                                    <i-input
                                        v-model="form.uid"
                                        :maxlength="50"
                                        :placeholder="$t('text.language.uid_code')"
                                    />
                                </i-form-item>

                                <i-form-item :label="$t('validation.attributes.status')" name="status">
                                    <i-select
                                        v-model="form.status"
                                        :options="statusOptions"
                                        :placeholder="$t('text.select')"
                                        class="w-full"
                                    />
                                </i-form-item>
                            </div>
                            <div>
                                <i-form-item :label="$t('validation.attributes.type')" name="type">
                                    <i-select
                                        v-model="form.type"
                                        :options="typeOptions"
                                        :placeholder="$t('validation.attributes.type')"
                                        class="w-full"
                                    />
                                </i-form-item>

                                <select-input-province
                                    v-if="form.type > 0"
                                    v-model="form.parent_id"
                                    :label="`${$t('validation.attributes.parent_id')} (${$t('nav.a.provinces')})`"
                                    name="parent_id"
                                />

                                <droppable-map v-model="form" :address-required="false" />

                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-x-4">
                                    <i-form-item :label="$t('validation.attributes.latitude')" name="latitude">
                                        <i-input-number
                                            v-model="form.latitude"
                                            :max="90"
                                            :min="-90"
                                            :step="0.000001"
                                            class="w-full!"
                                        />
                                    </i-form-item>
                                    <i-form-item :label="$t('validation.attributes.longitude')" name="longitude">
                                        <i-input-number
                                            v-model="form.longitude"
                                            :max="180"
                                            :min="-180"
                                            :step="0.000001"
                                            class="w-full!"
                                        />
                                    </i-form-item>
                                </div>
                            </div>
                        </div>
                    </i-tab-panel>

                    <i-tab-panel key="custom" :tab="$t('text.tab.config')">
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-x-6">
                            <i-form-item :label="$t('text.config.webDefault')" :name="['config', 'webDefault']">
                                <i-switch
                                    v-model="form.config.webDefault"
                                    :aria-label="$t('text.config.webDefault')"
                                />
                            </i-form-item>
                            <i-form-item :label="$t('text.config.webShow')" :name="['config', 'webShow']">
                                <i-switch
                                    v-model="form.config.webShow"
                                    :aria-label="$t('text.config.webShow')"
                                />
                            </i-form-item>
                            <i-form-item
                                v-if="form.type === 0"
                                :label="$t('text.config.flag')"
                                :name="['config', 'flag']"
                            >
                                <i-input
                                    v-model="form.config.flag"
                                    :placeholder="$t('text.config.flag')"
                                    type="url"
                                />
                            </i-form-item>
                            <i-form-item :label="$t('text.config.zipCode')" :name="['config', 'zipCode']">
                                <i-input
                                    v-model="form.config.zipCode"
                                    :maxlength="20"
                                    :placeholder="$t('text.config.zipCode')"
                                />
                            </i-form-item>
                            <i-form-item :label="$t('text.config.url')" :name="['config', 'url']">
                                <i-input
                                    v-model="form.config.url"
                                    :placeholder="$t('text.config.url')"
                                    type="url"
                                />
                            </i-form-item>
                            <i-form-item
                                :label="$t('text.config.administrative')"
                                :name="['config', 'administrative']"
                            >
                                <i-input
                                    v-model="form.config.administrative"
                                    :maxlength="100"
                                    :placeholder="$t('text.config.administrative')"
                                />
                            </i-form-item>
                            <i-form-item :label="$t('text.config.timeZone')" :name="['config', 'timeZone']">
                                <i-select
                                    v-model="form.config.timeZone"
                                    :options="timeZoneOptions"
                                    :placeholder="$t('text.config.timeZone')"
                                    allow-clear
                                    show-search
                                />
                            </i-form-item>
                            <i-form-item :label="$t('text.config.phoneCode')" :name="['config', 'phoneCode']">
                                <i-input
                                    v-model="form.config.phoneCode"
                                    :maxlength="10"
                                    :placeholder="'+84'"
                                />
                            </i-form-item>
                            <i-form-item :label="$t('text.config.areaCode')" :name="['config', 'areaCode']">
                                <i-input
                                    v-model="form.config.areaCode"
                                    :maxlength="10"
                                    :placeholder="$t('text.config.areaCode')"
                                />
                            </i-form-item>
                        </div>
                    </i-tab-panel>

                    <i-tab-panel key="content" :tab="$t('text.tab.content')">
                        <i-contents
                            v-model="form.content"
                            :plugins="['text', 'image', 'video']"
                            :target="'Province'"
                            :target-id="form.id"
                            category="content"
                            no-label
                        />
                    </i-tab-panel>
                </i-tabs>
            </i-form>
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
