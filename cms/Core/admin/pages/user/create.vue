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
                name: 'user-dashboard',
                icon: 'account-group',
                title: $t('nav.a.users'),
            },
            {
                text: $t('nav.b.create'),
                title: $t('nav.b.create'),
            },
        ]"
    >
        <i-button size="sm" :to="{ name: 'user-manage' }" as="router-link" variant="default">
            <template #icon>
                <i-icon class="size-3.5" icon="arrow-left" />
            </template>
            <span>{{ $t('nav.b.back') }}</span>
        </i-button>
        <i-button size="sm"
            :disabled="btnState"
            :loading="btnState"
            form="user-form"
            native-type="submit"
            variant="primary"
        >
            <template #icon>
                <i-icon class="size-3.5" icon="content-save" />
            </template>
            <span>{{ $t('nav.b.save') }}</span>
        </i-button>
    </breadcrumbs>

    <div class="mx-auto max-w-6xl space-y-4">
        <div v-if="rule('user.create') && rule('user.role')">
            <i-form id="user-form" :model="form" layout="vertical" @finish="userSubmit">
                <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
                    <div class="lg:col-span-2 space-y-3">
                        <i-box class="space-y-4">
                            <h3 class="text-sm font-semibold text-slate-700 dark:text-ink-muted uppercase">
                                {{ $t('text.s.basic') }}
                            </h3>

                            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                <i-form-item
                                    :label="$t('validation.attributes.fullname')"
                                    :rules="[
                                        {
                                            required: true,
                                            trigger: 'blur',
                                            message: $t('validation.required', { a: $t('validation.attributes.fullname') }),
                                        },
                                    ]"
                                    name="name"
                                >
                                    <i-input
                                        v-model="form.name"
                                        :placeholder="$t('validation.attributes.fullname')"
                                        type="text"
                                    >
                                        <template #prefix>
                                            <div class="flex items-center">
                                                <i-icon icon="id-card" class="size-4" />
                                            </div>
                                        </template>
                                    </i-input>
                                </i-form-item>

                                <i-form-item
                                    :label="$t('validation.attributes.username')"
                                    :rules="[
                                        {
                                            required: true,
                                            trigger: 'blur',
                                            message: $t('validation.required', { a: $t('validation.attributes.username') }),
                                        },
                                    ]"
                                    name="username"
                                >
                                    <i-input
                                        v-model="form.username"
                                        :placeholder="$t('validation.attributes.username')"
                                    >
                                        <template #prefix>
                                            <div class="flex items-center">
                                                <i-icon icon="fingerprint" class="size-4" />
                                            </div>
                                        </template>
                                    </i-input>
                                </i-form-item>

                                <i-form-item
                                    :label="$t('validation.attributes.password')"
                                    :rules="[
                                        {
                                            required: true,
                                            trigger: 'blur',
                                            message: $t('validation.required', { a: $t('validation.attributes.password') }),
                                        },
                                        {
                                            min: 6,
                                            trigger: 'blur',
                                            message: $t('validation.min.string', {
                                                a: $t('validation.attributes.password'),
                                                min: 6,
                                            }),
                                        },
                                    ]"
                                    name="password"
                                >
                                    <i-input type="password"
                                        v-model="form.password"
                                        :placeholder="$t('validation.attributes.password')"
                                    >
                                        <template #prefix>
                                            <div class="flex items-center">
                                                <i-icon class="size-3" icon="lock" />
                                            </div>
                                        </template>
                                    </i-input>
                                </i-form-item>

                                <i-form-item
                                    :label="$t('validation.attributes.email')"
                                    :rules="[
                                        {
                                            required: true,
                                            trigger: 'blur',
                                            message: $t('validation.required', { a: $t('validation.attributes.email') }),
                                        },
                                        {
                                            type: 'email',
                                            trigger: 'blur',
                                            message: $t('validation.email', { a: $t('validation.attributes.email') }),
                                        },
                                    ]"
                                    name="email"
                                >
                                    <i-input
                                        v-model="form.email"
                                        :placeholder="$t('validation.attributes.email')"
                                        type="email"
                                    >
                                        <template #prefix>
                                            <div class="flex items-center">
                                                <i-icon class="size-4" icon="email" />
                                            </div>
                                        </template>
                                    </i-input>
                                </i-form-item>

                                <i-form-item :label="$t('validation.attributes.mobile')" name="mobile">
                                    <i-input v-model="form.mobile" :placeholder="$t('validation.attributes.mobile')">
                                        <template #prefix>
                                            <div class="flex items-center">
                                                <i-icon icon="cellphone" class="size-4" />
                                            </div>
                                        </template>
                                    </i-input>
                                </i-form-item>
                            </div>
                        </i-box>

                        <div v-if="(attributesData || []).length" class="space-y-3">
                            <template v-for="meta in attributesData || []" :key="meta.id">
                                <i-box v-if="meta && meta.id" class="space-y-4">
                                    <h3 class="text-sm font-semibold uppercase text-slate-700 dark:text-ink-muted">
                                        {{ meta.name }}
                                    </h3>

                                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                                        <meta-attribute-input
                                            v-for="attribute in meta.options"
                                            :key="attribute.id"
                                            v-if="attribute && form.meta[attribute.name]"
                                            v-model="form.meta[attribute.name].value"
                                            :attribute="attribute"
                                            :name="['meta', attribute.name, 'value']"
                                        />
                                    </div>
                                </i-box>
                            </template>
                        </div>
                    </div>

                    <div class="space-y-3">
                        <i-box class="space-y-4">
                            <h3 class="text-sm font-semibold uppercase text-slate-700 dark:text-ink-muted">
                                {{ $t('text.config.title').replace(':name', $t('nav.a.users')) }}
                            </h3>

                            <div class="space-y-3">
                                <media-selection
                                    v-model="form.avatar"
                                    :limit="1"
                                    folder="User"
                                    type="avatar"
                                />

                                <select-input-user-role
                                    v-if="rule('user.role')"
                                    v-model="form.roles"
                                    :label="$t('nav.a.roles')"
                                    class="border-0"
                                    multiple
                                    name="roles"
                                    required
                                />

                                <i-form-item
                                    v-if="rule('user.type')"
                                    :label="$t('text.u.type')"
                                    name="type"
                                >
                                    <i-select v-model="form.type" :placeholder="$t('text.select')">
                                        <i-select-option :value="0">{{ $t('text.user.type_admin') }}</i-select-option>
                                        <i-select-option :value="1">
                                            {{ $t('text.user.type_organization') }}
                                        </i-select-option>
                                        <i-select-option :value="2">{{ $t('text.user.type_personal') }}</i-select-option>
                                        <i-select-option :value="3">{{ $t('text.user.type_guest') }}</i-select-option>
                                    </i-select>
                                </i-form-item>

                                <i-form-item
                                    v-if="accountData.id !== form.id"
                                    :label="$t('validation.attributes.status')"
                                >
                                    <i-radio-group v-model="form.status" class="flex flex-col gap-2">
                                        <i-radio
                                            v-for="(item, ind) in (statuses || []).filter(
                                                (s) => s.type === 'user_status'
                                            )"
                                            :key="ind"
                                            :value="item.enum_key"
                                        >
                                            {{ isVi ? item.name : item.name_alias }}
                                        </i-radio>
                                    </i-radio-group>
                                </i-form-item>
                            </div>
                        </i-box>
                    </div>
                </div>
            </i-form>
        </div>
        <no-permission-error v-else />
    </div>
