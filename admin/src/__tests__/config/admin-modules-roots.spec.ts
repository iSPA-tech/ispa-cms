import { describe, expect, it } from 'vitest'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'

/**
 * Module admin discovery roots (admin-modules.js). A site that is not a deployed release (an open-source install,
 * demo.ispa.tech) builds the admin with `cms:build --admin` straight from `admin/`, so the modules installed from the
 * hub (`runtime-modules/<Module>`, or `storage/app/runtime-modules` when the site has no runtime-modules folder) only
 * reach the admin through these globs (2026-11-29: their screens were missing). The release copy of a module keeps
 * precedence over a runtime copy of the same name, as in the deploy's admin-rebuild.sh, so every `cms/` root comes
 * first. Globs are static, so the roots are read from the source.
 */
const source = readFileSync(resolve(__dirname, '../../config/admin-modules.js'), 'utf8')

const globs = Object.fromEntries(
    [...source.matchAll(/const (\w+) = import\.meta\.glob\('([^']+)'/g)].map(([, name, pattern]) => [name, pattern])
)

/** The glob patterns handed to collectOptionalAdminModules, in precedence order, without the site prefix. */
const roots = (() => {
    const list = source.match(/collectOptionalAdminModules\(\[([^\]]*)\]\)/)?.[1] ?? ''
    return list
        .split(',')
        .map((name) => name.trim())
        .filter(Boolean)
        .map((name) => (globs[name] ?? `unknown:${name}`).replace(/^(\.\.\/)+/, '').replace(/^ispa-cms\//, ''))
})()

const CMS = 'cms/*/admin/module.js'
const RUNTIME = 'runtime-modules/*/admin/module.js'
const STORAGE_RUNTIME = 'storage/app/runtime-modules/*/admin/module.js'

describe('admin module discovery roots', () => {
    it('reads only module admin folders of the release and the runtime module roots', () => {
        expect(roots.length).toBeGreaterThan(0)
        roots.forEach((root) => expect([CMS, RUNTIME, STORAGE_RUNTIME]).toContain(root))
    })

    it('discovers modules installed from the hub, in runtime-modules and in its storage fallback', () => {
        expect(roots).toContain(RUNTIME)
        expect(roots).toContain(STORAGE_RUNTIME)
    })

    it('lets the release copy of a module win over a runtime copy of the same name', () => {
        const lastCms = roots.lastIndexOf(CMS)
        const firstRuntime = roots.findIndex((root) => root !== CMS)
        expect(lastCms).toBeGreaterThanOrEqual(0)
        expect(firstRuntime).toBeGreaterThan(lastCms)
        expect(roots.indexOf(RUNTIME)).toBeLessThan(roots.indexOf(STORAGE_RUNTIME))
    })
})
