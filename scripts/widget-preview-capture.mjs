#!/usr/bin/env node
/**
 * Capture a widget design preview to PNG for the hub bundle (`cms:widget-bundle-build`).
 *
 * Usage: node scripts/widget-preview-capture.mjs --html <file> --out <png> [--width 1200]
 *        node scripts/widget-preview-capture.mjs --url <http(s) address> [--locale vi] --out <png|webp> [--width 1440]
 *
 * URL mode (website template screenshots, `cms:site-template-screenshot`) opens a page of a running site instead of a
 * local file; its default width is 1440. --locale sets the site's plain `locale` cookie (the language of the page). An --out ending in .webp is written as WebP (converted in the browser).
 *
 * Playwright comes from the base-admin checkout next to ispa-cms (`../base-admin/node_modules`), or from the
 * directory named by ISPA_PLAYWRIGHT_FROM. The page is opened from the local file with network requests outside
 * file:, data: and http(s) images/styles/fonts left as they are; the screenshot is the full page at the given width.
 * Exit 3: Playwright or its Chromium cannot be loaded. Exit 4: a stylesheet or the Tailwind browser build did not load.
 * Exit 5: the page captures as one flat colour. Exit 6: the WebP conversion failed. No image in any of these cases.
 */
import { createRequire } from 'node:module'
import { existsSync, writeFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath, pathToFileURL } from 'node:url'

const args = process.argv.slice(2)
const option = (name, fallback = null) => {
    const index = args.indexOf(`--${name}`)
    return index >= 0 && args[index + 1] !== undefined ? args[index + 1] : fallback
}

const html = option('html')
const url = option('url')
const locale = option('locale')
const out = option('out')
const width = Number.parseInt(option('width', url ? '1440' : '1200'), 10)
if ((!html && !url) || (html && url) || !out || !Number.isInteger(width) || width < 200 || width > 4000
    || (url && !/^https?:\/\//.test(url)) || (locale && (!url || !/^[a-z]{2,3}(?:[_-][A-Za-z]{2,4})?$/.test(locale)))) {
    console.error('Usage: node scripts/widget-preview-capture.mjs (--html <file> | --url <http(s) address>) --out <png|webp> [--width 1200]')
    process.exit(2)
}
if (html && !existsSync(html)) {
    console.error(`HTML file not found: ${html}`)
    process.exit(2)
}

const here = dirname(fileURLToPath(import.meta.url))
const from = process.env.ISPA_PLAYWRIGHT_FROM || resolve(here, '../../base-admin')
let chromium
try {
    ;({ chromium } = createRequire(resolve(from, 'package.json'))('@playwright/test'))
} catch (error) {
    console.error(`Playwright not found under ${from}/node_modules (run pnpm install in base-admin): ${error.message}`)
    process.exit(3)
}

let browser
try {
    browser = await chromium.launch()
} catch (error) {
    console.error(`Playwright could not start Chromium (run pnpm exec playwright install chromium in ${from}): ${error.message}`)
    process.exit(3)
}
const webp = out.toLowerCase().endsWith('.webp')
try {
    const page = await browser.newPage({ viewport: { width, height: 800 }, deviceScaleFactor: 1 })
    // A stylesheet (the theme CSS) or the Tailwind browser build that fails to load would capture an unstyled page.
    const cssFailures = []
    const isCss = (request) => request.resourceType() === 'stylesheet' || request.url().includes('@tailwindcss/browser')
    page.on('requestfailed', (request) => {
        if (isCss(request)) cssFailures.push(`${request.url()} (${request.failure()?.errorText ?? 'failed'})`)
    })
    page.on('response', (response) => {
        if (response.status() >= 400 && isCss(response.request())) cssFailures.push(`${response.url()} (HTTP ${response.status()})`)
    })
    if (locale) await page.context().addCookies([{ name: 'locale', value: locale, url }])
    await page.goto(url ?? pathToFileURL(resolve(html)).href, { waitUntil: 'networkidle', timeout: 60000 })
    if (cssFailures.length > 0) {
        console.error(`Styles did not load: ${cssFailures.join(', ')}`)
        process.exitCode = 4
    } else {
        // A page of one flat colour is a blank image: fail instead of shipping it.
        const png = await page.screenshot({ fullPage: true, type: 'png' })
        const { blank, converted } = await page.evaluate(async ({ base64, toWebp }) => {
            const image = new Image()
            image.src = `data:image/png;base64,${base64}`
            await image.decode()
            const canvas = document.createElement('canvas')
            canvas.width = image.width
            canvas.height = image.height
            const context = canvas.getContext('2d')
            context.drawImage(image, 0, 0)
            const pixels = context.getImageData(0, 0, canvas.width, canvas.height).data
            for (let i = 4; i < pixels.length; i += 4) {
                if (Math.abs(pixels[i] - pixels[0]) > 8 || Math.abs(pixels[i + 1] - pixels[1]) > 8 || Math.abs(pixels[i + 2] - pixels[2]) > 8) {
                    // The same canvas gives the WebP, so a full page is decoded once.
                    const data = toWebp ? canvas.toDataURL('image/webp', 0.85) : null
                    return { blank: false, converted: data && data.startsWith('data:image/webp;base64,') ? data.slice(23) : null }
                }
            }
            return { blank: true, converted: null }
        }, { base64: png.toString('base64'), toWebp: webp })
        if (blank) {
            console.error('The page captures as one flat colour (blank render); no preview written.')
            process.exitCode = 5
        } else if (webp && !converted) {
            console.error('The browser could not encode the capture as WebP; no screenshot written.')
            process.exitCode = 6
        } else {
            writeFileSync(resolve(out), webp ? Buffer.from(converted, 'base64') : png)
        }
    }
} finally {
    await browser.close()
}
