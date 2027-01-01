<!--
  Copyright (c) 2025 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <div v-if="rule('enumerate.viewAny')" class="px-2 md:px-1 py-4 mb-12">
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
            <div v-if="canSave" class="col-span-1">
                <i-form :model="form" layout="vertical" @finish="submit">
                    <i-form-item :label="$t('validation.attributes.name')" name="name" required>
                        <i-input v-model="form.name" :placeholder="$t('validation.attributes.name')" />
                    </i-form-item>
                    <i-form-item :label="$t('validation.attributes.name_alias')" name="name_alias">
                        <i-input
                            v-model="form.name_alias"
                            :placeholder="$t('validation.attributes.name_alias')"
                        />
                    </i-form-item>
                    <i-form-item :label="$t('validation.attributes.enum_key')" name="enum_key" required>
                        <i-input v-model="form.enum_key" :placeholder="$t('validation.attributes.enum_key')" />
                    </i-form-item>
                    <i-form-item :label="$t('validation.attributes.input_type')" name="input_type">
                        <i-input
                            v-model="form.input_type"
                            :placeholder="$t('validation.attributes.input_type')"
                        />
                    </i-form-item>

                    <select-input-enumerate-type
                        v-if="canReadTypes"
                        v-model="form.type_id"
                        :label="$t('validation.attributes.type')"
                        name="type_id"
                        @change="(val) => setType(val)"
                    />

                    <i-form-item :label="$t('validation.attributes.is_filter')" name="is_filter">
                        <i-switch
                            v-model="form.is_filter"
                            :text-on="$t('text.turn-on')"
                            :text-off="$t('text.turn-off')"
                        />
                    </i-form-item>

                    <i-form-item :label="$t('validation.attributes.status')" name="status">
                        <i-switch
                            v-model="form.status"
                            :text-on="$t('text.turn-on')"
                            :text-off="$t('text.turn-off')"
                        />
                    </i-form-item>
                </i-form>

                <div class="flex justify-end space-x-3">
                    <i-button size="base" @click="resetForm">
                        <span><i-icon class="size-4" icon="close" /></span>
                        <span>{{ $t('nav.b.cancel') }}</span>
                    </i-button>
                    <i-button size="base" :loading="btnState" danger variant="primary" @click="submit">
                        <span><i-icon icon="content-save" /></span>
                        <span>{{ $t('nav.b.save') }}</span>
                    </i-button>
                </div>
            </div>
            <div :class="canSave ? 'col-span-1 lg:col-span-2' : 'col-span-full'">
                <div class="mb-3 flex flex-wrap items-start gap-2">
                    <select-input-enumerate-type
                        v-if="canReadTypes"
                        v-model="filters.type_id"
                        class="m-0"
                        :label="$t('validation.attributes.type')"
                        name="type_id"
                    />
                    <i-input
                        v-model="filters.keyword"
                        allow-clear
                        class="w-full md:w-72"
                        :placeholder="$t('text.f.search')"
                    />
                    <i-button size="base" @click="clearFilters">{{ $t('nav.b.clear') }}</i-button>
                    <div v-if="rule('enumerate.update')" class="ml-auto">
                        <i-popconfirm
                            :cancel-text="$t('nav.b.cancel')"
                            :ok-text="$t('nav.b.generate')"
                            :title="$t('text.enumerate.generate_prompt')"
                            @confirm="generateEnums"
                        >
                            <i-button size="base"
                                :disabled="generateLoading"
                                :loading="generateLoading"
                                variant="primary"
                            >
                                <span><i-icon class="size-4" icon="cog-sync" /></span>
                                <span>{{ $t('text.enumerate.generate_button') }}</span>
                            </i-button>
                        </i-popconfirm>
                    </div>
                </div>
                <i-table
                    :columns="columns"
                    :data-source="sortedRows"
                    :loading="isLoading || isFetching"
                    :pagination="pagination"
                    size="small"
                    @change="handleTableChange"
                >
                    <template #headerCell="{ column }">
                        <template v-if="Array.isArray(column.title)">
                            {{ column.title.map((t) => $t(t)).join(' ') }}
                        </template>
                    </template>
                    <template #bodyCell="{ column: col, record: row }">
                        <template v-if="col.key === 'name'">
                            <span v-if="rule('enumerate.update')" class="is-primary" role="button" @click="editEnum(row)">
                                {{ row.name }}
                            </span>
                            <span v-else>{{ row.name }}</span>
                            <span class="block text-green-600 dark:text-success-ink italic"
                                >({{ row.enum_key }}) / {{ row.name_alias }}</span
                            >
                        </template>
                        <template v-else-if="col.key === 'type'">
                            <span class="text-gray-700 dark:text-ink-muted font-medium">{{ row.type }}</span>
                            <span class="block text-green-600 dark:text-success-ink font-medium">{{
                                row.input_type
                            }}</span>
                        </template>
                        <template v-else>
                            <span v-if="row.id > 0" class="float-right flex items-end space-x-3">
                                <!-- View & Report -->
                                <template v-if="rule('enumerate.update')">
                                    <i-tooltip
                                        :title="$t('nav.b.edit')"
                                        placement="top"
                                    >
                                        <span
                                            class="text-blue-500 cursor-pointer"
                                            @click="editEnum(row)"
                                        >
                                            <i-icon class="size-4" icon="edit" />
                                        </span>
                                    </i-tooltip>
                                </template>
                                <template v-if="rule('enumerate.delete')">
                                    <i-popconfirm
                                        :title="$t('text.del-confirm')"
                                        :ok-text="$t('nav.b.delete')"
                                        :cancel-text="$t('nav.b.cancel')"
                                        ok-type="danger"
                                        @confirm="() => deleteEnum(row.id)"
                                    >
                                        <span class="cursor-pointer text-rose-500">
                                            <i-icon class="size-4" icon="delete" />
                                        </span>
                                    </i-popconfirm>
                                </template>
                            </span>
                        </template>
                    </template>
                </i-table>
            </div>
        </div>
    </div>
    <no-permission-error v-else></no-permission-error>
