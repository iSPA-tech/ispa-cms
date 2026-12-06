/**
 * Which sidebar rows a person sees. The sidebar (App.vue) and the header search (utils/shellSearch.js) both read these,
 * so a page is offered by the search exactly when the sidebar draws a link to it.
 */
import { rule } from '@/mixins'

/**
 * A row can hide itself: `hidden` is a boolean or a function returning one (read on every call, so a function that
 * reads a ref follows that ref).
 *
 * @param {object} item Navigation entry.
 * @returns {boolean}
 */
export const navHidden = (item) => (typeof item?.hidden === 'function' ? !!item.hidden() : !!item?.hidden)

/**
 * A module may grey a row out until its prerequisite exists: `disabled` is a translation key (the reason) or a function
 * returning one.
 *
 * @param {object} item Navigation entry.
 * @returns {string} The reason key, or '' when the row is usable.
 */
export const navDisabled = (item) => {
    const value = typeof item?.disabled === 'function' ? item.disabled() : item?.disabled
    return typeof value === 'string' ? value : ''
}

/**
 * A row is drawn when its permission passes and it is not hidden; dividers and headings are not rows.
 *
 * @param {object} item Navigation entry.
 * @returns {boolean}
 */
export const navRowShown = (item) => !!item && !item.divider && !item.heading && rule(item.rule) && !navHidden(item)

/**
 * Every link the sidebar draws for this person, flat: the top-level entries, their children and the third level, each
 * under the same check the sidebar template uses for that level. Rows without a route name and greyed-out rows (not
 * links) are left out; a route listed twice is kept once.
 *
 * @param {object[]} items Top-level navigation, already limited to active modules and the Webmaster flag (App.vue `mainNav`).
 * @returns {{name: string, text: string[], icon: string, parent: string[]}[]} `text` and `parent` are translation keys.
 */
export const visibleNavLinks = (items = []) => {
    const links = []
    const seen = new Set()
    const keys = (text) => (Array.isArray(text) ? text : [text]).filter((key) => typeof key === 'string' && key !== '')
    const add = (item, top) => {
        if (typeof item?.name !== 'string' || item.name === '' || seen.has(item.name)) return
        seen.add(item.name)
        links.push({
            name: item.name,
            text: keys(item.text),
            icon: (top || item).icon || '',
            parent: top ? keys(top.text) : [],
        })
    }
    for (const nav of items || []) {
        if (!nav || !rule(nav.rule) || navHidden(nav)) continue
        add(nav, null)
        for (const child of nav.children || []) {
            if (!navRowShown(child)) continue
            if (!navDisabled(child)) add(child, nav)
            for (const sub of child.children || []) {
                if (sub && rule(sub.rule)) add(sub, nav)
            }
        }
    }
    return links
}
