<!--
  Copyright (c) 2025 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <div class="space-y-4">
        <breadcrumbs :items="[{ icon: 'map-marker', title: $t('nav.a.provinces'), text: $t('nav.a.provinces') }]">
            <template #description>{{ $t('text.province-description') }}</template>
        </breadcrumbs>

        <i-box v-if="rule('province.viewAny')">
            <i-input type="search"
                v-model="keywords"
                :aria-label="$t('text.province-search')"
                :placeholder="$t('text.province-search')"
                allow-clear
                class="mb-4 w-full sm:max-w-md"
                data-testid="province-search"
                @search="search"
            />

            <!-- Search results: every level, with the parent so same-named wards are told apart. -->
            <template v-if="searchedFor">
                <i-spin :spinning="searching">
                    <i-empty
                        v-if="!searching && !matches.length"
                        :title="$t('text.province-no-match')"
                        class="my-6"
                    />
                    <ul v-else class="m-0 list-none divide-y divide-gray-100 p-0 dark:divide-gray-800">
                        <li
                            v-for="item in matches"
                            :key="item.uuid"
                            class="flex flex-wrap items-center gap-x-3 gap-y-1 py-2"
                        >
                            <span class="min-w-0 basis-full break-words sm:basis-auto sm:flex-1">
                                <span class="font-medium">{{ item.name }}</span>
                                <span v-if="item.parent" class="text-ink-faint"> · {{ item.parent.name }}</span>
                            </span>
                            <i-tag class="m-0">{{ levelLabel(item.type) }}</i-tag>
                            <province-actions :node="item" @deleted="removeMatch" />
                        </li>
                    </ul>
                </i-spin>
            </template>

            <!-- Tree: each level loads when it is opened. -->
            <template v-else>
                <i-spin :spinning="!loaded">
                    <i-empty
                        v-if="loaded && !treeData.length"
                        :title="$t('text.province_empty')"
                        class="my-6"
                        data-testid="province-empty"
                    />
                    <i-tree
                        v-else
                        :load-data="loadChildren"
                        :tree-data="treeData"
                        block-node
                        :field-names="{ key: 'uuid', title: 'name' }"
                    >
                        <template #title="node">
                            <span class="flex flex-wrap items-center gap-x-3 gap-y-1 py-0.5">
                                <span class="min-w-0 basis-full break-words sm:basis-auto sm:flex-1">{{ node.name }}</span>
                                <span v-if="node.children_count > 0" class="text-xs text-ink-faint">
                                    {{ $t('text.province-children', { count: node.children_count }) }}
                                </span>
                                <i-tag class="m-0">{{ levelLabel(node.type) }}</i-tag>
                                <province-actions :node="node" @deleted="reloadTree" />
                            </span>
                        </template>
                    </i-tree>
                </i-spin>
            </template>
        </i-box>
        <no-permission-error v-else></no-permission-error>
    </div>
</template>

