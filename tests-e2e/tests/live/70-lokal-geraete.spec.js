// Echte Gerätebuchungen NUR gegen die lokale Nachbildung (127.0.0.1): Tagesgeräte mit Abholtermin,
// Rückgabe per Termin und per Selbst-Ablage, Hauspost, Pflicht-Einführung, Set und Mehrfachbuchung,
// danach Prüfung in der Verwaltung und Storno. Gegen PROD läuft diese Datei nie (Selbst-Sperre über die
// Basis-URL), denn dort lösen diese Buchungen Terminplaner-Termine und Mails an das Team aus.
const fs = require('fs');
const path = require('path');
const { test } = require('@playwright/test');
const L = require('./_live');
const D = require('./_deep');

const BASE = process.env.ZHL_LIVE_BASE_URL || '';
const IS_LOCAL = /^http:\/\/(127\.0\.0\.1|localhost)[:/]/.test(BASE);
const STAMP = new Date().toISOString().replace(/[-:]/g, '').slice(0, 15);
const MIN_DAY = L.berlinDatePlus(Number(process.env.LOKAL_MIN_DAYS || 12));

// Fälle: jede Zeile ist eine echte Buchung über die Oberfläche.
const CASES = [
  { key: 'stativ-termin', url: 'zhl-book.php?rid=70', returnMode: 'termin' },
  { key: 'objektiv-ablage', url: 'zhl-book.php?rid=62', returnMode: 'ablage' },
  { key: 'moderation-hauspost', url: 'zhl-book.php?rid=30', fulfillment: 'hauspost' },
  { key: 'profikamera-einfuehrung', url: 'zhl-book.php?rid=22', returnMode: 'termin' },
  { key: 'set-videoblog', url: 'zhl-bundle-book.php?bid=1', returnMode: 'termin' },
  { key: 'set-drohne-ablage', url: 'zhl-bundle-book.php?bid=8', returnMode: 'ablage' },
  { key: 'mehrfach', mehrfach: true, returnMode: 'termin' },
];

// Radiofelder der ZHL-Formulare sind als „Pillen" gestaltet (Eingabe per CSS verdeckt): über das DOM anklicken,
// damit die echten click/change-Ereignisse der Seite laufen.
async function klick(page, selector) {
  // Das Set-Formular zeichnet die Rückgabewahl nach jeder Änderung neu: nach dem Klick frisch nachsehen.
  await page.waitForSelector(selector, { state: 'attached', timeout: 8000 });
  await page.evaluate((sel) => document.querySelector(sel).click(), selector);
  await page.waitForTimeout(250);
  const ok = await page.evaluate((sel) => { const el = document.querySelector(sel); return !!el && el.checked; }, selector);
  if (!ok) throw new Error('Auswahl nicht möglich: ' + selector);
}

