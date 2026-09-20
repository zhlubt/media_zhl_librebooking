// Helfer für den LIVE-Lauf gegen media.zhl-ubt.de (PROD). Regeln: docs/zhl/SPEC-E2E-LIVE.md §3.
// Alles läuft ausschließlich über die Oberfläche — keine DB, kein SSH, keine API-Abkürzungen.
const fs = require('fs');
const path = require('path');
const { expect } = require('@playwright/test');

// Einzige Ressource, auf der der Live-Lauf schreiben darf (Podcaststudio: keine Abholung, keine
// Einführung, keine Rückgabe-Pflicht, kein Hauspost → kein Terminplaner-Call, keine Team-Mail).
const LIVE_WRITE_RIDS = [72];
const WRITE_RID = Number(process.env.E2E_RID || 72);
const TITLE_PREFIX = 'E2E-TEST';
const ADMIN_HREFS = ['zhl-medienmanager.php', 'zhl-bundles-admin.php', 'zhl-certificates-admin.php'];
const BAD_WORDS = [/Fatal error/i, /Uncaught /, /\bWarning:/, /SQLSTATE/, /Stack trace/, /Unknown column/, /schiefgelaufen/i, /is not valid JSON/];

function creds() {
  const out = { email: process.env.E2E_USER_EMAIL || '', pw: process.env.E2E_USER_PW || '' };
  if (!out.email || !out.pw) {
    const file = path.resolve(__dirname, '../../../.zhl-credentials');
    if (fs.existsSync(file)) {
      for (const raw of fs.readFileSync(file, 'utf8').split(/\r?\n/)) {
        const m = /^([A-Z0-9_]+)=(.*)$/.exec(raw.trim());
        if (!m) continue;
        const v = m[2].trim().replace(/^["']|["']$/g, '');
        if (m[1] === 'E2E_USER_EMAIL' && !out.email) out.email = v;
        if (m[1] === 'E2E_USER_PW' && !out.pw) out.pw = v;
      }
    }
  }
  if (!out.email || !out.pw) {
    throw new Error('E2E_USER_EMAIL / E2E_USER_PW fehlen (Umgebung oder librebooking/.zhl-credentials).');
  }
  return out;
}

function assertWriteRidAllowed() {
  if (!LIVE_WRITE_RIDS.includes(WRITE_RID)) {
    throw new Error(`E2E_RID=${WRITE_RID} ist auf Live nicht erlaubt (Allowlist: ${LIVE_WRITE_RIDS.join(', ')}).`);
  }
  return WRITE_RID;
}

// Heutiges Datum + n Tage als YYYY-MM-DD in Europe/Berlin (vergleichbar mit data-day des Servers).
function berlinDatePlus(days) {
  const d = new Date(Date.now() + days * 86400000);
  return d.toLocaleDateString('sv-SE', { timeZone: 'Europe/Berlin' });
}

async function shot(page, testInfo, label) {
  await testInfo.attach(label, { body: await page.screenshot({ fullPage: true }), contentType: 'image/png' });
}

// Seite öffnen und auf Serverfehler prüfen (Statuscode + Fehlwortscan im sichtbaren Text).
async function open(page, testInfo, url, label) {
  const resp = await page.goto(url, { waitUntil: 'domcontentloaded' });
  expect(resp, `${label}: keine Antwort`).not.toBeNull();
  expect(resp.status(), `${label}: HTTP-Status`).toBeLessThan(400);
  await expectNoServerError(page, label);
  if (testInfo) await shot(page, testInfo, label);
  return resp;
}

async function expectNoServerError(page, label) {
  const text = await page.locator('body').innerText().catch(() => '');
  for (const re of BAD_WORDS) {
    expect(text, `${label}: Fehlwort ${re} im Seitentext`).not.toMatch(re);
  }
}

// Sammelt Konsolen- und Page-Errors; transiente Netzfehler zählen nicht als App-Fehler.
function collectErrors(page) {
  const errors = [];
  const ignore = /ERR_SOCKET_NOT_CONNECTED|ERR_NETWORK_CHANGED|QUIC|net::ERR_|Failed to load resource/;
  page.on('pageerror', (e) => { if (!ignore.test(String(e))) errors.push(`pageerror: ${e.message}`); });
  page.on('console', (m) => { if (m.type() === 'error' && !ignore.test(m.text())) errors.push(`console: ${m.text()}`); });
  return errors;
}

// Echtes Formular-Login über die ZHL-Login-Seite (index.php ist auf ZhlLoginPage geswappt).
async function login(page, { email, pw }) {
  await page.goto('index.php', { waitUntil: 'domcontentloaded' });
  await expect(page.locator('form#login')).toBeVisible();
  await page.fill('#email', email);
  await page.fill('#password', pw);
  await Promise.all([
    page.waitForLoadState('domcontentloaded'),
    page.click('form#login button[name=login]'),
  ]);
  await page.goto('zhl-dashboard.php', { waitUntil: 'domcontentloaded' });
  await expect(page.locator('a.zhl-mode-logout'), 'nach Login: Abmelden-Link auf dem Dashboard').toBeVisible();
}

async function logout(page) {
  await page.goto('zhl-dashboard.php', { waitUntil: 'domcontentloaded' });
  await page.click('a.zhl-mode-logout');
  await page.waitForLoadState('domcontentloaded');
}

// Admin-Erkennung über die bedingt gerenderten Admin-Links des Dashboards (Codex-Befund).
async function assertNotAdmin(page) {
  await page.goto('zhl-dashboard.php', { waitUntil: 'domcontentloaded' });
  for (const href of ADMIN_HREFS) {
    const n = await page.locator(`a[href*="${href}"]`).count();
    if (n > 0) throw new Error(`Testnutzer ist Admin (Link ${href} sichtbar) — Live-Schreibtests sind nur als regulärer Nutzer erlaubt.`);
  }
}

// Eigene Buchungen aus zhl-bookings.php je Gruppe (current/upcoming/past/cancelled), inkl. versteckter Tabs.
async function listOwnBookings(page) {
  await page.goto('zhl-bookings.php', { waitUntil: 'domcontentloaded' });
  await expectNoServerError(page, 'zhl-bookings');
  return page.$$eval('.zhl-bk-group', (groups) => groups.map((g) => ({
    group: g.getAttribute('data-group'),
    rows: Array.from(g.querySelectorAll('.booking')).map((b) => {
      const a = b.querySelector('a.b-link');
      let ref = '';
      if (a) {
        try { ref = new URL(a.getAttribute('href'), location.href).searchParams.get('id') || ''; } catch (e) { ref = ''; }
      }
      return { title: (b.querySelector('.b-title')?.textContent || '').trim(), ref };
    }),
  })));
}

function rowsOf(list, group) {
  const g = list.find((x) => x.group === group);
  return g ? g.rows : [];
}

// Storno über die Detailseite (Owner-Sicht) inkl. confirm()-Dialog. false = Formular nicht angeboten.
async function cancelByRef(page, ref) {
  await page.goto(`zhl-booking-detail.php?id=${encodeURIComponent(ref)}`, { waitUntil: 'domcontentloaded' });
  await expectNoServerError(page, `Detail ${ref}`);
  const form = page.locator('form[action*="zhl-booking-detail.php?id="]');
  if ((await form.count()) === 0) return false;
  page.once('dialog', (d) => d.accept());
  await Promise.all([
    page.waitForLoadState('domcontentloaded'),
    form.locator('button[type=submit]').click(),
  ]);
  await expectNoServerError(page, `Storno ${ref}`);
  return true;
}

// Altlasten früherer abgebrochener Läufe: nur „Anstehend" mit exaktem Titel-Präfix. „Aktuell" ist nicht
// selbst stornierbar → laut abbrechen, damit Paul manuell aufräumt.
async function sweepE2E(page) {
  const list = await listOwnBookings(page);
  const stuck = rowsOf(list, 'current').filter((r) => r.title.startsWith(TITLE_PREFIX));
  if (stuck.length) {
    throw new Error(`E2E-Altlast unter „Aktuell" (nicht selbst stornierbar): ${stuck.map((r) => r.ref).join(', ')} — bitte manuell bereinigen.`);
  }
  const todo = rowsOf(list, 'upcoming').filter((r) => r.title.startsWith(TITLE_PREFIX) && r.ref);
  let done = 0;
  for (const r of todo) {
    if (await cancelByRef(page, r.ref)) done++;
  }
  return { found: todo.length, cancelled: done };
}

// Preflight auf zhl-book.php?rid=<WRITE_RID>: Konfiguration muss der Allowlist-Annahme entsprechen.
async function preflightBookPage(page, rid) {
  const resp = await page.goto(`zhl-book.php?rid=${rid}`, { waitUntil: 'domcontentloaded' });
  expect(resp.status()).toBeLessThan(400);
  expect(page.url(), 'zhl-book.php hat nicht umgeleitet (Ressource sichtbar/buchbar)').toContain('zhl-book.php');
  await expectNoServerError(page, 'zhl-book preflight');
  await expect(page.locator('.zhl-book-card h2.zhl-h2, .zhl-card-sub').first()).toContainText('Podcaststudio');
  await expect(page.locator('table.zhl-weekgrid'), 'Slot-Wochenraster').toBeVisible();
  for (const sel of ['#zhl-pickup-wrap', '#zhl-einf-wrap', '#zhl-return-wrap', '.zhl-ff-radio']) {
    expect(await page.locator(sel).count(), `Preflight: ${sel} darf auf rid ${rid} nicht existieren (sonst Terminplaner-/Hauspost-Nebenwirkungen)`).toBe(0);
  }
}

// Erste vom Server als frei gerenderte 07:00-Zelle ab minDay; blättert bis zu maxWeeks über „Weiter ›".
async function findFreeMorningCell(page, rid, minDay, maxWeeks = 3) {
  await page.goto(`zhl-book.php?rid=${rid}`, { waitUntil: 'domcontentloaded' });
  for (let w = 0; w < maxWeeks; w++) {
    const cells = await page.$$eval('table.zhl-weekgrid td.zhl-wg-cell.s-free[data-day][data-b="07:00"]', (tds) =>
      tds.map((td) => ({ day: td.getAttribute('data-day'), b: td.getAttribute('data-b'), e: td.getAttribute('data-e') })));
    const hit = cells.find((c) => c.day >= minDay);
    if (hit) return hit;
    const next = page.locator('.zhl-week-nav a', { hasText: 'Weiter' });
    if ((await next.count()) === 0) break;
    await Promise.all([page.waitForLoadState('domcontentloaded'), next.first().click()]);
  }
  return null;
}

// Pflicht-Angaben der Reservierung (Block „Angaben", z. B. Haftpflicht-Checkbox) generisch ausfüllen.
async function fillRequiredAttributes(page) {
  const filled = [];
  for (const cb of await page.locator('.zhl-attrs input[type=checkbox][required]').all()) {
    if (!(await cb.isChecked())) { await cb.check(); filled.push('checkbox:' + await cb.getAttribute('name')); }
  }
  for (const ta of await page.locator('.zhl-attrs textarea[required], .zhl-attrs input[type=text][required]').all()) {
    if ((await ta.inputValue()).trim() === '') { await ta.fill('E2E'); filled.push('text:' + await ta.getAttribute('name')); }
  }
  for (const sel of await page.locator('.zhl-attrs select[required]').all()) {
    if ((await sel.inputValue()) === '') {
      const opts = await sel.locator('option').evaluateAll((os) => os.map((o) => o.value).filter((v) => v !== ''));
      if (opts.length) { await sel.selectOption(opts[0]); filled.push('select:' + await sel.getAttribute('name')); }
    }
  }
  return filled;
}

module.exports = {
  LIVE_WRITE_RIDS, TITLE_PREFIX, creds, assertWriteRidAllowed, berlinDatePlus, shot, open, expectNoServerError,
  collectErrors, login, logout, assertNotAdmin, listOwnBookings, rowsOf, cancelByRef, sweepE2E,
  preflightBookPage, findFreeMorningCell, fillRequiredAttributes, expect,
};
