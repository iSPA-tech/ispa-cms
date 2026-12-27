import { defineConfig } from '@playwright/test'

// Visual regression of the admin with a mocked API (tests/e2e/element-visual). No login setup and no web server:
// start the dev server first, then run
//   npx vite --port 8094 --host 127.0.0.1 --strictPort
//   rtk pnpm exec playwright test --config playwright.element-visual.config.ts
process.env.ELEMENT_VISUAL = '1'

export default defineConfig({
    testDir: 'tests/e2e/element-visual',
    outputDir: 'test-results/element-visual',
    timeout: 90 * 1000,
    expect: { timeout: 20000 },
    fullyParallel: true,
    workers: 3,
    retries: 0,
    reporter: [['list']],
    use: {
        baseURL: process.env.ELEMENT_VISUAL_BASE_URL || 'http://127.0.0.1:8094',
        viewport: { width: 1440, height: 900 },
        locale: 'vi-VN',
        timezoneId: 'Asia/Ho_Chi_Minh',
        contextOptions: { reducedMotion: 'reduce' },
    },
})