async function fillForm(page, c, title) {
  const pick = await D.pickFirstFreeDay(page, MIN_DAY);
  if (!pick) return { error: 'kein freier Tag' };
  const info = { day: pick.day, kind: pick.kind, ajax: pick.ajaxStatus };
  if (c.fulfillment) {
    const offered = await page.$$eval('.zhl-ff-radio', (rs) => rs.map((r) => r.value));
    const want = offered.includes(c.fulfillment) ? c.fulfillment : offered.find((v) => v !== 'pickup');
    if (!want) return { ...info, skip: `Versand nicht angeboten (Auswahl: ${offered.join(',') || 'keine'})` };
    info.fulfillment = want;
    await klick(page, `.zhl-ff-radio[value="${want}"]`);
    for (const inp of await page.locator('.zhl-ff-hauspost input[type=text]').all()) {
      if (await inp.isVisible()) await inp.fill('E2E lokal ' + (await inp.getAttribute('name')));
    }
  }
  await page.locator('input[name=projectTitle]').first().fill(title);
  info.attrs = await L.fillRequiredAttributes(page);
  const modes = page.locator('input[type=radio][name=return_mode]:not([disabled])');
  if (await modes.count()) {
    await klick(page, `input[type=radio][name=return_mode][value="${c.returnMode || 'termin'}"]`);
    info.returnMode = c.returnMode || 'termin';
  } else {
    info.returnMode = await page.locator('input[type=hidden][name=return_mode]').first().getAttribute('value').catch(() => null);
  }
  if (info.returnMode === 'ablage') {
    await klick(page, 'input[name=return_location]');
    const dd = page.locator('input[name=return_drop_date]');
    if ((await dd.inputValue()) === '') await dd.fill((await dd.getAttribute('min')) || pick.day);
    const tt = page.locator('input[name=return_drop_time]');
    if ((await tt.inputValue()) === '') await tt.fill('10:00');
    info.drop = `${await dd.inputValue()} ${await tt.inputValue()}`;
  }
  await page.waitForTimeout(300);
  info.picked = await page.evaluate((mode) => {
    const out = [];
    for (const name of ['pickup_slot', 'einf_slot', 'return_slot']) {
      if (name === 'return_slot' && mode === 'ablage') continue;
      const radios = Array.from(document.querySelectorAll(`input[name="${name}"]`)).filter((r) => !r.disabled && r.offsetParent !== null);
      if (radios.length && !radios.some((r) => r.checked)) {
        const r = name === 'pickup_slot' ? radios[radios.length - 1] : radios[0];
        r.click(); out.push(`${name}=${r.value}`);
      }
    }
    return out;
  }, info.returnMode);
  Object.assign(info, await page.evaluate(() => {
    const submit = document.querySelector('#zhl-submit');
    const f = submit ? submit.closest('form') : null;
    return { invalid: f ? Array.from(f.querySelectorAll(':invalid')).map((e) => e.getAttribute('name') || e.id) : ['kein Formular'],
      submitDisabled: submit ? submit.disabled : true };
  }));
  return info;
}

test.describe.configure({ mode: 'serial' });

