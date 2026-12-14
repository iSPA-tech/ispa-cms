import { readFileSync } from 'node:fs'
import path from 'node:path'
import { afterEach, describe, expect, it, vi } from 'vitest'

// Token values of the package, with every var() resolved the way a browser reports them.
const source = readFileSync(path.resolve(__dirname, '../../../node_modules/@ispa-tech/element-tokens/tokens.css'), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '')
const declarations = (block: string) => Object.fromEntries([...block.matchAll(/(--[\w-]+)\s*:\s*([^;{}]+);/g)].map((m) => [m[1], m[2].trim()]))
// The admin also imports admin.css, which holds the names of Tailwind's default theme (the font stacks among them).
const admin = readFileSync(path.resolve(__dirname, '../../../node_modules/@ispa-tech/element-tokens/admin.css'), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '')
const LIGHT: Record<string, string> = {
    ...declarations(source.slice(source.indexOf('@theme static'), source.indexOf('[data-motion="expressive"]'))),
    ...declarations(admin.slice(admin.indexOf('@theme static'), admin.indexOf('.dark'))),
}
const DARK: Record<string, string> = declarations(source.match(/\[data-theme="dark"\]\s*\{([\s\S]*?)\}/)![1])

const root = document.documentElement
const load = async () => {
    vi.resetModules()
    return import('@/config/antd-theme.js')
}

afterEach(() => {
    root.removeAttribute('style')
    root.classList.remove('dark')
    document.head.querySelectorAll('style[data-test-tokens]').forEach((el) => el.remove())
})

describe('antd theme from the design tokens', () => {
    it('reads the light and the dark values whatever theme the page is in, and leaves the class as it was', async () => {
        // jsdom applies a stylesheet but not var(): the values are written resolved.
        const resolve = (tokens: Record<string, string>, value: string): string => value.replace(/var\((--[\w-]+)\)/g, (_, name) => resolve(tokens, tokens[name] ?? ''))
        const block = (tokens: Record<string, string>, all: Record<string, string>) => Object.entries(tokens).map(([name, value]) => `${name}: ${resolve(all, value)};`).join('')
        const style = document.createElement('style')
        style.dataset.testTokens = ''
        style.textContent = `:root{${block(LIGHT, LIGHT)}} .dark{${block(DARK, { ...LIGHT, ...DARK })}}`
        document.head.append(style)

        for (const startDark of [false, true]) {
            root.classList.toggle('dark', startDark)
            const { antdTheme, antdDarkTokens, antdDarkComponents } = await load()
            expect(root.classList.contains('dark')).toBe(startDark)
            expect(antdTheme.token).toMatchObject({ colorPrimary: '#006f83', colorTextBase: '#0f172a', colorSuccessBg: '#dcfce7', borderRadius: 8 })
            expect(antdDarkTokens).toMatchObject({ colorBgBase: '#1e293b', colorTextBase: '#f1f5f9', colorLink: '#72d1e4', colorErrorBg: 'rgba(248, 113, 113, 0.14)' })
            expect(antdDarkComponents.Tabs.colorPrimary).toBe('#72d1e4')
        }
    })

    it('leaves Ant Design its defaults when no token stylesheet is loaded', async () => {
        const { antdTheme, antdDarkTokens, antdDarkComponents } = await load()
        expect(antdTheme).toEqual({ token: {} })
        expect(antdDarkTokens).toEqual({})
        expect(antdDarkComponents).toEqual({})
        expect(root.classList.contains('dark')).toBe(false)
    })
})
