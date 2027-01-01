<template>
    <div class="space-y-4">
        <breadcrumbs
            :items="[
                {
                    icon: 'text-box-edit-outline',
                    title: $t('nav.a.posts'),
                    text: $t('nav.a.posts'),
                },
            ]"
        >
            <i-button variant="primary" size="sm" v-if="can('post', 'create')" data-testid="post-create" @click="goToCreate">
                <template #icon>
                    <i-icon class="size-3.5" icon="plus-thick" />
                </template>
                <span>{{ $t('nav.b.create') }}</span>
            </i-button>

            <i-button size="sm" v-if="can('comment', 'viewAny')" data-testid="post-comments" @click="goToComment">
                <template #icon>
                    <i-icon class="size-3.5" icon="comment" />
                </template>
                <span>{{ $t('nav.b.comment') }}</span>
            </i-button>
        </breadcrumbs>

        <div class="i-box space-y-3">
            <template v-if="can(moduleName, 'viewAny')">
                <i-filter
                    :key="route.name"
                    ref="filterRef"
                    :defaults="filterDefaults"
                    :schema="filterSchema"
                    :sync-route="true"
                    @submit="handleFilterSubmit"
                />

                <i-bulk-action
                    v-model="selectedRowKeys"
                    :actions="bulkActions"
                    :texts="bulkActionTexts"
                    @success="handleBulkSuccess"
                >
                    <template #extra-actions="{ disabled }">
                        <i-button
                            v-if="can('post', 'update')"
                            :disabled="disabled"
                            size="sm"
                            data-bulk-authors-open
                            @click="bulkAuthorsOpen = true"
                        >
                            <template #icon><i-icon class="size-3" icon="account-tie" /></template>
                            {{ t('text.authors.bulk_action') }}
                        </i-button>
                    </template>
                </i-bulk-action>
                <bulk-authors-modal
                    v-model:open="bulkAuthorsOpen"
                    :post-uuids="selectedRowKeys"
                    @done="handleBulkAuthorsDone"
                />

                <i-skeleton v-if="isLoading || isFetching" :rows="5" active />
                <i-table
                    v-else
                    :columns="columns"
                    :data-source="dataRef?.data || []"
                    :pagination="{
                        pageSize: dataRef?.perPage || 10,
                        current: dataRef?.currentPage || 1,
                        total: dataRef?.total || 0,
                        showSizeChanger: true,
                        pageSizeOptions: ['10', '20', '50', '100'],
                        showTotal: (total, range) => {
                            return `${$t('pagination.showing')} ${range[0]}-${range[1]} ${$t(
                                'pagination.of'
                            )} ${total} ${$t('pagination.results')}`
                        },
                    }"
                    :row-selection="rowSelection"
                    row-key="uuid"
                    size="small"
                    :scroll="{ x: 1060 }"
                    @change="tableChange"
                >
                    <template #headerCell="{ column }">
                        <template v-if="column.key === 'name'">
                            <span>
                                {{ $t('validation.attributes.name') }}
                                {{ $t('nav.a.posts') }}
                            </span>
                        </template>
                        <template v-if="column.key === 'category'">
                            <span>
                                {{ $t('nav.a.categories') }}
                            </span>
                        </template>
                        <template v-if="column.key === 'status'">
                            <span class="whitespace-nowrap">
                                {{ $t('validation.attributes.status') }}
                            </span>
                        </template>
                        <template v-if="column.key === 'created_at'">
                            {{ $t('text.post.created_at') }}
                        </template>
                        <template v-if="column.key === 'published_at'">
                            {{ $t('text.post.published_at') }}
                        </template>
                        <template v-if="column.key === 'author'">
                            {{ $t('text.post.author') }}
                        </template>
                    </template>

                    <template #bodyCell="{ column: col, record: row }">
                        <template v-if="col.key === 'name'">
                            <div class="flex items-center space-x-3">
                                <image-v3 :alt="row.name" :src="row.image" class="w-10" />

                                <div class="flex-1">
                                    <p class="m-0 inline-flex flex-wrap items-center gap-x-2 gap-y-1">
                                        <span
                                            v-if="row.id > 0 && !row.isDeleted"
                                            class="text-cyan-500 hover:text-cyan-700 dark:hover:text-primary-ink cursor-pointer"
                                            role="button"
                                            @click="goToEditPage(row)"
                                        >
                                            {{ row.name }}
                                        </span>
                                        <span
                                            v-else
                                            :class="{
                                                'line-through text-ink-faint': row.isDeleted,
                                            }"
                                        >
                                            {{ row.name }}
                                        </span>
                                        <span
                                            v-if="row.isPublished"
                                            class="inline-flex items-center text-sm text-green-500"
                                        >
                                            <i-icon class="size-3" icon="check-circle" />
                                        </span>
                                        <span
                                            v-if="row.featured"
                                            class="inline-flex items-center text-sm text-yellow-500"
                                        >
                                            <i-icon class="size-3" icon="star" />
                                        </span>
                                        <span
                                            v-if="row.isLocked"
                                            class="inline-flex items-center text-sm text-slate-700 dark:text-ink-muted"
                                        >
                                            <i-icon class="size-3" icon="lock" />
                                        </span>
                                    </p>
                                    <span class="text-green-500 text-xs line-clamp-1 italic">
                                        {{ row.slug || '' }}
                                    </span>
                                </div>
                            </div>
                        </template>
                        <template v-else-if="col.key === 'status'">
                            <i-switch
                                v-if="can('post', 'update')"
                                data-testid="post-status"
                                :modelValue="row.status"
                                valueOn="status_published"
                                valueOff="status_draft"
                                :loading="statusUpdatingKeys.has(row.uuid)"
                                @change="(_, checked) => {
                                        onChangeStatus(checked, row)
                                    }"
                            />
                        </template>
                        <template v-else-if="col.key === 'category'">
                            {{ row.category?.name || $t('text.not_applicable') }}
                        </template>
                        <template v-else-if="col.key === 'created_at'">
                            {{ formatPostDate(row.created_at) }}
                        </template>
                        <template v-else-if="col.key === 'published_at'">
                            {{ formatPostDate(row.published_at) }}
                        </template>
                        <template v-else-if="col.key === 'author'">
                            {{ row.author?.name || row.author?.username || '—' }}
                        </template>
                        <template v-else>
                            <div
                                v-if="row.id > 0"
                                class="flex items-center justify-end gap-2 whitespace-nowrap"
                            >
                                <span
                                    v-if="canRecord('post.view', row, { owner: true })"
                                    class="text-green-500 cursor-pointer"
                                    data-testid="post-row-view"
                                    role="button"
                                    @click="goToViewPage(row)"
                                >
                                    <i-icon class="size-4" icon="eye" />
                                </span>
                                <span
                                    v-if="canRecord('post.update', row, { owner: isDraftPost })"
                                    class="text-blue-500 cursor-pointer"
                                    data-testid="post-row-edit"
                                    role="button"
                                    @click="goToEditPage(row)"
                                >
                                    <i-icon class="size-4" icon="pencil" />
                                </span>
                                <span
                                    v-if="row.isDeleted && canRecord(['post.restore', 'post.delete'], row, { owner: isDraftPost })"
                                    class="text-green-500 cursor-pointer"
                                    data-testid="post-row-restore"
                                    role="button"
                                    @click="restorePostByUuid(row.uuid)"
                                >
                                    <i-icon class="size-4" icon="undo" />
                                </span>
                                <i-popconfirm
                                    v-else-if="!row.isDeleted && canRecord('post.delete', row, { owner: isDraftPost })"
                                    :cancel-text="$t('nav.b.cancel')"
                                    :ok-text="$t('nav.b.delete')"
                                    :title="$t('text.del-confirm')"
                                    ok-type="danger"
                                    @confirm="() => delPost(row.uuid)"
                                >
                                    <span class="text-rose-500 cursor-pointer" data-testid="post-row-delete" role="button">
                                        <i-icon class="size-4" icon="delete" />
                                    </span>
                                </i-popconfirm>
                            </div>
                        </template>
                    </template>
                </i-table>
            </template>
            <no-permission-error v-else />
        </div>
    </div>
