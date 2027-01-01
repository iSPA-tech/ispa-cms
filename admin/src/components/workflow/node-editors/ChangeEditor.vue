<template>
    <div class="change-editor rounded-lg border border-solid border-border bg-surface p-2.5 space-y-3">
        <div class="space-y-1">
            <p class="text-sm font-semibold text-ink-muted mb-1">{{ t('text.workflow.editor.target_expr') }}</p>
            <ExpressionEditor
                v-model:model-value="config.targetExpr"
                variant="pick"
                :placeholder="'vars.customer'"
                :model-class="rootModel"
                :disabled="readOnly"
            />
            <p class="text-xs text-ink-faint">{{ t('text.workflow.editor.change.target_expr_hint') }}</p>
        </div>

        <div class="space-y-2">
            <div class="flex items-center justify-between">
                <p class="text-sm font-semibold text-ink-muted">{{ t('text.workflow.editor.change.changes') }}</p>
                <i-button variant="dashed" size="xs" @click="addChange" :disabled="readOnly">
                    <template #icon><i-icon icon="plus" class="size-3.5" /></template>
                    {{ t('text.workflow.editor.change.add_change') }}
                </i-button>
            </div>
            <div v-if="!config.changes.length" class="text-xs text-ink-faint">{{ t('text.workflow.editor.change.no_changes_yet') }}</div>
            <div
                v-for="(c, idx) in config.changes"
                :key="c.__id"
                class="rounded border border-border p-3 bg-bg space-y-2"
            >
                <div class="grid grid-cols-1 md:grid-cols-6 gap-2 items-center">
                    <i-select
                        v-if="fieldOptions.length"
                        v-model="c.field"
                        :options="fieldOptions"
                        show-search
                        :placeholder="t('text.workflow.editor.create_object.field_placeholder')"
                        class="md:col-span-2"
                        @change="emitConfig"
                        :disabled="readOnly"
                    />
                    <i-input
                        v-else
                        v-model="c.field"
                        :placeholder="t('text.workflow.editor.create_object.field_name_placeholder')"
                        class="md:col-span-2"
                        @change="emitConfig"
                        :disabled="readOnly"
                    />
                    <ExpressionEditor
                        class="md:col-span-4"
                        v-model:model-value="c.valueExpr"
                        :placeholder="'true'"
                        :model-class="rootModel"
                        :disabled="readOnly"
                    />
                </div>
                <div class="md:col-span-6 flex justify-end">
                    <i-button size="xs" danger @click="removeChange(idx)" :disabled="readOnly"
                        >
                        <template #icon><i-icon icon="trash-can-outline" class="size-3.5" /></template>
                        {{ t('text.workflow.editor.remove') }}
                    </i-button>
                </div>
            </div>
        </div>

        <i-checkbox v-model="config.save" @change="emitConfig" :disabled="readOnly">
            {{ t('text.workflow.editor.create_object.save_immediately') }}
        </i-checkbox>
    </div>
</template>

<script setup>
import { nanoid } from 'nanoid'
import { reactive, watch, computed } from 'vue'
import { useI18n } from 'vue-i18n'
import ExpressionEditor from '@/components/workflow/inputs/ExpressionEditor.vue'
import { fetchModelSchema } from '@/services/workflowApi'

const props = defineProps({
    modelValue: {
        type: Object,
        default: () => ({}),
    },
    rootModel: {
        type: String,
        default: '',
    },
    readOnly: {
        type: Boolean,
        default: false,
    },
})

const emit = defineEmits(['update:modelValue'])

const { t } = useI18n()

const config = reactive({
    targetExpr: 'vars.customer',
    changes: [],
    save: true,
    ...(props.modelValue || {}),
})

watch(
    () => props.modelValue,
    (val) => {
        Object.assign(config, {
            targetExpr: val?.targetExpr || 'vars.customer',
            changes: (val?.changes || []).map((c) => ({ __id: nanoid(), ...c })),
            save: val?.save ?? true,
        })
    },
    { immediate: true, deep: true }
)

const emitConfig = () => {
    emit('update:modelValue', {
        targetExpr: config.targetExpr,
        changes: config.changes.map(({ __id, ...rest }) => rest),
        save: config.save,
    })
}

const addChange = () => {
    config.changes.push({
        __id: nanoid(),
        field: '',
        valueExpr: '',
    })
    emitConfig()
}

const removeChange = (idx) => {
    config.changes.splice(idx, 1)
    emitConfig()
}

const schema = reactive({ fields: [] })
const fieldOptions = computed(() =>
    (schema.fields || []).map((f) => ({ label: f.name, value: f.name }))
)

const loadSchema = async () => {
    const model = props.rootModel
    if (!model) {
        schema.fields = []
        return
    }
    try {
        const res = await fetchModelSchema(model)
        schema.fields = res?.fields || []
    } catch (error) {
        schema.fields = []
    }
}

watch(
    () => props.rootModel,
    () => {
        loadSchema()
    },
    { immediate: true }
)
</script>