</template>

<script setup>
import { computed, defineComponent, reactive, ref, watch } from 'vue'
import { debounce } from 'lodash-es'
import { message } from '@ispa-tech/element-vue'
import { useI18n } from 'vue-i18n'
import { iAlert, rule } from '@/mixins'
import { storeEnumerate, updateEnumerate } from '@/libs'
import { useEnumerates } from '@/hooks'
import ajax from '@/ajax'

defineComponent({
    name: 'SettingEnumerate',
})

const { t } = useI18n()

const btnState = ref(false)
const filterDefaults = {
    type_id: null,
    keyword: '',
    page: 1,
    per_page: 20,
}
const filters = reactive({ ...filterDefaults })
const requestParams = reactive({})

const syncRequestParams = () => {
    requestParams.page = filters.page
    requestParams.per_page = filters.per_page
    if (filters.type_id) {
        requestParams.type_id = filters.type_id
    } else {
        delete requestParams.type_id
    }
    const keyword = (filters.keyword || '').trim()
    if (keyword) {
        requestParams.keyword = keyword
    } else {
        delete requestParams.keyword
    }
}

syncRequestParams()

const { data, isLoading, isFetching, refetch } = useEnumerates(requestParams, {
    refetchOnWindowFocus: false,
    enabled: computed(() => rule('enumerate.viewAny')),
})
const columns = ref([
    {
        key: 'name',
        title: ['validation.attributes.name', 'nav.a.enumerates'],
    },
    {
        key: 'type',
        title: ['validation.attributes.type'],
    },
    { key: 'action', align: 'right' },
])
const extractItems = (payload) => {
    if (Array.isArray(payload)) {
        return payload
    }

    if (payload?.data && Array.isArray(payload.data)) {
        return payload.data
    }

    return []
}
const rows = computed(() => extractItems(data?.value || []))
const sortedRows = computed(() =>
    [...rows.value].sort((a, b) => {
        return b.id - a.id
    })
)
const pagination = computed(() => {
    const meta = data?.value || {}
    return {
        current: meta.current_page || filters.page,
        total: meta.total || rows.value.length,
        pageSize: meta.per_page || filters.per_page,
        showSizeChanger: true,
        pageSizeOptions: ['10', '20', '50', '100'],
    }
})

