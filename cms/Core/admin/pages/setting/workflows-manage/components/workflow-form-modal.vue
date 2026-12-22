<!--
  Copyright (c) 2025 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <i-modal
        v-model="state.open"
        :title="
            $t(state.isEdit ? 'text.workflow.form.update_title' : 'text.workflow.form.create_title')
        "
        :keyboard="false"
        :maskClosable="false"
        :confirm-loading="state.loading"
        destroy-on-close
        width="640px"
        @cancel="closeForm"
    >
        <i-form
            id="workflowForm"
            ref="formRef"
            :model="form"
            :rules="formRules"
            layout="vertical"
            @finish="submitForm"
            @finish-failed="finishFailed"
        >
            <div class="grid gap-4 md:grid-cols-2">
                <i-form-item :label="$t('validation.attributes.name')" name="name">
                    <i-input v-model="form.name" :placeholder="$t('validation.attributes.name')" />
                </i-form-item>
                <i-form-item :label="$t('validation.attributes.slug')" name="slug">
                    <i-input
                        v-model="form.slug"
                        :placeholder="$t('validation.attributes.slug')"
                        @focus="slugTouched = true"
                    />
                </i-form-item>
            </div>

            <i-form-item :label="$t('validation.attributes.tags')">
                <i-select
                    v-model="form.tags"
                    mode="tags"
                    :options="tagOptions"
                    allow-clear
                    :placeholder="$t('text.workflow.form.tags_placeholder')"
                />
            </i-form-item>

            <div class="grid gap-4 md:grid-cols-[minmax(0,1fr)_auto] md:items-center">
                <i-form-item :label="$t('validation.attributes.description')" class="mb-0 md:mb-4">
                    <i-textarea
                        v-model="form.description"
                        :rows="3"
                        :placeholder="$t('text.workflow.form.description_placeholder')"
                    />
                </i-form-item>
                <i-form-item :label="$t('text.workflow.form.active')" class="mb-0 md:text-center">
                    <i-switch v-model="form.is_active" />
                </i-form-item>
            </div>
            <i-collapse :bordered="false" class="mt-2 bg-transparent" data-testid="workflow-form-advanced">
                <i-collapse-panel key="advanced" :header="$t('text.workflow.form.advanced')" force-render>
                    <p class="mb-3 text-xs text-ink-faint">{{ $t('text.workflow.form.advanced_hint') }}</p>
                    <div class="grid gap-4 md:grid-cols-2">
                        <i-form-item :label="$t('text.workflow.form.trigger_event')" name="trigger_event">
                            <i-auto-complete
                                v-model="form.trigger_event"
                                :options="triggerOptions"
                                :placeholder="'order.created'"
                                allow-clear
                            />
                        </i-form-item>
                        <i-form-item :label="$t('text.workflow.form.target_entity')" name="target_entity_type">
                            <i-auto-complete
                                v-model="form.target_entity_type"
                                :options="targetOptions"
                                :placeholder="'App\\\\Models\\\\Order'"
                                allow-clear
                            />
                        </i-form-item>
                    </div>
                </i-collapse-panel>
            </i-collapse>
        </i-form>

        <template #footer>
            <div class="flex flex-nowrap items-center justify-end gap-2">
                <i-button size="base" :icon="h(IIcon, { icon: 'close-circle-outline', class: 'size-4' })" @click="closeForm">
                    {{ $t('nav.b.cancel') }}
                </i-button>
                <i-button size="base"
                    variant="primary"
                    :icon="h(IIcon, { icon: 'content-save-outline', class: 'size-4' })"
                    form="workflowForm"
                    native-type="submit"
                    :loading="state.loading"
                    :disabled="state.loading"
                >
                    {{ state.isEdit ? $t('nav.b.save') : $t('nav.b.create') }}
                </i-button>
            </div>
        </template>
    </i-modal>
</template>

