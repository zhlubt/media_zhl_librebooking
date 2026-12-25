// Helfer der Tiefen-Tour (Stufe 2A, docs/zhl/SPEC-E2E-LIVE-STUFE2.md): ALLES lesend, nie Submit.
const fs = require('fs');
const path = require('path');
const L = require('./_live');

const DEEP_TITLE = 'E2E-DEEP (nicht abgeschickt)';

// Vollständige Geräteliste aus NUTZERSICHT: jede rid 1..maxRid wird über zhl-book.php?rid= geprüft.
// Dashboard (nur Geräte mit freiem 14-Tage-Fenster) und Katalog (ein Repräsentant je Modell, ohne Rechte)
// sind laut Codex-Review keine vollständigen Quellen. Redirect auf das Dashboard = nicht existent/nicht
// buchbar (wird nur gezählt); jeder andere Redirect ist ein harter Befund.
async function dashboardRids(page) {
  await page.goto('zhl-dashboard.php', { waitUntil: 'domcontentloaded' });
  const hrefs = await page.$$eval('a[href*="zhl-book.php?rid="]', (as) => as.map((a) => a.getAttribute('href')));
  return new Set(hrefs.map((h) => new URL(h, 'https://x/').searchParams.get('rid')).filter(Boolean).map(Number));
}

async function probeRid(page, rid) {
  const resp = await page.goto(`zhl-book.php?rid=${rid}`, { waitUntil: 'domcontentloaded' });
  const status = resp ? resp.status() : 0;
  const target = new URL(page.url()).pathname.split('/').pop();
  if (target === 'zhl-book.php') return { status, kind: 'form' };
  if (target === 'zhl-dashboard.php') return { status, kind: 'unsichtbar' };
  return { status, kind: 'redirect', target };
}

// DOM-Schnappschuss des Einzel-Buchungsformulars (ohne Interaktion).
async function snapshotBookForm(page) {
  return page.evaluate(() => {
    const q = (s) => document.querySelector(s);
    const n = (s) => document.querySelectorAll(s).length;
    const form = q('form.zhl-book-card');
    const body = document.body.innerText || '';
    const cat = /Kategorie:\s*([^\n]+)/.exec(body);
    const pick = q('#zhl-pickup-wrap'); const einf = q('#zhl-einf-wrap'); const ret = q('#zhl-return-wrap');
    return {
      hasForm: !!form,
      name: (q('h2.zhl-h2')?.textContent || q('.zhl-card-sub')?.textContent || '').trim(),
      category: cat ? cat[1].trim() : '',
      mode: q('table.zhl-weekgrid') ? 'slot' : (q('.zhl-monthgrid') ? 'tag' : 'none'),
      pickup: pick ? { mandatory: pick.getAttribute('data-mandatory') === '1' } : null,
      einf: einf ? { required: einf.getAttribute('data-required') === '1', certified: einf.getAttribute('data-active') === '0' } : null,
      ret: ret ? { mandatory: ret.getAttribute('data-mandatory') === '1' } : null,
      hauspost: n('.zhl-ff-radio') > 0,
      attrsRequired: Array.from(document.querySelectorAll('.zhl-attrs [required]')).map((e) => e.getAttribute('name')),
      maxNutzung: form?.getAttribute('data-maxnutzung') || '',
      maxPuffer: form?.getAttribute('data-maxpuffer') || '',
    };
  });
}

// Zählt die per AJAX gelieferten Termin-Optionen (Abholung/Einführung/Rückgabe).
async function countSlots(page) {
  return page.evaluate(() => ({
    pickupDays: document.querySelectorAll('#zhl-pickup-wrap .zhl-pickup-day').length,
    pickupSlots: document.querySelectorAll('input[name=pickup_slot]').length,
    einfDays: document.querySelectorAll('#zhl-einf-wrap .zhl-pickup-day').length,
    einfSlots: document.querySelectorAll('input[name=einf_slot]').length,
    returnDays: document.querySelectorAll('#zhl-return-wrap .zhl-pickup-day').length,
    returnSlots: document.querySelectorAll('input[name=return_slot]').length,
  }));
}

