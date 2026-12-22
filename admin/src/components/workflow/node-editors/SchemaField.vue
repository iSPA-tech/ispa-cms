<template>
    <div v-if="!hidden" class="space-y-1" :data-field="name" :data-kind="kind">
        <p v-if="label && kind !== 'boolean'" class="mb-1 break-words text-sm font-semibold text-ink-muted">
            {{ label }}
            <span v-if="required" class="text-red-600 dark:text-danger-ink" :title="t('text.workflow.schema_form.required')">*</span>
        </p>

        <!-- A record or a record type: taken from the workflow's own data, never typed. -->
        <div
            v-if="kind === 'derived'"
            class="flex items-start gap-2 rounded-lg border border-solid border-border bg-bg px-3 py-2"
            data-testid="schema-field-derived"
        >
            <i-icon icon="lock-outline" class="mt-0.5 h-4 w-4 shrink-0 text-ink-faint" />
            <span class="min-w-0">
                <span class="block break-words text-sm text-ink">{{ derivedText }}</span>
                <span class="block break-words text-xs text-ink-muted">{{ t(derivedNote) }}</span>
            </span>
        </div>

        <EditableFieldsPicker v-else-if="kind === 'editable_fields'" :model-value="modelValue" :read-only="readOnly" @update:model-value="update" />
        <JevCriteriaPicker v-else-if="kind === 'jev_criteria'" :model-value="modelValue" :read-only="readOnly" :fixed="hasFixedCriteria(stepType)" />
        <SwitchCasesPicker v-else-if="kind === 'switch_cases'" :model-value="modelValue" :read-only="readOnly" :values="switchValues" @update:model-value="update" />
        <ChildOutcomesPicker v-else-if="kind === 'child_outcomes'" :model-value="modelValue" :read-only="readOnly" @update:model-value="update" />
        <ChildRulesPicker v-else-if="kind === 'child_rules'" :model-value="modelValue" :read-only="readOnly" :outcomes="childRuleOutcomes" @update:model-value="update" />
        <template v-else-if="kind === 'end_outcome'">
            <i-select
                v-if="endOutcomeOptions.length"
                class="w-full"
                :modelValue="modelValue || undefined"
                :disabled="readOnly"
                :options="endOutcomeOptions"
                :placeholder="t('text.workflow.end_outcome.pick')"
                :aria-label="label"
                data-testid="end-outcome-select"
                @update:modelValue="(value) => update(value ?? '')"
            />
            <p v-else class="mb-0 break-words rounded-lg border border-solid border-amber-200 dark:border-warning bg-amber-50 dark:bg-warning-soft px-3 py-2 text-sm text-warning-ink" data-testid="end-outcome-none">
                {{ t('text.workflow.end_outcome.none') }}
            </p>
        </template>
        <!-- The workflow a step calls, picked by name (stored by slug), never typed. -->
        <template v-else-if="kind === 'workflow_project'">
            <i-select
                class="w-full"
                :modelValue="workflowPick.selected || undefined"
                :disabled="readOnly"
                :options="workflowPick.choices.map(({ value, label, missing }) => ({ value, label: missing ? t('text.workflow.workflow_project.missing', { name: label }) : label }))"
                :placeholder="t('text.workflow.workflow_project.pick')"
                :aria-label="label"
                data-testid="workflow-project-select"
                @update:modelValue="(value) => update(value ?? '')"
            />
            <p v-if="projectOutcomes.failed" class="mb-0 break-words text-xs text-red-700 dark:text-danger-ink" data-testid="workflow-project-failed">
                {{ t('text.workflow.workflow_project.failed') }}
            </p>
        </template>
        <PermissionPicker v-else-if="kind === 'permission'" :model-value="modelValue" :read-only="readOnly" :required="required" :label="label" @update:model-value="update" />
        <ExtractSchemaPicker v-else-if="kind === 'extract_schema'" :model-value="modelValue" :read-only="readOnly" @update:model-value="update" />
        <ClassifyLabelsPicker v-else-if="kind === 'classify_labels'" :model-value="modelValue" :read-only="readOnly" @update:model-value="update" />
        <RubricRows v-else-if="kind === 'rubric'" :model-value="modelValue" :read-only="readOnly" @update:model-value="update" />
        <NameValueRows
            v-else-if="kind === 'name_values' || kind === 'named_inputs'"
            :model-value="modelValue"
            :read-only="readOnly"
            :variant="kind === 'named_inputs' ? 'inputs' : 'map'"
            :names="name === 'headers' ? COMMON_HEADERS : []"
            :empty-text="authoredFieldText(name, scope, t, te, '_none')"
            :add-text="authoredFieldText(name, scope, t, te, '_add')"
            @update:model-value="update"
        />

        <ExpressionEditor
            v-else-if="kind === 'path'"
            :model-value="modelValue"
            variant="pick"
            :model-class="rootModel"
            :disabled="readOnly"
            @update:model-value="update"
        />

        <DataTokenInput
            v-else-if="kind === 'template'"
            :model-value="modelValue"
            :multiline="longText"
            :disabled="readOnly"
            :aria-label="label"
            :mentions="mentions"
            @update:model-value="update"
        />

        <StoreNameInput
            v-else-if="kind === 'store'"
            :model-value="modelValue"
            :disabled="readOnly"
            :label="label"
            @update:model-value="update"
        />

        <template v-else-if="kind === 'binding'">
            <i-input
                :modelValue="bindName"
                :disabled="readOnly"
                :placeholder="t('text.workflow.schema_form.binding_placeholder')"
                @update:modelValue="(value) => update(toBinding(value))"
            >
                <template #prefix>
                    <i-icon icon="lock-outline" class="h-4 w-4 text-ink-faint" />
                </template>
            </i-input>
            <p class="mb-0 break-words text-xs text-ink-faint">{{ t('text.workflow.schema_form.binding_help') }}</p>
        </template>

        <template v-else-if="kind === 'model'">
            <i-select
                class="w-full"
                :modelValue="modelValue ?? ''"
                :disabled="readOnly"
                :loading="modelsLoading"
                :options="modelOptions"
                :aria-label="label"
                data-testid="schema-field-model"
                @update:modelValue="(value) => update(value || '')"
            />
            <p v-if="modelsFailed" class="mb-0 break-words text-xs text-warning-ink" data-testid="schema-field-model-failed">
                {{ t('text.workflow.field.model_choice_load_failed') }}
            </p>
            <p v-else-if="modelMissing" class="mb-0 break-words text-xs text-warning-ink" data-testid="schema-field-model-missing">
                {{ t('text.workflow.field.model_choice_unavailable') }}
            </p>
        </template>

        <ReviewerPicker
            v-else-if="kind === 'users'"
            :model-value="modelValue"
            :read-only="readOnly"
            :max="schema.maxItems || 10"
            :audience="schema['x-audience'] || 'review'"
            :label="label"
            @update:model-value="(value) => update(value)"
        />

        <ResourcePicker
            v-else-if="kind === 'resources'"
            :model-value="modelValue"
            :read-only="readOnly"
            :max="schema.maxItems || 20"
            :label="label"
            :loader="schema['x-widget'] === 'pre_action_resources' ? loadPreActionScreens : null"
            @update:model-value="(value) => update(value)"
        />

        <SlaDurationInput
            v-else-if="kind === 'duration'"
            :model-value="modelValue"
            :read-only="readOnly"
            :label="label"
            :empty-label="authoredFieldText(name, scope, t, te, '_none')"
            @update:model-value="(value) => update(value)"
        />

        <i-select
            v-else-if="kind === 'enum'"
            class="w-full"
            :modelValue="modelValue ?? undefined"
            :disabled="readOnly"
            :options="enumOptions"
            :allow-clear="!required"
            @update:modelValue="(value) => update(value ?? null)"
        />

        <label v-else-if="kind === 'boolean'" class="flex items-center gap-2 text-sm font-semibold text-ink-muted">
            <i-switch :modelValue="modelValue === true" :disabled="readOnly" size="small" @change="(_, checked) => update(checked)" />
            <span class="break-words">{{ label }}</span>
        </label>

        <i-input-number
            v-else-if="kind === 'number'"
            class="w-full"
            :modelValue="modelValue ?? null"
            :disabled="readOnly"
            :min="schema.minimum"
            :max="schema.maximum"
            :precision="isInteger ? 0 : undefined"
            @update:modelValue="(value) => update(value ?? null)"
        />

        <template v-else-if="kind === 'string'">
            <i-textarea
                v-if="schema['x-widget'] === 'textarea'"
                :modelValue="modelValue ?? ''"
                :disabled="readOnly"
                :auto-size="{ minRows: 3, maxRows: 10 }"
                @update:modelValue="update"
            />
            <i-input v-else :modelValue="modelValue ?? ''" :disabled="readOnly" :maxlength="schema.maxLength" @update:modelValue="update" />
        </template>

        <div v-else-if="kind === 'object'" class="space-y-3 border-0 border-l-2 border-solid border-border pl-3">
            <SchemaField
                v-for="(childSchema, childName) in schema.properties"
                :key="childName"
                :name="String(childName)"
                :schema="childSchema"
                :model-value="objectValue[childName]"
                :required="requiredList.includes(childName)"
                :read-only="readOnly"
                :root-model="rootModel"
                :step-type="stepType"
                :scope="ownScope"
                @update:model-value="(value) => updateChild(childName, value)"
            />
        </div>

        <div v-else-if="kind === 'array'" class="space-y-2">
            <div
                v-for="(item, index) in arrayValue"
                :key="index"
                class="flex items-start gap-2 rounded-md border border-solid border-border p-2"
            >
                <SchemaField
                    class="min-w-0 flex-1"
                    :name="String(index)"
                    :schema="schema.items"
                    :model-value="item"
                    :read-only="readOnly"
                    :root-model="rootModel"
                    :step-type="stepType"
                    :scope="ownScope"
                    hide-label
                    @update:model-value="(value) => updateItem(index, value)"
                />
                <i-button
                    v-if="!readOnly"
                    size="xs"
                    variant="text"
                    danger
                    :aria-label="t('text.workflow.schema_form.remove_row')"
                    :title="t('text.workflow.schema_form.remove_row')"
                    @click="removeItem(index)"
                >
                    <i-icon icon="trash-can-outline" class="h-4 w-4" />
                </i-button>
            </div>
            <i-button v-if="!readOnly && !rowsFull" size="xs" variant="dashed" block @click="addItem">
                <template #icon><i-icon icon="plus" class="size-3.5" /></template>
                {{ t('text.workflow.schema_form.add_row') }}
            </i-button>
        </div>

        <template v-else>
            <i-textarea
                v-model="jsonText"
                :disabled="readOnly"
                :auto-size="{ minRows: 2, maxRows: 10 }"
                class="font-mono"
                @blur="commitJson"
            />
            <p v-if="jsonError" class="mb-0 text-xs text-red-600 dark:text-danger-ink">{{ t('text.workflow.schema_form.json_invalid') }}</p>
            <p v-else class="mb-0 text-xs text-ink-faint">{{ t('text.workflow.schema_form.json_help') }}</p>
        </template>

        <!-- The branches pickers explain themselves ("click a value"); the row wording of the plain field would mislead. -->
        <p v-if="hint && !['switch_cases', 'child_outcomes', 'child_rules'].includes(kind)" class="mb-0 break-words text-xs text-ink-faint" data-testid="schema-field-hint">{{ hint }}</p>
    </div>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import DataTokenInput from '@/components/workflow/inputs/DataTokenInput.vue'
