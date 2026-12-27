<!--
    The site language a shared-area block shows in (a Vietnamese block also showed on the English
    site). "Every language" (empty value) or one site language; stored as the placement's `rules.locales`. Hidden when
    the site shows only one language (`languages` is then empty).
-->
<template>
    <fieldset v-if="languages.length > 1" class="m-0 flex min-w-0 flex-col gap-2 border-0 p-0" data-test="placement-language">
        <legend class="mb-1 p-0 text-sm font-medium text-slate-700 dark:text-ink-muted">
            {{ $t('widget_site_layout.area.language') }}
        </legend>
        <label
            v-for="option in options"
            :key="option.code"
            class="flex cursor-pointer items-start gap-2.5 rounded-lg border px-3 py-2.5 text-sm"
            :class="
                modelValue === option.code
                    ? 'border-cyan-400 bg-cyan-50 dark:bg-primary-soft text-ink'
                    : 'border-border text-slate-700 dark:text-ink-muted hover:bg-slate-50 dark:hover:bg-surface-hover'
            "
        >
            <input
                :checked="modelValue === option.code"
                class="mt-0.5 accent-cyan-600"
                :data-test="`placement-language-${option.code || 'all'}`"
                :name="name"
                type="radio"
                :value="option.code"
                @change="emit('update:modelValue', option.code)"
            />
            <span class="min-w-0">
                <span class="block font-medium">{{ option.label }}</span>
                <span v-if="option.hint" class="block text-xs text-ink-faint">{{ option.hint }}</span>
            </span>
        </label>
    </fieldset>
</template>

<script setup>
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'

const props = defineProps({
    /** `[{code, name}]` from the draft read; empty when the site has one language. */
    languages: { type: Array, default: () => [] },
    /** '' = every language, else one language code. */
    modelValue: { type: String, default: '' },
    name: { type: String, default: 'placement-language' },
})
const emit = defineEmits(['update:modelValue'])
const { t } = useI18n()

const options = computed(() => [
    { code: '', label: t('widget_site_layout.area.language_all'), hint: t('widget_site_layout.area.language_all_hint') },
    ...props.languages.map((language) => ({ code: language.code, label: language.name, hint: '' })),
])
</script>
