// Klick-Tour: alle Nutzerseiten eingeloggt öffnen (nur lesen, nie absenden).
const { test } = require('@playwright/test');
const L = require('./_live');

test.describe.configure({ mode: 'serial' });

test.describe('live: klick-tour', () => {
  let page; let errors;

  test.beforeAll(async ({ browser }) => {
    page = await browser.newPage();
    errors = L.collectErrors(page);
    await L.login(page, L.creds());
  });
  test.afterAll(async () => { await page?.close(); });

  test('Dashboard, Suche, Kategorie', async ({}, testInfo) => {
    await L.open(page, testInfo, 'zhl-dashboard.php', 'dashboard');
    await L.open(page, testInfo, 'zhl-dashboard.php?q=kamera', 'dashboard-suche-kamera');
    const chip = page.locator('a[href*="zhl-dashboard.php?"]').first();
    if (await chip.count()) {
      await Promise.all([page.waitForLoadState('domcontentloaded'), chip.click()]);
      await L.expectNoServerError(page, 'dashboard-chip');
      await L.shot(page, testInfo, 'dashboard-chip');
    }
  });

  test('Assistent: jedes Set öffnen', async ({}, testInfo) => {
    await L.open(page, testInfo, 'zhl-assistant.php', 'assistant');
    const hrefs = await page.$$eval('a[href*="zhl-assistant.php?bundle="]', (as) => Array.from(new Set(as.map((a) => a.getAttribute('href')))));
    L.expect(hrefs.length, 'mindestens ein Set').toBeGreaterThan(0);
    for (const h of hrefs) {
      const id = (new URL(h, 'https://x/')).searchParams.get('bundle');
      await L.open(page, testInfo, `zhl-assistant.php?bundle=${id}`, `assistant-set-${id}`);
    }
  });

  test('Meine Buchungen: alle Tabs', async ({}, testInfo) => {
    await L.open(page, testInfo, 'zhl-bookings.php', 'bookings');
    for (const g of ['current', 'upcoming', 'past', 'cancelled']) {
      const btn = page.locator(`button[data-group="${g}"]`);
      if (await btn.count()) { await btn.click(); await L.shot(page, testInfo, `bookings-${g}`); }
    }
  });

  test('Konto, Willkommen, Termin-Anfrage', async ({}, testInfo) => {
    await L.open(page, testInfo, 'zhl-account.php', 'account');
    await L.open(page, testInfo, 'zhl-welcome.php', 'welcome');
    await L.open(page, testInfo, 'zhl-termin-anfrage.php?rid=21', 'termin-anfrage');
  });

  test('Buchungsformulare rendern (ohne Absenden)', async ({}, testInfo) => {
    await L.open(page, testInfo, 'zhl-dashboard.php', 'dashboard-for-links');
    const links = await page.$$eval('a[href*="zhl-book.php?rid="]', (as) => Array.from(new Set(as.map((a) => a.getAttribute('href')))));
    for (const h of links.slice(0, 3)) {
      const u = new URL(h, 'https://x/');
      await L.open(page, testInfo, `zhl-book.php?${u.searchParams.toString()}`, `book-rid-${u.searchParams.get('rid')}`);
      await L.expect(page.locator('form.zhl-book-card, .zhl-book-card').first()).toBeVisible();
    }
    await L.open(page, testInfo, `zhl-book.php?rid=${L.LIVE_WRITE_RIDS[0]}`, 'book-podcaststudio');
    const bundle = await page.$$eval('a[href*="zhl-bundle-book.php?"]', (as) => as.map((a) => a.getAttribute('href')));
    if (bundle.length) {
      const u = new URL(bundle[0], 'https://x/');
      await L.open(page, testInfo, `zhl-bundle-book.php?${u.searchParams.toString()}`, 'bundle-book');
    }
    await L.open(page, testInfo, 'zhl-mehrfach-book.php', 'mehrfach-book');
  });

  test('Keine Browser-Fehler auf der Tour', async () => {
    L.expect(errors).toEqual([]);
  });
});
