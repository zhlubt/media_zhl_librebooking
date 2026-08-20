{* ZHL — „Mehrere Geräte desselben Typs" (Weg 2).
   Schritt 1 (Mode 'chooser'): Typ, Anzahl, Modellwahl.
   Schritt 2+3: das Bundle-Formular bzw. die Erfolgsseite — dasselbe Template wie die
   Bundle-Buchung, nur mit eigenem Formular-Ziel und eigenem Zurück-Link. Damit erbt dieser
   Weg Kalender, Abholung, Einführung, Rückgabe und Dauerlimits ohne eine Zeile Duplikat. *}
{if $Mode == 'chooser'}
	{include file='globalheader.tpl'}
	{cssfile src="css/zhl-dashboard.css"}

	<div class="zhl-dash">
		<div class="zhl-dash-head">
			<div>
				<div class="zhl-uplabel">Medienausleihe ZHL</div>
				<h1 class="zhl-h1">Mehrere Geräte auf einmal</h1>
				<p class="zhl-sub">Für Seminare und Gruppen: mehrere Geräte desselben Typs in <strong>einer</strong>
					Buchung — ein Abholtermin, eine Rückgabe, eine Genehmigung.</p>
			</div>
		</div>

		<a class="zhl-back" href="{$Path}zhl-dashboard.php">← zurück zur Übersicht</a>

		{if !$Types}
			<div class="zhl-book-card" style="max-width:640px;">
				<p>Für dich ist derzeit kein Geräte-Typ mit mehreren Einheiten freigeschaltet.
					Einzelne Geräte buchst du über die <a href="{$Path}zhl-dashboard.php">Geräteübersicht</a>.</p>
			</div>
		{else}
			<form class="zhl-book-card" method="get" action="{$Path}zhl-mehrfach-book.php" style="max-width:640px;">
				<div class="zhl-uplabel">1 · Was brauchst du?</div>
				<div class="zhl-field" style="margin-top:10px;">
					<label class="zhl-label" for="typ">Geräte-Typ</label>
					<select class="zhl-input" name="typ" id="typ" required>
						<option value="">– bitte wählen –</option>
						{foreach from=$Types item=t}
							<option value="{$t.type|escape}" data-count="{$t.count}" data-models='{$t.models|@json_encode|escape}'>{$t.type|escape} ({$t.count} Stück)</option>
						{/foreach}
					</select>
				</div>

				<div class="zhl-field" style="margin-top:12px;">
					<label class="zhl-label" for="anzahl">Anzahl</label>
					<input class="zhl-input" type="number" name="anzahl" id="anzahl" min="1" max="50" value="3" required style="max-width:120px;">
					<p class="zhl-muted zhl-small" style="margin-top:4px;" id="anzahl-hint">Wie viele Geräte dieses Typs brauchst du gleichzeitig?
						Das Maximum ist der gesamte Bestand — wer „alle" braucht, trägt einfach die Höchstzahl ein.</p>
				</div>

				<div class="zhl-field" style="margin-top:12px;">
					<label class="zhl-label" for="modell">Modell</label>
					<select class="zhl-input" name="modell" id="modell">
						<option value="gleich">Egal welches — aber alle gleich</option>
						<option value="egal">Egal, gemischt ist in Ordnung</option>
					</select>
					<p class="zhl-muted zhl-small" id="modell-hint" style="margin-top:4px;">
						„Alle gleich" sucht eine Modellfamilie, von der genug Einheiten frei sind — praktisch,
						wenn alle Teilnehmenden dieselbe Bedienung haben sollen.
					</p>
				</div>

				<div class="zhl-book-actions" style="margin-top:16px;">
					<button type="submit" class="zhl-btn">Weiter zum Zeitraum</button>
				</div>
			</form>

			<script>
			(function () {
				var typ = document.getElementById('typ');
				var modell = document.getElementById('modell');
				if (!typ || !modell) { return; }
				// Die konkreten Modelle hängen am gewählten Typ — erst danach lässt sich „genau dieses
				// Modell" anbieten. Ohne Auswahl bleiben nur die beiden Strategien stehen.
				var anzahl = document.getElementById('anzahl');
				var anzahlHint = document.getElementById('anzahl-hint');
				function rebuild() {
					var opt = typ.options[typ.selectedIndex];
					// Obergrenze = Bestand des gewählten Typs. „Alle Geräte" ist damit einfach der
					// Höchstwert — eine eigene Option dafür wäre nur ein zweiter Weg zum selben Ziel.
					var bestand = parseInt(opt && opt.getAttribute('data-count') || '0', 10);
					if (anzahl && bestand > 0) {
						anzahl.max = String(bestand);
						if (parseInt(anzahl.value, 10) > bestand) { anzahl.value = String(bestand); }
						if (anzahlHint) {
							anzahlHint.textContent = 'Vom Typ „' + (opt.value || '—') + '" gibt es insgesamt '
								+ bestand + ' Geräte. Wer alle braucht, trägt ' + bestand + ' ein.';
						}
					}
					var models = [];
					try { models = JSON.parse(opt && opt.getAttribute('data-models') || '[]'); } catch (e) { models = []; }
					var keep = modell.value;
					modell.innerHTML = '';
					var o1 = document.createElement('option'); o1.value = 'gleich'; o1.textContent = 'Egal welches — aber alle gleich';
					var o2 = document.createElement('option'); o2.value = 'egal'; o2.textContent = 'Egal, gemischt ist in Ordnung';
					modell.appendChild(o1); modell.appendChild(o2);
					models.forEach(function (m) {
						if (!m.name || m.name === '—') { return; }
						var o = document.createElement('option');
						o.value = m.name;
						o.textContent = 'Genau dieses Modell: ' + m.name + ' (' + m.count + ' Stück)';
						modell.appendChild(o);
					});
					modell.value = keep;
					if (!modell.value) { modell.value = 'gleich'; }
				}
				typ.addEventListener('change', rebuild);
				rebuild();
			})();
			</script>
		{/if}
	</div>

	{include file='globalfooter.tpl'}
{else}
	{include file='zhl-bundle-book.tpl'}
{/if}