import ExpressionEditor from '@/components/workflow/inputs/ExpressionEditor.vue'
import StoreNameInput from '@/components/workflow/inputs/StoreNameInput.vue'
import { fieldSyntax, findDataItem, isIdField, readPath } from '@/components/workflow/inputs/dataTokens.js'
import { useStepData } from '@/components/workflow/inputs/useStepData.js'
import ResourcePicker from '@/components/workflow/inputs/ResourcePicker.vue'
import { loadPreActionScreens } from '@/components/workflow/inputs/preActionScreens.js'
import ReviewerPicker from '@/components/workflow/inputs/ReviewerPicker.vue'
import SlaDurationInput from '@/components/workflow/inputs/SlaDurationInput.vue'
import { fetchSelectableModels } from '@/services/workflowApi'
import { useStepForm } from '@/components/workflow/inputs/useStepData.js'
import ChildOutcomesPicker from '@/components/workflow/widgets/ChildOutcomesPicker.vue'
import ChildRulesPicker from '@/components/workflow/widgets/ChildRulesPicker.vue'
import ClassifyLabelsPicker from '@/components/workflow/widgets/ClassifyLabelsPicker.vue'
import EditableFieldsPicker from '@/components/workflow/widgets/EditableFieldsPicker.vue'
import ExtractSchemaPicker from '@/components/workflow/widgets/ExtractSchemaPicker.vue'
import JevCriteriaPicker from '@/components/workflow/widgets/JevCriteriaPicker.vue'
import NameValueRows from '@/components/workflow/widgets/NameValueRows.vue'
import PermissionPicker from '@/components/workflow/widgets/PermissionPicker.vue'
import RubricRows from '@/components/workflow/widgets/RubricRows.vue'
import SwitchCasesPicker from '@/components/workflow/widgets/SwitchCasesPicker.vue'
import { loadProjectOutcomes, outcomesOf, projectOutcomes, workflowChoices } from '@/components/workflows/projectOutcomes.js'
import { COMMON_HEADERS, childProjectOf, hasFixedCriteria, readPairs, startOutcomesOf, widgetFor } from '@/components/workflow/widgets/widgetRules.js'
import { authoredFieldText, bindingName, bindingValue, emptyValue, fieldKind, fieldLabel, modelOptionLabel } from './schemaForm.js'

