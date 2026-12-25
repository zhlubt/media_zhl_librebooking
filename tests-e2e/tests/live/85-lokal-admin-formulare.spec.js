// Verwaltungsformulare NUR gegen die lokale Nachbildung (127.0.0.1): jedes POST-Formular der ZHL-Verwaltungsseiten
// unverändert erneut speichern. Prüft, dass die Formulare das Sicherheitstoken mitsenden und der Server sie annimmt
// (LibreBooking 8.0.0 lehnt Anfragen ohne gültiges Token mit „Insecure request" ab). Löschformulare bleiben aus.
const fs = require('fs');
const path = require('path');
const { test } = require('@playwright/test');
const L = require('./_live');

const BASE = process.env.ZHL_LIVE_BASE_URL || '';
const IS_LOCAL = /^http:\/\/(127\.0\.0\.1|localhost)[:/]/.test(BASE);
const PAGES = ['zhl-bundles-admin.php', 'zhl-certificates-admin.php', 'zhl-typeinfo-admin.php', 'zhl-return-locations-admin.php', 'zhl-termine-admin.php',
  'zhl-mahnungen-admin.php', 'zhl-dauer-ausnahme-admin.php', 'zhl-termin-anfrage-admin.php', 'zhl-einfuehrung-report-admin.php', 'zhl-handover-admin.php',
  'zhl-uebergabe-admin.php', 'zhl-medienmanager.php', 'zhl-medienmanager-ausleihen.php', 'zhl-geraet-admin.php?rid=70', 'zhl-account.php', 'zhl-tafel.php'];
const BAD = [/Insecure request/i, /Fatal error/i, /Uncaught /, /\bWarning:/, /SQLSTATE/, /Stack trace/, /Unknown column/, /Call to undefined/, /TypeError/, /ArgumentCountError/];
const DANGER = /l(ö|oe)sch|delete|entfern|storn|remove|revoke|entzieh|ablehn|reject|abschalt|disable|toggle|umschalt|sichtbar|ausblend|einblend|neu erzeug|regen|zur(ü|ue)cksetz|reset|mahn.*send|senden|versend|logout|abmeld/i;

test.describe('lokal: verwaltungsformulare', () => {
  test.skip(!IS_LOCAL, 'nur gegen die lokale Nachbildung');

  test('jedes Speichern-Formular wird vom Server angenommen', async ({ browser }, testInfo) => {
    test.setTimeout(20 * 60 * 1000);
    const page = await browser.newPage();
    await L.login(page, { email: process.env.E2E_ADMIN_EMAIL, pw: process.env.E2E_ADMIN_PW });
    page.on('dialog', (d) => { d.accept().catch(() => {}); });
    const rows = [];
    for (const url of PAGES) {
      await page.goto(url, { waitUntil: 'domcontentloaded' });
      const forms = await page.$$eval('form', (fs2) => fs2.map((f, i) => ({ i, method: (f.getAttribute('method') || 'get').toLowerCase(),
        action: f.getAttribute('action') || '', text: (f.innerText || '').replace(/\s+/g, ' ').slice(0, 300),
        hidden: Array.from(f.querySelectorAll('input[type=hidden]')).map((h) => `${h.name}=${h.value}`.slice(0, 40)).join(';'),
        hasToken: !!f.querySelector('input[name="CSRF_TOKEN"]'), valid: f.checkValidity() })));
      const posts = forms.filter((f) => f.method === 'post');
      if (!posts.length) { rows.push({ url, note: 'kein POST-Formular' }); continue; }
      let n = 0;
      for (const f of posts) {
        const row = { url, form: f.i, hasToken: f.hasToken, hidden: f.hidden.slice(0, 120) };
        rows.push(row);
        if (DANGER.test(f.text + ' ' + f.action + ' ' + f.hidden)) { row.note = 'ausgelassen (löscht/sendet)'; continue; }
        if (!f.valid) { row.note = 'ausgelassen (Pflichtfeld leer)'; continue; }
        if (n >= 4) { row.note = 'ausgelassen (Stichprobe voll)'; continue; }
        n++;
        await page.goto(url, { waitUntil: 'domcontentloaded' });
        const nav = page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 20000 }).catch(() => null);
        // Frühere Speicherungen können die Seite verändern: fehlt das Formular inzwischen, wird es nur vermerkt.
        const sent = await page.evaluate((i) => { const fm = document.querySelectorAll('form')[i]; if (!fm) return false; if (fm.requestSubmit) fm.requestSubmit(); else fm.submit(); return true; }, f.i);
        if (!sent) { row.note = 'Formular nicht mehr vorhanden'; continue; }
        const resp = await nav;
        row.status = resp ? resp.status() : 'keine Navigation';
        row.after = page.url().replace(BASE, '').slice(0, 90);
        const text = await page.locator('body').innerText().catch(() => '');
        row.bad = BAD.filter((re) => re.test(text)).map(String);
        row.flash = (await page.locator('.zhl-flash, .zhl-error, .alert').allInnerTexts().catch(() => [])).join(' | ').replace(/\s+/g, ' ').slice(0, 160);
      }
    }
    await page.close();
    const out = path.resolve(__dirname, '../../results');
    fs.mkdirSync(out, { recursive: true });
    fs.writeFileSync(path.join(out, 'lokal-admin-formulare.json'), JSON.stringify(rows, null, 1));
    const submitted = rows.filter((r) => r.status !== undefined);
    testInfo.annotations.push({ type: 'abgesendet', description: String(submitted.length) });
    const noToken = rows.filter((r) => r.form !== undefined && r.hasToken === false);
    testInfo.annotations.push({ type: 'formulare-ohne-token', description: noToken.map((r) => `${r.url}#${r.form}`).join(', ') || 'keine' });
    const hard = submitted.filter((r) => (typeof r.status === 'number' && r.status >= 500) || r.bad.length);
    L.expect(hard.map((r) => `${r.url}#${r.form} ${r.status} ${r.bad.join(',')}`), 'abgelehnte oder fehlerhafte Formulare').toEqual([]);
  });
});
