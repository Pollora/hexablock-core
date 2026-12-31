// @ts-check
'use strict';

/*
 * The real-browser test of the editor runtime: `npm run test:browser`, after `npm ci` and `npx playwright install chromium`.
 * Chromium only, the engine of most editors; the page is a static file, so no server runs.
 */
const { defineConfig, devices } = require('@playwright/test');

module.exports = defineConfig({
    testDir: __dirname,
    testMatch: '*.spec.js',
    outputDir: '../../.playwright/results',
    forbidOnly: !!process.env.CI,
    retries: 0,
    reporter: process.env.CI ? [['list'], ['github']] : 'list',
    use: {
        trace: 'off',
    },
    projects: [
        { name: 'chromium', use: { ...devices['Desktop Chrome'] } },
    ],
});
