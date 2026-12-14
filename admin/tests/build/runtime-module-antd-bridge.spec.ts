import { rmSync } from 'node:fs'
import path from 'node:path'
import { build, loadConfigFromFile } from 'vite'
import { afterAll, describe, expect, it } from 'vitest'

/**
 * Compat bridge guard. A deployed site builds the modules it installed from the hub from `runtime/admin-workspace`, and
 * versions published before wave A5 still use Ant Design tags and `import ... from 'ant-design-vue'`. This builds a page of
 * that kind, placed under a runtime-modules-shaped path, with the plugins and aliases of the real `vite.config.js`. It
 * fails when ant-design-vue, its resolver or the icons package is removed while such a module can still be installed.
 * Remove it together with the bridge (see the comment on `resolvers` in vite.config.js).
 */
describe('hub module versions that still use Ant Design Vue', () => {
    // unplugin-vue-components writes its declaration file next to the build root.
    afterAll(() => rmSync(path.resolve(__dirname, '../fixtures/runtime-modules/.versions/Legacy-2026.11.01/components.d.ts'), { force: true }))

    it('build with the admin vite config', async () => {
        const root = path.resolve(__dirname, '../fixtures/runtime-modules/.versions/Legacy-2026.11.01')
        const loaded = await loadConfigFromFile({ command: 'build', mode: 'test' }, path.resolve(__dirname, '../../vite.config.js'))
        expect(loaded, 'vite.config.js loads').not.toBeNull()
        const config = loaded!.config

        const result = await build({
            configFile: false,
            root,
            logLevel: 'silent',
            plugins: config.plugins,
            resolve: config.resolve,
            build: {
                write: false,
                minify: false,
                lib: { entry: path.join(root, 'admin/pages/legacy-antd.vue'), formats: ['es'], fileName: 'legacy' },
                rollupOptions: { external: ['vue'] },
            },
        })

        const outputs = (Array.isArray(result) ? result : [result]).flatMap((r) => ('output' in r ? r.output : []))
        const code = outputs.map((o) => ('code' in o ? o.code : '')).join('\n')
        // The explicit import resolved (the package is installed), and the resolver turned `<a-button>` into an import.
        expect(code).toContain('ant-design-vue')
        expect(code).toMatch(/ant-design-vue\/es\/button/)
        expect(code).toContain('Legacy')
    }, 120_000)
})
