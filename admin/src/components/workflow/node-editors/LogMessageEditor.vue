<template>
    <div class="log-message-editor rounded-lg border border-solid border-border bg-surface p-2.5 space-y-3">
        <div class="grid grid-cols-1 md:grid-cols-3 gap-3 items-center">
            <div class="md:col-span-1">
                <p class="text-sm font-semibold text-ink-muted mb-1">{{ t('validation.attributes.level') }}</p>
                <i-select
                    v-model="config.level"
                    :options="levelOptions"
                    :placeholder="t('text.workflow.editor.log_message.level.info')"
                    @change="emitConfig"
                    :disabled="readOnly"
                />
            </div>
            <div class="md:col-span-2 space-y-1">
                <p class="text-sm font-semibold text-ink-muted mb-1">{{ t('text.workflow.editor.message') }}</p>
                <TemplateEditor
                    v-model:model-value="config.message"
                    :placeholder="'Order {{ root.id }} processed'"
                    :disabled="readOnly"
                />
            </div>
        </div>

        <div class="space-y-2">
            <div class="flex items-center justify-between">
                <p class="text-sm font-semibold text-ink-muted">{{ t('text.workflow.editor.log_message.context') }}</p>
                <i-button variant="dashed" size="xs" @click="addContext" :disabled="readOnly">
                    <template #icon><i-icon icon="plus" class="size-3.5" /></template>
                    {{ t('text.workflow.editor.log_message.add_context') }}
                </i-button>
            </div>
            <div v-if="!contextRows.length" class="text-xs text-ink-faint">{{ t('text.workflow.editor.log_message.no_context') }}</div>
            <div
                v-for="(row, idx) in contextRows"
                :key="row.__id"
                class="rounded border border-border p-3 bg-bg space-y-2"
            >
                <div class="grid grid-cols-1 md:grid-cols-5 gap-2 items-center">
                    <i-input
                        v-model="row.key"
                        placeholder="total"
                        class="md:col-span-2"
                        @change="emitConfig"
                        :disabled="readOnly"
                    />
                    <TemplateEditor
                        class="md:col-span-3"
                        v-model:model-value="row.value"
                        :placeholder="'{{ root.total }}'"
                        :disabled="readOnly"
                    />
                </div>
                <div class="flex justify-end">
                    <i-button size="xs" danger @click="removeContext(idx)" :disabled="readOnly">
                        <template #icon><i-icon icon="trash-can-outline" class="size-3.5" /></template>
                        {{ t('text.workflow.editor.remove') }}
                    </i-button>
                </div>
            </div>
        </div>

        <div class="flex items-center gap-2">
            <i-button variant="info" size="xs" @click="preview" :loading="previewing" :disabled="readOnly">
                <template #icon><i-icon icon="eye-outline" class="size-3.5" /></template>
                {{ t('nav.b.preview') }}
            </i-button>
            <span v-if="previewStatus === 'ok'" class="text-xs text-success-ink">{{ t('text.workflow.editor.log_message.preview_ready') }}</span>
            <span v-else-if="previewStatus === 'error'" class="text-xs text-red-600 dark:text-danger-ink">{{ t('text.workflow.editor.preview_failed') }}</span>
        </div>

        <div v-if="previewMessage !== null" class="p-2 rounded border bg-bg text-sm text-ink">
            {{ previewMessage }}
        </div>

        <div v-if="previewContext && Object.keys(previewContext).length" class="space-y-1 text-sm">
            <p class="font-semibold text-ink-muted mb-0">{{ t('text.workflow.editor.log_message.context_preview') }}</p>
            <div v-for="(val, key) in previewContext" :key="key" class="flex items-center gap-2">
                <span class="text-ink-faint">{{ key }}:</span>
                <span class="text-ink">{{ val }}</span>
            </div>
        </div>

        <div v-if="errors.length" class="space-y-1">
            <div v-for="(err, idx) in errors" :key="idx" class="text-xs text-red-600 dark:text-danger-ink">
                • {{ err }}
            </div>
        </div>
    </div>
</template>

<script setup>
import { nanoid } from 'nanoid'
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import TemplateEditor from '@/components/workflow/inputs/TemplateEditor.vue'
import { previewTemplate } from '@/services/workflowApi'