</template>

<script setup>
import { computed, defineComponent, inject, nextTick, onMounted, watch } from 'vue'
import { rule } from '@/mixins'
import { useStorage } from '@vueuse/core'
import { CACHE_KEY_ACCOUNT_DATA } from '@/config'
import { useEnumerates, useUserFormMeta } from '@/hooks'
import { useAppRuntime } from '@/runtime'
import { useRoute } from 'vue-router'

defineComponent({
    name: 'UserCreate',
})

// The form's own fields endpoint (user.create or user.update), shared with the shell of the user screens.
const {
    data: attributesData,
    refetch,
    isPending,
    isFetching,
} = useUserFormMeta()
const accountData = useStorage(CACHE_KEY_ACCOUNT_DATA, {})
// Only the user statuses are needed here (the endpoint filters by type and returns every row of it).
const { data: statuses } = useEnumerates({ type: 'user_status' })
const { locale } = useAppRuntime()
const isVi = computed(() => locale.value === 'vi')
const form = inject('form')
const userSubmit = inject('userSubmit')
const btnState = inject('btnState')
const resetUserForm = inject('resetUserForm')
const initFormMeta = inject('initFormMeta')

const route = useRoute()
/** Account types the form offers (Admin 0, Organization 1, Personal 2, Guest 3). */
const ACCOUNT_TYPES = [0, 1, 2, 3]

/**
 * Pre-select the account type named by the `?type=` query (the Students list links here with type 2),
 * so a person created from that list shows up in it.
 */
const applyTypeFromQuery = () => {
    const type = Number(route.query.type)
    if (route.query.type !== undefined && ACCOUNT_TYPES.includes(type)) {
        form.value = { ...form.value, type }
    }
}

onMounted(() => {
    resetUserForm()
    applyTypeFromQuery()
    if (!attributesData.value || attributesData.value.length === 0) {
        refetch()
    }
})

watch([() => isPending.value, () => isFetching.value], ([isLoading, isFetching]) => {
    if (!isLoading && !isFetching) {
        nextTick(() => {
            //  Get value of attributesData and process to init form meta
            initFormMeta(attributesData.value)
        })
    }
})
</script>
