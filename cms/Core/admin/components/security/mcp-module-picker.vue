<template>
    <fieldset class="m-0 flex min-w-0 flex-col gap-2 border-0 p-0" :data-testid="testId">
        <legend class="mb-2 block p-0 text-sm font-medium">{{ t('text.security_tokens.mcp.modules_label') }}</legend>
        <i-radio-group
            class="flex flex-col gap-1"
            :modelValue="mode"
            :options="modeOptions"
            :disabled="disabled"
            :data-testid="`${testId}-mode`"
            @update:modelValue="setMode"
        />
        <div v-if="mode === 'some'" class="flex flex-col gap-2 rounded-lg border border-border p-3" :data-testid="`${testId}-list`">
            <p class="m-0 text-xs text-ink-muted">{{ t('text.security_tokens.mcp.modules_some_hint') }}</p>
            <div class="grid gap-x-4 gap-y-1 sm:grid-cols-2">
                <i-checkbox
                    v-for="module in modules"
                    :key="module.key"
                    class="m-0 break-words"
                    :modelValue="picked.includes(module.key)"
                    :disabled="disabled"
                    :data-testid="`${testId}-option-${module.key}`"
                    @update:modelValue="(on) => toggle(module.key, on)"
                >
                    {{ module.name || module.key }}
                </i-checkbox>
            </div>
        </div>
        <p v-if="error" class="m-0 text-xs text-red-600" role="alert" :data-testid="`${testId}-error`">{{ t(error) }}</p>
    </fieldset>
</template>

<script setup>
/**
 * Which modules a token may read: every module (the default), or only the ones ticked. The value is `null` for every
 * module and a list of module keys otherwise; the parent refuses an empty list (nothing ticked) before it sends anything.
 * A site without any listed module offers only "every module".
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'

const props = defineProps({
    modelValue: { type: Array, default: null },
    modules: { type: Array, default: () => [] },
    disabled: { type: Boolean, default: false },
    error: { type: String, default: '' },
    testId: { type: String, default: 'mcp-modules' },
})
const emit = defineEmits(['update:modelValue'])
const { t } = useI18n()

const mode = computed(() => (Array.isArray(props.modelValue) ? 'some' : 'all'))
const picked = computed(() => (Array.isArray(props.modelValue) ? props.modelValue : []))
const modeOptions = computed(() => {
    const options = [{ value: 'all', label: t('text.security_tokens.mcp.modules_all') }]
    if (props.modules.length) options.push({ value: 'some', label: t('text.security_tokens.mcp.modules_some') })
    return options
})

const setMode = (value) => {
    if (value === mode.value) return
    emit('update:modelValue', value === 'some' ? [] : null)
}
/** Keep the ticked keys in the order the modules are listed. */
const toggle = (key, on) => {
    const next = new Set(picked.value)
    if (on) next.add(key)
    else next.delete(key)
    emit('update:modelValue', props.modules.map((module) => module.key).filter((k) => next.has(k)))
}
</script>
