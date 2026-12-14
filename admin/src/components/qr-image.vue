<!--
  Copyright (c) 2026 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <img
        v-if="url"
        :alt="alt"
        :height="size"
        :src="url"
        :width="size"
        class="rounded-lg border border-gray-200 bg-white p-2"
        data-part="qr-image"
    />
    <span
        v-else
        :aria-label="alt"
        :style="{ width: `${size}px`, height: `${size}px` }"
        :class="failed ? 'text-red-500' : 'animate-pulse'"
        class="flex items-center justify-center rounded-lg border border-gray-200 bg-gray-50 text-xs"
        data-part="qr-placeholder"
        role="img"
    >
        <template v-if="failed">!</template>
    </span>
</template>

<script setup>
import { onBeforeUnmount, ref, watch } from 'vue'
import { createAuthenticatorQrUrl, revokeAuthenticatorQrUrl } from '@/libs/authenticator'

/**
 * A QR code for a text, drawn by the server (`POST qr`) and shown as a picture. The same endpoint draws the
 * authenticator setup code. A text that changes asks again, and an answer that arrives late for an old text is dropped.
 */
const props = defineProps({
    value: { type: String, default: '' },
    size: { type: Number, default: 220 },
    alt: { type: String, default: '' },
})

const url = ref('')
const failed = ref(false)
let version = 0

const clear = () => {
    version += 1
    revokeAuthenticatorQrUrl(url.value)
    url.value = ''
    failed.value = false
}

watch(
    () => [props.value, props.size],
    async ([value]) => {
        clear()
        if (!value) return
        const mine = version
        try {
            const next = await createAuthenticatorQrUrl(value, props.size)
            if (mine === version) url.value = next
            else revokeAuthenticatorQrUrl(next)
        } catch {
            if (mine === version) failed.value = true
        }
    },
    { immediate: true }
)

onBeforeUnmount(clear)
</script>
