<!--
  Copyright (c) 2026 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <div class="i-box space-y-4" data-post-authors-box>
        <p class="m-0 text-xs text-slate-500">{{ t('text.authors.picker_help') }}</p>
        <author-picker
            :model-value="modelValue || []"
            role="author"
            @update:model-value="emit('update:modelValue', $event)"
        />
        <author-picker
            :model-value="modelValue || []"
            role="translator"
            @update:model-value="emit('update:modelValue', $event)"
        />
    </div>
</template>

<script setup>
import { useI18n } from 'vue-i18n'
import AuthorPicker from './author-picker.vue'

// The post form's `authors` rows (both roles). Undefined until the operator changes them, so a save leaves the
// authors untouched (the API reads an omitted `authors` as "unchanged").
defineProps({ modelValue: { type: Array, default: undefined } })
const emit = defineEmits(['update:modelValue'])
const { t } = useI18n()
</script>
