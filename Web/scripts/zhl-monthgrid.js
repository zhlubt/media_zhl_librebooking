/*
 * ZHL — Monats-Kalender mit monatsübergreifender Auswahl.
 *
 * Bis 11/2026 luden „‹ Zurück" / „Weiter ›" die ganze Seite neu. Der angeklickte Start-Tag ging
 * dabei verloren, eine Ausleihe vom 25.11. bis 05.12. ließ sich nur wählen, wenn beide Tage
 * zufällig im selben 6-Wochen-Raster lagen. Jetzt blättert der Kalender per AJAX (?ajax=month),
 * merkt sich die Zustände aller bereits geladenen Tage und lässt Start- und End-Tag in
 * verschiedenen Monaten anklicken.
 *
 * Die Links behalten ihr href: ohne JavaScript oder bei einem Ladefehler navigieren sie wie
 * bisher per GET.
 *
 * Konfiguration (ZhlMonthGrid(cfg)):
 *   grid        <table class="zhl-monthgrid">
 *   nav         Container mit den Links a[data-rd] und .zhl-week-label
 *   selectable  Zustände, die anklickbar sind (z. B. ['free', 'alt', 'altx'])
 *   url(rd)     URL des JSON-Endpunkts für den Monat, der rd (Y-m-d) enthält
 *   titleFor(state)          optional: title-Text einer Zelle
 *   validate(lo, hi, span)   optional: '' = ok, sonst Meldung (Spanne wird verworfen)
 *   onSelect(lo, hi, pending, message)
 *               pending = true, solange nur der Start-Tag gewählt ist (End-Tag steht noch aus)
 */
(function () {
	'use strict';

	var MAX_SPAN_DAYS = 400; // Schutz gegen Endlosschleifen; real begrenzt das Dauerlimit viel früher

	function addDays(ymd, n) {
		var d = new Date(ymd + 'T12:00:00Z');
		d.setUTCDate(d.getUTCDate() + n);
		return d.toISOString().slice(0, 10);
	}

	function spanDays(lo, hi) {
		return Math.round((Date.parse(hi + 'T12:00:00Z') - Date.parse(lo + 'T12:00:00Z')) / 86400000) + 1;
	}

	function ZhlMonthGrid(cfg) {
		var grid = cfg.grid;
		var tbody = grid.tBodies[0];
		var nav = cfg.nav;
		var label = nav ? nav.querySelector('.zhl-week-label') : null;
		var states = {}; // Y-m-d → Zustand, über alle bisher geladenen Monate
		var anchor = null; // gewählter Start-Tag, solange der End-Tag aussteht
		var selLo = null, selHi = null;
		var loadToken = 0;

		function isSelectable(state) { return cfg.selectable.indexOf(state) !== -1; }

		function harvest() {
			tbody.querySelectorAll('td.zhl-mg-cell[data-date]').forEach(function (td) {
				var m = /(?:^|\s)s-([a-z]+)/.exec(td.className);
				states[td.getAttribute('data-date')] = m ? m[1] : '';
			});
		}

		function paint() {
			tbody.querySelectorAll('td.zhl-mg-cell[data-day]').forEach(function (td) {
				var d = td.getAttribute('data-day');
				td.classList.toggle('sel', selLo !== null && d >= selLo && d <= selHi);
				td.classList.toggle('anchor', anchor !== null && d === anchor);
			});
		}

		/** Sind ALLE Tage lo..hi bekannt und wählbar? Unbekannte (nie geladene) Tage zählen als Lücke. */
		function contiguous(lo, hi) {
			var d = lo;
			for (var i = 0; i < MAX_SPAN_DAYS; i++) {
				if (!isSelectable(states[d])) { return false; }
				if (d === hi) { return true; }
				d = addDays(d, 1);
			}
			return false;
		}

		function select(lo, hi, message) {
			selLo = lo; selHi = hi;
			paint();
			if (cfg.onSelect) { cfg.onSelect(lo, hi, anchor !== null, message || ''); }
		}

		function setOneDay(day, message) {
			anchor = day;
			select(day, day, message);
		}

		grid.addEventListener('click', function (ev) {
			var td = ev.target.closest('td.zhl-mg-cell[data-day]');
			if (!td || !tbody.contains(td)) { return; }
			var day = td.getAttribute('data-day');
			if (anchor === null || day === anchor) { setOneDay(day); return; }
			var lo = (anchor <= day) ? anchor : day, hi = (anchor <= day) ? day : anchor;
			if (!contiguous(lo, hi)) {
				setOneDay(day, 'Dazwischen liegt ein belegter oder nicht buchbarer Tag.');
				return;
			}
			var msg = cfg.validate ? cfg.validate(lo, hi, spanDays(lo, hi)) : '';
			if (msg) { setOneDay(day, msg); return; }
			anchor = null;
			select(lo, hi);
		});

		function render(cal) {
			var html = document.createDocumentFragment();
			(cal.weeks || []).forEach(function (week) {
				var tr = document.createElement('tr');
				week.forEach(function (c) {
					var td = document.createElement('td');
					var cls = 'zhl-mg-cell s-' + c.state;
					if (!c.inMonth) { cls += ' out'; }
					if (c.weekend) { cls += ' wknd'; }
					td.className = cls;
					td.setAttribute('data-date', c.date);
					if (isSelectable(c.state)) { td.setAttribute('data-day', c.date); }
					var t = cfg.titleFor ? cfg.titleFor(c.state) : '';
					if (t) { td.title = t; }
					td.textContent = String(c.dom);
					tr.appendChild(td);
				});
				html.appendChild(tr);
			});
			tbody.innerHTML = '';
			tbody.appendChild(html);
			if (label && cal.monthLabel) { label.textContent = cal.monthLabel; }
			if (nav) {
				var map = { prev: cal.prevMonth, today: cal.thisMonth, next: cal.nextMonth };
				nav.querySelectorAll('a[data-rd]').forEach(function (a) {
					var v = map[a.getAttribute('data-nav')];
					if (!v) { return; }
					a.setAttribute('data-rd', v);
					a.href = a.href.replace(/([?&]rd=)[0-9-]*/, '$1' + v);
				});
			}
			harvest();
			paint();
		}

		function load(rd, fallbackHref) {
			var token = ++loadToken;
			grid.setAttribute('aria-busy', 'true');
			fetch(cfg.url(rd), { headers: { 'X-Requested-With': 'fetch' }, credentials: 'same-origin' })
				.then(function (r) { if (!r.ok) { throw new Error('http'); } return r.json(); })
				.then(function (j) {
					if (token !== loadToken) { return; }
					if (!j || j.error || !j.cal) { throw new Error('data'); }
					grid.removeAttribute('aria-busy');
					render(j.cal);
				})
				.catch(function () {
					if (token !== loadToken) { return; }
					// Wie vor 11/2026: Seite per GET laden (Auswahl geht dann verloren, Buchen klappt).
					window.location.href = fallbackHref;
				});
		}

		if (nav) {
			nav.addEventListener('click', function (ev) {
				var a = ev.target.closest('a[data-rd]');
				if (!a || ev.ctrlKey || ev.metaKey || ev.shiftKey || ev.button === 1) { return; }
				ev.preventDefault();
				load(a.getAttribute('data-rd'), a.href);
			});
		}

		harvest();

		return {
			/** Vorauswahl setzen (z. B. Re-Render nach POST-Fehler). */
			select: function (lo, hi) { anchor = null; select(lo, hi || lo); }
		};
	}

	window.ZhlMonthGrid = ZhlMonthGrid;
})();