</template>

<script setup>
import { computed, defineComponent, nextTick, onMounted, reactive, ref, watch } from 'vue'
import { message } from '@ispa-tech/element-vue'
import dayjs from 'dayjs'
import ajax from '@/ajax'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { can } from '@/mixins'
import { canRecord } from '@/hooks/useCan'
import IBulkAction from '@/components/common/i-bulk-action.vue'
import BulkAuthorsModal from '../authors/bulk-authors-modal.vue'
import { CATEGORY_TYPE, CATEGORY_TYPE_STR_POST } from '@/config'
import { deletePost, getPost, quickPost, restorePost } from '@/libs'
import { useBulkSelection, useCategories, usePosts, useQuickPost } from '@/hooks'

const routeList = [
    'post-post',
    'post-audio',
    'post-video',
    'post-document',
    'post-notification',
    'post-admission',
    'post-events',
]
defineComponent({
    name: 'PostManage',
})

const { t } = useI18n()
const formatPostDate = (value) => value && dayjs(value).isValid() ? dayjs(value).format('DD/MM/YYYY HH:mm') : '—'
const { mutate: updatePostStatus } = useQuickPost()
const statusUpdatingKeys = ref(new Set())
const getTypeByRouteName = (routeName) => {
    //    Split the route name by '-' and get the last element
    //    Example: post-manage => ['my', 'post', 'manage'] => 'manage'
    const type = routeName.split('-').pop()

    return type === 'manage' ? 'post' : type
}