<script setup>
import { defineComponent, h, onMounted, ref, resolveComponent, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { iAlert, rule } from '@/mixins'
import ajax from '@/ajax'

defineComponent({
    name: 'ProvinceManage',
})

const { t } = useI18n()

const LEVEL_KEYS = {
    0: 'text.province-nation',
    1: 'text.province-country',
    2: 'text.province-city',
    3: 'text.province-district',
    4: 'text.province-ward',
}
const levelLabel = (type) => t(LEVEL_KEYS[type] ?? 'text.province-ward')

/** Fetch one level of the tree ('0' = top level) or search every level. */
const fetchLevel = async (parentUuid, params = {}) => {
    const res = await ajax.get(`province/getFolderTree/${parentUuid}`, { params })
    if (res.data?.status !== 'success') {
        if (res.data?.message) iAlert(res.data, true)
        return []
    }
    return (res.data.data || []).map((item) => ({ ...item, isLeaf: !(item.children_count > 0) }))
}

const treeData = ref([])
/** True once the first request settled, so the empty state never flashes while loading. */
const loaded = ref(false)
const reloadTree = async () => {
    loaded.value = false
    try {
        treeData.value = await fetchLevel('0')
    } catch (err) {
        iAlert(err, true)
    } finally {
        loaded.value = true
    }
}
const loadChildren = async (treeNode) => {
    if (treeNode.dataRef.children) return
    try {
        treeNode.dataRef.children = await fetchLevel(treeNode.dataRef.uuid)
        treeData.value = [...treeData.value]
    } catch (err) {
        iAlert(err, true)
    }
}

const keywords = ref('')
const searchedFor = ref('')
const searching = ref(false)
const matches = ref([])
const search = async (value) => {
    const term = (value || '').trim()
    searchedFor.value = term
    if (!term) {
        matches.value = []
        return
    }
    searching.value = true
    try {
        matches.value = await fetchLevel('0', { keywords: term })
    } catch (err) {
        iAlert(err, true)
    } finally {
        searching.value = false
    }
}
// Clearing the box (x button or deleting the text) returns to the tree.
watch(keywords, (value) => {
    if (!(value || '').trim()) {
        searchedFor.value = ''
        matches.value = []
    }
})
const removeMatch = (uuid) => {
    matches.value = matches.value.filter((m) => m.uuid !== uuid)
}

/** Edit link + delete confirm for one place; emits `deleted` with its uuid. */
const ProvinceActions = {
    props: { node: { type: Object, required: true } },
    emits: ['deleted'],
    setup(props, { emit }) {
        const busy = ref(false)
        const remove = async () => {
            if (busy.value) return
            busy.value = true
            try {
                const res = await ajax.delete(`province/${props.node.uuid}`)
                if (res.data?.message) iAlert(res.data, res.data.status !== 'success')
                if (res.data?.status === 'success') emit('deleted', props.node.uuid)
            } catch (err) {
                iAlert(err, true)
            } finally {
                busy.value = false
            }
        }
        return () => {
            const RouterLink = resolveComponent('router-link')
            const Popconfirm = resolveComponent('i-popconfirm')
            const IIcon = resolveComponent('i-icon')
            const items = []
            if (rule('province.update')) {
                items.push(
                    h(
                        RouterLink,
                        {
                            to: { name: 'province-update', params: { id: props.node.uuid } },
                            class: 'inline-flex size-8 items-center justify-center rounded text-brand-700 dark:text-primary-ink hover:bg-gray-100 dark:hover:bg-gray-800',
                            title: t('nav.b.edit'),
                            'aria-label': `${t('nav.b.edit')} ${props.node.name}`,
                            onClick: (e) => e.stopPropagation(),
                        },
                        () => h(IIcon, { icon: 'edit', class: 'size-4' })
                    )
                )
            }
            if (rule('province.delete') && !(props.node.children_count > 0)) {
                items.push(
                    h(
                        Popconfirm,
                        {
                            title: t('text.del-confirm'),
                            okText: t('nav.b.delete'),
                            cancelText: t('nav.b.cancel'),
                            okType: 'danger',
                            onConfirm: remove,
                        },
                        () =>
                            h(
                                'button',
                                {
                                    type: 'button',
                                    disabled: busy.value,
                                    class: 'inline-flex size-8 items-center justify-center rounded text-rose-600 dark:text-danger-ink hover:bg-gray-100 disabled:opacity-50 dark:hover:bg-gray-800',
                                    title: t('nav.b.delete'),
                                    'aria-label': `${t('nav.b.delete')} ${props.node.name}`,
                                    onClick: (e) => e.stopPropagation(),
                                },
                                [h(IIcon, { icon: 'delete', class: 'size-4' })]
                            )
                    )
                )
            }
            return h('span', { class: 'inline-flex items-center gap-1' }, items)
        }
    },
}

// The page shows "no permission" without this key: asking for the tree anyway would add a refusal message.
onMounted(() => {
    if (rule('province.viewAny')) reloadTree()
})
</script>
