// Anmelden / falsches Passwort / Abmelden über die echte Oberfläche.
const { test } = require('@playwright/test');
const L = require('./_live');

test.describe('live: anmelden & abmelden', () => {
  test('Login führt zum Dashboard', async ({ page }, testInfo) => {
    const errors = L.collectErrors(page);
    await L.login(page, L.creds());
    await L.expectNoServerError(page, 'dashboard nach login');
    await L.shot(page, testInfo, 'dashboard-nach-login');
    L.expect(errors, 'Browser-Fehler').toEqual([]);
  });

  test('Falsches Passwort wird abgelehnt', async ({ page }, testInfo) => {
    const { email } = L.creds();
    await page.goto('index.php', { waitUntil: 'domcontentloaded' });
    await page.fill('#email', email);
    await page.fill('#password', 'falsch-' + Date.now());
    await Promise.all([page.waitForLoadState('domcontentloaded'), page.click('form#login button[name=login]')]);
    await L.expect(page.locator('form#login'), 'bleibt auf der Login-Seite').toBeVisible();
    await page.goto('zhl-bookings.php', { waitUntil: 'domcontentloaded' });
    await L.expect(page.locator('form#login'), 'keine Session entstanden').toBeVisible();
    await L.shot(page, testInfo, 'login-abgelehnt');
  });

  test('Abmelden beendet die Session', async ({ page }, testInfo) => {
    await L.login(page, L.creds());
    await L.logout(page);
    await page.goto('zhl-bookings.php', { waitUntil: 'domcontentloaded' });
    await L.expect(page.locator('form#login'), 'nach Logout wieder Login').toBeVisible();
    await L.shot(page, testInfo, 'nach-logout');
  });
});
