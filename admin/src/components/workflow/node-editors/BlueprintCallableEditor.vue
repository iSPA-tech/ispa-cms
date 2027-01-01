<template>
    <div class="blueprint-editor rounded-lg border border-solid border-border bg-surface p-2.5 space-y-3">
        <div class="grid grid-cols-1 md:grid-cols-3 gap-3 items-start">
            <div>
                <p class="text-sm font-semibold text-ink-muted mb-1">{{ t('text.workflow.editor.blueprint.type') }}</p>
                <i-select v-model="cfg.callableType" :options="typeOptions" @change="emitConfig" :disabled="readOnly" />
            </div>
            <div>
                <p class="text-sm font-semibold text-ink-muted mb-1">{{ t('text.workflow.editor.blueprint.class') }}</p>
                <i-select
                    show-search
                    v-model="cfg.class"
                    :options="classOptions"
                    :placeholder="t('text.workflow.editor.blueprint.select_class')"
                    @change="onClassChange"
                    :disabled="readOnly"
                />
            </div>
            <div v-if="cfg.callableType === 'service'">
                <p class="text-sm font-semibold text-ink-muted mb-1">{{ t('text.workflow.editor.blueprint.method') }}</p>
                <i-select
                    show-search
                    v-model="cfg.method"
                    :options="methodOptions"
                    :placeholder="t('text.workflow.editor.blueprint.select_method')"
                    @change="emitConfig"
                    :disabled="readOnly"
                />
            </div>
        </div>

        <div v-if="cfg.callableType === 'job'" class="grid grid-cols-1 md:grid-cols-3 gap-3 items-center">
            <div>
                <p class="text-sm font-semibold text-ink-muted mb-1">{{ t('text.workflow.editor.blueprint.mode') }}</p>
                <i-select v-model="cfg.execution.mode" :options="modeOptions" @change="emitConfig" :disabled="readOnly" />
                <p class="text-xs text-warning-ink">{{ t('text.workflow.editor.blueprint.async_warning_short') }}</p>
            </div>
            <div v-if="cfg.execution.mode === 'async'">
                <p class="text-sm font-semibold text-ink-muted mb-1">{{ t('text.workflow.editor.blueprint.queue') }}</p>
                <i-input
                    v-model="cfg.execution.queue"
                    :placeholder="t('text.workflow.editor.blueprint.queue_placeholder')"
                    @change="emitConfig"
                    :disabled="readOnly"
                />
            </div>
            <div v-if="cfg.execution.mode === 'async'">
                <p class="text-sm font-semibold text-ink-muted mb-1">{{ t('text.workflow.editor.blueprint.connection') }}</p>
                <i-input
                    v-model="cfg.execution.connection"
                    :placeholder="t('text.workflow.editor.blueprint.connection_placeholder')"
                    @change="emitConfig"
                    :disabled="readOnly"
                />
            </div>
        </div>

        <div>
            <div class="flex items-center justify-between mb-1">
                <p class="text-sm font-semibold text-ink-muted">{{ t('text.workflow.editor.blueprint.arguments_mapping') }}</p>
                <i-button variant="dashed" size="xs" @click="addArg">
                    <template #icon><i-icon icon="plus" class="size-3.5" /></template>
                    {{ t('text.workflow.editor.blueprint.add_argument') }}
                </i-button>
            </div>
            <div v-if="argList.length === 0" class="text-xs text-ink-faint">
                {{ t('text.workflow.editor.blueprint.no_arguments_mapped') }}
            </div>
            <div
                v-for="(arg, idx) in argList"
                :key="arg.__id"
                class="grid grid-cols-1 md:grid-cols-3 gap-2 items-center mb-2"
            >
                <i-input v-model="arg.name" readonly class="md:col-span-1" />
                <i-input
                    v-model="arg.expr"
                    :placeholder="t('text.workflow.editor.blueprint.argument_expr_placeholder')"
                    class="md:col-span-2"
                    @change="emitConfig"
                />
                <div class="md:col-span-3 flex justify-end">
                    <i-button size="xs" danger @click="removeArg(idx)">
                        <template #icon><i-icon icon="trash-can-outline" class="size-3.5" /></template>
                        {{ t('text.workflow.editor.remove') }}
                    </i-button>
                </div>
            </div>
        </div>

        <div>
            <p class="text-sm font-semibold text-ink-muted mb-1">{{ t('text.workflow.editor.store_as') }}</p>
            <i-input
                v-model="cfg.storeAs"
                :placeholder="t('text.workflow.editor.blueprint.store_as_placeholder')"
                @change="emitConfig"
                :disabled="readOnly"
            />
            <p class="text-xs" :class="storeAsValid ? 'text-success-ink' : 'text-red-600 dark:text-danger-ink'">
                {{ t('text.workflow.editor.store_as_hint_optional') }}
            </p>
        </div>

        <div v-if="warning" class="text-xs text-warning-ink">{{ warning }}</div>
    </div>
