<!--
  Copyright (c) 2025 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <breadcrumbs
        :items="[
            {
                name: 'contact-dashboard',
                title: $t('nav.a.contacts'),
                icon: 'email-outline',
            },
            {
                name: 'contact-manage',
                title: $t('nav.a.contact-manage'),
                icon: 'card-account-mail',
            },
            {
                text: $t('nav.b.update'),
                title: $t('nav.b.update'),
            },
        ]"
    >
        <i-button size="sm" variant="default" @click="goBack">
            <template #icon>
                <i-icon class="size-3.5" icon="arrow-left" />
            </template>
            <span>{{ $t('nav.b.back') }}</span>
        </i-button>
        <i-button size="sm"
            :disabled="btnState"
            :loading="btnState"
            form="contact-form"
            native-type="submit"
            variant="primary"
        >
            <template #icon>
                <i-icon class="size-3.5" icon="content-save" />
            </template>
            <span>{{ $t('nav.b.save') }}</span>
        </i-button>
    </breadcrumbs>

    <i-box v-if="rule('contact.update')">
        <i-spin :indicator="loadingSpinner()" :spinning="isLoading">
            <i-form
                id="contact-form"
                ref="formRef"
                :model="form"
                layout="vertical"
                @finish="submitForm"
            >
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 md:gap-6">
                    <div class="space-y-0">
                        <i-form-item
                            :label="$t('validation.attributes.name')"
                            name="name"
                            :rules="[
                                {
                                    required: true,
                                    trigger: 'blur',
                                    message: $t('validation.required', {
                                        a: $t('validation.attributes.name'),
                                    }),
                                },
                            ]"
                        >
                            <i-input
                                v-model="form.name"
                                :maxlength="255"
                                :placeholder="$t('validation.attributes.name')"
                                show-count
                            />
                        </i-form-item>

                        <i-form-item
                            :label="$t('validation.attributes.email')"
                            name="email"
                            :rules="[
                                {
                                    type: 'email',
                                    trigger: 'blur',
                                    message: $t('validation.email', {
                                        a: $t('validation.attributes.email'),
                                    }),
                                },
                            ]"
                        >
                            <i-input
                                v-model="form.email"
                                :maxlength="255"
                                :placeholder="$t('validation.attributes.email')"
                                type="email"
                            />
                        </i-form-item>

                        <i-form-item :label="$t('validation.attributes.mobile')" name="mobile">
                            <i-input
                                v-model="form.mobile"
                                :maxlength="20"
                                :placeholder="$t('validation.attributes.mobile')"
                            />
                        </i-form-item>

                        <i-form-item :label="$t('validation.attributes.birthday')" name="birthday">
                            <i-date-picker
                                v-model="form.birthday"
                                class="w-full"
                                :placeholder="$t('validation.attributes.birthday')"
                                value-format="YYYY-MM-DD"
                            />
                        </i-form-item>

                        <i-form-item :label="$t('validation.attributes.gender')" name="gender">
                            <i-select
                                v-model="form.gender"
                                :placeholder="$t('validation.attributes.gender')"
                                allow-clear
                            >
                                <i-select-option :value="0">{{
                                    $t('text.gender.unknown')
                                }}</i-select-option>
                                <i-select-option :value="1">{{
                                    $t('text.gender.male')
                                }}</i-select-option>
                                <i-select-option :value="2">{{
                                    $t('text.gender.female')
                                }}</i-select-option>
                            </i-select>
                        </i-form-item>
                    </div>

                    <div class="space-y-0">
                        <i-form-item
                            :label="$t('validation.attributes.organization')"
                            name="organization"
                        >
                            <i-input
                                v-model="form.organization"
                                :maxlength="255"
                                :placeholder="$t('validation.attributes.organization')"
                            />
                        </i-form-item>

                        <i-form-item :label="$t('validation.attributes.address')" name="address">
                            <i-textarea
                                v-model="form.address"
                                :rows="2"
                                :maxlength="500"
                                :placeholder="$t('validation.attributes.address')"
                                show-count
                            />
                        </i-form-item>

                        <i-form-item :label="$t('validation.attributes.url')" name="url">
                            <i-input
                                v-model="form.url"
                                :maxlength="255"
                                :placeholder="$t('validation.attributes.url')"
                            />
                        </i-form-item>

                        <i-form-item :label="$t('validation.attributes.source')" name="source">
                            <i-input
                                v-model="form.source"
                                :maxlength="100"
                                :placeholder="$t('validation.attributes.source')"
                            />
                        </i-form-item>

                        <i-form-item :label="$t('validation.attributes.type')" name="type">
                            <i-input
                                v-model="form.type"
                                :maxlength="100"
                                :placeholder="$t('validation.attributes.type')"
                            />
                        </i-form-item>

                        <i-form-item name="is_subscribe">
                            <i-checkbox v-model="form.is_subscribe">
                                {{ $t('text.is_subscribe') }}
                            </i-checkbox>
                        </i-form-item>
                    </div>
                </div>
            </i-form>
        </i-spin>
    </i-box>
    <no-permission-error v-else />
</template>

<script setup>
import { defineComponent, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { iAlert, loadingSpinner, objectAssignOnlyByKeyHasValue, rule } from '@/mixins'
import { getContact, updateContact } from '@/libs'

defineComponent({
    name: 'ContactUpdate',
})

const route = useRoute()
const router = useRouter()
const isLoading = ref(false)
const btnState = ref(false)
const formRef = ref(null)

const formDefault = () => ({
    id: 0,
    name: '',
    email: '',
    mobile: '',
    address: '',
    organization: '',
    url: '',
    source: '',
    type: '',
    birthday: null,
    gender: 0,
    is_subscribe: false,
})

const form = ref(formDefault())

const loadContact = async () => {
    isLoading.value = true
    try {
        const data = await getContact(route.params.id, true)
        form.value = objectAssignOnlyByKeyHasValue(formDefault(), data)
    } catch (err) {
        iAlert(err, true)
    } finally {
        isLoading.value = false
    }
}

const submitForm = async () => {
    if (btnState.value) {
        return
    }
    btnState.value = true
    try {
        const res = await updateContact(form.value.id, form.value)
        if (res.data.message) {
            iAlert(res.data)
        }
        if (res.data.status === 'success') {
            router.push({ name: 'contact-manage' })
        }
    } catch (err) {
        iAlert(err, true)
    } finally {
        btnState.value = false
    }
}

const goBack = () => {
    router.go(-1)
}

onMounted(() => {
    loadContact()
})
</script>