const statusErrorMessage = (error) =>
    error?.response?.data?.message ||
    error?.message ||
    t('text.post.status_update_failed')

const setStatusUpdating = (uuid, updating) => {
    const next = new Set(statusUpdatingKeys.value)
    if (updating) {
        next.add(uuid)
    } else {
        next.delete(uuid)
    }
    statusUpdatingKeys.value = next
}

const onChangeStatus = (checked, row) => {
    const uuid = row?.uuid
    if (!uuid || statusUpdatingKeys.value.has(uuid)) return

    const previousStatus = row.status
    row.status = checked
    setStatusUpdating(uuid, true)

    updatePostStatus(
        { id: uuid, status: checked },
        {
            onSuccess: (response) => {
                if (response?.status && response.status !== 'success') {
                    row.status = previousStatus
                    message.error(response?.message || statusErrorMessage())
                    return
                }

                refetch()
            },
            onError: (error) => {
                row.status = previousStatus
                message.error(statusErrorMessage(error))
            },
            onSettled: () => {
                setStatusUpdating(uuid, false)
            },
        }
    )
}

const moduleName = 'post'
const route = useRoute()

const filterDefaults = {
    keywords: '',
    categoryId: [],
    // Empty means "any status": the status select has no "all" option, so 'all' rendered as a raw value.
    status: '',
    page: 1,
    pageSize: 20,
    type: getTypeByRouteName(route.name),
}

const filters = reactive({
    ...filterDefaults,
    page: Number(route.query.page) || filterDefaults.page,
    pageSize: Number(route.query.pageSize ?? route.query.page_size) || filterDefaults.pageSize,
})

const {
    data: dataRef,
    refetch,
    isLoading,
    isFetching,
} = usePosts(filters, {
    staleTime: 1000 * 60 * 5,
    enabled: routeList.includes(route.name),
})

const goToCreate = () => {
    router.push({
        name: 'post-create',
        query: { type: filters.type },
    })
}

const goToComment = () => {
    router.push({ name: 'post-comment' })
}

const goToEditPage = (record = {}) => {
    router.push({
        name: 'post-update',
        params: { uuid: record.uuid },
        query: { ...filters },
    })
}

const goToViewPage = (record = {}) => {
    router.push({
        name: 'post-view',
        params: { uuid: record.uuid },
    })
}

