<template>
    <div class="flex flex-col gap-2 rounded-[10px] border border-solid border-border bg-surface p-2.5 shadow-[0_8px_24px_-12px_rgba(15,23,42,0.18)]">
        <div class="flex items-center justify-between">
            <div>
                <p class="m-0 font-semibold text-ink">{{ $t('text.workflow.builder.variables') }}</p>
                <p class="m-0 text-[12px] text-ink-faint">{{ $t('text.workflow.var_browser.hint') }}</p>
            </div>
            <i-button size="xs" variant="link" @click="$emit('insert', 'root')">
                <template #icon><i-icon icon="plus" class="size-3.5" /></template>
                {{ $t('text.workflow.var_browser.copy_root') }}
            </i-button>
        </div>

        <i-collapse v-model="activeKeys" :bordered="false">
            <i-collapse-panel key="root" :header="rootHeader">
                <div class="flex flex-col gap-1.5">
                    <div class="text-[12px] text-ink-muted" v-if="rootLoading">{{ $t('text.loading') }}</div>
                    <template v-else-if="rootSchema">
                        <p class="m-0 text-[12px] text-ink-muted">{{ $t('text.workflow.editor.create_object.fields') }}</p>
                        <ul class="m-0 flex list-none flex-col gap-1 p-0">
                            <li v-for="field in rootSchema.fields" :key="field.name">
                                <button class="flex w-full cursor-pointer items-center justify-between rounded-md border border-solid border-border bg-bg px-2 py-1.5 text-left text-ink hover:bg-primary-soft" type="button" @click="onInsert(`root.${field.name}`)">
                                    <span>{{ field.name }}</span>
                                    <span class="text-[12px] text-ink-faint">{{ field.type }}</span>
                                </button>
                            </li>
                        </ul>

                        <p class="m-0 text-[12px] text-ink-muted" v-if="rootSchema.relations?.length">{{ $t('text.workflow.var_browser.relations') }}</p>
                        <ul class="m-0 flex list-none flex-col gap-1 p-0" v-if="rootSchema.relations?.length">
                            <li v-for="rel in rootSchema.relations" :key="rel.name">
                                <div>
                                    <button class="flex w-full cursor-pointer items-center justify-between rounded-md border border-solid border-border bg-bg px-2 py-1.5 text-left text-ink hover:bg-primary-soft" type="button" @click="toggleRelation(rel)">
                                        <span>{{ rel.name }}</span>
                                        <span class="text-[12px] text-ink-faint">
                                            {{ rel.cardinality === 'many' ? '[*]' : '' }} {{ rel.model }}
                                        </span>
                                    </button>
                                    <div v-if="isRelationOpen(rel)" class="mt-1.5 flex flex-col gap-1">
                                        <div class="text-[12px] text-ink-muted" v-if="relationLoading[rel.name]">{{ $t('text.loading') }}</div>
                                        <template v-else-if="relationSchemas[rel.name]">
                                            <button
                                                v-for="field in relationSchemas[rel.name].fields"
                                                :key="field.name"
                                                class="flex w-full cursor-pointer items-center justify-between rounded-md border border-solid border-border bg-bg px-2 py-1.5 text-left text-ink hover:bg-primary-soft"
                                                type="button"
                                                @click="onInsert(`root.${rel.name}.${field.name}`)"
                                            >
                                                <span>{{ field.name }}</span>
                                                <span class="text-[12px] text-ink-faint">{{ field.type }}</span>
                                            </button>
                                        </template>
                                    </div>
                                </div>
                            </li>
                        </ul>
                    </template>
                    <div class="text-[12px] text-ink-muted" v-else>{{ $t('text.workflow.var_browser.no_model') }}</div>
                </div>
            </i-collapse-panel>

            <i-collapse-panel key="vars" header="vars">
                <div class="flex flex-col gap-1.5">
                    <div class="flex items-center gap-2">
                        <i-input v-model="varKey" size="xs" placeholder="variable_name" />
                        <i-button size="xs" @click="onInsertVar">
                            <template #icon><i-icon icon="plus" class="size-3.5" /></template>
                            {{ $t('text.workflow.var_browser.insert') }}
                        </i-button>
                    </div>
                    <p class="m-0 text-[12px] text-ink-muted">{{ $t('text.workflow.var_browser.vars_hint') }}</p>
                </div>
            </i-collapse-panel>

            <i-collapse-panel key="steps" header="steps">
                <div class="flex flex-col gap-1.5">
                    <ul class="m-0 flex list-none flex-col gap-1 p-0">
                        <li v-for="code in stepCodes" :key="code">
                            <div class="flex items-center justify-between rounded-md border border-dashed border-border bg-bg px-2 py-1.5">
                                <span class="font-semibold">{{ code }}</span>
                                <div class="flex gap-1">
                                    <i-button size="xs" variant="link" @click="onInsert(`steps.${code}.result`)">
                                        <template #icon><i-icon icon="plus" class="size-3.5" /></template>
                                        result
                                    </i-button>
                                    <i-button size="xs" variant="link" @click="onInsert(`steps.${code}.status`)">
                                        <template #icon><i-icon icon="plus" class="size-3.5" /></template>
                                        status
                                    </i-button>
                                </div>
                            </div>
                        </li>
                    </ul>
                    <div class="m-0 text-[12px] text-ink-muted" v-if="!stepCodes.length">{{ $t('text.workflow.var_browser.no_steps') }}</div>
                </div>
            </i-collapse-panel>

            <i-collapse-panel key="trigger" header="trigger">
                <div class="flex flex-col gap-1.5">
                    <ul class="m-0 flex list-none flex-col gap-1 p-0">
                        <li>
                            <button class="flex w-full cursor-pointer items-center justify-between rounded-md border border-solid border-border bg-bg px-2 py-1.5 text-left text-ink hover:bg-primary-soft" type="button" @click="onInsert('trigger.event')">
                                <span>event</span>
                            </button>
                        </li>
                        <li>
                            <button class="flex w-full cursor-pointer items-center justify-between rounded-md border border-solid border-border bg-bg px-2 py-1.5 text-left text-ink hover:bg-primary-soft" type="button" @click="onInsert('trigger.at')">
                                <span>at</span>
                            </button>
                        </li>
                        <li>
                            <button class="flex w-full cursor-pointer items-center justify-between rounded-md border border-solid border-border bg-bg px-2 py-1.5 text-left text-ink hover:bg-primary-soft" type="button" @click="onInsert('trigger.meta')">
                                <span>meta.*</span>
                            </button>
                        </li>
                    </ul>
                </div>
            </i-collapse-panel>
        </i-collapse>
    </div>
