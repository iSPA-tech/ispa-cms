<!--
  Copyright (c) 2025 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <template v-if="rule('meta_class.viewAny')" class="px-2 md:px-1 py-4 mb-12">
        <div class="flex items-center">
            <h2 class="text-xl font-bold mb-4 md:mb-6 flex-1">{{ $t('nav.a.meta_classes') }}</h2>
            <div>
                <i-button v-if="rule('meta_class.create')" variant="outline-green" size="base" :icon="h(IIcon, { icon: 'plus', class: 'size-4' })"  @click="createClass">
                    {{ $t('nav.b.create') }} {{ $t('nav.a.meta_classes') }}
                </i-button>
            </div>
        </div>

        <i-table :columns="columns" :data-source="dataRef || []" size="small">
            <template #headerCell="{ column }">
                <template v-if="Array.isArray(column.title)">
                    {{ column.title.map((t) => $t(t)).join(' ') }}
                </template>
            </template>
            <template #bodyCell="{ column: col, record: row }">
                <template v-if="col.key === 'name'">
                    <p class="m-0">{{ row.name }}</p>
                    <p class="text-gray-400 text-sm m-0">
                        {{ row.options.length }}
                        {{ $t('nav.a.meta_attributes') }}
                    </p>
                </template>
                <template v-if="col.key === 'target'">
                    <span class="font-semibold hover:text-ink" role="button">
                        {{ metaTargetLabel(row.target) }}
                    </span>
                </template>
                <template v-if="col.key === 'enumerate'">
                    <span class="font-semibold hover:text-ink" role="button">
                        {{ metaTypeLabel(row.type) }}
                    </span>
                </template>
                <template v-if="col.key === 'action'">
                    <i-tooltip v-if="rule('meta_class.update')" :title="$t('nav.b.edit')">
                        <i-button variant="link" size="base"
                            :icon="h(IIcon, { icon: 'pencil-outline', class: 'size-4' })"
                            @click="editClass(row.id)"
                        />
                    </i-tooltip>
                </template>
            </template>
        </i-table>

        <i-modal
            v-model="modalState"
            :title="`${$t(form.id > 0 ? 'nav.b.update' : 'nav.b.create')} ${$t('nav.a.meta_classes')}`"
            :width="$isMobile() ? '100%' : '50%'"
        >
            <i-form
                id="metaClassForm"
                :model="form"
                :rules="formRule"
                layout="vertical"
                @finish="submitForm"
                @finish-failed="finishFailed"
            >
                <select-input-translate
                    v-model="form.name"
                    :label="`${$t('validation.attributes.name')} (${$t('nav.a.meta_classes')})`"
                    name="name"
                    required
                />

                <div class="grid gap-x-3 grid-cols-2 pick-color">
                    <i-form-item :label="$t('validation.attributes.target')" name="target">
                        <i-select
                            v-model="form.target"
                            :placeholder="$t('text.select')"
                            class="w-full"
                        >
                            <i-select-option value="User">{{ $t('text.setting.meta_class.target_user') }}</i-select-option>
                            <i-select-option value="Product">{{ $t('text.setting.meta_class.target_product') }}</i-select-option>
                            <i-select-option value="Place">{{ $t('text.setting.meta_class.target_place') }}</i-select-option>
                            <i-select-option value="Item">{{ $t('text.setting.meta_class.target_item') }}</i-select-option>
                            <i-select-option value="Service">{{ $t('text.setting.meta_class.target_service') }}</i-select-option>
                            <i-select-option value="Order">{{ $t('text.setting.meta_class.target_order') }}</i-select-option>
                        </i-select>
                    </i-form-item>

                    <i-form-item :label="$t('validation.attributes.type')" name="type">
                        <i-select v-model="form.type" :placeholder="$t('text.select')">
                            <i-select-option value="class">{{ $t('text.setting.meta_class.type_class') }}</i-select-option>
                            <i-select-option value="group">{{ $t('text.setting.meta_class.type_group') }}</i-select-option>
                        </i-select>
                    </i-form-item>

                    <i-form-item
                        v-if="form.type === 'group'"
                        :label="$t('validation.attributes.parent_id')"
                        name="parent_id"
                    >
                        <i-select v-model="form.parent_id" :placeholder="$t('text.select')">
                            <i-select-option
                                :label="$t('text.select')"
                                :value="0"
                                disabled
                            ></i-select-option>
                        </i-select>
                    </i-form-item>
                </div>

                <select-input-meta-attribute
                    v-model="form.options"
                    :label="$t('nav.a.meta_attributes')"
                    multiple="multiple"
                    name="options"
                    required
                />
            </i-form>

            <template #footer>
                <div class="flex flex-nowrap items-center justify-end gap-2">
                    <i-button size="base"
                        :icon="h(IIcon, { icon: 'ban', class: 'size-4' })"
                        @click="closeModal"
                    >
                        {{ $t('nav.b.cancel') }}
                    </i-button>
                    <i-button v-if="canSave" size="base"
                        :disabled="btnState"
                        :icon="h(IIcon, { icon: 'content-save-outline', class: 'size-4' })"
                        :loading="btnState"
                        danger
                        form="metaClassForm"
                        native-type="submit"
                        variant="primary"
                    >
                        {{ $t('nav.b.save') }}
                    </i-button>
                </div>
            </template>
        </i-modal>
    </template>
    <no-permission-error v-else></no-permission-error>