defineOptions({ name: 'SchemaField' })

const props = defineProps({
    name: {
        type: String,
        default: '',
    },
    schema: {
        type: Object,
        default: () => ({}),
    },
    modelValue: {
        type: null,
        default: undefined,
    },
    required: {
        type: Boolean,
        default: false,
    },
    readOnly: {
        type: Boolean,
        default: false,
    },
    rootModel: {
        type: String,
        default: '',
    },
    hideLabel: {
        type: Boolean,
        default: false,
    },
    /** Step type of the form: it decides how a data setting is stored (a template or one expression). */
    stepType: {
        type: String,
        default: '',
    },
    /** Name of the parent field (a repeater or a group), used to find this field's authored wording. */
    scope: {
        type: String,
        default: '',
    },
    /** A setting of the step itself (not a field inside a group or a row): it may have a "pick" widget. */
    top: {
        type: Boolean,
        default: false,
    },
})

const emit = defineEmits(['update:modelValue'])

const { t, te } = useI18n()

const stepData = useStepData()

const baseKind = computed(() => fieldKind(props.schema, props.modelValue))
/** `path` (one expression) or `template` (text with placeholders) for a setting that may hold data, else null. */
const syntax = computed(() => fieldSyntax(props.stepType, props.name, props.schema))
const isText = computed(() => baseKind.value === 'expr' || baseKind.value === 'string')
const filled = computed(() => props.modelValue !== null && props.modelValue !== undefined && props.modelValue !== '')
const idField = computed(() => isText.value && isIdField(props.name, syntax.value))
/**
 * Widget of the field. On top of the schema kinds:
 * - `derived`: a record or record type, shown read-only (changed only in advanced mode)
 * - `path` / `template`: data picked from a list, shown as chips
 * - `store`: the name of the step's own result
 */