<script setup>
import { IIcon } from '@ispa-tech/element-vue'
import { computed, h, nextTick, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { finishFailed, iAlert } from '@/mixins'
import { storeWorkflow, updateWorkflow } from '@/libs'

defineOptions({
    name: 'WorkflowFormModal',
})

const props = defineProps({
    tagOptions: {
        type: Array,
        default: () => [],
    },
    triggerOptions: {
        type: Array,
        default: () => [],
    },
    targetOptions: {
        type: Array,
        default: () => [],
    },
    activationState: {
        type: Object,
        default: () => ({}),
    },
})

const emit = defineEmits(['saved'])

const { t } = useI18n()
const formRef = ref()
const slugTouched = ref(false)

const formDefault = () => ({
    id: 0,
    uuid: '',
    name: '',
    slug: '',
    trigger_event: '',
    target_entity_type: '',
    description: '',
    is_active: true,
    tags: [],
})

const form = reactive(formDefault())

const state = reactive({
    open: false,
    loading: false,
    isEdit: false,
})

const formRules = computed(() => ({
    name: [
        {
            required: true,
            message: t('validation.required', { a: t('validation.attributes.name') }),
            trigger: 'blur',
        },
    ],
    slug: [
        {
            required: true,
            message: t('validation.required', { a: t('validation.attributes.slug') }),
            trigger: 'blur',
        },
        {
            pattern: /^[a-z0-9-_.]+$/,
            message: t('text.workflow.form.slug_rule'),
            trigger: 'blur',
        },
    ],
}))

const resetForm = () => {
    Object.assign(form, formDefault())
    slugTouched.value = false
    state.loading = false
}

const closeForm = () => {
    state.open = false
}

watch(
    () => state.open,
    (open) => {
        if (!open) {
            nextTick(() => {
                formRef.value?.resetFields?.()
                resetForm()
            })
        }
    }
)

const generateSlug = (value = '') =>
    value
        .toString()
        .normalize('NFKD')
        .replace(/[\u0300-\u036f]/g, '')
        // \u0111/\u0110 are letters of their own, not d plus a mark: NFKD leaves them, and the next line used to drop them.
        .replace(/\u0111/g, 'd')
        .replace(/\u0110/g, 'D')
        .replace(/[^a-zA-Z0-9\s-_.]/g, '')
        .trim()
        .replace(/\s+/g, '-')
        .replace(/-+/g, '-')
        .toLowerCase()

watch(
    () => form.name,
    (val) => {
        if (!state.isEdit && !slugTouched.value) {
            form.slug = generateSlug(val || '')
        }
    }
)

const openCreate = () => {
    resetForm()
    state.isEdit = false
    state.open = true
    nextTick(() => formRef.value?.clearValidate?.())
}

const openEdit = (workflow) => {
    if (!workflow) return
    state.isEdit = true
    state.open = true
    Object.assign(form, {
        id: workflow.id,
        uuid: workflow.uuid || '',
        name: workflow.name,
        slug: workflow.slug,
        trigger_event: workflow.trigger_event,
        target_entity_type: workflow.target_entity_type,
        description: workflow.description,
        is_active: props.activationState?.[workflow.id] ?? workflow.is_active,
        tags: [...(workflow.tags || [])],
    })
    slugTouched.value = true
    nextTick(() => formRef.value?.clearValidate?.())
}

// A workflow that starts from a step of the "Start" group needs no event or record type; the API still wants both.
const DEFAULT_TRIGGER_EVENT = 'manual'
const DEFAULT_TARGET_ENTITY = 'none'

const submitForm = () => {
    if (state.loading) return
    formRef.value
        ?.validate()
        .then(async () => {
            state.loading = true
            const payload = {
                name: form.name,
                slug: form.slug,
                trigger_event: (form.trigger_event || '').trim() || DEFAULT_TRIGGER_EVENT,
                target_entity_type: (form.target_entity_type || '').trim() || DEFAULT_TARGET_ENTITY,
                description: form.description,
                is_active: form.is_active,
                tags: form.tags,
            }

            try {
                let res
                if (state.isEdit) {
                    res = await updateWorkflow(form.uuid, payload)
                } else {
                    res = await storeWorkflow({
                        ...payload,
                        nodes: [],
                    })
                }

                if (res?.status === 'success') {
                    iAlert(res)
                    closeForm()
                    emit('saved', {
                        workflow: res?.data || null,
                        slug: payload.slug,
                        mode: state.isEdit ? 'edit' : 'create',
                        openBuilder: !state.isEdit,
                    })
                } else {
                    iAlert(res, true)
                }
            } catch (error) {
                iAlert(error, true)
            } finally {
                state.loading = false
            }
        })
        .catch(finishFailed)
}

defineExpose({
    openCreate,
    openEdit,
    closeForm,
})
</script>