</template>

<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { getModelSchema, getRelationSchema } from '@/libs'

const props = defineProps({
    rootModel: {
        type: String,
        default: null,
    },
    steps: {
        type: Array,
        default: () => [],
    },
})

const emit = defineEmits(['insert'])

const activeKeys = ref(['root', 'vars'])
const rootSchema = ref(null)
const rootLoading = ref(false)
const relationLoading = reactive({})
const relationSchemas = reactive({})
const openRelations = ref(new Set())
const varKey = ref('')

const schemaCache = new Map()

const rootHeader = computed(() => (props.rootModel ? `root (${props.rootModel})` : 'root'))

const isActive = (key) =>
    Array.isArray(activeKeys.value) ? activeKeys.value.includes(key) : activeKeys.value === key

async function loadRootSchema(model) {
    if (!model) return
    if (schemaCache.has(model)) {
        rootSchema.value = schemaCache.get(model)
        return
    }
    rootLoading.value = true
    try {
        const schema = await getModelSchema(model)
        schemaCache.set(model, schema)
        rootSchema.value = schema
    } catch (error) {
        // eslint-disable-next-line no-console
        console.error('Failed to load model schema', error)
    } finally {
        rootLoading.value = false
    }
}

watch(
    () => props.rootModel,
    async (model) => {
        rootSchema.value = null
        openRelations.value = new Set()
        Object.keys(relationSchemas).forEach((key) => delete relationSchemas[key])
        if (model && isActive('root')) {
            await loadRootSchema(model)
        }
    },
    { immediate: true }
)

watch(
    () => activeKeys.value,
    () => {
        if (isActive('root') && props.rootModel) {
            loadRootSchema(props.rootModel)
        }
    }
)

const stepCodes = computed(() =>
    Array.from(
        new Set(
            (props.steps || [])
                .map((n) => n.data?.step_code || n.id || n.name)
                .filter((v) => !!v)
        )
    )
)

const toggleRelation = async (rel) => {
    const isOpen = openRelations.value.has(rel.name)
    if (isOpen) {
        openRelations.value.delete(rel.name)
        return
    }
    openRelations.value.add(rel.name)
    if (!relationSchemas[rel.name]) {
        relationLoading[rel.name] = true
        try {
            const cacheKey = `${rel.model}`
            if (schemaCache.has(cacheKey)) {
                relationSchemas[rel.name] = schemaCache.get(cacheKey)
            } else {
                const schema = await getRelationSchema(props.rootModel, rel.name)
                schemaCache.set(cacheKey, schema)
                relationSchemas[rel.name] = schema
            }
        } catch (error) {
            // eslint-disable-next-line no-console
            console.error('Failed to load relation schema', error)
        } finally {
            relationLoading[rel.name] = false
        }
    }
}

const isRelationOpen = (rel) => openRelations.value.has(rel.name)

const onInsert = (expr) => emit('insert', expr)

const onInsertVar = () => {
    const key = (varKey.value || '').trim()
    if (!key) return
    onInsert(`vars.${key}`)
}
</script>