const router = useRouter()
// Widths add up to the table scroll width (1060): the list fills the desktop box and scrolls inside it on phones
// instead of squeezing the title column to a few pixels.
const columns = [
    {
        key: 'name',
        width: 280,
    },
    {
        key: 'category',
        width: 150,
    },
    {
        key: 'status',
        width: 90,
    },
    {
        key: 'created_at',
        width: 140,
    },
    {
        key: 'published_at',
        width: 140,
    },
    {
        key: 'author',
        width: 140,
    },
    {
        fixed: 'right',
        width: 120,
        align: 'right',
    },
]

const tableChange = (pagination) => {
    filters.page = pagination.current
    filters.pageSize = pagination.pageSize
    selectedRowKeys.value = []
    filterRef.value?.applyRoute?.(filters, { replace: true })
    refetch()
}

const restorePostByUuid = (id = 0) => {
    restorePost(id).then(() => {
        refetch()
    })
}

// Author rule of PostPolicy: the author views their own post, and edits, deletes or restores it only while it is a draft.
const isDraftPost = (post) => post?.status === 'status_draft'

const delPost = (id = 0) => {
    deletePost(id).then(() => {
        refetch()
    })
}

// The category filter is loaded only for an account that may read categories: a refused call would show a
// "no permission" message on a list the person is allowed to open.
const { data: categories } = useCategories(
    { type: CATEGORY_TYPE[CATEGORY_TYPE_STR_POST] },
    { enabled: computed(() => can('category', 'viewAny')) }
)

const mapCategoryOptions = (items = []) => {
    return items.map((item) => ({
        label: item.id > 0 ? item.name : t('text.filter.all'),
        value: item.id > 0 ? parseInt(item.id, 10) : 'all',
        children: mapCategoryOptions(item.children || []),
    }))
}

const categoryOptions = computed(() => {
    const payload = categories?.value?.data ?? categories?.value ?? {}
    const list = Array.isArray(payload?.data) ? payload.data : Array.isArray(payload) ? payload : []
    const mapped = mapCategoryOptions(list)
    return [{ label: t('text.filter.no_category'), value: 0 }, ...mapped]
})

const flattenCategoryOptions = (items = [], prefix = '') => {
    const result = []

    items.forEach((item) => {
        if (!item || typeof item !== 'object') {
            return
        }

        const name = item.name || item.label || `${item.id ?? ''}`.trim()
        const label = prefix ? `${prefix} / ${name}` : name

        if (item.id !== undefined && item.id !== null) {
            result.push({ label, value: item.id })
        }

        if (Array.isArray(item.children) && item.children.length) {
            result.push(...flattenCategoryOptions(item.children, label))
        }
    })

    return result
}

const categorySelectOptions = computed(() => {
    const payload = categories?.value?.data ?? categories?.value ?? {}
    const list = Array.isArray(payload?.data) ? payload.data : Array.isArray(payload) ? payload : []
    return flattenCategoryOptions(list)
})

const filterSchema = computed(() => [
    {
        key: 'keywords',
        type: 'search',
        placeholderKey: 'nav.b.search',
        debounce: 400,
        valueType: 'string',
        widthClass: 'w-56',
    },
    // Without the categories there is nothing to choose, so the field is left out.
    ...(can('category', 'viewAny')
        ? [
              {
                  key: 'categoryId',
                  type: 'cascader',
                  placeholderKey: 'text.select',
                  options: categoryOptions,
                  allowClear: true,
                  changeOnSelect: true,
                  valueType: 'array',
                  arrayItemType: 'number',
                  widthClass: 'w-40',
              },
          ]
        : []),
    {
        key: 'status',
        type: 'status',
        placeholderKey: 'validation.attributes.status',
        allowClear: true,
        emitChange: true,
        valueType: 'string',
        widthClass: 'w-32',
    },
])

const filterRef = ref(null)

