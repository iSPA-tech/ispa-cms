<!--
  Copyright (c) 2025 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <i-form :model="form" layout="horizontal" @finish="onFinish">
        <div
            class="mb-6 border border-rose-500/20 p-4 rounded-sm bg-rose-50 text-rose-900 shadow-xs"
        >
            {{ $t('mgs.advanced_setting') }}
        </div>

        <!-- An account without setting.update reads the choice as text. -->
        <template v-if="!canUpdate">
            <i-form-item :label="$t('text.s.homepage_display')">
                <span class="break-words text-sm text-ink" data-testid="homepage-value">{{ $t(chosenOption.label) }}</span>
            </i-form-item>
            <i-form-item v-if="form.homepage === 'static-page'" :label="$t('text.s.select_static_page')">
                <span class="break-words text-sm text-ink" data-testid="homepage-page-value">
                    {{ form.static_id > 0 ? pageName || `#${form.static_id}` : $t('text.environment.status_not_set') }}
                </span>
            </i-form-item>
        </template>
        <template v-else>
            <i-form-item :label="$t('text.s.homepage_display')" name="homepage">
                <i-radio-group
                    v-model="form.homepage"
                    :options="options.map((option) => ({ value: option.value, label: $t(option.label) }))"
                />
            </i-form-item>
            <!-- The page picker searches posts, which needs post.viewAny; without it the saved page stays as text. -->
            <i-form-item v-if="canPickPage" name="static_id" :label="$t('text.s.select_static_page')">
                <select-input-post
                    v-model="form.static_id"
                    :disabled="form.homepage !== 'static-page'"
                    type="page"
                />
            </i-form-item>
            <i-form-item v-else-if="form.homepage === 'static-page'" :label="$t('text.s.select_static_page')">
                <span class="break-words text-sm text-ink" data-testid="homepage-page-value">
                    {{ form.static_id > 0 ? `#${form.static_id}` : $t('text.environment.status_not_set') }}
                </span>
            </i-form-item>
        </template>
        <div v-if="canUpdate" class="flex justify-end items-center" data-testid="homepage-save-bar">
            <i-button variant="primary" danger size="base"
                :disabled="btnState"
                :loading="btnState"
                native-type="submit"
            >
                <i-icon icon="content-save" class="size-4" />
                {{ $t('nav.b.save') }}
            </i-button>
        </div>
    </i-form>
</template>

<script setup>
import { computed, defineComponent, onMounted, ref } from 'vue'
import { getHomepageSetting, searchFilterPosts, updateHomepageSetting } from '@/libs'
import { iAlert, rule } from '@/mixins'

defineComponent({
    name: 'SettingHomepage',
})

const options = [
    { value: 'default', label: 'text.s.homepage_default' },
    { value: 'latest-post', label: 'text.s.homepage_latest_blog' },
    { value: 'latest-product', label: 'text.s.homepage_latest_product' },
    { value: 'static-page', label: 'text.s.homepage_static' },
]

/** `PUT setting/homepage` is refused without this key. */
const canUpdate = computed(() => rule('setting.update'))
/** `GET post/search` is refused without this key. */
const canPickPage = computed(() => rule('post.viewAny'))

const form = ref({
    homepage: 'default',
    static_id: null,
})
const btnState = ref(false)
const chosenOption = computed(() => options.find((option) => option.value === form.value.homepage) || options[0])
const pageName = ref('')

// The page search needs `post.viewAny`; without it the page number is shown instead.
const loadPageName = async () => {
    const { homepage, static_id: id } = form.value
    if (canUpdate.value || homepage !== 'static-page' || !(id > 0) || !rule('post.viewAny')) return

    const res = await searchFilterPosts({ type: 'page', limit: 100 }).catch(() => null)
    const pages = Array.isArray(res) ? res : res?.data || []
    pageName.value = pages.find((page) => Number(page.id) === id)?.name || ''
}

const onFinish = async (value = {}) => {
    if (btnState.value) {
        return
    }

    btnState.value = true
    await updateHomepageSetting(value)
        .then((res) => {
            if (res.message) {
                iAlert(res.message)
            }
        })
        .catch((err) => {
            iAlert(err, true)
        })
        .finally(() => {
            btnState.value = false
        })
}

const getSetting = async () => {
    await getHomepageSetting()
        .then((res) => {
            if (res?.data) {
                form.value = {
                    ...form.value,
                    homepage: res.data.homepage,
                    static_id: parseInt(res.data.static_id) || null,
                }
                loadPageName()
            }
        })
        .catch((err) => {
            iAlert(err, true)
        })
}

onMounted(() => {
    getSetting()
})
</script>
