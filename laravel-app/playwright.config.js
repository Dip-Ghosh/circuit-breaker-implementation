import { defineConfig, devices } from '@playwright/test';

/**
 * End-to-end tests for the storefront. They expect the app to be running
 * with the demo data seeded (see README: "Run the shop locally").
 *   E2E_BASE_URL=http://127.0.0.1:8000 npx playwright test
 */
export default defineConfig({
    testDir: './e2e',
    outputDir: './e2e/.results',
    timeout: 30_000,
    expect: { timeout: 7_000 },
    fullyParallel: false,
    workers: 1,
    retries: process.env.CI ? 1 : 0,
    reporter: [['list'], ['html', { outputFolder: 'e2e/.report', open: 'never' }]],
    use: {
        baseURL: process.env.E2E_BASE_URL || 'http://127.0.0.1:8000',
        locale: 'en-GB',
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
    },
    projects: [
        { name: 'desktop', use: { ...devices['Desktop Chrome'], viewport: { width: 1366, height: 860 } }, testIgnore: /mobile\.spec\.js/ },
        { name: 'mobile', use: { ...devices['Pixel 7'] }, testMatch: /mobile\.spec\.js/ },
    ],
});
