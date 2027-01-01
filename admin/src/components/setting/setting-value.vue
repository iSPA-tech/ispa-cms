<!--
  Value of one setting row for an account that may read settings but not change them: readable text, never a
  control. A secret only says whether a value is stored; the value itself is never put into the DOM.
-->
<template>
    <div class="min-w-0 break-words text-sm text-ink md:pt-1.5" data-testid="setting-value">
        <span v-if="isSecret">{{ t(isStored ? 'text.environment.status_set' : 'text.environment.status_not_set') }}</span>
        <span v-else-if="item.type === 'boolean'">{{ t(isOn ? 'text.acc.enabled' : 'text.acc.disabled') }}</span>
        <div v-else-if="item.type === 'image' && images.length" class="flex flex-wrap gap-3">
            <img
                v-for="src in images"
                :key="src"
                :alt="title"
                :src="src"
                class="size-20 rounded-lg border border-border bg-surface-sunken object-contain"
            />
        </div>
        <span v-else-if="item.type === 'color' && !isEmptyValue" class="inline-flex items-center gap-2">
            <svg aria-hidden="true" class="size-5 shrink-0 rounded border border-border">
                <rect :fill="item.value" height="100%" width="100%" />
            </svg>
            {{ item.value }}
        </span>
        <span v-else-if="item.type === 'color'" class="text-ink-muted">{{ t('text.setting.color_empty') }}</span>
        <span v-else-if="isEmptyValue || item.type === 'image'" class="text-ink-muted">
            {{ t('text.environment.status_not_set') }}
        </span>
        <span v-else class="whitespace-pre-wrap">{{ text }}</span>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'

defineOptions({ name: 'SettingValue' })

/** Value the settings API returns for a stored secret. */
const MASKED_SECRET_VALUE = '********'
const SECRET_TYPES = ['password', 'token', 'key', 'secret']

const props = defineProps({
    /** Settings row as the API returns it: `type`, `value`, `input_setting`, and `has_value` for a masked secret. */
    item: { type: Object, required: true },
})
const { t, te } = useI18n()

const input = computed(() => props.item.input_setting || {})
const title = computed(() => (input.value.title ? t(input.value.title) : ''))
const isYes = (value) => [true, 'true', 1, '1'].includes(value)
const isNo = (value) => [false, 'false', 0, '0'].includes(value)

const isSecret = computed(
    () =>
        SECRET_TYPES.includes(props.item.type) ||
        props.item.has_value !== undefined ||
        props.item.value === MASKED_SECRET_VALUE ||
        isYes(input.value.secret ?? input.value.is_secret) ||
        isNo(input.value.isPublic ?? input.value.is_public)
)
const isEmptyValue = computed(() => {
    const value = props.item.value
    return value === null || value === undefined || value === '' || (Array.isArray(value) && value.length === 0)
})
const isStored = computed(() => props.item.has_value ?? !isEmptyValue.value)
const isOn = computed(() => isYes(props.item.value))

const images = computed(() =>
    (Array.isArray(props.item.value) ? props.item.value : [props.item.value])
        .map((file) => (typeof file === 'string' ? file : file?.url))
        .filter(Boolean)
)

/** Label of the chosen option(s); a value with no matching option shows as it is. */
const text = computed(() => {
    const options = input.value.options || []
    return (Array.isArray(props.item.value) ? props.item.value : [props.item.value])
        .map((value) => {
            const label = options.find((option) => String(option.value) === String(value))?.label
            if (label === undefined) return String(value)
            return te(label) ? t(label) : label
        })
        .join(', ')
})
</script>