const stepForm = useStepForm()
/** "Pick, don't type" widget of this setting, '' for none. */
const widget = computed(() => (props.top ? widgetFor(props.stepType, props.name, props.schema) : ''))
// The named inputs of an AI step can be called by name in its instructions: typing @ lists them.
const mentions = computed(() =>
    props.top && ['instructions', 'system'].includes(props.name) && /^ai_/.test(props.stepType)
        ? readPairs(stepForm?.config.value?.inputs).map((row) => row.name).filter(Boolean)
        : []
)
/** The values the data a "switch" step looks at may hold; its branches are then picked instead of typed. */
const switchValues = computed(() => {
    if (widget.value !== 'switch_cases') return []
    const view = readPath(stepForm?.config.value?.valueExpr)
    return view.kind === 'chip' ? findDataItem(view.path, stepData.groups.value)?.item?.values || [] : []
})
/** The results the workflow started by this step's group declares, for the rule list of "check the other workflows". */
const childRuleOutcomes = computed(() => outcomesOf(childProjectOf(stepData.nodes.value, stepForm?.config.value?.from)))
/** The results the start step of this graph declares, for "end with a result": picked by label, stored by key. */
const endOutcomeOptions = computed(() => {
    if (widget.value !== 'end_outcome') return []
    const options = startOutcomesOf(stepData.nodes.value).map((row) => ({ value: row.key, label: row.label }))
    // A result the start step no longer declares stays selected, named as removed (its key is never shown).
    const stored = typeof props.modelValue === 'string' ? props.modelValue : ''
    if (options.length && stored !== '' && !options.some((option) => option.value === stored)) {
        options.push({ value: stored, label: t('text.workflow.output.removed_outcome') })
    }
    return options
})
const kind = computed(() => {
    // Branches are picked only when the values are known; otherwise they stay rows of a key and a value.
    if (widget.value === 'switch_cases' && !switchValues.value.length) return baseKind.value
    if (widget.value) return widget.value
    if (idField.value && filled.value) return 'derived'
    if (props.schema['x-store'] && isText.value) return 'store'
    // A data setting saved as a list or a group is edited as JSON, never flattened to text.
    if (baseKind.value === 'expr' && props.modelValue !== null && typeof props.modelValue === 'object') return 'json'
    if (isText.value && syntax.value) return syntax.value
    return baseKind.value === 'expr' ? 'template' : baseKind.value
})
// A record setting nobody filled in is left out: there is nothing to show, and it is never typed.
// A required one is the exception: it is picked from the data of an earlier step, which is not typing an id.
const hidden = computed(() => !widget.value && idField.value && !filled.value && !(props.required && syntax.value === 'path'))