</template>

<script setup>
import { IIcon } from '@ispa-tech/element-vue'
import { computed, defineComponent, h, onMounted, ref, watch } from 'vue'
import { finishFailed, iAlert, objectAssignOnlyByKeyHasValue, rule } from '@/mixins'
import ajax from '@/ajax'
import { useMetaClasses } from '@/hooks'
import { getMetaClass } from '@/libs'
import { isEmpty } from 'lodash-es'
import { Form } from '@ispa-tech/element-vue'
import { useI18n } from 'vue-i18n'

const useForm = Form.useForm
const { t } = useI18n()

const metaTargetKeys = {
    User: 'text.setting.meta_class.target_user',
    Product: 'text.setting.meta_class.target_product',
    Place: 'text.setting.meta_class.target_place',
    Item: 'text.setting.meta_class.target_item',
    Service: 'text.setting.meta_class.target_service',
    Order: 'text.setting.meta_class.target_order',
}
const metaTypeKeys = {
    class: 'text.setting.meta_class.type_class',
    group: 'text.setting.meta_class.type_group',
}
const metaTargetLabel = (target) => (metaTargetKeys[target] ? t(metaTargetKeys[target]) : target)
const metaTypeLabel = (type) => (metaTypeKeys[type] ? t(metaTypeKeys[type]) : type)

defineComponent({
    name: 'SettingMetaClass',
})

const dataRef = ref([])
const { data: dataResponse, refetch } = useMetaClasses(
    {},
    { enabled: computed(() => rule('meta_class.viewAny')) }
)
const columns = [
    {
        key: 'name',
        title: ['nav.a.meta_attributes'],
    },
    {
        key: 'target',
        title: ['validation.attributes.target'],
    },
    {
        key: 'enumerate',
        title: ['validation.attributes.enumerate_id'],
    },
    {
        key: 'action',
        align: 'right',
    },
]
const modalState = ref(false)
const editClass = async (id) => {
    const data = await getMetaClass(id, true)
    setForm(data)
    openModal()
}
const createClass = () => {
    // The form keeps the class edited last; an unsaved new class stays as it was typed.
    if (form.value.id > 0) {
        resetForm()
    }
    openModal()
}
const setForm = (data) => {
    form.value = data
}
const closeModal = () => {
    modalState.value = false
}
const openModal = () => {
    modalState.value = true
}

const dialogState = ref(false)
const formDefault = () => {
    return {
        id: 0,
        name: null,
        target: 'User',
        type: 'class',
        parent_id: null,
        user_id: null,
        options: [],
    }
}
const form = ref(formDefault())
const canSave = computed(() => rule(form.value.id > 0 ? 'meta_class.update' : 'meta_class.create'))
const formRule = ref({})
const { resetFields, clearValidate } = useForm(form, formRule)
const selectedList = ref([])
const btnState = ref(false)
const resetForm = () => {
    form.value = formDefault()

    resetFields()
    clearValidate()
}
const submitForm = (data = {}) => {
    if (btnState.value) {
        return
    }

    const value = objectAssignOnlyByKeyHasValue(form.value, data)
    btnState.value = true
    const call =
        form.value.id > 0
            ? ajax.put('meta-class/' + value.id, value)
            : ajax.post('meta-class', value)

    call.then((res) => {
        if (res?.status === 'success') {
            if (value.id < 1) {
                resetForm()
                //  Re-call the list
                // refetch()
            }
        }
        if (res?.message) {
            iAlert(res.data)
        }
    }).finally(() => {
        btnState.value = false
    })
}

const openDialog = () => {
    dialogState.value = true
}

onMounted(() => {
    //  No need to get options of attributes
})

watch(
    () => dataResponse.value,
    (val) => {
        dataRef.value = val
    }
)
</script>
