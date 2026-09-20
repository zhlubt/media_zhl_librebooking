// ZHL E2E — Playwright config. Zwei Projekte:
//   local : gegen die lokale php -S Instanz (historisch, tests/*.spec.js)
//   live  : gegen media.zhl-ubt.de (PROD) als regulärer Nutzer, tests/live/*.spec.js — siehe docs/zhl/SPEC-E2E-LIVE.md
const { defineConfig, devices } = require('@playwright/test');

module.exports = defineConfig({
  testDir: './tests',
  timeout: 30000,
  expect: { timeout: 7000 },
  // Sequentiell: php -S lokal ist single-threaded, und live darf es nie parallele Buchungen geben.
  fullyParallel: false,
  workers: 1,
  // Nie retries: ein Retry würde auf Live eine zweite echte Buchung riskieren.
  retries: 0,
  reporter: [['list'], ['html', { open: 'never' }]],
  use: {
    baseURL: process.env.ZHL_BASE_URL || 'http://127.0.0.1:8080/Web/',
    headless: true,
    screenshot: 'only-on-failure',
    trace: 'retain-on-failure',
    locale: 'de-DE',
    navigationTimeout: 20000,
    actionTimeout: 10000,
  },
  projects: [
    {
      name: 'local',
      testIgnore: /live\//,
      use: { ...devices['Desktop Chrome'] },
    },
    {
      name: 'live',
      testMatch: /live\/.*\.spec\.js/,
      timeout: 120000,
      use: {
        ...devices['Desktop Chrome'],
        baseURL: process.env.ZHL_LIVE_BASE_URL || 'https://media.zhl-ubt.de/Web/',
        timezoneId: 'Europe/Berlin',
        locale: 'de-DE',
        // Kein Trace/Video auf Live: das Passwort würde sonst im Trace landen.
        trace: 'off',
        video: 'off',
        screenshot: 'only-on-failure',
        navigationTimeout: 30000,
        actionTimeout: 15000,
      },
    },
  ],
});