// Ersten freien Tag ≥ minDay im Monatsraster anklicken (EIN Klick = ein Tag) und auf ajax=slots warten.
async function pickFirstFreeDay(page, minDay) {
  const cells = await page.$$eval('.zhl-monthgrid td.zhl-mg-cell[data-day]', (tds) => tds.map((td) => ({
    day: td.getAttribute('data-day'), kind: td.classList.contains('s-free') ? 'free' : (td.classList.contains('s-alt') ? 'alt' : 'altx') })));
  const hit = cells.find((c) => c.day >= minDay && c.kind === 'free') || cells.find((c) => c.day >= minDay);
  if (!hit) return null;
  const waitAjax = page.waitForResponse((r) => r.url().includes('ajax=slots'), { timeout: 25000 }).catch(() => null);
  await page.click(`.zhl-monthgrid td.zhl-mg-cell[data-day="${hit.day}"]`);
  const resp = await waitAjax;
  await page.waitForTimeout(400); // Render nach AJAX
  return { day: hit.day, kind: hit.kind, ajaxStatus: resp ? resp.status() : 'timeout' };
}

// Bundle: Pflicht-/Aktiv-Flags liegen als data-* an #zhl-slots (nicht an den Wraps).
async function bundleSlotFlags(page) {
  return page.evaluate(() => {
    const el = document.querySelector('#zhl-slots');
    if (!el) return null;
    const out = {};
    for (const [k, v] of Object.entries(el.dataset)) if (k !== 'bid') out[k] = v;
    return out;
  });
}

// Formular so weit ausfüllen, wie es der Browser für „gültig" braucht — rein clientseitig, KEIN Submit.
// checkValidity() sendet nichts ab.
async function readiness(page, formSelector, titleSelector) {
  const title = page.locator(titleSelector);
  if (await title.count()) await title.fill(DEEP_TITLE);
  const attrs = await L.fillRequiredAttributes(page);
  const picked = await page.evaluate(() => {
    const out = [];
    // Rückgabeart ist seit 30.09.2026 Pflichtwahl (Termin oder Selbst-Ablage): „Termin" wählen, falls offen.
    const modes = Array.from(document.querySelectorAll('input[type=radio][name="return_mode"]')).filter((r) => !r.disabled);
    if (modes.length && !modes.some((r) => r.checked)) {
      const m = modes.find((r) => r.value === 'termin') || modes[0];
      m.checked = true; m.dispatchEvent(new Event('change', { bubbles: true })); out.push('return_mode=' + m.value);
    }
    // Abholung: Slots liegen VOR dem Ausleihstart → der letzte ist der startnächste (sonst Puffer-Warnung);
    // Einführung/Rückgabe: der erste ist der früheste passende.
    for (const name of ['pickup_slot', 'einf_slot', 'return_slot']) {
      const radios = Array.from(document.querySelectorAll(`input[name="${name}"]`));
      if (radios.length && !radios.some((r) => r.checked)) {
        const r = name === 'pickup_slot' ? radios[radios.length - 1] : radios[0];
        r.checked = true; r.dispatchEvent(new Event('change', { bubbles: true })); out.push(name);
      }
    }
    return out;
  });
  const state = await page.evaluate((sel) => {
    const f = document.querySelector(sel);
    const submit = document.querySelector('#zhl-submit');
    const warn = document.querySelector('#zhl-limit-warn');
    const invalid = f ? Array.from(f.querySelectorAll(':invalid')).map((e) => e.getAttribute('name') || e.id || e.tagName) : [];
    return {
      valid: f ? f.checkValidity() : null,
      invalid,
      submitDisabled: submit ? submit.disabled : null,
      limitWarnVisible: warn ? getComputedStyle(warn).display !== 'none' : false,
    };
  }, formSelector);
  return { attrs, picked, ...state };
}