test.describe('lokal: echte gerätebuchungen', () => {
  test.skip(!IS_LOCAL, 'nur gegen die lokale Nachbildung');
  let page; let admin; let errors; let adminErrors;
  const done = [];

  test.beforeAll(async ({ browser }) => {
    if (!IS_LOCAL) return;
    page = await (await browser.newContext()).newPage();
    errors = L.collectErrors(page);
    await L.login(page, L.creds());
    // Reste früherer abgebrochener Läufe stornieren (nur Titel mit dem lokalen Präfix).
    const alt = await L.listOwnBookings(page);
    for (const r of [...L.rowsOf(alt, 'upcoming'), ...L.rowsOf(alt, 'current')].filter((x) => x.title.startsWith('E2E-LOKAL'))) await L.cancelByRef(page, r.ref);
    admin = await (await browser.newContext()).newPage();
    adminErrors = L.collectErrors(admin);
    await L.login(admin, { email: process.env.E2E_ADMIN_EMAIL, pw: process.env.E2E_ADMIN_PW });
  });
  test.afterAll(async () => {
    const out = path.resolve(__dirname, '../../results');
    fs.mkdirSync(out, { recursive: true });
    fs.writeFileSync(path.join(out, 'lokal-geraete.json'), JSON.stringify({ stamp: STAMP, done, errors, adminErrors }, null, 1));
    await page?.close(); await admin?.close();
  });

  for (const c of CASES) {
    test(`buchen: ${c.key}`, async ({}, testInfo) => {
      test.setTimeout(180000);
      const title = `E2E-LOKAL ${c.key} ${STAMP}`;
      const rec = { key: c.key, title };
      done.push(rec);
      if (c.mehrfach) {
        await L.open(page, testInfo, 'zhl-mehrfach-book.php', 'mehrfach-start');
        const typen = await page.$$eval('#typ option', (os) => os.map((o) => o.value).filter(Boolean));
        L.expect(typen.length, 'Gerätetypen in der Mehrfachbuchung').toBeGreaterThan(0);
        rec.typ = typen.find((t) => /stativ|objektiv|moderation/i.test(t)) || typen[0];
        await page.selectOption('#typ', rec.typ);
        await page.fill('#anzahl', '2');
        await Promise.all([page.waitForLoadState('domcontentloaded'), page.click('form.zhl-book-card button[type=submit]')]);
      } else {
        await page.goto(c.url, { waitUntil: 'domcontentloaded' });
      }
      await L.expectNoServerError(page, `${c.key} formular`);
      rec.formUrl = page.url().replace(BASE, '');
      Object.assign(rec, await fillForm(page, c, title));
      await L.shot(page, testInfo, `${c.key}-ausgefuellt`);
      test.skip(!!rec.skip, rec.skip || '');
      L.expect(rec.error, 'Formular ausfüllbar').toBeUndefined();
      L.expect(rec.invalid, 'keine ungültigen Pflichtfelder').toEqual([]);
      L.expect(rec.submitDisabled, 'Absenden möglich').toBe(false);
      await page.click('#zhl-submit');
      try { await page.waitForURL(/[?&]booked=/, { timeout: 60000 }); } catch (e) { /* unten ausgewertet */ }
      await page.waitForLoadState('domcontentloaded');
      rec.afterUrl = page.url().replace(BASE, '');
      await L.expectNoServerError(page, `${c.key} nach Absenden`);
      await L.shot(page, testInfo, `${c.key}-nach-absenden`);
      rec.ref = new URL(page.url()).searchParams.get('booked') || '';
      if (!rec.ref) rec.flash = (await page.locator('.zhl-flash, .zhl-error, .alert, .zhl-warn').allInnerTexts().catch(() => [])).join(' | ').replace(/\s+/g, ' ').slice(0, 500);
      L.expect(rec.ref, `Buchung angelegt (${c.key}); Meldung: ${rec.flash || ''}`).not.toBe('');
      const list = await L.listOwnBookings(page);
      rec.inList = [...L.rowsOf(list, 'upcoming'), ...L.rowsOf(list, 'current')].filter((r) => r.title === title).map((r) => r.ref);
      L.expect(rec.inList.length, 'unter „Meine Buchungen" sichtbar').toBeGreaterThan(0);
    });
  }

  test('Detailseiten und Verwaltungssicht der neuen Buchungen', async ({}, testInfo) => {
    test.setTimeout(240000);
    for (const rec of done.filter((r) => r.ref)) {
      for (const ref of rec.inList) {
        await L.open(page, null, `zhl-booking-detail.php?id=${encodeURIComponent(ref)}`, `detail ${rec.key}`);
        await L.expect(page.locator('body')).toContainText(rec.title);
      }
      await L.shot(page, testInfo, `detail-${rec.key}`);
    }
    for (const url of ['zhl-medienmanager.php', 'zhl-medienmanager-ausleihen.php', 'zhl-uebergabe-admin.php', 'zhl-handover-admin.php', 'zhl-termine-admin.php',
      'zhl-mahnungen-admin.php', 'zhl-audit.php', 'admin/manage_reservations.php']) {
      await L.open(admin, testInfo, url, `admin ${url}`);
    }
    await admin.goto('zhl-medienmanager-ausleihen.php', { waitUntil: 'domcontentloaded' });
    const body = await admin.locator('body').innerText();
    const seen = done.filter((r) => r.ref && body.includes(r.title)).map((r) => r.key);
    testInfo.annotations.push({ type: 'in-ausleihen-liste', description: seen.join(', ') || 'keine' });
    // Buchungsakte je Buchung über die Verknüpfungen der Ausleihen-Liste.
    const akten = await admin.$$eval('a[href*="zhl-buchung-admin.php"]', (as) => Array.from(new Set(as.map((a) => a.getAttribute('href')))));
    for (const h of akten.slice(0, 12)) await L.open(admin, null, new URL(h, admin.url()).href, `akte ${h}`);
    testInfo.annotations.push({ type: 'buchungsakten-geöffnet', description: String(Math.min(akten.length, 12)) });
  });

  test('Storno aller Testbuchungen', async ({}, testInfo) => {
    test.setTimeout(240000);
    for (const rec of done.filter((r) => r.ref)) {
      rec.cancelled = [];
      for (const ref of rec.inList) rec.cancelled.push(await L.cancelByRef(page, ref));
    }
    const list = await L.listOwnBookings(page);
    const left = [...L.rowsOf(list, 'upcoming'), ...L.rowsOf(list, 'current')].filter((r) => r.title.includes(STAMP));
    await L.shot(page, testInfo, 'nach-storno');
    L.expect(left.map((r) => r.title), 'alle Testbuchungen storniert').toEqual([]);
    L.expect(errors, 'Browserfehler Nutzer').toEqual([]);
    L.expect(adminErrors, 'Browserfehler Verwaltung').toEqual([]);
  });
});
