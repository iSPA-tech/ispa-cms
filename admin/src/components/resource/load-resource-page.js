/**
 * Route helper for schema-driven pages. Route configs take `load: () => Promise<Component>` (see `src/config/route.js`
 * and `cms/<Module>/admin/page-loaders.js`), so `resourcePage()` returns exactly that shape and the page code
 * stays lazy-loaded:
 *
 *     load: resourcePage({ resource: 'helpdesk/organizations', title: 'nav.a.helpdesk-organizations' })
 *
 * The loader carries the resource key (`load.resource`); the route builders (`src/config/route.js`,
 * `src/config/admin-modules.js`) put it in `meta.resource`, which `resourceScreen()` reads.
 */
import { defineComponent, h } from 'vue'

/**
 * Build a route `load` function that resolves to a ResourcePage bound to the given props.
 *
 * @param {{ resource: string, title?: string, subtitle?: string, detailRoute?: string }} options Resource path `<module>/<resource>`, title, optional subtitle (keys or text) and optional route name of a profile page that replaces the detail drawer.
 * @returns {() => Promise<object>} Loader resolving to a component.
 */
export const resourcePage = ({ resource, title = '', subtitle = '', detailRoute = '' }) => {
    const load = () =>
        import('./resource-page.vue').then(({ default: ResourcePage }) =>
            defineComponent({
                name: 'ResourcePageRoute',
                render: () => h(ResourcePage, { resource, title, subtitle, detailRoute }),
            }),
        )
    // The route builders copy this into `meta.resource`, so another screen can link to a record of the resource.
    load.resource = resource
    return load
}

/**
 * The admin screen that shows a resource, for a link to one of its records from elsewhere (an approval names the
 * record its workflow run was started on). Null when this admin has no such screen.
 *
 * @param {import('vue-router').Router} router Vue router.
 * @param {string} resource Resource key `<module>/<resource>`.
 * @returns {{ name: string, title: string }|null} Route name and title key of the screen.
 */
export function resourceScreen(router, resource) {
    if (!resource || typeof router?.getRoutes !== 'function') return null
    const route = router.getRoutes().find((candidate) => candidate.name && candidate.meta?.resource === resource)
    return route ? { name: String(route.name), title: String(route.meta?.title || '') } : null
}

/** Link to one record of a resource screen (its detail drawer), or null when there is no screen or no record. */
export function recordRoute(router, resource, uuid) {
    const screen = uuid ? resourceScreen(router, resource) : null
    return screen ? { name: screen.name, query: { record: uuid } } : null
}