</template>

<script setup>
import { computed, reactive, watch } from 'vue'
import { nanoid } from 'nanoid'
import { useI18n } from 'vue-i18n'

const props = defineProps({
    modelValue: {
        type: Object,
        default: () => ({}),
    },
    blueprintCatalog: {
        type: Array,
        default: () => [],
    },
    readOnly: {
        type: Boolean,
        default: false,
    },
})

const emit = defineEmits(['update:modelValue'])
const { t } = useI18n()

const cfg = reactive({
    callableType: 'service',
    class: '',
    method: '',
    argsMapping: {},
    execution: {
        mode: 'sync',
        queue: '',
        connection: '',
        delay: null,
    },
    storeAs: '',
    ...(props.modelValue || {}),
})

const typeOptions = computed(() => [
    { label: t('text.workflow.editor.blueprint.type_option.service'), value: 'service' },
    { label: t('text.workflow.editor.blueprint.type_option.job'), value: 'job' },
    { label: t('text.workflow.editor.blueprint.type_option.command'), value: 'command' },
    { label: t('text.workflow.editor.blueprint.type_option.event'), value: 'event' },
])

const modeOptions = computed(() => [
    { label: t('text.workflow.editor.blueprint.mode_option.sync'), value: 'sync' },
    { label: t('text.workflow.editor.blueprint.mode_option.async'), value: 'async' },
])

const classOptions = computed(() =>
    (props.blueprintCatalog || []).map((item) => ({
        label: item.class || item.short_name || item.display_name || item.class,
        value: item.class,
        category: item.category,
    }))
)

const methodOptions = computed(() => {
    const entry = (props.blueprintCatalog || []).find((i) => i.class === cfg.class)
    const methods = entry?.functions || []

    return methods.map((m) => {
        const hidden = !!m?.ui?.hidden
        const reason =
            m?.ui?.disallowed_reason ||
            (hidden ? t('text.workflow.editor.blueprint.callable_hidden') : '')
        const label = hidden && reason
            ? t('text.workflow.editor.blueprint.hidden_with_reason', { name: m.name, reason })
            : m.name
        return {
            label,
            value: m.name,
            disabled: hidden,
            hidden,
            reason,
        }
    })
})

const argList = reactive([])

const loadArgList = () => {
    argList.splice(0, argList.length)
    Object.entries(cfg.argsMapping || {}).forEach(([name, expr]) => {
        argList.push({ __id: nanoid(), name, expr })
    })
}

watch(
    () => props.modelValue,
    (val) => {
        Object.assign(cfg, {
            callableType: val?.callableType || 'service',
            class: val?.class || '',
            method: val?.method || '',
            argsMapping: val?.argsMapping || {},
            execution: { mode: 'sync', queue: '', connection: '', delay: null, ...(val?.execution || {}) },
            storeAs: val?.storeAs || '',
        })
        loadArgList()
    },
    { immediate: true, deep: true }
)

const emitConfig = () => {
    const argsMapping = {}
    argList.forEach((a) => {
        if (a.name && a.expr) {
            argsMapping[a.name] = a.expr
        }
    })

    emit('update:modelValue', {
        callableType: cfg.callableType,
        class: cfg.class,
        method: cfg.method,
        argsMapping,
        execution: cfg.execution,
        storeAs: cfg.storeAs,
    })
}

const onClassChange = () => {
    cfg.method = ''
    emitConfig()
}

const addArg = () => {
    argList.push({
        __id: nanoid(),
        name: '',
        expr: '',
    })
    emitConfig()
}

const removeArg = (idx) => {
    argList.splice(idx, 1)
    emitConfig()
}

const storeAsValid = computed(() => !cfg.storeAs || cfg.storeAs.startsWith('vars.'))

const currentMethodMeta = computed(() => methodOptions.value.find((m) => m.value === cfg.method))

const warning = computed(() => {
    if (currentMethodMeta.value?.hidden) {
        return (
            currentMethodMeta.value.reason ||
            t('text.workflow.editor.blueprint.callable_hidden_cannot_select')
        )
    }
    if (cfg.callableType === 'job' && cfg.execution.mode === 'async') {
        return t('text.workflow.editor.blueprint.async_warning_long')
    }
    return ''
})
</script>
