/**
 * Vite config for the CSS of ONE website template package.
 *
 * Run by App\Support\SiteTemplates\TemplateCssBuilder through Cms\Core\...\FrontendBuilder::run() in the ispa-cms root
 * with a cleaned environment:
 * - ISPA_TEMPLATE_DIR     absolute template folder, `<...>/site-templates/<Name>` (required);
 * - ISPA_MODULE_OUT_DIR   absolute, fresh output folder (required);
 * - ISPA_MODULE_CACHE_DIR Vite cache folder.
 *
 * The folder that holds `site-templates` is the Vite root, so the manifest keys are
 * `site-templates/<Name>/theme/dev/theme.css` and `.../designs.css`. Both entries are written by the builder.
 * No source map and no `.env` value reaches the output.
 */

import { existsSync, realpathSync } from 'node:fs'
import { dirname, isAbsolute, join, relative, resolve } from 'node:path'
import { defineConfig } from 'vite'
import tailwindcss from '@tailwindcss/vite'

const ENTRIES = ['theme/dev/theme.css', 'theme/dev/designs.css']

function requiredEnv(name) {
    const value = String(process.env[name] ?? '').trim()

    if (value === '') {
        throw new Error(`vite.theme.config.mjs: ${name} is required.`)
    }

    return value
}

export default defineConfig(() => {
    const outDir = requiredEnv('ISPA_MODULE_OUT_DIR')
    const templateEnv = requiredEnv('ISPA_TEMPLATE_DIR')

    if (!isAbsolute(outDir) || !isAbsolute(templateEnv)) {
        throw new Error('vite.theme.config.mjs: ISPA_MODULE_OUT_DIR and ISPA_TEMPLATE_DIR must be absolute.')
    }

    // Real path: a symlinked folder (macOS /var -> /private/var) would turn manifest keys into ../ paths.
    const templateDir = realpathSync(resolve(templateEnv))
    const root = dirname(dirname(templateDir))
    const cacheDir = String(process.env.ISPA_MODULE_CACHE_DIR ?? '').trim() || join(dirname(outDir), 'vite-cache')
    const input = ENTRIES.map((entry) => join(templateDir, entry))

    for (const file of input) {
        if (!existsSync(file)) {
            throw new Error(`vite.theme.config.mjs: ${relative(root, file)} does not exist.`)
        }
    }

    return {
        root,
        base: './',
        publicDir: false,
        envDir: false,
        cacheDir,
        logLevel: 'warn',
        clearScreen: false,
        build: {
            outDir,
            emptyOutDir: true,
            manifest: 'manifest.json',
            sourcemap: false,
            copyPublicDir: false,
            assetsInlineLimit: 0,
            rollupOptions: { input },
        },
        plugins: [tailwindcss()],
    }
})
