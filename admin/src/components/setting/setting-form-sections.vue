<!--
  Body of a key-value settings page: one card per setting group (title + purpose from `text.s.<group>` /
  `text.s.<group>-desc`), sub-groups as small headings inside the card, one row per setting, and the single Save
  button in a bar that stays at the bottom of the screen. The page keeps the data (setting list, form, save call).
-->
<template>
    <div class="mx-auto max-w-3xl">
        <i-form :model="form">
            <div v-if="$slots.notice" class="mb-4"><slot name="notice" /></div>

            <i-spin :indicator="loadingSpinner()" :spinning="!ready">
                <i-empty v-if="ready && groupKeys.length === 0" :title="$t('text.no-data')" />
                <div v-if="ready" class="space-y-6">
                    <setting-section-card
                        v-for="groupKey in groupKeys"
                        :key="groupKey"
                        :description="$t(`text.s.${groupKey}-desc`)"
                        :heading-id="makeSlug($t(`text.s.${groupKey}`))"
                        :title="$t(`text.s.${groupKey}`)"
                    >
                        <template v-for="(child, childKey) in settingList[groupKey]" :key="childKey">
                            <h3
                                v-if="childKey !== 'unGroup'"
                                class="m-0 break-words px-4 pb-2 pt-4 text-sm font-semibold text-primary-ink sm:px-6"
                                data-testid="setting-subgroup"
                            >
                                {{ $t('text.s.group-' + childKey) }}
                            </h3>
                            <setting-items
                                v-for="(name, nameKey) in child.languages"
                                :key="nameKey"
                                v-model="form[nameKey]"
                                :items="name.items"
                                :required="name.required"
                                :setting-key="nameKey"
                                @edit="$emit('edit', $event)"
                            />
                            <setting-item
                                v-for="item in child.list"
                                :key="item.setting_key"
                                :item="item"
                                :model-value="form[formKey(item)]?.[item.setting_key]"
                                @edit="$emit('edit', $event)"
                                @update:model-value="setValue(item, $event)"
                            />
                        </template>
                    </setting-section-card>
                </div>
            </i-spin>

            <!--
              One save button for the page: the server writes the settings and refreshes the site's settings file on
              every save. -bottom-3 covers the 0.75rem padding of the app's scroll area, so no row shows under the bar.
              The server saves only for `setting.update`, so an account that may only read gets no button.
            -->
            <div
                v-if="canSave"
                class="sticky -bottom-3 z-10 mt-6 flex justify-end border-t border-border bg-surface py-3"
                data-testid="setting-save-bar"
            >
                <i-button
                    :disabled="saving"
                    :loading="saving"
                    data-testid="setting-save"
                    size="md"
                    variant="primary"
                    @click="$emit('save')"
                >
                    <template #icon><i-icon class="size-4" icon="content-save" /></template>
                    {{ $t('nav.b.save') }}
                </i-button>
            </div>
        </i-form>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import { loadingSpinner, makeSlug, rule, settingFormKey } from '@/mixins'
import SettingItem from '@/pages/setting/setting-item.vue'
import SettingItems from '@/pages/setting/setting-items.vue'
import SettingSectionCard from '@/components/setting/setting-section-card.vue'

defineOptions({ name: 'SettingFormSections' })

const props = defineProps({
    /** Groups from `initSettingList`: `{ group: { subGroup | 'unGroup': { languages, list } } }`. */
    settingList: { type: Object, default: () => ({}) },
    /** True once the list and the form are both ready; the cards render only then. */
    ready: { type: Boolean, default: false },
    /** True while the page is saving: the Save button is disabled and shows progress. */
    saving: { type: Boolean, default: false },
})
defineEmits(['save', 'edit'])

/** Form state of the page (from `initForm`); rows write into it in place, the save payload is this object. */
const form = defineModel('form', { type: Object, default: () => ({}) })

/** `POST setting/save` is refused without this key. */
const canSave = computed(() => rule('setting.update'))

const groupKeys = computed(() => Object.keys(props.settingList || {}))

/** `initForm` files a single setting under its title key with dots turned into dashes. */
const formKey = settingFormKey
const setValue = (item, value) => {
    const key = formKey(item)
    if (!form.value[key]) form.value[key] = {}
    form.value[key][item.setting_key] = value
}
</script>
