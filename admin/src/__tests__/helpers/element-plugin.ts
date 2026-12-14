import { IspaElement } from '@ispa-tech/element-vue'
import type { App } from 'vue'

/**
 * iSPA Element as src/main.js installs it, for specs that mount with the real components:
 *
 *   global: { plugins: [AdminElement] }
 */
export const AdminElement = {
    install(app: App) {
        app.use(IspaElement)
    },
}
