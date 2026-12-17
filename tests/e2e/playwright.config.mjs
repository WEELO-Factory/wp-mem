import { defineConfig } from '@playwright/test';

export default defineConfig({
    testDir: '.',
    testMatch: '**/*.spec.mjs',
    globalSetup: './setup.mjs',
    workers: process.env.CI ? 2 : 4,
    fullyParallel: true,
    forbidOnly: true,
    timeout: 45_000,
    expect: { timeout: 8_000 },
    use: {
        browserName: 'chromium',
        actionTimeout: 10_000,
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
        viewport: { width: 1440, height: 1000 },
        timezoneId: 'UTC',
    },
});