const applyFilterValues = (payload = {}, { resetPage = true } = {}) => {
    Object.assign(filters, {
        ...filterDefaults,
        page: resetPage ? 1 : filters.page,
        pageSize: filters.pageSize,
        type: getTypeByRouteName(route.name),
        ...payload,
    })
    selectedRowKeys.value = []
    refetch()
}

const handleFilterSubmit = (payload) => {
    applyFilterValues(payload, { resetPage: true })
}

const syncFiltersFromRoute = async () => {
    if (!routeList.includes(route.name)) {
        return
    }

    await nextTick()

    const values = filterRef.value?.getValues?.() || {}

    filters.page = Number(route.query.page) || filterDefaults.page
    filters.pageSize =
        Number(route.query.pageSize ?? route.query.page_size) || filterDefaults.pageSize

    applyFilterValues(values, { resetPage: false })
}

watch(
    () => route.name,
    (nextName, prevName) => {
        if (nextName === prevName) {
            return
        }
        syncFiltersFromRoute()
    }
)

const selectedRowKeys = ref([])
const { rowSelection } = useBulkSelection(selectedRowKeys, {
    messageApi: message,
    maxMessage: t('text.bulk.max-items', { number: 20 }),
})

const bulkActionTexts = computed(() => ({
    selectedLabel: t('text.selected'),
    maxMessage: t('text.bulk.max-items', { number: 20 }),
    rateLimitMessage: t('text.rate_limit'),
}))

const buildPreviewResponse = (ids) => ({
    status: 'success',
    data: {
        affected_count: ids.length,
        eligible_ids: ids,
        preview: true,
    },
})

const normalizeCategoryIds = (changes = {}) => {
    const source = changes?.category_id ?? changes?.category_ids
    const list = Array.isArray(source) ? source : source ? [source] : []

    return list
        .map((item) => {
            if (Array.isArray(item)) {
                return item[item.length - 1]
            }
            return typeof item === 'string' ? parseInt(item, 10) : item
        })
        .filter((item) => Number.isFinite(item))
}

const updatePostsStatusBulk = async ({ ids, dry_run, status } = {}) => {
    const targetIds = Array.isArray(ids) ? ids : []
    if (!targetIds.length) {
        return {
            status: 'error',
            message: t('text.bulk.no-items-selected'),
        }
    }

    if (dry_run) {
        return buildPreviewResponse(targetIds)
    }

    for (const id of targetIds) {
        const response = await quickPost(id, status).catch((error) => {
            throw error
        })

        if (response?.status && response.status !== 'success') {
            return {
                status: 'error',
                message:
                    response?.message ||
                    t('text.post.bulk_status_failed'),
            }
        }
    }

    return {
        status: 'success',
        data: {
            affected_count: targetIds.length,
            ids: targetIds,
        },
    }
}

const changeCategoriesBulk = async ({ ids, changes, dry_run } = {}) => {
    const targetIds = Array.isArray(ids) ? ids : []
    const categoryIds = normalizeCategoryIds(changes)

    if (!targetIds.length) {
        return {
            status: 'error',
            message: t('text.bulk.no-items-selected'),
        }
    }

    if (!categoryIds.length) {
        return {
            status: 'error',
            message: t('text.post.bulk_category_missing'),
        }
    }

    if (dry_run) {
        return buildPreviewResponse(targetIds)
    }

    for (const uuid of targetIds) {
        const detail = await getPost(uuid, true).catch((error) => {
            throw error
        })

        if (!detail?.data) {
            return {
                status: 'error',
                message:
                    detail?.message ||
                    t('text.post.bulk_category_load_failed'),
            }
        }

        const payload = {
            ...detail.data,
            category_id: categoryIds,
        }

        const response = await ajax
            .put(`post/${detail.data.id}`, payload)
            .then((res) => res.data || {})

        if (response?.status && response.status !== 'success') {
            return {
                status: 'error',
                message:
                    response?.message ||
                    t('text.post.bulk_category_failed'),
            }
        }
    }

    return {
        status: 'success',
        data: {
            affected_count: targetIds.length,
            ids: targetIds,
        },
    }
}

