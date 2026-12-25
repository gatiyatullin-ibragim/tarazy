import { defineConfig } from '@playwright/test';

// Runs inside the pinned Playwright image on the Compose network (scripts/e2e.sh). The browser sees the app at
// http://localhost:8080 exactly as a developer does (forward.mjs relays it to Caddy), so origins, cookies and the
// Reverb origin check behave as in a real browser.
export default defineConfig({
    testDir: 'tests',
    timeout: 90_000,
    workers: 1,
    retries: 0,
    reporter: [['list']],
    use: {
        baseURL: 'http://localhost:8080',
        locale: 'ru-RU',
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
    },
    outputDir: 'results',
});
