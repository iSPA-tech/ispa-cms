<!--
  Copyright (c) 2026 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <span>
        <slot>{{ content }}</slot>
        <button
            :aria-label="label || $t('text.copy')"
            :title="label || $t('text.copy')"
            class="ml-1 inline-flex size-4 cursor-pointer items-center justify-center rounded-sm align-text-bottom text-indigo-600 dark:text-info-ink outline-0 hover:text-indigo-500 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600"
            type="button"
            @click="copy"
        >
            <i-icon :icon="copied ? 'check-circle' : 'content-copy'" class="size-3.5" />
        </button>
    </span>
</template>

<script setup>
import { onBeforeUnmount, ref } from 'vue'
import { iCopy } from '@/mixins'

/**
 * Text with a button that copies a value. It replaces Ant Design's `copyable` text: the value to copy is `text`
 * (the shown text when none is given), the button's name is `label` (the "click to copy" wording by default), and
 * the copy confirmation is the admin's usual toast from `iCopy`.
 */
const props = defineProps({
    text: { type: String, default: '' },
    content: { type: String, default: '' },
    label: { type: String, default: '' },
})

const copied = ref(false)
let timer = null

const copy = async () => {
    if (await iCopy(props.text || props.content)) {
        copied.value = true
        clearTimeout(timer)
        timer = setTimeout(() => {
            copied.value = false
        }, 2000)
    }
}

onBeforeUnmount(() => clearTimeout(timer))
</script>
