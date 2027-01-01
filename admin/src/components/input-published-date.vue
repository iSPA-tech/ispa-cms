<template>
    <i-tooltip v-if="!isEdit" :title="$t('nav.b.set_published_date')">
        <span
            @click="openModal"
            role="button"
            class="flex rounded-sm bg-surface hover:bg-blk-100 dark:hover:bg-surface-hover transition-all size-6 p-1"
        >
            <i-icon
                icon="calendar-clock-outline"
                class="size-4 text-slate-600 dark:text-ink-muted hover:text-slate-800 dark:hover:text-ink"
            />
        </span>
    </i-tooltip>
    <i-tooltip v-else :title="`${$t('nav.b.update')} ${$t('validation.attributes.published_at')}`">
        <span
            @click="openModal"
            role="button"
            class="flex rounded-sm bg-surface hover:bg-blk-100 dark:hover:bg-surface-hover transition-all size-6 p-1"
        >
            <i-icon icon="pencil-outline" class="size-4 text-slate-600 dark:text-ink-muted hover:text-slate-800 dark:hover:text-ink" />
        </span>
    </i-tooltip>

    <i-modal
        v-model="modalState"
        :title="$t('validation.attributes.published_at')"
        @ok="updateValue"
        @cancel="closeModal"
        class="cms-modal"
    >
        <div class="p-3 space-y-3">
            <div class="text-blk-500">
                {{ $t('text.form.published_at').replace(':name', type) }}
            </div>

            <i-form ref="formRef" :model="{ published_at: innerValue }">
                <i-date-picker
                    class="w-full"
                    v-model="innerValue"
                    :show-time="{ defaultValue: dayjs().hour(0).minute(0) }"
                    format="YYYY-MM-DD HH:mm:ss"
                    :placeholder="$t('text.form.select_published_date')"
                    :allow-clear="false"
                />
            </i-form>
        </div>
        <template #footer>
            <div class="flex flex-nowrap justify-end gap-x-2 px-3 py-2">
                <i-button size="base" @click="closeModal" variant="default" class="rounded-lg">
                    <i-icon icon="close" class="size-4" />
                    <span class="pl-1.5">{{ $t('nav.b.cancel') }}</span>
                </i-button>
                <i-button size="base"
                    @click="updateValue"
                    :disabled="!innerValue"
                    variant="primary"
                    class="rounded-lg bg-blk-600 hover:bg-blk-700 disabled:bg-blk-100 disabled:text-blk-500"
                >
                    <i-icon icon="content-save" class="size-4" />
                    <span class="pl-1.5">{{ $t('nav.b.set_published_date') }}</span>
                </i-button>
            </div>
        </template>
    </i-modal>
</template>

<script setup>
import { defineComponent, ref, watch } from 'vue'
import dayjs from 'dayjs'

defineComponent({
    name: 'InputPublishedDate',
})

const props = defineProps({
    modelValue: { type: [String, Object], default: null },
    type: { type: String, default: 'post' },
    isEdit: { type: Boolean, default: false },
})
const emit = defineEmits(['update:modelValue'])

const modalState = ref(false)
const toPickerValue = (value) => {
    if (!value) {
        return dayjs()
    }

    if (dayjs.isDayjs(value)) {
        return value
    }

    const parsed = dayjs(value)

    return parsed.isValid() ? parsed : dayjs()
}
const innerValue = ref(toPickerValue(props.modelValue))

watch(
    () => props.modelValue,
    (value) => {
        if (!modalState.value) {
            innerValue.value = toPickerValue(value)
        }
    }
)

const formRef = ref(null)
const updateValue = async () => {
    // The picker keeps the earlier date while its field holds a text that nobody can read; the form refuses that text.
    try {
        await formRef.value.validate()
    } catch {
        return
    }
    emit(
        'update:modelValue',
        innerValue.value ? dayjs(innerValue.value).format('YYYY-MM-DD HH:mm:ss') : null
    )
    modalState.value = false
}
const openModal = () => {
    innerValue.value = toPickerValue(props.modelValue)
    modalState.value = true
}

const closeModal = () => {
    modalState.value = false
    innerValue.value = toPickerValue(props.modelValue)
}
</script>
