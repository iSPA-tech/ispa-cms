/**
 * Client hooks for resource actions. A schema action may name a hook (`after: 'hookName'`); a module registers the
 * implementation here and the generic screens run it once after the server accepted the action.
 */
import { h } from 'vue'
import { message, Modal } from '@ispa-tech/element-vue'

/** @type {Map<string, (context: object) => (void|Promise<void>)>} */
const hooks = new Map()

/**
 * Register a hook under a name; a later registration with the same name replaces the earlier one.
 *
 * @param {string} name Hook name used in the schema `after` key.
 * @param {(context: object) => (void|Promise<void>)} fn Hook implementation.
 * @returns {void}
 */
export function registerActionHook(name, fn) {
    if (typeof name !== 'string' || name === '' || typeof fn !== 'function') {
        throw new TypeError('registerActionHook expects a non-empty name and a function.')
    }
    hooks.set(name, fn)
}

/**
 * Remove a registered hook.
 *
 * @param {string} name Hook name.
 * @returns {boolean} True when a hook was removed.
 */
export function unregisterActionHook(name) {
    return hooks.delete(name)
}

/**
 * Run a hook after a successful action. Never throws: an unknown name only warns in development, and a hook
 * error is shown as a message without undoing the server change.
 *
 * @param {string|undefined|null} name Hook name; empty means no hook.
 * @param {object} context Data passed to the hook (action, record or uuids, response).
 * @returns {Promise<boolean>} True when a hook ran without error.
 */
export async function runActionHook(name, context = {}) {
    if (!name) return false
    const fn = hooks.get(name)
    if (!fn) {
        if (import.meta.env.DEV) console.warn(`[resource] Unknown action hook "${name}".`)
        return false
    }
    try {
        await fn(context)
        return true
    } catch (error) {
        message.error(error?.message || String(name))
        return false
    }
}

/**
 * Message the server sent with a failed response (for example a 409 "has children" guard), or an empty string.
 *
 * @param {unknown} error Request error.
 * @returns {string}
 */
export function serverMessage(error) {
    const text = error?.response?.data?.message
    return typeof text === 'string' ? text.trim() : ''
}

/** `error_code` of the answer a site rule (a workflow that checks an action before it is saved) gives when it refuses. */
export const RULE_REFUSED = 'WORKFLOW_ACTION_REFUSED'

/**
 * The refusal of a site rule carried by a failed request, or null when the request failed for another reason.
 * `message` is the text the rule's author wrote for staff, `rule` the rule's name and `unavailable` is true when the
 * rule could not be checked (the action was stopped to be safe) rather than refused on purpose.
 *
 * @param {unknown} error Request error.
 * @returns {{message: string, rule: string, unavailable: boolean}|null}
 */
export function ruleRefusal(error) {
    const body = error?.response?.data
    if (error?.response?.status !== 422 || body?.error_code !== RULE_REFUSED) return null
    const rule = body?.data?.workflow?.name
    return { message: serverMessage(error), rule: typeof rule === 'string' ? rule.trim() : '', unavailable: body?.data?.reason === 'check_unavailable' }
}

/**
 * Heading and closing line of a rule refusal, in the operator's language.
 *
 * @param {{rule: string, unavailable: boolean}} refusal Refusal from `ruleRefusal`.
 * @param {(key: string, params?: object) => string} t Translator.
 * @returns {{title: string, by: string}}
 */
export function ruleRefusalText(refusal, t) {
    return {
        title: t(refusal.unavailable ? 'text.resource.rule_unavailable_title' : 'text.resource.rule_refused_title'),
        by: refusal.rule ? t('text.resource.rule_refused_by', { rule: refusal.rule }) : '',
    }
}

/**
 * Tell the operator why an action on a list, a board or a record failed. A site rule's refusal opens a notice that
 * stays until it is read (it names the rule and shows its author's text); any other failure shows the server message
 * or the generic failure text as a short message.
 *
 * @param {unknown} error Request error.
 * @param {(key: string, params?: object) => string} t Translator.
 * @param {string} [fallbackKey] Translation key of the generic failure text.
 * @returns {void}
 */
export function reportActionFailure(error, t, fallbackKey = 'text.resource.save_failed') {
    const refusal = ruleRefusal(error)
    if (!refusal) {
        message.error(serverMessage(error) || t(fallbackKey))
        return
    }
    const { title, by } = ruleRefusalText(refusal, t)
    Modal.warning({
        title,
        content: h('div', { class: 'space-y-2', 'data-test': 'rule-refusal' }, [
            h('p', { class: 'break-words text-sm' }, refusal.message),
            ...(by ? [h('p', { class: 'break-words text-xs' }, by)] : []),
            h('p', { class: 'break-words text-xs' }, t('text.resource.rule_refused_nothing_changed')),
        ]),
        okText: t('text.resource.rule_refused_ok'),
    })
}
