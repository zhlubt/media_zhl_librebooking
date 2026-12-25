// Verwaltungsseiten als Admin öffnen, rein lesend (nur GET auf eine feste Liste, keine Verknüpfungen
// verfolgen, kein Formular absenden). Läuft lokal und gegen PROD; ohne Admin-Zugang wird übersprungen.
const { test } = require('@playwright/test');
const L = require('./_live');

const PAGES = ['zhl-dashboard.php', 'zhl-medienmanager.php', 'zhl-medienmanager-ausleihen.php', 'zhl-uebergabe-admin.php', 'zhl-handover-admin.php',
  'zhl-termine-admin.php', 'zhl-termin-anfrage-admin.php', 'zhl-mahnungen-admin.php', 'zhl-bundles-admin.php', 'zhl-certificates-admin.php',
  'zhl-typeinfo-admin.php', 'zhl-return-locations-admin.php', 'zhl-dauer-ausnahme-admin.php', 'zhl-einfuehrung-report-admin.php', 'zhl-audit.php',
  'zhl-geraet-admin.php?rid=72', 'admin/manage_resources.php', 'admin/manage_reservations.php', 'admin/manage_users.php',
  'admin/manage_schedules.php', 'admin/manage_groups.php', 'admin/manage_attributes.php', 'admin/manage_announcements.php', 'admin/manage_blackouts.php',
  'admin/manage_quotas.php', 'admin/manage_resource_types.php', 'admin/manage_resource_status.php',
  'admin/server_settings.php', 'reports/generate-report.php', 'reports/common-reports.php', 'schedule.php', 'calendar.php', 'profile.php'];
// NICHT in der Liste: admin/manage_configuration.php. Die Seite führt beim Öffnen config.php mit config.dist.php
// zusammen und schreibt die Datei neu (am 25.12.2026 auf PROD so passiert). Sie ist also nicht lesend.
const BAD = [/Fatal error/i, /Uncaught /, /\bWarning:/, /SQLSTATE/, /Stack trace/, /Unknown column/, /schiefgelaufen/i, /Call to undefined/, /TypeError/,
  /ArgumentCountError/, /Insecure request/i];

test.describe('live: verwaltung lesend', () => {
  test.skip(!process.env.E2E_ADMIN_EMAIL || !process.env.E2E_ADMIN_PW, 'kein Admin-Zugang in der Umgebung');

  test('Verwaltungsseiten öffnen ohne Serverfehler', async ({ browser }, testInfo) => {
    test.setTimeout(10 * 60 * 1000);
    const page = await browser.newPage();
    const errors = L.collectErrors(page);
    await L.login(page, { email: process.env.E2E_ADMIN_EMAIL, pw: process.env.E2E_ADMIN_PW });
    const hard = []; const rows = [];
    for (const url of PAGES) {
      const resp = await page.goto(url, { waitUntil: 'domcontentloaded' });
      const status = resp ? resp.status() : 0;
      const text = await page.locator('body').innerText().catch(() => '');
      const bad = BAD.filter((re) => re.test(text)).map(String);
      const landed = new URL(page.url()).pathname.split('/').pop();
      rows.push(`${status} ${url}${landed !== url.split('?')[0].split('/').pop() ? ' -> ' + landed : ''}`);
      if (status >= 400 || bad.length || text.trim().length < 50) hard.push(`${status} ${url} ${bad.join(',')} (${text.trim().length} Zeichen)`);
    }
    await page.close();
    testInfo.annotations.push({ type: 'seiten', description: rows.join(' | ').slice(0, 3000) });
    testInfo.annotations.push({ type: 'browserfehler', description: Array.from(new Set(errors)).join(' | ').slice(0, 600) || 'keine' });
    L.expect(hard, 'Verwaltungsseiten mit Fehler').toEqual([]);
  });
});
