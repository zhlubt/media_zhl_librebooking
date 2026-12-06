/*
 * ZHL — „Eigenes Paket" (11/2026): Geräte-Korb in der Geräteübersicht.
 *
 * Jede paketfähige Gerätekarte hat „+ Paket". Der Korb sammelt nach MODELL (data-key = Typ|Modell):
 * zweimal ein „DJI Mic" angeklickt ergibt die Zeile „2× DJI Mic". Plus/Minus bis zum Bestand des
 * Modells (data-max). „Zeitraum wählen" öffnet zhl-paket-book.php mit pos[<resource_id>]=<Anzahl>;
 * dort wird alles in EINER Reservierung gebucht.
 *
 * Der Korb liegt im localStorage dieses Browsers (überlebt Kategorie-/Suchwechsel und Reloads) und
 * wird nach erfolgreicher Paketbuchung geleert. Ohne localStorage funktioniert er nur bis zum
 * nächsten Seitenwechsel.
 */
(function () {
	'use strict';

	var KEY = 'zhlPaket';
	var MAX_LINES = 30; // gleiche Grenze wie ZhlPaketBookPresenter::MAX_POSITIONEN
	var bar = document.getElementById('zhl-paketbar');
	var list = document.getElementById('zhl-paket-list');
	var go = document.getElementById('zhl-paket-go');
	var clearBtn = document.getElementById('zhl-paket-clear');
	if (!bar || !list || !go) { return; }

	var memory = null; // Rückfall, wenn localStorage gesperrt ist

	/** Nur wohlgeformte Zeilen übernehmen — der Speicher kann veraltet oder von Hand verändert sein. */
	function clean(data) {
		var out = { v: 1, items: {} };
		var src = (data && data.items && typeof data.items === 'object') ? data.items : {};
		Object.keys(src).slice(0, MAX_LINES).forEach(function (k) {
			var it = src[k];
			if (!it || typeof it !== 'object') { return; }
			var rid = parseInt(it.rid, 10), max = parseInt(it.max, 10), qty = parseInt(it.qty, 10);
			if (!(rid > 0)) { return; }
			max = max > 0 ? Math.min(max, 50) : 1;
			out.items[k] = {
				rid: rid,
				label: String(it.label || ''),
				type: String(it.type || ''),
				max: max,
				qty: Math.max(1, Math.min(max, qty > 0 ? qty : 1))
			};
		});
		return out;
	}

	function load() {
		try {
			var raw = localStorage.getItem(KEY);
			if (raw) { return clean(JSON.parse(raw)); }
		} catch (e) { /* gesperrt oder kaputt → leer bzw. Speicher im RAM */ }
		return clean(memory);
	}

	function save(data) {
		memory = data;
		try { localStorage.setItem(KEY, JSON.stringify(data)); } catch (e) { /* nur im RAM */ }
	}

	function keys(data) {
		return Object.keys(data.items).sort(function (a, b) {
			var x = data.items[a], y = data.items[b];
			return (x.type + x.label).localeCompare(y.type + y.label, 'de');
		});
	}

	function el(tag, cls, text) {
		var n = document.createElement(tag);
		if (cls) { n.className = cls; }
		if (text !== undefined) { n.textContent = text; }
		return n;
	}

	function render() {
		var data = load();
		var ks = keys(data);
		list.innerHTML = '';
		var total = 0;
		var params = [];
		ks.forEach(function (k) {
			var it = data.items[k];
			total += it.qty;
			params.push('pos%5B' + encodeURIComponent(it.rid) + '%5D=' + encodeURIComponent(it.qty));

			var li = el('li');
			var name = el('span', 'zhl-paket-name', it.label);
			name.appendChild(el('small', '', it.type));
			li.appendChild(name);

			var q = el('span', 'zhl-paket-qty');
			var minus = el('button', '', '−');
			minus.type = 'button';
			minus.setAttribute('aria-label', 'Eins weniger: ' + it.label);
			minus.disabled = it.qty <= 1;
			minus.addEventListener('click', function () { change(k, -1); });
			var out = el('output', '', String(it.qty));
			var plus = el('button', '', '+');
			plus.type = 'button';
			plus.setAttribute('aria-label', 'Eins mehr: ' + it.label);
			plus.disabled = it.qty >= it.max;
			plus.title = it.qty >= it.max ? ('Mehr als ' + it.max + ' gibt es von diesem Modell nicht.') : '';
			plus.addEventListener('click', function () { change(k, 1); });
			q.appendChild(minus); q.appendChild(out); q.appendChild(plus);
			li.appendChild(q);

			var del = el('button', 'zhl-paket-del', '×');
			del.type = 'button';
			del.setAttribute('aria-label', 'Aus dem Paket entfernen: ' + it.label);
			del.addEventListener('click', function () { remove(k); });
			li.appendChild(del);
			list.appendChild(li);
		});
		go.href = (bar.getAttribute('data-href') || 'zhl-paket-book.php') + (params.length ? '?' + params.join('&') : '');
		bar.hidden = ks.length === 0;
		document.body.classList.toggle('zhl-has-paketbar', ks.length > 0);
		document.querySelectorAll('.zhl-paket-add').forEach(function (b) {
			var inCart = !!data.items[b.getAttribute('data-key')];
			b.classList.toggle('is-in', inCart);
			b.setAttribute('aria-pressed', inCart ? 'true' : 'false');
		});
		return total;
	}

	function change(k, delta) {
		var data = load();
		var it = data.items[k];
		if (!it) { return; }
		it.qty = Math.max(1, Math.min(it.max, it.qty + delta));
		save(data);
		render();
	}

	function remove(k) {
		var data = load();
		delete data.items[k];
		save(data);
		render();
	}

	document.addEventListener('click', function (ev) {
		var b = ev.target.closest('.zhl-paket-add');
		if (!b) { return; }
		var k = b.getAttribute('data-key');
		var max = Math.max(1, parseInt(b.getAttribute('data-max') || '1', 10) || 1);
		var data = load();
		var it = data.items[k];
		if (it) {
			it.max = max;
			it.qty = Math.min(max, it.qty + 1);
		} else {
			if (Object.keys(data.items).length >= MAX_LINES) {
				var head = bar.querySelector('.zhl-paketbar-head .zhl-muted');
				if (head) { head.textContent = 'Mehr als ' + MAX_LINES + ' verschiedene Geräte passen nicht in ein Paket.'; }
				return;
			}
			data.items[k] = {
				rid: parseInt(b.getAttribute('data-rid'), 10),
				label: b.getAttribute('data-label') || '',
				type: b.getAttribute('data-type') || '',
				qty: 1,
				max: max
			};
		}
		save(data);
		render();
	});

	if (clearBtn) {
		clearBtn.addEventListener('click', function () {
			save({ v: 1, items: {} });
			render();
		});
	}

	// Korb kann in einem anderen Tab geändert worden sein (z. B. nach dem Buchen geleert).
	window.addEventListener('storage', function (ev) { if (ev.key === KEY) { memory = null; render(); } });

	render();
})();
