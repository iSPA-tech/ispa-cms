<!--
  Full-size picture over the page. It is an i-modal (native dialog), so it also shows above a modal or drawer that is
  already open: those sit in the browser's top layer, which no z-index can reach.
-->
<template>
    <i-modal v-model="open" :title="caption || ''" :footer="null" width="fit-content" centered destroy-on-close>
        <img :src="src" :alt="caption || ''" class="mx-auto mt-3 max-h-[80vh] max-w-full rounded-sm object-contain" />
    </i-modal>
</template>

<script setup>
defineOptions({ name: 'ImageLightbox' })

defineProps({
    src: { type: String, required: true },
    caption: { type: String, default: null },
})

const open = defineModel({ type: Boolean, default: false })
</script>
