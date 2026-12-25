// Verwaltungs-Rundgang NUR gegen die lokale Nachbildung (127.0.0.1): als Admin anmelden und jede
// erreichbare Seite per GET öffnen. Gegen PROD läuft diese Datei nie (Selbst-Sperre über die Basis-URL),
// weil ein Admin-Rundgang dort Seiten mit Nebenwirkungen treffen könnte.
const fs = require('fs');
const path = require('path');
const { test } = require('@playwright/test');
const L = require('./_live');

const BASE = process.env.ZHL_LIVE_BASE_URL || '';
const IS_LOCAL = /^http:\/\/(127\.0\.0\.1|localhost)[:/]/.test(BASE);
const MAX_PAGES = Number(process.env.CRAWL_MAX || 260);
// Nie anklicken: Abmelden, Exporte/Downloads mit Nebenwirkung, Aktionen per GET.
const SKIP = [/logout/i, /[?&](action|a|do)=(delete|remove|cancel|approve|reject|send|run)/i, /\.(pdf|zip|csv|ics|png|jpe?g|svg|css|js)(\?|$)/i,
  /export/i, /mailto:/i, /^javascript:/i, /#/];
const BAD = [/Fatal error/i, /Uncaught /, /\bWarning:/, /\bNotice:/, /\bDeprecated:/, /SQLSTATE/, /Stack trace/, /Unknown column/, /schiefgelaufen/i,
  /is not valid JSON/, /Smarty.*(error|exception)/i, /Call to undefined/, /TypeError/, /ArgumentCountError/];

test.describe.configure({ mode: 'serial' });

test.describe('lokal: verwaltungs-rundgang', () => {
  test.skip(!IS_LOCAL, 'nur gegen die lokale Nachbildung');
  let page; let errors;

  test.beforeAll(async ({ browser }) => {
    if (!IS_LOCAL) return;
    page = await browser.newPage();
    errors = L.collectErrors(page);
    await L.login(page, { email: process.env.E2E_ADMIN_EMAIL, pw: process.env.E2E_ADMIN_PW });
  });
  test.afterAll(async () => { await page?.close(); });

  test('jede erreichbare Seite öffnet ohne Serverfehler', async ({}, testInfo) => {
    test.setTimeout(30 * 60 * 1000);
    const origin = new URL(BASE).origin;
    const seeds = ['zhl-dashboard.php', 'zhl-medienmanager.php', 'zhl-bundles-admin.php', 'zhl-certificates-admin.php', 'admin/manage_resources.php',
      'admin/manage_users.php', 'admin/manage_reservations.php', 'admin/manage_schedules.php', 'admin/manage_groups.php', 'admin/manage_quotas.php',
      'admin/manage_attributes.php', 'admin/manage_accessories.php', 'admin/manage_announcements.php', 'admin/manage_configuration.php',
      'admin/manage_blackouts.php', 'admin/manage_email_templates.php', 'admin/manage_resource_types.php', 'admin/manage_resource_status.php',
      'admin/manage_resource_groups.php', 'admin/manage_theme.php', 'admin/server_settings.php', 'admin/data_cleanup.php', 'admin/manage_payments.php',
      'reports/generate-report.php', 'reports/common-reports.php', 'reports/saved-reports.php', 'dashboard.php', 'schedule.php', 'calendar.php',
      'my-calendar.php', 'profile.php', 'notification-preferences.php', 'password.php', 'participation.php', 'search-availability.php',
      'search-reservations.php', 'view-schedule.php', 'help.php', 'help.php?ht=admin', 'help.php?ht=about', 'reservation.php?rid=72'];
    const queue = seeds.map((s) => new URL(s, BASE).href);
    const seen = new Set(queue.map((u) => u));
    // Gleichartige Detailseiten (nur die ID unterscheidet sich) höchstens 3-mal je Muster öffnen.
    const shape = (u) => { const x = new URL(u); return x.pathname + '?' + [...x.searchParams.keys()].sort().join('&'); };
    const perShape = new Map();
    const rows = [];
    while (queue.length && rows.length < MAX_PAGES) {
      const url = queue.shift();
      const sh = shape(url);
      const n = perShape.get(sh) || 0;
      if (n >= 3) continue;
      perShape.set(sh, n + 1);
      const before = errors.length;
      let status = 0; let bad = []; let title = ''; let finalUrl = url; let note = '';
      try {
        const resp = await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 30000 });
        status = resp ? resp.status() : 0;
        finalUrl = page.url();
        const ct = resp ? (resp.headers()['content-type'] || '') : '';
        if (/html/.test(ct)) {
          const text = await page.locator('body').innerText().catch(() => '');
          bad = BAD.filter((re) => re.test(text)).map(String);
          title = (await page.title()).slice(0, 60);
          const hrefs = await page.$$eval('a[href]', (as) => as.map((a) => a.href));
          for (const h of hrefs) {
            if (!h.startsWith(origin + '/Web/')) continue;
            if (SKIP.some((re) => re.test(h.replace(origin, '')))) continue;
            if (!seen.has(h)) { seen.add(h); queue.push(h); }
          }
        } else { note = 'kein HTML: ' + ct; }
      } catch (e) { note = 'Ausnahme: ' + String(e.message).split('\n')[0].slice(0, 120); }
      const js = errors.slice(before);
      rows.push({ url: url.replace(origin, ''), status, final: finalUrl.replace(origin, ''), title, bad, js, note });
    }
    const out = path.resolve(__dirname, '../../results');
    fs.mkdirSync(out, { recursive: true });
    fs.writeFileSync(path.join(out, 'lokal-admin-crawl.json'), JSON.stringify({ base: BASE, pages: rows.length, queueRest: queue.length, rows }, null, 1));
    // Verknüpfungen, die einen Download auslösen (CSV, Importvorlagen), sind kein Fehler.
    const hard = rows.filter((r) => r.status >= 500 || r.bad.length || (/Ausnahme/.test(r.note) && !/Download is starting/.test(r.note)));
    const notFound = rows.filter((r) => r.status === 404);
    testInfo.annotations.push({ type: 'seiten', description: String(rows.length) });
    testInfo.annotations.push({ type: '404', description: notFound.map((r) => r.url).join(' | ').slice(0, 900) });
    testInfo.annotations.push({ type: 'js-fehler', description: String(rows.filter((r) => r.js.length).length) });
    L.expect(hard.map((r) => `${r.status} ${r.url} ${r.bad.join(',')} ${r.note}`), 'Seiten mit Serverfehler oder Fehlwort').toEqual([]);
  });
});
