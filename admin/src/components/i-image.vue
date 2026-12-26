@ -1,171 +0,0 @@
<!--
  Copyright (c) 2025 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <div>
        <img
            v-if="src"
            :alt="altText"
            :class="{ 'cursor-pointer hover:shadow-xs': original }"
            :src="url"
            class="shrink-0 border rounded-sm w-full"
            @click="open = true"
        />
        <span
            v-else
            class="block w-10 h-10 border rounded-sm flex items-center text-gray-300 text-xl"
        >
            <i-icon icon="images" class="size-4 mx-auto" />
        </span>
        <image-lightbox v-if="original" v-model="open" :caption="altText" :src="original" />
    </div>
</template>
<script setup>
import { defineComponent, onMounted, ref, watch } from 'vue'
import ImageLightbox from '@/components/image-lightbox.vue'
import { apiUrl } from '@/config'

const props = defineProps({
    src: { type: [String, Object], default: null },
    type: { type: String, default: 'thumbnail_lg' },
    //  Use for quick upload
    targetId: {
        type: Number,
        default: (val) => {
            return val >>> 0
        },
    },
    target: { type: String, default: null },
    alt: { type: String, default: null },
})

defineComponent({
    name: 'iImage',
})

const open = ref(false)

const altText = ref(props.alt || null)
const original = ref(null)
const url = ref(null)

/** Show image by input
 * @param {Object} obj
 * @return {String}
 * @last_updated 6.19.6 - 2022-05-05, 08:34 ICT - by malayvuong
 * - detected is deleted and add the params
 */
const showUrl = (obj) => {
    let url

    if (obj) {
        let path
        if (props.type === 'cover') {
            path = obj.cover
        } else if (props.type === 'url') {
            path = obj.url
        } else {
            path = obj.thumbnail_sm
        }
        //  Files stored outside the media library (e.g. seeded project assets) only carry `url`
        path = path || obj.url
        url = path ? path + (obj.deleted_at ? '&isDelete=true' : '') : null
        altText.value = props.alt || obj.name || null
        original.value = obj.url || null
    }
    //  Detect if url has not http, then set with apiUrl
    if (url && url.indexOf('http') === -1) {
        let baseUrl = apiUrl.trim()
        //  remove last slash of apiUrl
        if (baseUrl[baseUrl.length - 1] === '/') {
            baseUrl = baseUrl.slice(0, -1)
        }
        url = baseUrl + url
    }

    return url
}

onMounted(() => {
    if (typeof props.src === 'object') {
        url.value = showUrl(props.src)
    } else {
        url.value = props.src
    }
})

watch(
    () => props.src,
    (val) => {
        if (val) {
            if (typeof props.src === 'object') {
                url.value = showUrl(val)
            } else {
                url.value = val
            }
        }
    }
)
</script>
