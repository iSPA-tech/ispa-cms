import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { mkdirSync, mkdtempSync, realpathSync, rmSync, symlinkSync, unlinkSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import { build, type Plugin } from 'vite'
import { shadowedRuntimeModules } from '../../../vite.config.js'

/**
 * A deployed release holds `runtime-modules`, a link to every module copy installed from the hub, also copies that
 * are older than the module the release ships. admin-modules.js never uses such a copy, but its globs still compiled
 * it: an old Content copy that imports ant-design-vue stopped the admin build of a site.
 */
let site = ''

const write = (path: string, code: string) => {
    mkdirSync(dirname(join(site, path)), { recursive: true })
    writeFileSync(join(site, path), code)
}

/** A hub copy as the installer places it: `.versions/<Module>-<version>` behind a `<Module>` link. */
const installFromHub = (root: string, module: string, version: string, code: string) => {
    write(`${root}/.versions/${module}-${version}/admin/module.js`, code)
    symlinkSync(join('.versions', `${module}-${version}`), join(site, root, module))
}

const buildAdmin = async (plugins: Plugin[]) => {
    const result = await build({
        configFile: false,
        logLevel: 'silent',
        root: join(site, 'admin'),
        plugins,
        build: { write: false, minify: false, lib: { entry: 'src/config/entry.js', formats: ['es'] } },
    })
    const outputs = (Array.isArray(result) ? result : [result]) as Array<{ output: Array<{ code?: string }> }>
    return outputs.flatMap(({ output }) => output.map((chunk) => chunk.code ?? '')).join('\n')
}

beforeEach(() => {
    site = realpathSync(mkdtempSync(join(tmpdir(), 'admin-runtime-modules-')))
    write(
        'admin/src/config/entry.js',
        `export const release = import.meta.glob('../../../cms/*/admin/module.js', { eager: true })
export const runtime = import.meta.glob('../../../runtime-modules/*/admin/module.js', { eager: true })
export const storage = import.meta.glob('../../../storage/app/runtime-modules/*/admin/module.js', { eager: true })`
    )
    write('cms/Content/admin/module.js', "export const content = 'content from the release'")
    installFromHub(
        'runtime-modules',
        'Content',
        '2026.11.1',
        "import 'package-the-admin-dropped'\nexport const content = 'old content'"
    )
    installFromHub('runtime-modules', 'Product', '2026.12.02', "export const product = 'product from the hub'")
})

afterEach(() => rmSync(site, { recursive: true, force: true }))

describe('shadowedRuntimeModules', () => {
    it('leaves out a hub copy of a module the release ships, so its imports cannot stop the build', async () => {
        const code = await buildAdmin([shadowedRuntimeModules(join(site, 'admin'))])

        expect(code).toContain('content from the release')
        expect(code).not.toContain('old content')
        expect(code).not.toContain('package-the-admin-dropped')
    })

    it('keeps the hub copy of a module the release does not ship', async () => {
        installFromHub('storage/app/runtime-modules', 'Demo', '2026.12.01', "export const demo = 'demo from storage'")

        const code = await buildAdmin([shadowedRuntimeModules(join(site, 'admin'))])

        expect(code).toContain('product from the hub')
        expect(code).toContain('demo from storage')
    })

    it('still stops the build when a hub copy the admin really uses imports a missing package', async () => {
        installFromHub('runtime-modules', 'Ecommerce', '2026.11.01', "import 'package-the-admin-dropped'")

        await expect(buildAdmin([shadowedRuntimeModules(join(site, 'admin'))])).rejects.toThrow(
            /package-the-admin-dropped/
        )
    })

    it('builds the hub copy where it wins, so an old release copy cannot stop the build', async () => {
        // A core update never replaces cms/Content: the release copy stays old and the hub copy is the one PHP runs.
        write(
            'cms/Content/admin/module.js',
            "import 'package-the-admin-dropped'\nexport const content = 'old content of the release'"
        )
        unlinkSync(join(site, 'runtime-modules/Content'))
        installFromHub('runtime-modules', 'Content', '2026.12.21', "export const content = 'new content from the hub'")
        const admin = join(site, 'admin')

        await expect(buildAdmin([shadowedRuntimeModules(admin, [])])).rejects.toThrow(/package-the-admin-dropped/)
        const code = await buildAdmin([shadowedRuntimeModules(admin, ['Content'])])

        expect(code).toContain('new content from the hub')
        expect(code).toContain('product from the hub')
        expect(code).not.toContain('old content of the release')
        expect(code).not.toContain('package-the-admin-dropped')
    })

    it('keeps the release copy of a named module without a hub copy', async () => {
        unlinkSync(join(site, 'runtime-modules/Content'))

        const code = await buildAdmin([shadowedRuntimeModules(join(site, 'admin'), ['Content'])])

        expect(code).toContain('content from the release')
    })
})
