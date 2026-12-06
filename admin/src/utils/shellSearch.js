/**
 * Matching behind the header search box (components/shell-search.vue): pages from the sidebar and settings pages from
 * the settings registry. Pure: the caller passes the links and groups the person may open, and the translate function.
 */
import { filterSettingGroups, normalizeSearchText } from '@/config/setting-registry'

/** Most suggestions shown per section. */
export const SHELL_SEARCH_LIMIT = 6

/** Route of the Settings home, which lists every match of a settings search (`?q=`). */
export const SETTING_HUB_ROUTE = 'setting-hub'

/**
 * How well a title answers the query: 0 it starts with the typed text, 1 it holds every word, 2 the match came from
 * the description, the keywords or the group name.
 */
const titleRank = (title, phrase, words) => {
    const text = normalizeSearchText(title)
    if (text.startsWith(phrase)) return 0
    return words.every((word) => text.includes(word)) ? 1 : 2
}

/** Stable sort by title rank, then cut to the limit. */
const best = (items, phrase, words, limit) =>
    items
        .map((item, index) => ({ item, index, rank: titleRank(item.title, phrase, words) }))
        .sort((a, b) => a.rank - b.rank || a.index - b.index)
        .slice(0, limit)
        .map(({ item }) => item)

/**
 * Suggestions for what the person typed.
 *
 * Pages match on their sidebar label or the label of their sidebar group; settings match the way the Settings home
 * does (title, description, keywords, group name). Both ignore case and Vietnamese tone marks, and need every word.
 * A settings page that is also a sidebar row is listed once, under settings.
 *
 * `enter` is where Enter goes while no suggestion is highlighted: the Settings home with the words (`?q=`) when a
 * setting matches and the person may open the home, otherwise the first suggestion, otherwise nowhere (null).
 *
 * @param {object} input
 * @param {string} input.query What the person typed.
 * @param {{name: string, text: string[], icon: string, parent: string[]}[]} [input.navLinks] Sidebar links (`visibleNavLinks`).
 * @param {object[]} [input.settingGroups] Settings groups (`visibleSettingGroups`).
 * @param {(key: string) => string} [input.t] Translate function.
 * @param {number} [input.limit] Most suggestions per section.
 * @returns {{query: string, pages: object[], settings: object[], options: object[], hub: boolean, enter: object|null}}
 */
export const searchShell = ({ query, navLinks = [], settingGroups = [], t = (key) => key, limit = SHELL_SEARCH_LIMIT }) => {
    const text = String(query ?? '').trim()
    const phrase = normalizeSearchText(text)
    const words = phrase.split(' ').filter(Boolean)
    // The Settings home is offered only to people whose sidebar links to it.
    const hub = navLinks.some((link) => link.name === SETTING_HUB_ROUTE)
    if (words.length === 0) return { query: text, pages: [], settings: [], options: [], hub, enter: null }

    const settingMatches = filterSettingGroups(settingGroups, text, t).flatMap((group) =>
        group.entries.map((entry) => ({
            kind: 'setting',
            name: entry.name,
            title: t(entry.text),
            desc: entry.desc ? t(entry.desc) : '',
            icon: group.icon || 'cog-sync',
        }))
    )
    const settingNames = new Set(settingMatches.map((item) => item.name))

    const pageMatches = navLinks
        .filter((link) => !settingNames.has(link.name))
        .map((link) => ({
            kind: 'page',
            name: link.name,
            title: link.text.map((key) => t(key)).join(' '),
            desc: link.parent.map((key) => t(key)).join(' '),
            icon: link.icon || 'arrow-right-bottom',
        }))
        .filter((item) => {
            const haystack = normalizeSearchText(`${item.title} ${item.desc}`)
            return words.every((word) => haystack.includes(word))
        })

    const withTarget = (item, index) => ({ ...item, id: `${item.kind}-${index}`, to: { name: item.name } })
    const pages = best(pageMatches, phrase, words, limit).map(withTarget)
    const settings = best(settingMatches, phrase, words, limit).map(withTarget)
    const options = [...pages, ...settings]

    let enter = null
    if (settings.length > 0 && hub) enter = { name: SETTING_HUB_ROUTE, query: { q: text } }
    else if (options.length > 0) enter = options[0].to

    return { query: text, pages, settings, options, hub, enter }
}