const derivedPath = computed(() => {
    const view = syntax.value === 'path' ? readPath(props.modelValue) : null
    return view?.kind === 'chip' ? view.path : ''
})
const derivedText = computed(() => {
    if (derivedPath.value) return stepData.labelFor(derivedPath.value)
    // A record type is stored as a class name: its last word is the only readable part.
    return String(props.modelValue ?? '')
        .split('\\')
        .filter(Boolean)
        .pop()
})
const derivedNote = computed(() => (derivedPath.value ? 'text.workflow.data.derived_note' : 'text.workflow.data.derived_fixed_note'))

/** Settings that hold a paragraph rather than a line. */
const LONG_TEXT = ['instructions', 'system', 'body', 'text', 'message', 'html', 'content', 'policy', 'criteria', 'question']
const longText = computed(
    () => props.schema['x-widget'] === 'textarea' || LONG_TEXT.includes(props.name) || (typeof props.modelValue === 'string' && props.modelValue.includes('\n'))
)
// A repeater row has no name of its own: its fields are looked up under the repeater's name.
const ownScope = computed(() => (props.hideLabel ? props.scope : props.name))
const label = computed(() =>
    props.hideLabel ? '' : authoredFieldText(props.name, props.scope, t, te) || fieldLabel(props.name, props.schema)
)
const hint = computed(() =>
    props.hideLabel ? props.schema.description || '' : authoredFieldText(props.name, props.scope, t, te, '_hint') || props.schema.description || ''
)
const requiredList = computed(() => (Array.isArray(props.schema.required) ? props.schema.required : []))
const isInteger = computed(() => {
    const types = Array.isArray(props.schema.type) ? props.schema.type : [props.schema.type]
    return types.includes('integer') && !types.includes('number')
})

