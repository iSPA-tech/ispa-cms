<!--
  Copyright (c) 2025 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <!-- One row of a settings card for a setting kept per language: one label, one input per language. -->
    <div class="relative flex flex-col gap-x-4 gap-y-1.5 px-4 py-4 sm:px-6 md:flex-row">
        <div class="flex w-full min-w-0 items-start gap-1 text-sm font-medium text-ink md:w-56 md:shrink-0 md:pt-1.5">
            <span class="min-w-0 break-words">
                {{ settingKey ? $t(settingKey) : $t('text.not_applicable') }}
                <span v-if="required" class="pl-1 text-danger dark:text-danger-ink">*</span>
            </span>
            <button
                v-if="canUpdate"
                :aria-label="$t('nav.b.edit')"
                :title="$t('nav.b.edit')"
                class="-my-1.5 ml-auto inline-flex size-8 shrink-0 items-center justify-center rounded-lg text-ink-faint transition-colors hover:bg-surface-hover hover:text-primary-ink"
                data-testid="setting-edit"
                type="button"
                @click="editSetting(settingKey)"
            >
                <i-icon class="size-4" icon="edit" />
            </button>
        </div>
        <div class="w-full min-w-0 flex-1 space-y-1">
            <div
                v-for="(item, nameIndex) in items"
                :key="nameIndex"
                :class="{ 'mt-1': nameIndex !== 0 }"
            >
                <!-- Read-only account: each language as text, no control. -->
                <template v-if="!canUpdate">
                    <span v-if="item.language?.name" class="block text-xs text-ink-muted md:pt-1.5">
                        {{ item.language.name }}
                    </span>
                    <setting-value :item="item" />
                </template>
                <template v-else>
                    <field-image v-if="item.type === 'image'" v-model="innerValue" />
                    <field-text
                        v-else-if="item.type === 'textarea'"
                        v-model="innerValue[item.setting_key]"
                        :name="item.name"
                        :required="required"
                        :rows="item?.input_setting?.rows"
                        :setting="item"
                        no-style
                    />
                    <field-input
                        v-else-if="
                            ['text', 'email', 'password', 'number', 'url', 'tel'].includes(item.type) &&
                            item.input_setting.options.length < 1 &&
                            item.name !== 'VITE_TEMPLATE_FOLDER'
                        "
                        v-model="innerValue[item.setting_key]"
                        :name="item.name"
                        :required="required"
                        :setting="item"
                        no-style
                    />
                    <field-select
                        v-else-if="
                            item.input_setting.options.length > 0 ||
                            item.name === 'VITE_TEMPLATE_FOLDER'
                        "
                        v-model="innerValue[item.setting_key]"
                        :name="item.name"
                        :options="
                            item.name === 'VITE_TEMPLATE_FOLDER'
                                ? (settings?.template || []).map((t) => ({
                                      value: t,
                                      label: t,
                                  }))
                                : item.input_setting.options
                        "
                        :disabled="item.name === 'VITE_TEMPLATE_FOLDER'"
                        :required="required"
                        :setting="item"
                        no-style
                    />
                </template>
                <p
                    v-if="item.name === 'VITE_TEMPLATE_FOLDER'"
                    class="text-xs text-ink-muted"
                    data-testid="setting-theme-read-only"
                >
                    {{ $t('text.setting.theme_read_only') }}
                </p>
            </div>
            <p v-if="description" class="m-0 break-words text-xs text-ink-muted">{{ $t(description) }}</p>
        </div>
    </div>
</template>
<script setup>
import { rule } from '@/mixins'
import SettingValue from '@/components/setting/setting-value.vue'
import { computed, defineComponent, ref, watch } from 'vue'
import { useSettings } from '@/hooks'

defineComponent({
    name: 'SettingItems',
})

const { data: settings } = useSettings({})
const { modelValue } = defineProps({
    modelValue: { default: null },
    settingKey: { type: String, default: '' },
    items: { type: Array, default: [] },
    description: { type: String, default: '' },
    required: { type: Boolean, default: false },
})
const emit = defineEmits(['update:modelValue', 'edit'])

const canUpdate = computed(() => rule('setting.update'))
const innerValue = ref(modelValue ?? null)
const editSetting = (name) => {
    emit('edit', name)
}

watch(
    () => modelValue,
    (val) => {
        innerValue.value = val ?? null
    },
    { deep: true }
)

watch(
    () => innerValue.value,
    (val) => {
        emit('update:modelValue', val)
    },
    { deep: true }
)
</script>