const props = defineProps({
    modelValue: {
        type: Object,
        default: () => ({}),
    },
    readOnly: {
        type: Boolean,
        default: false,
    },
})

const emit = defineEmits(['update:modelValue'])

const { t } = useI18n()

const config = reactive({
    level: 'info',
    message: '',
    context: {},
    ...(props.modelValue || {}),
})

const contextRows = ref([])

/** Context as a plain object: an empty list stored by the server counts as no context. */
const contextObject = (value) => (value && typeof value === 'object' && !Array.isArray(value) ? value : {})
/** Context the rows describe; a row without a key is still being typed and is left out. */
const rowsContext = () => {
    const ctx = {}
    contextRows.value.forEach((row) => {
        if (!row.key) return
        ctx[row.key] = row.value ?? ''
    })
    return ctx
}
/** What this form shows, in a form two values can be compared by. */
const shown = (value) => JSON.stringify({ level: value?.level || 'info', message: value?.message || '', context: contextObject(value?.context) })

// A new value is taken only when it says something else than the form shows. Rebuilding the rows for the value the
// form just sent (or for the same settings in another shape, after a save) would give them new ids, the rows watcher
// would send again, and the two would feed each other without end.
watch(
    () => props.modelValue,
    (val) => {
        if (shown(val) === shown({ level: config.level, message: config.message, context: rowsContext() })) return
        config.level = val?.level || 'info'
        config.message = val?.message || ''
        config.context = contextObject(val?.context)
        contextRows.value = Object.entries(config.context).map(([key, value]) => ({
            __id: nanoid(),
            key,
            value: typeof value === 'string' ? value : JSON.stringify(value),
        }))
    },
    { immediate: true, deep: true }
)

const levelOptions = computed(() => [
    { label: t('text.workflow.editor.log_message.level.info'), value: 'info' },
    { label: t('text.workflow.editor.log_message.level.warning'), value: 'warning' },
    { label: t('mgs.title.error'), value: 'error' },
])

// Settings this form does not show (`node_type`, `on_error`, ...) are kept; nothing is sent when nothing changed.
const emitConfig = () => {
    const next = { ...(props.modelValue || {}), level: config.level, message: config.message, context: rowsContext() }
    if (shown(next) === shown(props.modelValue)) return
    emit('update:modelValue', next)
}

const addContext = () => {
    contextRows.value.push({
        __id: nanoid(),
        key: '',
        value: '',
    })
    emitConfig()
}

const removeContext = (idx) => {
    contextRows.value.splice(idx, 1)
    emitConfig()
}

const previewing = ref(false)
const previewMessage = ref(null)
const previewContext = ref(null)
const previewStatus = ref('idle')
const errors = ref([])

const preview = async () => {
    errors.value = []
    previewStatus.value = 'idle'
    previewMessage.value = null
    previewContext.value = null
    previewing.value = true
    try {
        const msgRes = await previewTemplate(config.message || '')
        const ok = msgRes?.ok ?? false
        const errList = msgRes?.errors || []
        if (!ok && errList?.length) {
            errors.value.push(...errList.map((e) => e.message || t('text.workflow.editor.log_message.message_preview_failed')))
        }
        previewMessage.value = msgRes?.rendered ?? config.message

        const ctxRendered = {}
        for (const row of contextRows.value) {
            if (!row.key) continue
            const res = await previewTemplate(row.value || '')
            const okCtx = res?.ok ?? false
            const errCtx = res?.errors || []
            if (!okCtx && errCtx?.length) {
                errors.value.push(...errCtx.map((e) => `${row.key}: ${e.message || t('text.workflow.editor.preview_failed')}`))
            }
            ctxRendered[row.key] = res?.rendered ?? row.value
        }
        previewContext.value = ctxRendered
        previewStatus.value = errors.value.length ? 'error' : 'ok'
    } catch (error) {
        previewStatus.value = 'error'
        errors.value.push(error?.message || t('text.workflow.editor.preview_failed'))
    } finally {
        previewing.value = false
    }
}

watch(
    () => [config.level, config.message, contextRows.value],
    () => emitConfig(),
    { deep: true }
)
</script>
