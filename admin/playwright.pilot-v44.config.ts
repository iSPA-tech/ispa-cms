import { defineConfig } from '@playwright/test'

// iSPA Element consumer checks (first written for the v4.4 pilot): real admin screens with a mocked API, the same checks on every element version.
//   PILOT_STAGE=A PILOT_BASE_URL=http://127.0.0.1:8355 pnpm exec playwright test --config playwright.pilot-v44.config.ts
process.env.ELEMENT_VISUAL = '1'

export default defineConfig({
    testDir: 'tests/pilot-v44',
    // With PILOT_BACKEND the checks that save on a real scratch server run instead of the mocked ones (backend.be.ts).
    testMatch: process.env.PILOT_BACKEND ? '*.be.ts' : '*.pw.ts',
    outputDir: 'test-results/pilot-v44',
    timeout: 90 * 1000,
    expect: { timeout: 5000 },
    fullyParallel: true,
    workers: 2,
    retries: 0,
    reporter: [['list']],
    use: {
        baseURL: process.env.PILOT_BASE_URL || 'http://127.0.0.1:8355',
        actionTimeout: 8000,
        viewport: { width: 1440, height: 1000 },
        locale: 'vi-VN',
        timezoneId: 'Asia/Ho_Chi_Minh',
    },
})
