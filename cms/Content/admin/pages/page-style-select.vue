<!---------------------------------------------------------------------------------------------------------------------
  The "Kiểu trang" (page style) choice of a Content page: the frames the active website template offers, from
  GET content/page-layouts. The box is not shown when the template has none, or the site has no template. The choice is
  saved as `config.page_layout`; "Mặc định" removes it, so the page uses the normal page view.
---------------------------------------------------------------------------------------------------------------------->

<template>
    <div v-if="layouts.length > 0" class="i-box" data-testid="page-style-box">
        <h3 class="mb-1 font-medium text-slate-800 dark:text-ink">{{ $t('text.post.page_style') }}</h3>
        <p class="mb-2 text-sm text-ink-faint">{{ $t('text.post.page_style_desc') }}</p>
        <i-form-item :name="['config', 'page_layout']" no-style>
            <i-select v-model="style" :options="options" class="w-full" />
        </i-form-item>
    </div>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import ajax from '@/ajax'

defineOptions({ name: 'PageStyleSelect' })

const { t } = useI18n()
/** The page's `config` object (it may be empty or null); only its `page_layout` key is written here. */
const config = defineModel('config', { type: Object, default: null })
const layouts = ref([])

const options = computed(() => [
    { label: t('text.post.page_style_default'), value: '' },
    ...layouts.value.map((layout) => ({ label: layout.title, value: layout.key })),
])

const style = computed({
    get: () => config.value?.page_layout || '',
    set: (value) => {
        const { page_layout: _old, ...rest } = config.value || {}
        config.value = value ? { ...rest, page_layout: value } : rest
    },
})

onMounted(async () => {
    try {
        const res = await ajax.get('/content/page-layouts')
        layouts.value = Array.isArray(res.data?.data) ? res.data.data : []
    } catch {
        // The box simply stays hidden when the list cannot be read.
        layouts.value = []
    }
})
</script>