const handleTableChange = (pager) => {
    if (!pager) {
        return
    }
    filters.page = pager.current || filters.page
    filters.per_page = pager.pageSize || filters.per_page
}

const clearFilters = () => {
    filters.type_id = null
    filters.keyword = ''
    filters.page = 1
    syncRequestParams()
    refetch()
}

watch(
    () => filters.type_id,
    () => {
        const shouldRefetch = filters.page === 1
        filters.page = 1
        syncRequestParams()
        if (shouldRefetch) {
            refetch()
        }
    }
)

let suppressKeywordWatch = false
const applyKeywordFilter = debounce(() => {
    const trimmed = (filters.keyword || '').trim()
    if (trimmed !== filters.keyword) {
        suppressKeywordWatch = true
        filters.keyword = trimmed
        return
    }
    if (filters.page !== 1) {
        filters.page = 1
        syncRequestParams()
        return
    }
    syncRequestParams()
    refetch()
}, 300)

watch(
    () => filters.keyword,
    () => {
        if (suppressKeywordWatch) {
            suppressKeywordWatch = false
            return
        }
        applyKeywordFilter()
    }
)

watch(
    () => [filters.page, filters.per_page],
    () => {
        syncRequestParams()
        refetch()
    }
)

/** Form defaults. */
const formDefault = () => {
    return {
        id: 0,
        name: null,
        name_alias: null,
        enum_key: null,
        type: null,
        type_id: null,
        input_type: null,
        is_filter: false,
        status: false,
    }
}
const form = ref(formDefault())
/** The type pickers read the enumerate types as soon as they are drawn. */
const canReadTypes = computed(() => rule('enumerates_type.viewAny'))
/**
 * The form creates a value, or updates the one picked from the list: each needs its own key. The server refuses a new
 * value without a type, and only the type picker can give one, so creating also needs the types.
 */
const canSave = computed(() =>
    form.value.id > 0 ? rule('enumerate.update') : rule('enumerate.create') && canReadTypes.value
)
/** Load the selected enum into the form. */
const editEnum = (item) => {
    form.value = Object.assign(formDefault(), item)
    form.value.type_id = parseInt(item.type_id)
}
/** Submit the create or update form. */
const submit = async () => {
    if (btnState.value) {
        return
    }
    btnState.value = true

    if (form.value.id > 0) {
        await updateEnumerate(form.value.id, form.value)
            .then((res) => {
                if (res.status === 'success') {
                    refetch()
                }
                if (res.message) {
                    iAlert(res)
                }
            })
            .catch((err) => {
                iAlert(err, true)
            })
            .finally(() => {
                btnState.value = false
            })
    } else {
        await storeEnumerate(form.value)
            .then((res) => {
                if (res.status === 'success') {
                    resetForm()
                    refetch()
                }
                if (res.message) {
                    iAlert(res)
                }
            })
            .catch((err) => {
                iAlert(err, true)
            })
            .finally(() => {
                btnState.value = false
            })
    }
}
/** Delete a value after the confirmation. */
const deleteEnum = (id) => {
    ajax.delete(`enumerate/${id}`)
        .then((res) => {
            if (res.data.status === 'success') {
                if (form.value.id === id) {
                    resetForm()
                }
                refetch()
            }
            if (res.data.message) {
                iAlert(res.data)
            }
        })
        .catch((err) => {
            iAlert(err, true)
        })
}
/** Reset the form. */
const resetForm = () => {
    form.value = formDefault()
}

const generateLoading = ref(false)
const generateEnums = async () => {
    generateLoading.value = true
    try {
        const res = await ajax.post('enumerate/generate')
        if (res.data?.data?.success) {
            message.success(res.data?.data.message || t('text.generate.success'))
        } else {
            message.error(res.data?.data?.message || t('text.generate.failed'))
        }
    } catch (err) {
        if (err.response?.status === 429) {
            message.warning(t('text.generate.running'))
        } else {
            message.error(err.response?.data?.message || t('text.generate.failed'))
        }
    } finally {
        generateLoading.value = false
    }
}

/** Update type metadata from the selected enum type. */
const setType = (type = {}) => {
    if (type && type.id) {
        form.value.type_id = type.id
        form.value.type = type.key_name
    }
}
</script>