function writeMatrix(rows, sets, certs, stamp, meta = { maxRid: '?', unsichtbar: '?' }) {
  const dir = path.resolve(__dirname, '../../results');
  fs.mkdirSync(dir, { recursive: true });
  const jsonPath = path.join(dir, `deep-tour-${stamp}.json`);
  fs.writeFileSync(jsonPath, JSON.stringify({ stamp, certs, devices: rows, sets }, null, 2));
  const yn = (v) => (v ? 'ja' : 'nein');
  const einfLabel = (r) => !r.einf ? '–' : (r.einf.required ? (r.einf.certified ? 'nötig, zertifiziert' : 'nötig, NICHT zert.') : (r.einf.certified ? 'empfohlen, zert.' : 'empfohlen'));
  let md = `# Tiefen-Tour media.zhl-ubt.de — ${stamp}\n\nZertifikate des Testnutzers (gültig): ${certs.valid.length ? certs.valid.join('; ') : 'keine'} · abgelaufen: ${certs.expired.length} · erwerbbar: ${certs.erwerbbar.length}\n\n## Geräte (${rows.length})\n\n`;
  md += '| rid | Gerät | Kategorie | Dash | Modus | Abholung | Einführung | Rückgabe | Hauspost | Tag | Slots A/E/R | gültig | Hinweis |\n|---|---|---|---|---|---|---|---|---|---|---|---|---|\n';
  for (const r of rows) {
    const s = r.slots || {};
    md += `| ${r.rid} | ${r.name || '–'} | ${r.category || '–'} | ${yn(r.imDashboard)} | ${r.mode || '–'} | ${r.pickup ? (r.pickup.mandatory ? 'Pflicht' : 'optional') : '–'} | ${einfLabel(r)} | ${r.ret ? (r.ret.mandatory ? 'Pflicht' : 'optional') : '–'} | ${yn(r.hauspost)} | ${r.day || '–'} | ${s.pickupSlots ?? '–'}/${s.einfSlots ?? '–'}/${s.returnSlots ?? '–'} | ${r.ready ? (r.ready.valid ? 'ja' : 'NEIN') : '–'} | ${(r.notes || []).join('; ')} |\n`;
  }
  md += `\n## Sets (${sets.length})\n\n| bid | Set | Einweisung | Positionen | fehlend | Verfügbar | Buchungsseite | Flags | Tag | Slots A/E/R | gültig | Hinweis |\n|---|---|---|---|---|---|---|---|---|---|---|---|\n`;
  for (const b of sets) {
    const s = b.slots || {};
    md += `| ${b.bid} | ${b.name || '–'} | ${b.level || '–'} | ${b.items ?? '–'} | ${b.missing ?? '–'} | ${b.badge || '–'} | ${b.bookPage || '–'} | ${b.flags ? Object.entries(b.flags).map(([k, v]) => `${k}=${v}`).join(' ') : '–'} | ${b.day || '–'} | ${s.pickupSlots ?? '–'}/${s.einfSlots ?? '–'}/${s.returnSlots ?? '–'} | ${b.ready ? (b.ready.valid ? 'ja' : 'NEIN') : '–'} | ${(b.notes || []).join('; ')} |\n`;
  }
  const warn = [...rows, ...sets].filter((x) => (x.notes || []).length).length;
  md += `\n## Summe\n- Geprüfte rid-Spanne: 1–${meta.maxRid}, unsichtbar/nicht buchbar: ${meta.unsichtbar}\n- Geräte: ${rows.length} (slot ${rows.filter((r) => r.mode === 'slot').length}, tag ${rows.filter((r) => r.mode === 'tag').length}, nicht buchbar ${rows.filter((r) => r.mode === 'none').length})\n`;
  md += `- mit Abholung ${rows.filter((r) => r.pickup).length}, mit Einführung ${rows.filter((r) => r.einf).length} (zertifiziert ${rows.filter((r) => r.einf && r.einf.certified).length}), mit Rückgabetermin ${rows.filter((r) => r.ret).length}, Hauspost ${rows.filter((r) => r.hauspost).length}\n`;
  md += `- Sets: ${sets.length}; Zeilen mit Hinweisen: ${warn}\n`;
  const mdPath = path.join(dir, `deep-tour-${stamp}.md`);
  fs.writeFileSync(mdPath, md);
  return { mdPath, jsonPath, md };
}

module.exports = { DEEP_TITLE, dashboardRids, probeRid, bundleSlotFlags, snapshotBookForm, countSlots, pickFirstFreeDay, readiness, writeMatrix };
