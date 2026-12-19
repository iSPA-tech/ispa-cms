import ajax from '@/ajax'

export const validateExpression = async (expression, payload = {}) => {
    const body = { expression, ...payload }
    const res = await ajax.post('workflow/expression/validate', body)

    return res?.data
}

export const previewTemplate = async (template, payload = {}) => {
    const body = { template, ...payload }
    const res = await ajax.post('workflow/template/preview', body)

    return res?.data
}

export const fetchModelSchema = async (model) => {
    const res = await ajax.get('workflow/schema', {
        params: { model },
    })

    return res?.data?.data || res?.data
}

export const fetchRelationSchema = async (model, relation) => {
    const res = await ajax.get('workflow/schema/relation', {
        params: { model, relation },
    })

    return res?.data?.data || res?.data
}

export const fetchModelList = async () => {
    const res = await ajax.get('workflow/models')

    return res?.data?.data || res?.data || []
}

let selectableModelsRequest = null

/**
 * AI models a workflow step may pick: `[{ value: "provider:model", provider, provider_label, model, price_known }]`,
 * only for providers that have an API key. Loaded once per page; a failed request is retried on the next call.
 */
export const fetchSelectableModels = () => {
    if (!selectableModelsRequest) {
        selectableModelsRequest = ajax
            .get('ai-runtime/selectable-models', { silent: true })
            .then((res) => (Array.isArray(res?.data?.data) ? res.data.data : []))
            .catch((error) => {
                selectableModelsRequest = null
                throw error
            })
    }
    return selectableModelsRequest
}

const reviewerRows = (res) =>
    (Array.isArray(res?.data?.data) ? res.data.data : [])
        .filter((row) => row?.uuid)
        .map((row) => ({ uuid: row.uuid, name: row.name || '', detail: row.detail || '', can_review: row.can_review !== false }))

/**
 * People a workflow step may name as reviewers, found by name: `[{ uuid, name, detail, can_review }]` (at most 20, only
 * people who may approve; `detail` = username, or the email of an account without one). Silent: the picker shows its
 * own "could not load" line.
 */
export const searchReviewers = async (keywords = '', audience = 'review') => {
    const q = String(keywords ?? '').trim()
    const params = { ...(q !== '' ? { q } : {}), ...(audience === 'notice' ? { for: 'notice' } : {}) }
    const res = await ajax.get('workflows/reviewers', { params, silent: true })
    return reviewerRows(res)
}

/**
 * Saved reviewers (user uuids) as `[{ uuid, name, can_review }]`. An account that no longer exists is not returned;
 * `can_review: false` marks a person who lost the right to approve.
 */
export const resolveReviewers = async (uuids = [], audience = 'review') => {
    const list = (Array.isArray(uuids) ? uuids : []).filter((uuid) => typeof uuid === 'string' && uuid !== '')
    if (!list.length) return []
    const res = await ajax.get('workflows/reviewers', { params: { uuids: list, ...(audience === 'notice' ? { for: 'notice' } : {}) }, silent: true })
    return reviewerRows(res)
}

/**
 * Admin screens a manual trigger may be offered on, as `[{ key, label, labelKey }]` (only screens the account may view
 * and whose records the server can look up). `labelKey` is the admin translation key of the screen name, '' when the
 * server sent none. Silent: the picker shows its own "could not load" line.
 */
export const fetchRecordResources = async () => {
    const res = await ajax.get('workflows/record-resources', { silent: true })
    return (Array.isArray(res?.data?.data) ? res.data.data : [])
        .filter((row) => typeof row?.key === 'string' && row.key !== '')
        .map((row) => ({ key: row.key, label: row.label || row.key, labelKey: typeof row.label_key === 'string' ? row.label_key : '' }))
}

/**
 * Admin screens a check before an action (`trigger_pre_action`) may guard, as
 * `{ resources: [{ key, label, labelKey, fields }], switchedOff }`. `fields` are the record's visible fields
 * (`[{ name, type, label, labelKey, options }]`, empty when the server sends none; `options` are the values a field
 * with a fixed set may hold, `[{ value, label, label_key }]`); `switchedOff` is true while the Webmaster has
 * turned every such check off for the whole site. Silent: the picker shows its own "could not load" line.
 */
export const fetchPreActionResources = async () => {
    const res = await ajax.get('workflows/pre-action-resources', { silent: true })
    const data = res?.data?.data && typeof res.data.data === 'object' ? res.data.data : {}
    const resources = (Array.isArray(data.resources) ? data.resources : [])
        .filter((row) => typeof row?.key === 'string' && row.key !== '')
        .map((row) => ({
            key: row.key,
            label: row.label || row.key,
            labelKey: typeof row.label_key === 'string' ? row.label_key : '',
            fields: (Array.isArray(row.fields) ? row.fields : [])
                .filter((field) => typeof field?.name === 'string' && field.name !== '')
                .map((field) => ({
                    name: field.name,
                    type: typeof field.type === 'string' ? field.type : '',
                    label: typeof field.label === 'string' ? field.label : '',
                    labelKey: typeof field.label_key === 'string' ? field.label_key : '',
                    // Values a field with a fixed set may hold: a condition picks one by label and stores the value.
                    options: (Array.isArray(field.options) ? field.options : [])
                        .filter((option) => option && typeof option === 'object' && option.value !== undefined && option.value !== null && option.value !== '')
                        .map((option) => ({ value: option.value, label: typeof option.label === 'string' ? option.label : '', label_key: typeof option.label_key === 'string' ? option.label_key : '' })),
                })),
        }))
    return { resources, switchedOff: data.switched_off === true }
}

