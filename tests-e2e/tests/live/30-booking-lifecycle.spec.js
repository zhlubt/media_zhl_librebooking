// Lifecycle auf PROD: Sweep → Buchen (Podcaststudio, 1 Stunde 07–08) → sichtbar → Stornieren → weg.
// Harte Regeln: docs/zhl/SPEC-E2E-LIVE.md §3/§9. Nie zweimal absenden.
const { test } = require('@playwright/test');
const L = require('./_live');

test.describe.configure({ mode: 'serial' });

test.describe('live: buchen & stornieren (lifecycle)', () => {
  const rid = L.assertWriteRidAllowed();
  const runId = new Date().toISOString().replace(/[:.]/g, '-');
  const title = `${L.TITLE_PREFIX} ${runId}`;
  let page; let cell = null; let ref = '';

  test.beforeAll(async ({ browser }) => {
    page = await browser.newPage();
    await L.login(page, L.creds());
    await L.assertNotAdmin(page);
  });

  test.afterAll(async () => {
    // Sicherheitsnetz: eigene Buchung dieses Laufs nie stehen lassen.
    try {
      if (page) {
        const list = await L.listOwnBookings(page);
        const mine = L.rowsOf(list, 'upcoming').find((r) => r.title === title && r.ref);
        if (mine) await L.cancelByRef(page, mine.ref);
      }
    } finally { await page?.close(); }
  });

  test('Sweep + Preflight', async ({}, testInfo) => {
    const sw = await L.sweepE2E(page);
    testInfo.annotations.push({ type: 'sweep', description: `Altlasten: ${sw.found} gefunden, ${sw.cancelled} storniert` });
    await L.preflightBookPage(page, rid);
    const minDay = L.berlinDatePlus(7);
    cell = await L.findFreeMorningCell(page, rid, minDay);
    test.skip(!cell, `keine freie 07:00-Zelle ab ${minDay} in 3 Wochen`);
    testInfo.annotations.push({ type: 'slot', description: `${cell.day} ${cell.b}–${cell.e}` });
    await L.shot(page, testInfo, 'raster-vor-auswahl');
  });

  test('Buchen', async ({}, testInfo) => {
    test.skip(!cell, 'keine Zelle');
    // Doppelbuchungs-Schutz: exakter Titel darf noch nicht existieren.
    const before = await L.listOwnBookings(page);
    L.expect([...L.rowsOf(before, 'upcoming'), ...L.rowsOf(before, 'current')].some((r) => r.title === title)).toBe(false);

    await page.goto(`zhl-book.php?rid=${rid}&rd=${cell.day}`, { waitUntil: 'domcontentloaded' });
    const td = page.locator(`table.zhl-weekgrid td.zhl-wg-cell.s-free[data-day="${cell.day}"][data-b="07:00"]`);
    await L.expect(td, 'Zielzelle noch frei').toHaveCount(1);
    await td.click(); // EIN Klick setzt Tag/Start/Ende der Stunde
    await L.expect(page.locator('#slotDay')).toHaveValue(cell.day);
    await L.expect(page.locator('#slotBegin')).toHaveValue('07:00');
    await L.expect(page.locator('#slotEnd')).toHaveValue('08:00');
    await page.fill('input[name=projectTitle]', title);
    const attrs = await L.fillRequiredAttributes(page);
    testInfo.annotations.push({ type: 'attrs', description: attrs.join(', ') || 'keine Pflicht-Angaben' });
    await L.expect(page.locator('#zhl-submit')).toBeEnabled();
    await L.shot(page, testInfo, 'formular-ausgefuellt');

    await page.click('#zhl-submit');
    let booked = false;
    try {
      await page.waitForURL(/zhl-book\.php\?booked=/, { timeout: 45000 });
      booked = true;
    } catch (e) { booked = false; }
    if (booked) {
      ref = new URL(page.url()).searchParams.get('booked') || '';
      await L.expectNoServerError(page, 'erfolgsseite');
      await L.expect(page.locator('body')).toContainText('Buchungsnummer');
    } else {
      // Kein Redirect: NIE erneut absenden — stattdessen nachsehen, ob der Server gespeichert hat.
      await L.shot(page, testInfo, 'kein-redirect');
      const text = await page.locator('body').innerText().catch(() => '');
      const list = await L.listOwnBookings(page);
      const mine = L.rowsOf(list, 'upcoming').find((r) => r.title === title);
      if (mine) ref = mine.ref;
      L.expect(ref, `Buchung nicht angelegt. Seitentext: ${text.slice(0, 600)}`).not.toBe('');
    }
    testInfo.annotations.push({ type: 'ref', description: ref });
    await L.shot(page, testInfo, 'erfolg');
  });

  test('Buchung erscheint unter Anstehend', async ({}, testInfo) => {
    test.skip(!ref, 'keine Buchung');
    const list = await L.listOwnBookings(page);
    const row = L.rowsOf(list, 'upcoming').find((r) => r.ref === ref);
    L.expect(row, 'Zeile mit Referenz').toBeTruthy();
    L.expect(row.title).toBe(title);
    await page.click('button[data-group="upcoming"]');
    await L.shot(page, testInfo, 'anstehend');
    await L.open(page, testInfo, `zhl-booking-detail.php?id=${encodeURIComponent(ref)}`, 'detail');
    await L.expect(page.locator('form[action*="zhl-booking-detail.php?id="]'), 'Storno wird angeboten').toBeVisible();
  });

  test('Stornieren', async ({}, testInfo) => {
    test.skip(!ref, 'keine Buchung');
    const ok = await L.cancelByRef(page, ref);
    L.expect(ok, 'Storno-Formular vorhanden').toBe(true);
    await L.shot(page, testInfo, 'nach-storno');
  });

  test('Nachweis: weg aus Anstehend, Zelle wieder frei, Eintrag unter Storniert', async ({}, testInfo) => {
    test.skip(!ref, 'keine Buchung');
    const list = await L.listOwnBookings(page);
    L.expect([...L.rowsOf(list, 'upcoming'), ...L.rowsOf(list, 'current')].some((r) => r.ref === ref), 'Referenz noch aktiv').toBe(false);
    const inCancelled = L.rowsOf(list, 'cancelled').some((r) => r.title === title);
    if (!inCancelled) testInfo.annotations.push({ type: 'warn', description: 'Kein Eintrag im Tab „Storniert" (Snapshot best effort)' });
    await page.click('button[data-group="cancelled"]');
    await L.shot(page, testInfo, 'storniert-tab');
    await page.goto(`zhl-book.php?rid=${rid}&rd=${cell.day}`, { waitUntil: 'domcontentloaded' });
    await L.expect(page.locator(`table.zhl-weekgrid td.zhl-wg-cell.s-free[data-day="${cell.day}"][data-b="07:00"]`), 'Zelle wieder frei').toHaveCount(1);
    await L.shot(page, testInfo, 'raster-nach-storno');
    ref = '';
  });
});