const update = (value) => emit('update:modelValue', value)

const bindName = computed(() => bindingName(props.modelValue))
const toBinding = (value) => bindingValue(value)

// A choice shows its authored wording (`text.workflow.field.<name>_option_<value>`) when the pack has it.
const enumOptions = computed(() =>
    (props.schema.enum || [])
        .filter((value) => value !== null)
        .map((value) => ({
            value,
            label: authoredFieldText(props.name, props.scope, t, te, `_option_${value}`) || String(value),
        }))
)

// AI model picker: the models the site can call, after an empty entry that keeps the AI Runtime setting.
const models = ref([])
const modelsLoading = ref(false)
const modelsFailed = ref(false)
const loadModels = async () => {
    if (modelsLoading.value) return
    modelsLoading.value = true
    modelsFailed.value = false
    try {
        models.value = await fetchSelectableModels()
    } catch (error) {
        modelsFailed.value = true
    } finally {
        modelsLoading.value = false
    }
}
watch(kind, (value) => value === 'model' && !models.value.length && loadModels(), { immediate: true })
watch(kind, (value) => (value === 'child_rules' || value === 'workflow_project') && loadProjectOutcomes(), { immediate: true })
// Workflows this step may call, by name; the workflow being edited is left out.
const workflowPick = computed(() => workflowChoices(stepData.projectId?.value, props.modelValue))
const storedModel = computed(() => (typeof props.modelValue === 'string' ? props.modelValue : ''))
/** The saved model is no longer offered (its API key was removed, or the list changed). */
const modelMissing = computed(
    () => storedModel.value !== '' && !modelsLoading.value && !modelsFailed.value && !models.value.some((row) => row.value === storedModel.value)
)
const modelOptions = computed(() => {
    const options = [
        { value: '', label: t('text.workflow.field.model_choice_default') },
        ...models.value.map((row) => ({ value: row.value, label: modelOptionLabel(row) })),
    ]
    // Keep a saved model readable while the list loads or after it left the list.
    if (storedModel.value !== '' && !options.some((option) => option.value === storedModel.value)) {
        options.push({ value: storedModel.value, label: modelOptionLabel({ value: storedModel.value }) })
    }
    return options
})

const objectValue = computed(() =>
    props.modelValue && typeof props.modelValue === 'object' && !Array.isArray(props.modelValue) ? props.modelValue : {}
)
const updateChild = (childName, value) => update({ ...objectValue.value, [childName]: value })

const arrayValue = computed(() => (Array.isArray(props.modelValue) ? props.modelValue : []))
const updateItem = (index, value) => update(arrayValue.value.map((item, i) => (i === index ? value : item)))
const removeItem = (index) => update(arrayValue.value.filter((_, i) => i !== index))
const rowsFull = computed(() => Number.isInteger(props.schema.maxItems) && arrayValue.value.length >= props.schema.maxItems)
const addItem = () => update([...arrayValue.value, emptyValue(props.schema.items)])

const jsonText = ref('')
const jsonError = ref(false)
watch(
    () => props.modelValue,
    (value) => {
        if (kind.value !== 'json') return
        jsonText.value = value === undefined || value === null ? '' : JSON.stringify(value, null, 2)
        jsonError.value = false
    },
    { immediate: true, deep: true }
)
const commitJson = () => {
    const text = jsonText.value.trim()
    if (text === '') {
        jsonError.value = false
        update(null)
        return
    }
    try {
        const parsed = JSON.parse(text)
        jsonError.value = false
        update(parsed)
    } catch (error) {
        // Keep the stored value until the text is valid JSON.
        jsonError.value = true
    }
}
</script>