/**
 * The workflows the designer may call, with the outcomes each one declares, as
 * `[{ refs: [id, slug, uuid], outcomes: [{ key, label }] }]`. Outcomes come from the published start step of a
 * workflow that starts with "when another workflow calls this" (the server sends `[]` for any other). Silent.
 */
export const fetchWorkflowOutcomes = async () => {
    const res = await ajax.get('workflows', { silent: true })
    return (Array.isArray(res?.data?.data) ? res.data.data : [])
        .map((row) => ({
            id: row?.id ?? null,
            slug: typeof row?.slug === 'string' ? row.slug : '',
            name: typeof row?.name === 'string' ? row.name : '',
            refs: [row?.id, row?.slug, row?.uuid].filter((ref) => ref !== undefined && ref !== null && ref !== '').map(String),
            outcomes: (Array.isArray(row?.sub_workflow_outcomes) ? row.sub_workflow_outcomes : [])
                .filter((outcome) => outcome && typeof outcome.key === 'string' && outcome.key !== '')
                .map((outcome) => ({ key: outcome.key, label: typeof outcome.label === 'string' && outcome.label !== '' ? outcome.label : outcome.key })),
        }))
        .filter((row) => row.refs.length > 0)
}

/**
 * Node catalog for the workflow designer: groups and node definitions the signed-in user may use.
 * Silent: the designer falls back to its built-in list when the request fails.
 */
export const fetchNodeCatalog = async () => {
    const res = await ajax.get('workflow/node-catalog', { silent: true })

    return res?.data?.data || {}
}

/**
 * Data of the workflow's most recent run, used as sample values in the step form: `{ vars, trigger }`, or null when
 * the workflow (named by its uuid) never ran or the account may not see runs. Silent: the form then shows data types instead of samples.
 */
export const fetchLastRunContext = async (projectUuid) => {
    if (!projectUuid) return null
    try {
        const list = await ajax.get(`workflow/projects/${encodeURIComponent(projectUuid)}/instances`, { params: { page: 1, per_page: 1 }, silent: true })
        const run = list?.data?.data?.data?.[0]
        if (!run?.id) return null
        const detail = await ajax.get(`workflow/instances/${run.id}`, { silent: true })
        const snapshot = detail?.data?.data?.instance?.context_snapshot
        if (!snapshot || typeof snapshot !== 'object') return null
        const vars = snapshot.vars && typeof snapshot.vars === 'object' && !Array.isArray(snapshot.vars) ? snapshot.vars : {}
        return { vars, trigger: snapshot.trigger && typeof snapshot.trigger === 'object' ? snapshot.trigger : {} }
    } catch (error) {
        return null
    }
}

const presetRequests = {}

/**
 * Ready-made sets a step setting is picked from: `[{ key, label, description, module, source?, items: [...] }]`, with
 * labels in the operator's language. Kinds: `jev_criteria` (items `{ key, label, text, default }`), `score_rubric`
 * (items `{ key, label, text, weight }`) and `classify_labels` (items `{ key, label }`; a set with `source` lists
 * things of this site, such as the post categories). Loaded once per kind; a failed request is retried on the next call.
 */
export const fetchWorkflowPresets = (kind) => {
    if (!presetRequests[kind]) {
        presetRequests[kind] = ajax
            .get('workflows/presets', { params: { kind }, silent: true })
            .then((res) => (Array.isArray(res?.data?.data) ? res.data.data : []).filter((row) => row?.key))
            .catch((error) => {
                delete presetRequests[kind]
                throw error
            })
    }
    return presetRequests[kind]
}

let permissionOptionsRequest = null

/**
 * Permissions a step may name (who reviews, who is told): `[{ key, label, module, module_label }]`. Loaded once per
 * page; a failed request is retried on the next call.
 */
export const fetchPermissionOptions = () => {
    if (!permissionOptionsRequest) {
        permissionOptionsRequest = ajax
            .get('workflows/permission-options', { silent: true })
            .then((res) => (Array.isArray(res?.data?.data) ? res.data.data : []).filter((row) => row?.key))
            .catch((error) => {
                permissionOptionsRequest = null
                throw error
            })
    }
    return permissionOptionsRequest
}

/**
 * Where "auto-publish when JEV is sure" stands for one review step: `{ available, mode, min_confidence, source,
 * decided, required, agreed, disagreed, agreement_rate, minimum_agreement, approved_after_edit, excluded, ready,
 * paused, estimate: { "0.6": n, "0.8": n, "0.9": n, of: n }, last_30_days: { auto, human, withdrawn } }`.
 * Silent: a step the server does not know yet (never saved) simply has no such section.
 */
export const fetchAutoApproval = async (projectUuid, stepCode) => {
    const res = await ajax.get(`workflows/${encodeURIComponent(projectUuid)}/steps/${encodeURIComponent(stepCode)}/auto-approval`, { silent: true })
    const data = res?.data?.data
    return data && typeof data === 'object' && !Array.isArray(data) ? data : { available: false }
}

/**
 * Managed e-mail templates a workflow `email_send` step may send (group `workflow`):
 * `[{ key_name, mail_class, name, languages: [{ id, language_id, code, name, mail_class }], variables: [{ key,
 * description, sample, declared, builtin }] }]`. Silent: the step form words a failure itself.
 */
export const fetchEmailTemplateCatalog = async () => {
    const res = await ajax.get('email-template/catalog', { params: { group: 'workflow' }, silent: true })
    return (Array.isArray(res?.data?.data) ? res.data.data : []).filter((row) => row?.key_name)
}