const publishBulk = (payload = {}) => updatePostsStatusBulk({ ...payload, status: 'status_published' })
const unpublishBulk = (payload = {}) => updatePostsStatusBulk({ ...payload, status: 'status_draft' })

const deletePostsBulk = async ({ ids, dry_run } = {}) => {
    const targetIds = Array.isArray(ids) ? ids : []
    if (!targetIds.length) {
        return {
            status: 'error',
            message: t('text.bulk.no-items-selected'),
        }
    }

    if (dry_run) {
        return buildPreviewResponse(targetIds)
    }

    for (const id of targetIds) {
        const response = await deletePost(id).catch((error) => {
            throw error
        })

        if (response?.status && response.status !== 'success') {
            return {
                status: 'error',
                message:
                    response?.message ||
                    t('text.post.bulk_delete_failed'),
            }
        }
    }

    return {
        status: 'success',
        data: {
            affected_count: targetIds.length,
            ids: targetIds,
        },
    }
}

const allBulkActions = computed(() => [
    {
        key: 'publish',
        label: t('nav.b.publish'),
        icon: 'eye',
        type: 'primary',
        confirm: {
            title: t('text.bulk.publish-selected'),
            okText: t('nav.b.publish'),
            cancelText: t('nav.b.cancel'),
        },
        request: publishBulk,
    },
    {
        key: 'unpublish',
        label: t('nav.b.un-published'),
        icon: 'eye-slash',
        confirm: {
            title: t('text.bulk.unpublish-selected'),
            okText: t('nav.b.un-published'),
            cancelText: t('nav.b.cancel'),
        },
        request: unpublishBulk,
    },
    {
        key: 'change-category',
        label: t('text.change-category'),
        icon: 'file-tree',
        kind: 'change',
        modal: {
            title: t('text.change-category'),
            okText: t('nav.b.apply'),
            cancelText: t('nav.b.cancel'),
            fields: [
                {
                    key: 'category_id',
                    type: 'select',
                    mode: 'multiple',
                    required: true,
                    placeholder: t('nav.a.categories'),
                    options: categorySelectOptions,
                    allowClear: true,
                    props: () => ({
                        showSearch: true,
                        optionFilterProp: 'label',
                    }),
                },
            ],
        },
        buildPayload: (ids, formValues) => ({
            ids,
            changes: {
                category_id: formValues.category_id,
            },
        }),
        request: changeCategoriesBulk,
    },
    {
        key: 'delete',
        label: t('nav.b.delete'),
        icon: 'delete',
        danger: true,
        confirm: {
            title: t('text.bulk.delete-selected'),
            okText: t('nav.b.delete'),
            cancelText: t('nav.b.cancel'),
            okType: 'danger',
            contentSuffix: t('text.bulk.delete-selected-warning'),
        },
        request: deletePostsBulk,
    },
])

// The server asks post.update for publish, unpublish and the category change, and post.delete for a delete. The
// category change also needs the category list: without category.viewAny there is nothing to choose.
const bulkActions = computed(() =>
    allBulkActions.value.filter(
        (action) =>
            can('post', action.key === 'delete' ? 'delete' : 'update') &&
            (action.key !== 'change-category' || can('category', 'viewAny'))
    )
)

const bulkAuthorsOpen = ref(false)
const handleBulkAuthorsDone = () => {
    selectedRowKeys.value = []
    refetch()
}

const handleBulkSuccess = ({ actionKey } = {}) => {
    if (actionKey === 'publish') {
        message.success(t('text.post.bulk_publish_success'))
    } else if (actionKey === 'unpublish') {
        message.success(t('text.post.bulk_unpublish_success'))
    } else if (actionKey === 'delete') {
        message.success(t('text.post.bulk_delete_success'))
    } else if (actionKey === 'change-category') {
        message.success(t('text.post.bulk_category_success'))
    } else {
        message.success(t('text.post.bulk_success'))
    }
    refetch()
}

onMounted(() => {
    const values = filterRef.value?.getValues?.()
    if (values) {
        applyFilterValues(values, { resetPage: false })
    }
})
</script>
