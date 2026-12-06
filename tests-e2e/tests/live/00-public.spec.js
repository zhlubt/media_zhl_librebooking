// Öffentliche Seiten ohne Login + Schutz der Nutzerseiten.
const { test } = require('@playwright/test');
const L = require('./_live');

test.describe('live: öffentlich', () => {
  test('Katalog zhl-start.php lädt fehlerfrei', async ({ page }, testInfo) => {
    const errors = L.collectErrors(page);
    await L.open(page, testInfo, 'zhl-start.php', 'zhl-start');
    await L.expect(page.locator('body')).toContainText(/Medien|ZHL/);
    L.expect(errors, 'Browser-Fehler').toEqual([]);
  });

  test('Login-Seite zeigt das Formular', async ({ page }, testInfo) => {
    await L.open(page, testInfo, 'index.php', 'login');
    await L.expect(page.locator('form#login #email')).toBeVisible();
    await L.expect(page.locator('form#login #password')).toBeVisible();
  });

  test('Nutzerseiten ohne Login landen auf dem Login', async ({ page }, testInfo) => {
    for (const p of ['zhl-dashboard.php', 'zhl-bookings.php', 'zhl-account.php', 'zhl-assistant.php']) {
      await page.goto(p, { waitUntil: 'domcontentloaded' });
      await L.expect(page.locator('form#login'), `${p} ohne Session`).toBeVisible();
    }
    await L.shot(page, testInfo, 'redirect-to-login');
  });
});
