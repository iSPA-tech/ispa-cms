/**
 * The site is closed by an update: the API answers 503 with one of two codes before the framework starts
 * (ispa-cms `app/Support/Updates/UpdateGate.php`). This is the one place that state is kept; the ajax clients write
 * it and `components/site-update-screen.vue` shows it.
 */

import { reactive } from 'vue'

export const SITE_UPDATING = 'SITE_UPDATING'
export const SITE_UPDATE_HELD = 'SITE_UPDATE_HELD'

export const MODE_UPDATING = 'updating'
export const MODE_HELD = 'held'

/** `mode` is '' while the site is open. `reload`: load the admin again once the site is open. */
export const siteUpdate = reactive({ mode: '', reload: false })

/** The gate's code of a failed request, or '' when the failure is something else. */
export const siteUpdateCodeOf = (error) => {
    if (error?.response?.status !== 503) return ''
    const code = error.response.data?.error_code || error.response.data?.errorCode
    return code === SITE_UPDATING || code === SITE_UPDATE_HELD ? code : ''
}

/**
 * Note a refused request. True when the update gate refused it: the screen speaks for it, so neither the ajax client
 * nor a page that alerts the failure again (`iAlert` skips what is marked `reported`) raises a toast.
 */
export const noteSiteUpdate = (error) => {
    const code = siteUpdateCodeOf(error)
    if (!code) return false
    siteUpdate.mode = code === SITE_UPDATE_HELD ? MODE_HELD : MODE_UPDATING
    error.reported = true
    error.response.data.reported = true
    return true
}
