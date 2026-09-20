// Tiefen-Tour (Stufe 2A): alle Geräte + alle Sets bis vor den Submit, Matrix als Ergebnis. NIE Submit.
const { test } = require('@playwright/test');
const L = require('./_live');
const D = require('./_deep');

test.describe.configure({ mode: 'serial' });

test.describe('live: deep-tour (alle Geräte, alle Sets)', () => {
  const stamp = new Date().toISOString().slice(0, 16).replace(/[:T]/g, '-');
  const minDay = L.berlinDatePlus(7);
  const max = Number(process.env.E2E_MAX_DEVICES || 0);
  const maxRid = Number(process.env.E2E_MAX_RID || 120);
  let page; const rows = []; const sets = []; let certs = { valid: [], expired: [], erwerbbar: [] }; let unsichtbar = 0;

  test.beforeAll(async ({ browser }) => {
    page = await browser.newPage();
    await L.login(page, L.creds());
    await L.assertNotAdmin(page); // data-active=0 hieße sonst „Admin-ausgenommen", nicht „zertifiziert"
  });
  test.afterAll(async () => { await page?.close(); });

  test('Zertifikate des Testnutzers', async ({}, testInfo) => {
    await L.open(page, testInfo, 'zhl-account.php', 'account');
    // Karten nach Inhalt klassifizieren: „erwerbbar"-Badge/Anfrage-Link = noch nicht erworben; sonst eigenes
    // Zertifikat (abgelaufen = .zhl-cert-expired). Reihenfolge der Listen ist NICHT verlässlich (Lauf 1 las
    // die „erwerbbar"-Liste als gültig, weil der Nutzer keine eigenen Zertifikate hat).
    certs = await page.$$eval('.zhl-cert', (cards) => {
      const out = { valid: [], expired: [], erwerbbar: [] };
      for (const c of cards) {
        const title = (c.querySelector('.zc-title')?.textContent || '').trim();
        const txt = (c.textContent || '');
        if (/erwerbbar/i.test(txt) || c.querySelector('a[href*="zhl-termin-anfrage.php"]')) out.erwerbbar.push(title);
        else if (c.classList.contains('zhl-cert-expired')) out.expired.push(title);
        else out.valid.push(title);
      }
      return out;
    });
    testInfo.annotations.push({ type: 'certs', description: `gültig: ${certs.valid.join('; ') || 'keine'} | abgelaufen: ${certs.expired.length} | erwerbbar: ${certs.erwerbbar.length}` });
  });

  test('Alle Geräte bis vor den Submit', async ({}, testInfo) => {
    test.setTimeout(30 * 60 * 1000);
    const inDash = await D.dashboardRids(page);
    testInfo.annotations.push({ type: 'dashboard', description: `${inDash.size} Geräte mit Buchen-Link im Dashboard` });
    for (let rid = 1; rid <= maxRid; rid++) {
      if (max > 0 && rows.length >= max) break;
      const probe = await D.probeRid(page, rid);
      L.expect(probe.status, `rid ${rid}`).toBeLessThan(400);
      await L.expectNoServerError(page, `zhl-book rid ${rid}`);
      if (probe.kind === 'unsichtbar') { unsichtbar++; continue; }
      const dev = { rid };
      const row = { rid, imDashboard: inDash.has(rid), notes: [] };
      rows.push(row);
      if (probe.kind === 'redirect') { row.mode = 'none'; row.notes.push(`unerwarteter Redirect → ${probe.target}`); continue; }
      Object.assign(row, await D.snapshotBookForm(page));
      if (!row.hasForm) { row.notes.push('kein Formular (Ersatz-/Hinweisseite)'); await L.shot(page, testInfo, `rid-${dev.rid}`); continue; }
      if (row.mode === 'tag') {
        const pick = await D.pickFirstFreeDay(page, minDay);
        if (!pick) { row.notes.push('kein freier Tag im Monat'); }
        else { row.day = pick.day; if (pick.kind !== 'free') row.notes.push(`Tag nur als Pool-Ersatz (${pick.kind})`); if (pick.ajaxStatus !== 200) row.notes.push(`ajax=slots ${pick.ajaxStatus}`); }
      } else if (row.mode === 'slot') {
        const cell = await L.findFreeMorningCell(page, dev.rid, minDay, 2);
        if (!cell) row.notes.push('keine freie 07:00-Zelle');
        else {
          const waitAjax = page.waitForResponse((r) => r.url().includes('ajax=slots'), { timeout: 25000 }).catch(() => null);
          await page.click(`table.zhl-weekgrid td.zhl-wg-cell.s-free[data-day="${cell.day}"][data-b="07:00"]`);
          const r = await waitAjax; row.day = cell.day; if (!r || r.status() !== 200) row.notes.push(`ajax=slots ${r ? r.status() : 'timeout'}`);
          await page.waitForTimeout(300);
        }
      }
      row.slots = await D.countSlots(page);
      const hintOf = async (sel) => (await page.locator(sel).innerText().catch(() => '')).replace(/\s+/g, ' ').trim().slice(0, 140);
      if (row.pickup?.mandatory && row.slots.pickupSlots === 0) row.notes.push('Abholung Pflicht, aber 0 Slots: ' + await hintOf('#zhl-pickup-wrap'));
      if (row.einf?.required && !row.einf.certified && row.slots.einfSlots === 0) row.notes.push('Einführung nötig, aber 0 Slots: ' + await hintOf('#zhl-einf-wrap'));
      if (row.ret?.mandatory && row.slots.returnSlots === 0) row.notes.push('Rückgabe Pflicht, aber 0 Slots');
      if (row.day) {
        row.ready = await D.readiness(page, 'form.zhl-book-card', 'form.zhl-book-card input[name=projectTitle]');
        if (row.ready.valid === false) row.notes.push(`ungültig: ${row.ready.invalid.join(',')}`);
        if (row.ready.limitWarnVisible) {
          const why = await page.locator('#zhl-limit-reasons').innerText().catch(() => '');
          row.notes.push('Dauer-Limit: ' + (why.trim().replace(/\s+/g, ' ') || 'Warnbox sichtbar'));
        }
        if (row.ready.submitDisabled) row.notes.push('Submit fachlich gesperrt');
      }
      await L.shot(page, testInfo, `rid-${dev.rid}`);
    }
  });

  test('Alle Sets bis vor den Submit', async ({}, testInfo) => {
    test.setTimeout(15 * 60 * 1000);
    await page.goto('zhl-assistant.php', { waitUntil: 'domcontentloaded' });
    const ids = await page.$$eval('a[href*="zhl-assistant.php?bundle="]', (as) => Array.from(new Set(as.map((a) => new URL(a.getAttribute('href'), location.href).searchParams.get('bundle')))));
    L.expect(ids.length, 'Sets gefunden').toBeGreaterThan(0);
    for (const bid of ids) {
      const b = { bid: Number(bid), notes: [] };
      sets.push(b);
      await L.open(page, testInfo, `zhl-assistant.php?bundle=${bid}`, `set-${bid}-assistant`);
      Object.assign(b, await page.evaluate(() => {
        const q = (s) => document.querySelector(s);
        const einw = q('.zhl-einw');
        return {
          name: (q('.zhl-bundle-detail h2, .zhl-h2, h2')?.textContent || '').trim(),
          level: einw ? (einw.classList.contains('zwingend') ? 'zwingend' : einw.classList.contains('empf') ? 'empfehlenswert' : 'beratung') : 'keine',
          items: document.querySelectorAll('.zhl-bundle-items li').length,
          missing: document.querySelectorAll('.zhl-bundle-items li.miss').length,
          badge: (q('.zhl-bundle-foot .zhl-badge')?.textContent || '').trim(),
          bookHref: q('a[href*="zhl-bundle-book.php?bid="]')?.getAttribute('href') || '',
        };
      }));
      if (!b.bookHref) { b.notes.push('kein Buchen-Link im Assistenten'); continue; }
      const u = new URL(b.bookHref, 'https://x/');
      await page.goto(`zhl-bundle-book.php?${u.searchParams.toString()}`, { waitUntil: 'domcontentloaded' });
      await L.expectNoServerError(page, `bundle-book bid ${bid}`);
      const p = new URL(page.url()).pathname.split('/').pop();
      const qs = new URL(page.url()).searchParams;
      if (p === 'zhl-book.php' && qs.get('rid')) { b.bookPage = `Redirect Einzelbuchung rid ${qs.get('rid')} (Slot-Gerät)`; await L.shot(page, testInfo, `set-${bid}-redirect`); continue; }
      if (p === 'zhl-mehrfach-book.php' && qs.get('typ')) { b.bookPage = `Redirect Mehrfach (${qs.get('typ')} ×${qs.get('anzahl')})`; await L.shot(page, testInfo, `set-${bid}-redirect`); continue; }
      if (p === 'zhl-assistant.php') { b.bookPage = 'Redirect Assistent'; b.notes.push('Set inaktiv/ungültig für Buchung'); continue; }
      if (p !== 'zhl-bundle-book.php') { b.bookPage = `Redirect ${p}`; b.notes.push('unerwarteter Redirect'); continue; }
      b.bookPage = 'Formular';
      b.keepOptional = await page.locator('input[name="keep_item[]"]').count();
      b.flags = await D.bundleSlotFlags(page);
      const pick = await D.pickFirstFreeDay(page, minDay);
      if (!pick) { b.notes.push('kein freier Tag im Monat'); await L.shot(page, testInfo, `set-${bid}-form`); continue; }
      b.day = pick.day; if (pick.ajaxStatus !== 200) b.notes.push(`ajax=slots ${pick.ajaxStatus}`);
      b.slots = await D.countSlots(page);
      const devNote = (await page.locator('#zhl-devpreview').innerText().catch(() => '')).replace(/\s+/g, ' ').trim();
      if (/Bitte für|Noch nicht vollständig/.test(devNote)) b.notes.push('Bundle-Option offen: ' + devNote.slice(0, 120));
      if (b.flags && b.flags.einfActive === '1' && b.slots.einfSlots === 0 && b.slots.pickupSlots === 0) b.notes.push('zusammen-Modus ohne Picker (weder Abholung noch Einführung angezeigt)');
      b.ready = await D.readiness(page, '#zhl-bundle-form', '#zhl-bundle-form input[name=projectTitle]');
      if (b.ready.valid === false) b.notes.push(`ungültig: ${b.ready.invalid.join(',')}`);
      if (b.ready.submitDisabled) b.notes.push('Submit gesperrt (Hinweis im Formular)');
      await L.shot(page, testInfo, `set-${bid}-form`);
    }
  });

  test('Matrix schreiben + Konsistenz', async ({}, testInfo) => {
    const out = D.writeMatrix(rows, sets, certs, stamp, { maxRid, unsichtbar });
    await testInfo.attach('deep-tour.md', { body: out.md, contentType: 'text/markdown' });
    testInfo.annotations.push({ type: 'matrix', description: out.mdPath });
    // Zertifikate: Gate (zhl_certificate-Projektion) und Konto (zhl_cert_grant) sind verschiedene Quellen —
    // deshalb nur Hinweis, kein Fail (Codex-Befund Stufe 2).
    const certified = rows.filter((r) => r.einf && r.einf.certified);
    if (certified.length && certs.valid.length === 0) testInfo.annotations.push({ type: 'warn', description: `Geräte ${certified.map((r) => r.rid).join(',')} gelten als zertifiziert, Konto listet aber kein gültiges Zertifikat` });
    // Harte Fails: unerfüllbare Pflicht trotz Ausfüllen, unerklärte Redirects.
    const hard = [...rows, ...sets].filter((x) => (x.notes || []).some((n) => n.startsWith('ungültig:') || n.startsWith('unerwarteter Redirect')));
    L.expect(hard.map((x) => `${x.rid ?? 'bid ' + x.bid}: ${x.notes.join('; ')}`), 'harte Befunde').toEqual([]);
  });
});
