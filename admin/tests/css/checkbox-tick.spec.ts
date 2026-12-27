import { readFileSync } from 'node:fs'
import { createRequire } from 'node:module'
import { resolve } from 'node:path'

// The compiler comes with `@tailwindcss/postcss`, the package the admin declares. A strict pnpm install does not put
// `@tailwindcss/node` itself within reach of this file, so it is resolved from there.
const postcssPlugin = createRequire(import.meta.url).resolve('@tailwindcss/postcss')
const { compile } = createRequire(postcssPlugin)('@tailwindcss/node')

// The iSPA Element checkbox draws its tick with an animation. `app.css` imports Tailwind as `important`,
// and an animation cannot override an `!important` declaration: a resting dash offset hides the tick.
describe('checkbox tick in the admin stylesheet', () => {
    it('never pins the tick path out of sight and keeps the draw animation', async () => {
        const base = resolve(__dirname, '../../src/css')
        const compiler = await compile(readFileSync(resolve(base, 'app.css'), 'utf8'), {
            base,
            onDependency: () => {},
        })
        const css = compiler.build([
            'expressive:animate-draw',
            'expressive:[stroke-dasharray:12]',
            'expressive:[stroke-dashoffset:12]',
        ])

        expect(css).toContain('stroke-dasharray: 12')
        expect(css).not.toContain('stroke-dashoffset: 12 !important')

        // The last `@keyframes draw` wins; without a start value of its own the tick would not be drawn.
        const keyframes = css.slice(css.lastIndexOf('@keyframes draw {'))
        expect(keyframes).toMatch(/^@keyframes draw \{\s*from \{\s*stroke-dashoffset: 12;/)
    })
})
