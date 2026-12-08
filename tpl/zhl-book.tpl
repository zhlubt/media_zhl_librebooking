{include file='globalheader.tpl'}
{cssfile src="css/zhl-dashboard.css"}

<div class="zhl-dash">

	{if $Mode == 'success'}
		<div class="zhl-dash-head">
			<div>
				<div class="zhl-uplabel">Medienausleihe ZHL</div>
				<h1 class="zhl-h1"><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg> Buchung bestätigt</h1>
			</div>
		</div>
		<div class="zhl-book-card" style="max-width:560px;">
			<p class="zhl-sub">Deine Reservierung ist angelegt.</p>
			{if $ReferenceNumber}<p>Buchungsnummer: <strong>{$ReferenceNumber|escape}</strong></p>{/if}
			{if $BookedDevices}
				<p style="margin:10px 0 0;">Reserviert{if $BookedDevices|@count > 1}e Geräte{/if}:
					{foreach from=$BookedDevices item=dev name=bd}<strong>{$dev|escape}</strong>{if !$smarty.foreach.bd.last}, {/if}{/foreach}
				</p>
				<p class="zhl-muted zhl-small" style="margin:4px 0 0;">Bitte genau dieses Gerät abholen — der Name steht auf dem Gerät.</p>
			{/if}
			{if $Warning}<div class="zhl-ueb-item req" style="margin:10px 0;"><strong><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg> Bitte beachten</strong> <span class="zhl-muted zhl-small">{$Warning|escape}</span></div>{/if}
			{include file='zhl-mediainfo.tpl' MediaInfos=$MediaInfos}
			<div class="zhl-book-actions" style="display:flex; gap:10px; flex-wrap:wrap;">
				<a class="zhl-btn" href="{$Path}zhl-bookings.php"><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg> Meine Buchungen</a>
				<a class="zhl-btn zhl-btn-ghost" href="{$Path}zhl-dashboard.php">Weiteres Gerät buchen</a>
			</div>
		</div>

	{elseif $Mode == 'ersatz'}
		{* Zwischenschritt: Wunschgerät belegt, gleichwertige Einheit frei — einmal bestätigen. *}
		<div class="zhl-dash-head">
			<div>
				<div class="zhl-uplabel">Medienausleihe ZHL</div>
				<h1 class="zhl-h1">{if $GleichesModell}Anderes Exemplar verfügbar{else}Anderes Modell verfügbar{/if}</h1>
				<p class="zhl-sub">Dein Wunschgerät ist in diesem Zeitraum belegt.
					{if $GleichesModell}Ein weiteres Exemplar <strong>desselben Modells</strong> ist frei.{else}Frei ist nur ein <strong>anderes Modell</strong> desselben Geräte-Typs.{/if}</p>
			</div>
		</div>

		<div class="zhl-book-card" style="max-width:620px;">
			<div class="zhl-ueb-item req" style="margin-bottom:14px;">
				<strong>{if $GleichesModell}Bitte prüfen — du bekommst ein anderes Exemplar als angeklickt.{else}Achtung — du bekommst ein ANDERES MODELL als angeklickt.{/if}</strong>
			</div>
			<table style="width:100%;margin-bottom:14px;border-collapse:collapse;">
				<tr><td class="zhl-muted" style="width:190px;">Angeklickt</td><td><s>{$WunschName|escape}</s>{if $WunschModell != ''} <span class="zhl-muted">({$WunschModell|escape})</span>{/if}</td></tr>
				<tr><td class="zhl-muted">Du bekommst</td><td><strong>{$ErsatzName|escape}</strong>{if $ErsatzModell != ''} <span class="zhl-muted">({$ErsatzModell|escape})</span>{/if}</td></tr>
				<tr><td class="zhl-muted">Zeitraum</td><td>{$Zeitraum|escape}</td></tr>
				{if $ProjectTitle != ''}<tr><td class="zhl-muted">Vorhaben</td><td>{$ProjectTitle|escape}</td></tr>{/if}
			</table>
			<p class="zhl-muted zhl-small">
				{if $GleichesModell}
					Gleiches Modell, andere Einheit — Bedienung und Zubehör sind identisch. Beide Geräte haben
					dieselben Ausleih-, Übergabe- und Einführungsregeln.
				{else}
					<strong>{$WunschModell|escape}</strong> und <strong>{$ErsatzModell|escape}</strong> sind
					verschiedene Modelle: Bedienung, Controller und Zubehör können sich deutlich unterscheiden.
					Die Ausleih-, Übergabe- und Einführungsregeln sind gleich. Wenn du auf das angeklickte Modell
					angewiesen bist, wähle bitte einen anderen Zeitraum.
				{/if}
			</p>
			<form method="post" action="zhl-book.php" style="margin-top:14px;">
				{csrf_token}
				{foreach from=$Carry key=cKey item=cVal}
					<input type="hidden" name="{$cKey|escape}" value="{$cVal|escape}">
				{/foreach}
				<input type="hidden" name="ersatz_ok" value="{$ErsatzId|escape}">
				<div style="display:flex; gap:10px; flex-wrap:wrap;">
					<button type="submit" class="zhl-btn">Ja, {$ErsatzName|escape} buchen</button>
					<a class="zhl-btn zhl-btn-ghost" href="{$Path}zhl-book.php?rid={$ResourceId}&amp;sid={$ScheduleId}">Anderen Zeitraum wählen</a>
				</div>
			</form>
		</div>

	{else}
		<div class="zhl-dash-head">
			<div>
				<div class="zhl-uplabel">Medienausleihe ZHL</div>
				<h1 class="zhl-h1">Buchung</h1>
				<p class="zhl-sub">Prüfe dein Gerät und den Zeitraum und wähle, ob du <strong>abholst</strong> oder eine <strong>Einführung</strong> brauchst.</p>
			</div>
		</div>

		<a class="zhl-back" href="{$Path}zhl-dashboard.php">← zurück zur Geräteauswahl</a>

		{if $Errors}
			<div class="zhl-book-errors">
				<strong>Buchung nicht möglich:</strong>
				<ul>{foreach from=$Errors item=e}<li>{$e|escape}</li>{/foreach}</ul>
			</div>
		{/if}

		<div class="zhl-book-grid">
			{* Gerät *}
			<div class="zhl-book-card">
				<div class="zhl-uplabel">Dein Gerät</div>
				{if $ResourceType}
					<h2 class="zhl-h2">{$ResourceType|escape}</h2>
					<div class="zhl-card-sub">{$ResourceName|escape}</div>
				{else}
					<h2 class="zhl-h2">{$ResourceName|escape}</h2>
				{/if}
				{if $ScheduleName}<div class="zhl-muted zhl-small" style="margin-top:6px;">Kategorie: {$ScheduleName|escape}</div>{/if}
				{if $MinNoticeDays > 0}
					<div class="zhl-vorlauf-note" style="margin-top:10px;"><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg> Vorlauf {$MinNoticeDays} Tage — frühester Start: <strong>{$EarliestLabel}</strong></div>
				{/if}
			</div>

			{* Buchungs-Formular *}
			<form class="zhl-book-card" method="post" action="{$Path}zhl-book.php" data-maxnutzung="{$MaxNutzungDays}" data-maxpuffer="{$MaxPufferDays}">
				{csrf_token}
				<input type="hidden" name="resourceId" value="{$ResourceId}">
				<input type="hidden" name="scheduleId" value="{$ScheduleId}">
				{if $AusnahmeToken}<input type="hidden" name="ausnahme_token" value="{$AusnahmeToken|escape}">{/if}

				<div class="zhl-uplabel">Projekt</div>
				<div class="zhl-field" style="margin-bottom:16px;">
					<label>Titel des Projekts <span class="zhl-req">*</span></label>
					<input class="zhl-input" type="text" name="projectTitle" maxlength="120" required
						placeholder="z. B. Podcast-Aufnahme Lehrstuhl XY" value="{$ProjectTitle|escape}">
					<div class="zhl-muted zhl-small" style="margin-top:4px;">Wofür leihst du das Gerät? Erscheint in deiner Buchung.</div>
				</div>

				<div class="zhl-uplabel">Zeitraum</div>
				{if $Picker.mode == 'slot'}
					{* Wochen-Raster: freie Zeitspanne anklicken (Start- und End-Feld). Beliebige Länge. *}
					<input type="hidden" name="slotDay" id="slotDay" value="">
					<input type="hidden" name="slotBegin" id="slotBegin" value="">
					<input type="hidden" name="slotEnd" id="slotEnd" value="">
					<div class="zhl-week-nav">
						<a class="zhl-btn zhl-btn-ghost zhl-btn-sm" href="{$Path}zhl-book.php?rid={$ResourceId}&amp;sid={$ScheduleId}&amp;rd={$Picker.grid.prevWeek}">‹ Zurück</a>
						<a class="zhl-btn zhl-btn-ghost zhl-btn-sm" href="{$Path}zhl-book.php?rid={$ResourceId}&amp;sid={$ScheduleId}&amp;rd={$Picker.grid.thisWeek}">Diese Woche</a>
						<span class="zhl-week-label">{$Picker.grid.weekLabel}</span>
						<a class="zhl-btn zhl-btn-ghost zhl-btn-sm" href="{$Path}zhl-book.php?rid={$ResourceId}&amp;sid={$ScheduleId}&amp;rd={$Picker.grid.nextWeek}">Weiter ›</a>
					</div>
					<div class="zhl-grid-scroll">
						<table class="zhl-weekgrid">
							<thead><tr><th></th>{foreach from=$Picker.grid.hours item=h}<th>{$h}</th>{/foreach}</tr></thead>
							<tbody>
								{foreach from=$Picker.grid.days item=d}
									<tr{if $d.weekend} class="zhl-wg-weekend"{/if}>
										<th class="zhl-wg-day">{$d.label}{if $d.weekend} <span class="zhl-wg-tp" title="Zugang nur mit freigeschaltetem Transponder"><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="7.5" cy="15.5" r="5.5"/><path d="m21 2-9.6 9.6"/><path d="m15.5 7.5 3 3L22 7l-3-3"/></svg></span>{/if}<br><span>{$d.dm}</span></th>
										{foreach from=$d.cells item=c}
											<td class="zhl-wg-cell s-{$c.state}" {if $c.state == 'free' || $c.state == 'alt' || $c.state == 'altx'}data-day="{$d.date}" data-b="{$c.h}" data-e="{$c.he}"{/if}{if $c.state == 'alt'} title="{$ResourceName|escape} ist in dieser Stunde belegt — du bekommst ein anderes Exemplar desselben Modells."{elseif $c.state == 'altx'} title="{$ResourceName|escape} ist in dieser Stunde belegt. Frei ist nur ein ANDERES MODELL desselben Geräte-Typs — welches, siehst du vor dem Buchen."{/if}></td>
										{/foreach}
									</tr>
								{/foreach}
							</tbody>
						</table>
					</div>
					<div class="zhl-wg-legend zhl-muted zhl-small">
						<span><i class="lg lg-free"></i> dieses Gerät frei</span>
						<span><i class="lg lg-alt"></i> belegt — anderes Exemplar desselben Modells frei</span>
						<span><i class="lg lg-altx"></i> belegt — nur ein <em>anderes Modell</em> frei</span>
						<span><i class="lg lg-busy"></i> alle Geräte dieses Typs belegt</span>
						<span><i class="lg lg-past"></i> nicht buchbar</span>
						<span><i class="lg lg-sel"></i> deine Auswahl</span>
						<strong id="zhl-sel-label" style="margin-left:auto;">Klicke Start- und End-Feld an einem Tag.</strong>
					</div>
					{if $Picker.grid.hasWeekend}<div class="zhl-muted zhl-small" style="margin-top:6px;"><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="7.5" cy="15.5" r="5.5"/><path d="m21 2-9.6 9.6"/><path d="m15.5 7.5 3 3L22 7l-3-3"/></svg> Wochenende (Sa/So): Zugang nur mit für das Gebäude freigeschaltetem Transponder.</div>{/if}
				{else}
					{* Tagesmodus: Monats-Kalender — Start- und End-Tag anklicken (zusammenhängende Spanne). *}
					<input type="hidden" name="dayStart" id="dayStart" value="">
					<input type="hidden" name="dayEnd" id="dayEnd" value="">
					<div class="zhl-week-nav">
						<a class="zhl-btn zhl-btn-ghost zhl-btn-sm" data-nav="prev" data-rd="{$Picker.cal.prevMonth}" href="{$Path}zhl-book.php?rid={$ResourceId}&amp;sid={$ScheduleId}&amp;rd={$Picker.cal.prevMonth}">‹ Zurück</a>
						<a class="zhl-btn zhl-btn-ghost zhl-btn-sm" data-nav="today" data-rd="{$Picker.cal.thisMonth}" href="{$Path}zhl-book.php?rid={$ResourceId}&amp;sid={$ScheduleId}&amp;rd={$Picker.cal.thisMonth}">Heute</a>
						<span class="zhl-week-label">{$Picker.cal.monthLabel}</span>
						<a class="zhl-btn zhl-btn-ghost zhl-btn-sm" data-nav="next" data-rd="{$Picker.cal.nextMonth}" href="{$Path}zhl-book.php?rid={$ResourceId}&amp;sid={$ScheduleId}&amp;rd={$Picker.cal.nextMonth}">Weiter ›</a>
					</div>
					<table class="zhl-monthgrid" data-resource-name="{$ResourceName|escape}">
						<thead><tr><th>Mo</th><th>Di</th><th>Mi</th><th>Do</th><th>Fr</th><th class="wknd">Sa</th><th class="wknd">So</th></tr></thead>
						<tbody>
							{foreach from=$Picker.cal.weeks item=week}
								<tr>
									{foreach from=$week item=c}
										<td class="zhl-mg-cell s-{$c.state}{if !$c.inMonth} out{/if}{if $c.weekend} wknd{/if}" data-date="{$c.date}"{if $c.state == 'free' || $c.state == 'alt' || $c.state == 'altx'} data-day="{$c.date}"{/if}{if $c.state == 'alt'} title="{$ResourceName|escape} ist an diesem Tag belegt — du bekommst ein anderes Exemplar desselben Modells."{elseif $c.state == 'altx'} title="{$ResourceName|escape} ist an diesem Tag belegt. Frei ist nur ein ANDERES MODELL desselben Geräte-Typs — welches, siehst du vor dem Buchen."{/if}>{$c.dom}</td>
									{/foreach}
								</tr>
							{/foreach}
						</tbody>
					</table>
					<div class="zhl-wg-legend zhl-muted zhl-small">
						<span><i class="lg lg-free"></i> dieses Gerät frei</span>
						<span><i class="lg lg-alt"></i> belegt — anderes Exemplar desselben Modells frei</span>
						<span><i class="lg lg-altx"></i> belegt — nur ein <em>anderes Modell</em> frei</span>
						<span><i class="lg lg-busy"></i> alle Geräte dieses Typs belegt</span>
						<span><i class="lg lg-past"></i> nicht buchbar</span>
						<span><i class="lg lg-sel"></i> deine Auswahl</span>
						<strong id="zhl-day-label" style="margin-left:auto;">Klicke Start- und End-Tag an.</strong>
					</div>
					<div class="zhl-muted zhl-small" style="margin-top:6px;">Der Zeitraum darf über das Monatsende gehen: Start-Tag anklicken, mit „Weiter ›“ blättern, End-Tag anklicken.</div>
					<div class="zhl-muted zhl-small" id="zhl-day-wknd" style="margin-top:6px;display:none;"><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="7.5" cy="15.5" r="5.5"/><path d="m21 2-9.6 9.6"/><path d="m15.5 7.5 3 3L22 7l-3-3"/></svg> Wochenende (Sa/So) im Zeitraum: Zugang nur mit für das Gebäude freigeschaltetem Transponder.</div>
				{/if}

				<div class="zhl-uplabel" style="margin-top:16px;">Übergabe & Einführung</div>
				<div class="zhl-ueb">
					{if $Abholung == 'nicht_noetig'}
						<div class="zhl-ueb-item"><strong><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="7.5" cy="15.5" r="5.5"/><path d="m21 2-9.6 9.6"/><path d="m15.5 7.5 3 3L22 7l-3-3"/></svg> Keine Abholung nötig</strong> <span class="zhl-muted zhl-small">Zugang z. B. über Schlüsseltresor.</span></div>
					{elseif $Abholung == 'abholen_persoenlich'}
						<div class="zhl-ueb-item"><strong><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16.5 9.4 7.5 4.21"/><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/></svg> Abholung – persönlich</strong> <span class="zhl-muted zhl-small">{if $Abholort}Ort: {$Abholort|escape} · {/if}Dieses Gerät wird persönlich übergeben.</span></div>
					{else}
						<div class="zhl-ueb-item"><strong><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16.5 9.4 7.5 4.21"/><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/></svg> Abholung</strong>{if $Abholort} <span class="zhl-muted zhl-small">Ort: {$Abholort|escape}</span>{/if}</div>
					{/if}

					{* „Zusammen oder getrennt" — nur wenn eine Einführung ansteht UND eine Abholung greift.
					   Zusammen = ein Termin (der Einführungs-Slot) deckt Einführung + Abholung ab. *}
					{if $CombineEligible}
						<div class="zhl-handovermode" style="margin:14px 0;">
							<div class="zhl-uplabel">Einführung und Abholung</div>
							<label class="zhl-attr-check">
								<input type="radio" name="handover_mode" value="zusammen" class="zhl-hm-radio"{if $HandoverMode != 'getrennt'} checked{/if}>
								<span><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg> Zusammen <span class="zhl-muted zhl-small">— ein gemeinsamer Termin für Einführung und Abholung</span></span>
							</label>
							<label class="zhl-attr-check">
								<input type="radio" name="handover_mode" value="getrennt" class="zhl-hm-radio"{if $HandoverMode == 'getrennt'} checked{/if}>
								<span><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg> Getrennt <span class="zhl-muted zhl-small">— Einführung und Abholung an zwei verschiedenen Terminen</span></span>
							</label>
							<div class="zhl-combined-note zhl-ueb-item ok" style="display:none; margin-top:8px;">
								<strong>✓ Ein Termin genügt</strong> <span class="zhl-muted zhl-small">Der unten gewählte Einführungstermin ist zugleich der Abholtermin — du bekommst das Gerät direkt im Anschluss.</span>
							</div>
						</div>
					{else}
						<input type="hidden" name="handover_mode" value="getrennt">
					{/if}

					{* Fulfillment-Wahl (C2): persönliche Abholung vs. Hauspost vs. Hausdienst — je nach Geräte-Flags.
					   Hausdienst (2026-10-21) = einzeln beauftragter Transport großer Teile (Flipchart, Pinnwand). *}
					{if $Hauspost && $Hauspost.allowed}
						<div class="zhl-fulfillment" style="margin:14px 0;">
							<div class="zhl-uplabel">Wie möchtest du das Material erhalten?</div>
							<label class="zhl-attr-check">
								<input type="radio" name="fulfillment" value="pickup" class="zhl-ff-radio"{if $Fulfillment == 'pickup'} checked{/if}>
								<span>{if $Abholung == 'ablageort'}<svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg> Am Ablageort abholen{elseif $Abholung == 'nicht_noetig'}<svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg> Selbst abholen (vor Ort){else}<svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16.5 9.4 7.5 4.21"/><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/></svg> Persönlich abholen{/if}</span>
							</label>
							{if $Hauspost.hauspost}
							<label class="zhl-attr-check">
								<input type="radio" name="fulfillment" value="hauspost" class="zhl-ff-radio"{if $Fulfillment == 'hauspost'} checked{/if}>
								<span><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-10 5L2 7"/></svg> Per Hauspost verschicken</span>
							</label>
							{/if}
							{if $Hauspost.hausdienst}
							<label class="zhl-attr-check">
								<input type="radio" name="fulfillment" value="hausdienst" class="zhl-ff-radio"{if $Fulfillment == 'hausdienst'} checked{/if}>
								<span><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 18V6a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2v11a1 1 0 0 0 1 1h2"/><path d="M15 18H9"/><path d="M19 18h2a1 1 0 0 0 1-1v-3.65a1 1 0 0 0-.22-.62l-3.48-4.35A1 1 0 0 0 17.52 8H14"/><circle cx="17" cy="18" r="2"/><circle cx="7" cy="18" r="2"/></svg> Vom Hausdienst bringen lassen <span class="zhl-muted zhl-small">(für große Teile wie Flipchart oder Pinnwand)</span></span>
							</label>
							{/if}
						</div>
					{else}
						<input type="hidden" name="fulfillment" value="pickup">
					{/if}

					{* --- Block A: persönliche Abholung (Slot-Picker C1) --- *}
					<div class="zhl-ff-pickup"{if $Hauspost && $Hauspost.allowed && $Fulfillment != 'pickup'} style="display:none;"{/if}>
					{* Abhol-Slot-Picker (C1) — kompakt: Tag-Chips + scrollbare Zeit-Pills. Nur wenn Abholung nötig. *}
					{if $Pickup}
						<div id="zhl-pickup-wrap" data-mandatory="{if $Pickup.mandatory}1{else}0{/if}">
						{if $Pickup.days}
							<div class="zhl-einf-pick zhl-pickup">
								<div class="zhl-einf-head">Abholtermin wählen{if $Pickup.mandatory} <span class="zhl-req">*</span>{/if}</div>
								<div class="zhl-muted zhl-small" style="margin-bottom:8px;">Nur Termine, deren Abholung <strong>vor</strong> deinem Ausleihstart abgeschlossen ist. <strong>Ab dem Abholtag ist das Gerät für dich reserviert</strong> (nicht erst ab Nutzungsbeginn). Die Termine aktualisieren sich automatisch, sobald du den Start änderst.</div>
								<div class="zhl-pickup-daybar">
									{foreach from=$Pickup.days item=d name=pd}
										<button type="button" class="zhl-pickup-day{if $smarty.foreach.pd.first} active{/if}" data-day="{$d.date}">{$d.label|escape}</button>
									{/foreach}
								</div>
								{foreach from=$Pickup.days item=d name=pd2}
									<div class="zhl-pickup-times" data-day="{$d.date}"{if !$smarty.foreach.pd2.first} style="display:none;"{/if}>
										{foreach from=$d.slots item=s}
											<label class="zhl-pickup-pill">
												<input type="radio" name="pickup_slot" value="{$s.slot_id|escape}" {if $Pickup.selected == $s.slot_id}checked{/if} {if $Pickup.mandatory}required{/if}>
												<span>{$s.timeLabel|escape}{if $s.memberName} · {$s.memberName|escape}{/if}</span>
											</label>
										{/foreach}
									</div>
								{/foreach}
							</div>
						{elseif $Pickup.mandatory}
							<div class="zhl-ueb-item req">
								<strong><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/></svg> Kein Abholtermin vor deinem Ausleihstart frei</strong>
								<span class="zhl-muted zhl-small">{if $Pickup.earliestLabel}Frühester Termin: {$Pickup.earliestLabel}. Wähle einen späteren Ausleihstart.{else}Aktuell ist kein Abholtermin verfügbar — eine Buchung ist erst möglich, sobald Termine frei sind.{/if}</span>
							</div>
						{/if}
						</div>{* /#zhl-pickup-wrap *}
						{* „Abholtermin anfragen" (2026-10-21): passt kein Termin, wird trotzdem gebucht und das Team meldet sich. *}
						<div id="zhl-pickup-anfrage" style="margin-top:10px;">
							<label class="zhl-attr-check">
								<input type="checkbox" name="pickup_anfrage" value="1" id="zhl-pickup-anfrage-cb"{if $PickupAnfrage.checked} checked{/if}>
								<span>Kein passender Abholtermin dabei? Termin mit dem Team vereinbaren</span>
							</label>
							<div id="zhl-pickup-anfrage-box"{if !$PickupAnfrage.checked} style="display:none;"{/if}>
								<div class="zhl-field"><label>Wann kannst du das Material abholen? <span class="zhl-req">*</span></label>
									<textarea class="zhl-input" name="pickup_wunsch" rows="2" maxlength="1000" placeholder="z. B. Mo–Mi ab 14 Uhr, Do ganztags">{$PickupAnfrage.wunsch|escape}</textarea></div>
								<div class="zhl-muted zhl-small">Die Ausleihe wird gebucht, das Medien-Team schickt dir passende Abholtermine ab deinem Ausleihstart zur Auswahl.{if $Hauspost && $Hauspost.allowed} Alternativ kannst du oben {if $Hauspost.hauspost && $Hauspost.hausdienst}Hauspost oder Hausdienst{elseif $Hauspost.hausdienst}den Hausdienst{else}die Hauspost{/if} wählen.{/if}</div>
							</div>
						</div>
					{/if}
					</div>{* /.zhl-ff-pickup *}

					{* --- Block B: Hauspost-Zusatzformular (C2) — alle Felder Pflicht, wenn Hauspost gewählt --- *}
					{if $Hauspost && $Hauspost.allowed}
						<div class="zhl-ff-hauspost"{if $Fulfillment == 'pickup'} style="display:none;"{/if}>
							<div class="zhl-einf-pick">
								<div class="zhl-einf-head"><span class="zhl-ff-txt-hauspost">Angaben für den Hauspost-Versand</span><span class="zhl-ff-txt-hausdienst" style="display:none;">Angaben für den Hausdienst</span></div>
								<div class="zhl-muted zhl-small" style="margin-bottom:10px;"><span class="zhl-ff-txt-hauspost">Der Versand wird vom Medienmanager geprüft. Transport organisiert Stefan Bauernschmitt.</span><span class="zhl-ff-txt-hausdienst" style="display:none;">Der Antrag wird vom Medienmanager geprüft, der Hausdienst wird für Anlieferung und Rückholung beauftragt.</span> Bitte plane mindestens {$Hauspost.leadDays} Werktage Vorlauf ein.</div>
								<div class="zhl-field"><label>Termin des Einsatzes <span class="zhl-req">*</span></label>
									<input class="zhl-input" type="text" name="einsatz_termin" maxlength="120" value="{$Hauspost.values.einsatz_termin|escape}" placeholder="z. B. 15.07.2026, 09–13 Uhr"></div>
								<div class="zhl-field"><label>Raum des Einsatzorts <span class="zhl-req">*</span></label>
									<input class="zhl-input" type="text" name="einsatz_raum" maxlength="190" value="{$Hauspost.values.einsatz_raum|escape}" placeholder="z. B. Gebäude X, Raum 1.23"></div>
								<div class="zhl-field"><label>Titel/Name des Einsatzes <span class="zhl-req">*</span></label>
									<input class="zhl-input zhl-hp-titel" type="text" name="einsatz_titel" maxlength="190" value="{$Hauspost.values.einsatz_titel|escape}"></div>
								<div class="zhl-field"><label>Wann kann angeliefert werden? <span class="zhl-req">*</span></label>
									<input class="zhl-input" type="text" name="liefer_fenster" maxlength="190" value="{$Hauspost.values.liefer_fenster|escape}" placeholder="z. B. ab 14.07. vormittags"></div>
								<div class="zhl-field"><label>Wann kann wieder abgeholt werden? <span class="zhl-req">*</span></label>
									<input class="zhl-input" type="text" name="rueckhol_fenster" maxlength="190" value="{$Hauspost.values.rueckhol_fenster|escape}" placeholder="z. B. 16.07. nachmittags"></div>
								<div class="zhl-field"><label>Eindeutige Bezeichnung des Anlieferungsorts <span class="zhl-req">*</span></label>
									<input class="zhl-input" type="text" name="anlieferort" maxlength="190" value="{$Hauspost.values.anlieferort|escape}" placeholder="z. B. Sekretariat Gebäude X, Raum 1.01"></div>
								<div class="zhl-field"><label>Eindeutige Bezeichnung des Abholungsorts <span class="zhl-req">*</span></label>
									<input class="zhl-input" type="text" name="abholort_hauspost" maxlength="190" value="{$Hauspost.values.abholort_hauspost|escape}" placeholder="z. B. Poststelle ZHL"></div>
							</div>
						</div>
					{/if}

					{if $Einfuehrung == 'notwendig'}
						<div class="zhl-ueb-item req"><strong><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 10v6"/><path d="m2 10 10-5 10 5-10 5z"/><path d="M6 12v5c3 3 9 3 12 0v-5"/></svg> Einführung erforderlich</strong> <span class="zhl-muted zhl-small">{if $EinfuehrungTyp}Termintyp „{$EinfuehrungTyp|escape}" · {/if}vor der Nutzung persönlich nötig (auch zu früherem Termin).</span></div>
					{elseif $Einfuehrung == 'moeglich'}
						<div class="zhl-ueb-item"><strong><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 10v6"/><path d="m2 10 10-5 10 5-10 5z"/><path d="M6 12v5c3 3 9 3 12 0v-5"/></svg> Einführung möglich</strong> <span class="zhl-muted zhl-small">{if $EinfuehrungTyp}Termintyp „{$EinfuehrungTyp|escape}"{/if}</span></div>
					{/if}

					{if $Einf.mode != 'keine'}
						<div id="zhl-einf-wrap" data-required="{if $Einfuehrung == 'notwendig'}1{else}0{/if}" data-active="{if !$Einf.certified}1{else}0{/if}">
						{if $Einf.certified}
							<div class="zhl-ueb-item ok"><strong>✓ Keine Einführung nötig</strong> <span class="zhl-muted zhl-small">Du hattest schon eine Einführung oder hast dieses Gerät schon ausgeliehen. Einen Einführungstermin brauchst du nicht.</span></div>
						{elseif $Einf.days}
							<div class="zhl-einf-pick zhl-pickup">
								<div class="zhl-einf-head">Einführungstermin wählen{if $Einfuehrung == 'notwendig'} <span class="zhl-req">*</span>{/if}</div>
								<div class="zhl-muted zhl-small" style="margin-bottom:8px;">Erst Tag, dann Uhrzeit. Nur Termine <strong>vor</strong> deinem Ausleihstart. Die Termine aktualisieren sich automatisch, sobald du den Start änderst.</div>
								<div class="zhl-pickup-daybar">
									{foreach from=$Einf.days item=d name=ed}
										<button type="button" class="zhl-pickup-day{if $smarty.foreach.ed.first} active{/if}" data-day="{$d.date}">{$d.label|escape}</button>
									{/foreach}
								</div>
								{foreach from=$Einf.days item=d name=ed2}
									<div class="zhl-pickup-times" data-day="{$d.date}"{if !$smarty.foreach.ed2.first} style="display:none;"{/if}>
										{foreach from=$d.slots item=s}
											<label class="zhl-pickup-pill">
												<input type="radio" name="einf_slot" value="{$s.slot_id|escape}" {if $Einfuehrung == 'notwendig'}required{/if}>
												<span>{$s.timeLabel|escape}{if $s.memberName} · {$s.memberName|escape}{/if}</span>
											</label>
										{/foreach}
									</div>
								{/foreach}
							</div>
						{else}
							<div class="zhl-ueb-item req">
								<strong><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/></svg> Kein Einführungstermin vor deinem Ausleihstart frei</strong>
								<span class="zhl-muted zhl-small">{if $Picker.mode == 'slot'}{* ZHL 2026-09-20: Slot-Modus (Studio) — Termine fallen weg, weil das Studio in der Stunde belegt ist, nicht weil keine angeboten werden. *}Für deinen gewählten Zeitraum ist kein Einführungstermin möglich. Die Einführung findet im Studio statt und braucht eine freie Stunde vor deiner Aufnahme.{if $Einf.earliestLabel} Nächster angebotener Termin: {$Einf.earliestLabel}, zu dieser Zeit ist das Studio aber belegt.{/if} Wähle einen späteren Aufnahmetermin oder frage unten einen Einführungstermin an.{elseif $Einf.earliestLabel}Frühester Termin: {$Einf.earliestLabel}. Wähle einen späteren Ausleihstart.{else}Aktuell ist kein Einführungstermin verfügbar — eine Buchung ist erst möglich, sobald Termine frei sind.{/if}</span>
							</div>
						{/if}
						</div>{* /#zhl-einf-wrap *}
						{if !$Einf.certified}
							{* Immer sichtbar für nicht-eingeführte Nutzer (auch wenn Slots frei sind): Wunschtermin-Anfrage
							   für die Einführung. Außerhalb von #zhl-einf-wrap, damit das Slot-JS es nicht überschreibt. *}
							<div class="zhl-ueb-item" style="margin-top:8px;display:block;">
								<strong><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg> Kein passender Einführungstermin dabei?</strong>
								<span class="zhl-muted zhl-small">Frag einen Wunschtermin für die Einführung an — das ZHL-Medien-Team schlägt dir konkrete Termine vor, du wählst einen aus.</span>
								<div style="margin-top:8px;"><a class="zhl-btn zhl-btn-ghost zhl-btn-sm" target="_blank" rel="noopener" href="{$Path}zhl-termin-anfrage.php?rid={$ResourceId}&amp;pt={$ProjectTitle|escape:'url'}"><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg> Einführungstermin anfragen</a></div>
							</div>
						{/if}
					{/if}

					{* --- Block C: Rückgabe. Zwei Wege (Nutzer-Entscheidung 2026-09-30): persönlicher Termin
					   aus dem Terminplaner ODER Selbst-Ablage an einem für das Gerät freigegebenen Ort. --- *}
					{if $Return && $Return.applies}
						<div class="zhl-ff-return" data-termin-required="{if $Return.terminOnly}1{else}0{/if}"{if $Hauspost && $Hauspost.allowed && $Fulfillment != 'pickup'} style="display:none;"{/if}>
						{if $Return.multiMode}
							<div class="zhl-einf-pick" style="margin-top:10px;">
								<div class="zhl-einf-head">Wie gibst du das Gerät zurück? <span class="zhl-req">*</span></div>
								<div class="zhl-muted zhl-small" style="margin-bottom:8px;">Bis zum gewählten Rückgabezeitpunkt bleibt das Gerät auf dich gebucht — nicht nur bis zum Nutzungsende.</div>
								<label class="zhl-pickup-pill"><input type="radio" name="return_mode" value="termin"{if $Return.chosenMode == 'termin'} checked{/if} required><span>Persönlich übergeben (Termin wählen)</span></label>
								<label class="zhl-pickup-pill"><input type="radio" name="return_mode" value="ablage"{if $Return.chosenMode == 'ablage'} checked{/if} required><span>Selbst ablegen (Ort und Zeitpunkt wählen)</span></label>
							</div>
						{else}
							<input type="hidden" name="return_mode" value="{$Return.singleMode|escape}">
						{/if}
						<div id="zhl-return-pane-termin">
						<div id="zhl-return-wrap" data-mandatory="{if $Return.terminOnly}1{else}0{/if}">
						{if $Return.days}
							<div class="zhl-einf-pick zhl-pickup">
								<div class="zhl-einf-head">Rückgabetermin wählen{if $Return.mandatory} <span class="zhl-req">*</span>{/if}</div>
								<div class="zhl-muted zhl-small" style="margin-bottom:8px;">Nur Termine <strong>am oder nach</strong> deinem Ausleihende. <strong>Bis zum Rückgabetag bleibt das Gerät auf dich gebucht</strong> (nicht nur bis Nutzungsende).{if $Rueckgabeort} Rückgabeort: {$Rueckgabeort|escape}.{/if} Die Termine aktualisieren sich automatisch, sobald du den Zeitraum änderst.</div>
								<div class="zhl-pickup-daybar">
									{foreach from=$Return.days item=d name=rd}
										<button type="button" class="zhl-pickup-day{if $smarty.foreach.rd.first} active{/if}" data-day="{$d.date}">{$d.label|escape}</button>
									{/foreach}
								</div>
								{foreach from=$Return.days item=d name=rd2}
									<div class="zhl-pickup-times" data-day="{$d.date}"{if !$smarty.foreach.rd2.first} style="display:none;"{/if}>
										{foreach from=$d.slots item=s}
											<label class="zhl-pickup-pill">
												<input type="radio" name="return_slot" value="{$s.slot_id|escape}" {if $Return.selected == $s.slot_id}checked{/if} {if $Return.mandatory}required{/if}>
												<span>{$s.timeLabel|escape}{if $s.memberName} · {$s.memberName|escape}{/if}</span>
											</label>
										{/foreach}
									</div>
								{/foreach}
							</div>
						{elseif $Return.mandatory}
							<div class="zhl-ueb-item req">
								<strong><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/></svg> Kein Rückgabetermin ab deinem Ausleihende frei</strong>
								<span class="zhl-muted zhl-small">{if $Return.earliestLabel}Frühester Termin: {$Return.earliestLabel}.{else}Aktuell ist kein Rückgabetermin verfügbar.{/if} Frag einen Wunschtermin für die Rückgabe an — das ZHL-Medien-Team schlägt dir konkrete Termine vor, du wählst einen aus und bekommst eine Kalendereinladung.</span>
									<div style="margin-top:8px;"><a class="zhl-btn zhl-btn-ghost zhl-btn-sm" target="_blank" rel="noopener" href="{$Path}zhl-termin-anfrage.php?purpose=return&amp;rid={$ResourceId}&amp;pt={$ProjectTitle|escape:'url'}"><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg> Rückgabetermin anfragen</a></div>
							</div>
						{/if}
						</div>{* /#zhl-return-wrap *}
						</div>{* /#zhl-return-pane-termin *}
						{if $Return.locations}
							<div id="zhl-return-pane-ablage" style="display:none;">
								<div class="zhl-einf-pick">
									<div class="zhl-einf-head">Wo legst du es ab? <span class="zhl-req">*</span></div>
									{foreach from=$Return.locations item=l}
										<label class="zhl-pickup-pill"><input type="radio" name="return_location" value="{$l.id}"{if $Return.selectedLocation == $l.id} checked{/if}><span>{$l.label|escape}</span></label>
									{/foreach}
									{foreach from=$Return.locations item=l}
										{if $l.note}<div class="zhl-muted zhl-small" style="margin-top:6px;"><strong>{$l.label|escape}:</strong> {$l.note|escape}</div>{/if}
									{/foreach}
									<div class="zhl-einf-head" style="margin-top:12px;">Wann legst du es ab? <span class="zhl-req">*</span></div>
									<div class="zhl-muted zhl-small" style="margin-bottom:8px;">Frühestens am Ende deiner Nutzung. Vor Ort scannst du den QR-Code am Ablageort und machst ein Foto — erst die Prüfung durch das ZHL-Team schließt die Ausleihe ab.</div>
									<div style="display:flex;gap:8px;flex-wrap:wrap;">
										<input class="zhl-input" type="date" name="return_drop_date" min="{$Return.dropFloorYmd|escape}" value="{$Return.dropDate|escape}">
										<input class="zhl-input" type="time" name="return_drop_time" value="{$Return.dropTime|escape}">
									</div>
								</div>
							</div>
						{/if}
						</div>{* /.zhl-ff-return *}
					{/if}
				</div>

				{if $Attributes}
					<div class="zhl-uplabel" style="margin-top:16px;">Angaben</div>
					<div class="zhl-attrs">
						{foreach from=$Attributes item=a}
							{if $a.type == 4}
								<label class="zhl-attr-check">
									<input type="checkbox" name="attr_{$a.id}" value="1" {if $a.value != ''}checked{/if} {if $a.required}required{/if}>
									<span>{$a.label|escape}{if $a.required} <span class="zhl-req">*</span>{/if}</span>
								</label>
							{elseif $a.type == 2}
								<div class="zhl-field"><label>{$a.label|escape}{if $a.required} <span class="zhl-req">*</span>{/if}</label><textarea class="zhl-input" name="attr_{$a.id}" rows="2" {if $a.required}required{/if}>{$a.value|escape}</textarea></div>
							{elseif $a.type == 3}
								<div class="zhl-field"><label>{$a.label|escape}{if $a.required} <span class="zhl-req">*</span>{/if}</label>
									<select class="zhl-input" name="attr_{$a.id}" {if $a.required}required{/if}>
										<option value="">– bitte wählen –</option>
										{foreach from=$a.options item=opt}<option value="{$opt|escape}" {if $a.value == $opt}selected{/if}>{$opt|escape}</option>{/foreach}
									</select>
								</div>
							{else}
								<div class="zhl-field"><label>{$a.label|escape}{if $a.required} <span class="zhl-req">*</span>{/if}</label><input class="zhl-input" type="text" name="attr_{$a.id}" value="{$a.value|escape}" {if $a.required}required{/if}></div>
							{/if}
						{/foreach}
					</div>
				{/if}

				{* Client-seitige Live-Warnung: erscheint, SOBALD die gewählte Dauer/der Puffer das Limit reißt — VOR dem Absenden. *}
					<div id="zhl-limit-warn" class="zhl-ueb-item req" style="margin-top:14px;display:none;">
						<strong><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg> Diese Ausleihe liegt über dem Standard-Limit</strong>
						<ul id="zhl-limit-reasons" class="zhl-small" style="margin:6px 0 10px 1.2em;padding:0;"></ul>
						<span class="zhl-muted zhl-small">Du kannst die Auswahl anpassen — oder, wenn du das Gerät wirklich länger brauchst, hier eine begründete Sonderfreigabe anfragen (dein gewähltes Fenster ist schon eingetragen):</span>
						<div style="margin-top:8px;"><a id="zhl-limit-cta" class="zhl-btn zhl-btn-sm" target="_blank" rel="noopener" href="{$Path}zhl-dauer-ausnahme.php?rid={$ResourceId}"><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 12l2 2 4-4"/><circle cx="12" cy="12" r="10"/></svg> Sonderfreigabe anfragen</a></div>
					</div>

					<div class="zhl-book-actions">
					<button class="zhl-btn" type="submit" id="zhl-submit" {if $Einf.blocked || ($Pickup && $Pickup.blocked && $Fulfillment == 'pickup' && !$PickupAnfrage.checked) || ($Return && $Return.blocked && $Fulfillment == 'pickup')}disabled{/if}>Verbindlich buchen ▸</button>
					{if $Einf.blocked}<span class="zhl-muted zhl-small" style="margin-left:10px;">Buchung erst möglich, wenn ein Einführungstermin frei ist.</span>{/if}
					{if $Pickup && $Pickup.blocked && $Fulfillment == 'pickup' && !$PickupAnfrage.checked}<span class="zhl-muted zhl-small" style="margin-left:10px;">Buchung erst möglich, wenn ein Abholtermin frei ist.</span>{/if}
					{if $Return && $Return.blocked && $Fulfillment == 'pickup'}<span class="zhl-muted zhl-small" style="margin-left:10px;">Buchung erst möglich, wenn ein Rückgabetermin frei ist.</span>{/if}
				</div>
				{if $Einf.blocked || ($Pickup && $Pickup.blocked && $Fulfillment == 'pickup' && !$PickupAnfrage.checked) || ($Return && $Return.blocked && $Fulfillment == 'pickup')}
					<div class="zhl-ueb-item req" style="margin-top:14px;display:block;">
						<strong>Kein passender Einführungstermin frei?</strong>
						<span class="zhl-muted zhl-small">Frag einen Wunschtermin für die <strong>Einführung</strong> an — das ZHL-Medien-Team schlägt dir konkrete Termine vor, du wählst einen aus. Das Gerät buchst du danach selbst.</span>
						<div style="margin-top:8px;"><a class="zhl-btn zhl-btn-ghost zhl-btn-sm" target="_blank" rel="noopener" href="{$Path}zhl-termin-anfrage.php?rid={$ResourceId}&amp;pt={$ProjectTitle|escape:'url'}"><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg> Einführungstermin anfragen</a></div>
					</div>
				{/if}
				<p class="zhl-note">Verfügbarkeit, Vorlauf und Konflikte werden beim Buchen verbindlich geprüft. Ist eine Einführung nötig, wird der gewählte Termin direkt im Terminplaner gebucht; danach wird die Reservierung angelegt. <a href="{$Path}zhl-termin-anfrage.php?rid={$ResourceId}" target="_blank" rel="noopener">Kein passender Einführungstermin? Einführungstermin anfragen.</a></p>
					{if $AusnahmeToken}
						<p class="zhl-note"><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 12l2 2 4-4"/><circle cx="12" cy="12" r="10"/></svg> <strong>Sonderfreigabe aktiv:</strong> Für diese Buchung wurde eine längere Ausleihe genehmigt. Wähle dein zugesagtes Fenster und buche.</p>
					{else}
						<p class="zhl-note">Ausleihen sind standardmäßig auf max. <strong>{$MaxNutzungDays}&nbsp;Tage</strong> Nutzung begrenzt (Abholung/Rückgabe je bis zu {$MaxPufferDays}&nbsp;Tage Versatz). Brauchst du länger? <a href="{$Path}zhl-dauer-ausnahme.php?rid={$ResourceId}&amp;pt={$ProjectTitle|escape:'url'}" target="_blank" rel="noopener">Sonderfreigabe anfragen</a> — das ZHL-Team prüft deine Begründung.</p>
					{/if}
			</form>
		</div>
	{/if}
</div>

<script src="{$Path}scripts/zhl-monthgrid.js?v=20261118"></script>
<script>
(function () {
	var submit = document.getElementById('zhl-submit');
	var pickupWrap = document.getElementById('zhl-pickup-wrap');
	var einfWrap = document.getElementById('zhl-einf-wrap');
	var returnWrap = document.getElementById('zhl-return-wrap');
	var returnPaneTermin = document.getElementById('zhl-return-pane-termin');
	var returnPaneAblage = document.getElementById('zhl-return-pane-ablage');
	var ridEl = document.querySelector('input[name=resourceId]');
	var fetchToken = 0;
	function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]; }); }
	function curFulfillment() { var v = 'pickup'; document.querySelectorAll('.zhl-ff-radio').forEach(function (r) { if (r.checked) { v = r.value; } }); return v; }
	// Hauspost UND Hausdienst = Lieferung: keine persönliche Abholung/Rückgabe.
	function isDelivery() { return curFulfillment() !== 'pickup'; }
	var pickupAnfrageCb = document.getElementById('zhl-pickup-anfrage-cb');
	var pickupAnfrageBox = document.getElementById('zhl-pickup-anfrage-box');
	// Im „zusammen"-Modus steckt die Abholung im Einführungstermin; dann gilt die Anfrage nicht (wie serverseitig).
	function pickupAnfrageActive() { return !!(pickupAnfrageCb && pickupAnfrageCb.checked) && !isDelivery() && !combinedActive(); }
	// Gewählter Rückgabeweg. Bei nur einem Weg trägt ein Hidden-Feld den Wert, sonst die Radios.
	function curReturnMode() {
		var v = '';
		document.querySelectorAll('input[name=return_mode]').forEach(function (r) { if (r.type === 'hidden' || r.checked) { v = r.value; } });
		return v;
	}
	function setSubmitBlocked(blocked, reason) { if (!submit) { return; } submit.disabled = blocked; submit.title = blocked && reason ? reason : ''; }
	// Submit-Sperre als Zustand: Einführung blockiert immer (Pflicht), Abholung nur wenn NICHT Hauspost.
	var pickupBlocked = false, einfBlocked = false, returnBlocked = false, slotsLoading = false;
	var durationExceeded = false, durationReason = '';
	function updateSubmitState() {
		if (slotsLoading) { setSubmitBlocked(true, 'Termine werden geladen …'); return; }
			if (durationExceeded) { setSubmitBlocked(true, durationReason); return; }
		if (einfBlocked) { setSubmitBlocked(true, 'Kein Einführungstermin verfügbar — bitte anderen Ausleihstart wählen.'); return; }
		if (pickupBlocked && !isDelivery() && !combinedActive() && !pickupAnfrageActive()) { setSubmitBlocked(true, 'Kein Abholtermin verfügbar — anderen Ausleihstart wählen oder unten einen Termin mit dem Team vereinbaren.'); return; }
		if (returnBlocked && !isDelivery() && curReturnMode() === 'termin') { setSubmitBlocked(true, 'Kein Rückgabetermin verfügbar — bitte anderes Ausleihende wählen oder das Gerät selbst ablegen.'); return; }
		setSubmitBlocked(false);
	}
	function recomputeBlockedFromDom() {
		einfBlocked = !!(einfWrap && einfWrap.getAttribute('data-active') === '1' && einfWrap.getAttribute('data-required') === '1' && !einfWrap.querySelector('input[name=einf_slot]'));
		pickupBlocked = !!(pickupWrap && pickupWrap.getAttribute('data-mandatory') === '1' && !pickupWrap.querySelector('input[name=pickup_slot]'));
		returnBlocked = !!(returnWrap && returnWrap.getAttribute('data-mandatory') === '1' && !returnWrap.querySelector('input[name=return_slot]'));
	}

		// --- SPEC-AUSLEIHDAUER-LIMIT: Client-seitige Live-Prüfung (Dauer + Puffer) VOR dem Absenden ---
		var bookForm = submit ? submit.closest('form') : document.querySelector('form.zhl-book-card');
		var maxNutz = bookForm ? (parseInt(bookForm.getAttribute('data-maxnutzung'), 10) || 14) : 14;
		var maxPufRaw = bookForm ? bookForm.getAttribute('data-maxpuffer') : null;
		var maxPuf = (maxPufRaw === null || maxPufRaw === '' || isNaN(parseInt(maxPufRaw, 10))) ? 5 : parseInt(maxPufRaw, 10);
		var limitWarn = document.getElementById('zhl-limit-warn');
		var limitReasons = document.getElementById('zhl-limit-reasons');
		var limitCta = document.getElementById('zhl-limit-cta');
		function dayDiff(a, b) { var t1 = Date.parse(a + 'T00:00:00'), t2 = Date.parse(b + 'T00:00:00'); if (isNaN(t1) || isNaN(t2)) { return 0; } return Math.round((t2 - t1) / 86400000); }
		function usageWindow() {
			var ds = document.getElementById('dayStart'), de = document.getElementById('dayEnd'), sd = document.getElementById('slotDay');
			if (ds && de && ds.value && de.value) { return { start: ds.value, end: de.value, nutz: dayDiff(ds.value, de.value) }; }
			if (sd && sd.value) { return { start: sd.value, end: sd.value, nutz: 1 }; }
			return null;
		}
		function selectedSlotDay(wrap, name) {
			if (!wrap) { return null; }
			var r = wrap.querySelector('input[name=' + name + ']:checked');
			if (!r) { return null; }
			var box = r.closest('.zhl-pickup-times');
			return box ? box.getAttribute('data-day') : null;
		}
		function checkDurationLimit() {
			durationExceeded = false; durationReason = '';
			var reasons = [];
			var u = usageWindow();
			if (u) {
				if (u.nutz > maxNutz) { reasons.push('Nutzungsdauer ' + u.nutz + ' Tage — Maximum ' + maxNutz + '.'); }
				var pday = combinedActive() ? selectedSlotDay(einfWrap, 'einf_slot') : selectedSlotDay(pickupWrap, 'pickup_slot');
				if (pday) { var pv = dayDiff(pday, u.start); if (pv > maxPuf) { reasons.push('Abholung ' + pv + ' Tage vor Nutzungsbeginn — Maximum ' + maxPuf + '.'); } }
				var rday = selectedSlotDay(returnWrap, 'return_slot');
				if (rday) { var pn = dayDiff(u.end, rday); if (pn > maxPuf) { reasons.push('Rückgabe ' + pn + ' Tage nach Nutzungsende — Maximum ' + maxPuf + '.'); } }
			}
			if (reasons.length && limitWarn) {
				durationExceeded = true;
				durationReason = 'Über dem Standard-Limit — Auswahl anpassen oder Sonderfreigabe anfragen.';
				if (limitReasons) { limitReasons.innerHTML = reasons.map(function (r) { return '<li>' + esc(r) + '</li>'; }).join(''); }
				if (limitCta && bookForm) {
					var base = bookForm.getAttribute('action').replace(/zhl-book\.php.*$/, '');
					var pt = projTitle ? encodeURIComponent(projTitle.value || '') : '';
					limitCta.href = base + 'zhl-dauer-ausnahme.php?rid=' + encodeURIComponent(ridEl ? ridEl.value : '') + '&start=' + encodeURIComponent(u.start) + '&end=' + encodeURIComponent(u.end) + '&pt=' + pt;
				}
				limitWarn.style.display = '';
			} else if (limitWarn) {
				limitWarn.style.display = 'none';
			}
			updateSubmitState();
		}

	// --- Abhol-/Einführungstermine client-seitig rendern (Struktur = Server-Render) ---
	function renderPickup(vm) {
		if (!pickupWrap) { return false; }
		var mandatory = pickupWrap.getAttribute('data-mandatory') === '1';
		if (!vm || !vm.days || !vm.days.length) {
			if (vm && mandatory) {
				pickupWrap.innerHTML = '<div class="zhl-ueb-item req"><strong><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/></svg> Kein Abholtermin vor deinem Ausleihstart frei</strong> <span class="zhl-muted zhl-small">' +
					(vm.earliestLabel ? 'Frühester Termin: ' + esc(vm.earliestLabel) + '. Wähle einen späteren Ausleihstart.' : 'Aktuell ist kein Abholtermin verfügbar.') + '</span></div>';
				return true;
			}
			pickupWrap.innerHTML = '';
			return false;
		}
		var h = '<div class="zhl-einf-pick zhl-pickup"><div class="zhl-einf-head">Abholtermin wählen' + (mandatory ? ' <span class="zhl-req">*</span>' : '') + '</div>' +
			'<div class="zhl-muted zhl-small" style="margin-bottom:8px;">Nur Termine, deren Abholung <strong>vor</strong> deinem Ausleihstart abgeschlossen ist. <strong>Ab dem Abholtag ist das Gerät für dich reserviert</strong> (nicht erst ab Nutzungsbeginn).</div><div class="zhl-pickup-daybar">';
		vm.days.forEach(function (d, i) { h += '<button type="button" class="zhl-pickup-day' + (i === 0 ? ' active' : '') + '" data-day="' + esc(d.date) + '">' + esc(d.label) + '</button>'; });
		h += '</div>';
		vm.days.forEach(function (d, i) {
			h += '<div class="zhl-pickup-times" data-day="' + esc(d.date) + '"' + (i === 0 ? '' : ' style="display:none;"') + '>';
			(d.slots || []).forEach(function (s) { h += '<label class="zhl-pickup-pill"><input type="radio" name="pickup_slot" value="' + esc(s.slot_id) + '"' + (mandatory ? ' required' : '') + '><span>' + esc(s.timeLabel) + (s.memberName ? ' · ' + esc(s.memberName) : '') + '</span></label>'; });
			h += '</div>';
		});
		h += '</div>';
		pickupWrap.innerHTML = h;
		return false;
	}
	var slotMode = !!document.querySelector('table.zhl-weekgrid');
	function renderEinf(vm) {
		if (!einfWrap) { return false; }
		var active = einfWrap.getAttribute('data-active') === '1';
		var required = einfWrap.getAttribute('data-required') === '1';
		if (vm && vm.certified) {
			einfWrap.innerHTML = '<div class="zhl-ueb-item ok"><strong>✓ Keine Einführung nötig</strong> <span class="zhl-muted zhl-small">Du hattest schon eine Einführung oder hast dieses Gerät schon ausgeliehen. Einen Einführungstermin brauchst du nicht.</span></div>';
			return false;
		}
		if (!active || !vm) { return false; }
		if (!vm.days || !vm.days.length) {
			einfWrap.innerHTML = '<div class="zhl-ueb-item req"><strong><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/></svg> Kein Einführungstermin vor deinem Ausleihstart frei</strong> <span class="zhl-muted zhl-small">' +
				(slotMode
					// ZHL 2026-09-20: Slot-Modus (Studio) — der Termin fällt weg, weil das Studio in der Stunde belegt ist.
					? 'Für deinen gewählten Zeitraum ist kein Einführungstermin möglich. Die Einführung findet im Studio statt und braucht eine freie Stunde vor deiner Aufnahme.' + (vm.earliestLabel ? ' Nächster angebotener Termin: ' + esc(vm.earliestLabel) + ', zu dieser Zeit ist das Studio aber belegt.' : '') + ' Wähle einen späteren Aufnahmetermin oder frage unten einen Einführungstermin an.'
					: (vm.earliestLabel ? 'Frühester Termin: ' + esc(vm.earliestLabel) + '. Wähle einen späteren Ausleihstart.' : 'Aktuell ist kein Einführungstermin verfügbar.')) + '</span></div>';
			return required;
		}
		var h = '<div class="zhl-einf-pick zhl-pickup"><div class="zhl-einf-head">Einführungstermin wählen' + (required ? ' <span class="zhl-req">*</span>' : '') + '</div>' +
			'<div class="zhl-muted zhl-small" style="margin-bottom:8px;">Erst Tag, dann Uhrzeit. Nur Termine <strong>vor</strong> deinem Ausleihstart.</div><div class="zhl-pickup-daybar">';
		vm.days.forEach(function (d, i) { h += '<button type="button" class="zhl-pickup-day' + (i === 0 ? ' active' : '') + '" data-day="' + esc(d.date) + '">' + esc(d.label) + '</button>'; });
		h += '</div>';
		vm.days.forEach(function (d, i) {
			h += '<div class="zhl-pickup-times" data-day="' + esc(d.date) + '"' + (i === 0 ? '' : ' style="display:none;"') + '>';
			(d.slots || []).forEach(function (s) { h += '<label class="zhl-pickup-pill"><input type="radio" name="einf_slot" value="' + esc(s.slot_id) + '"' + (required ? ' required' : '') + '><span>' + esc(s.timeLabel) + (s.memberName ? ' · ' + esc(s.memberName) : '') + '</span></label>'; });
			h += '</div>';
		});
		h += '</div>';
		einfWrap.innerHTML = h;
		return false;
	}
	// Rückgabe-Picker (SPEC-RUECKGABE) — Struktur = Abhol-Picker, name=return_slot. Gibt 'blocked' zurück.
	function renderReturn(vm) {
		if (!returnWrap) { return false; }
		var mandatory = returnWrap.getAttribute('data-mandatory') === '1';
		if (!vm || !vm.days || !vm.days.length) {
			if (vm && mandatory) {
				var anfrageBase = (bookForm ? bookForm.getAttribute('action').replace(/zhl-book\.php.*$/, '') : '');
				var anfragePt = (typeof projTitle !== 'undefined' && projTitle) ? encodeURIComponent(projTitle.value || '') : '';
				var anfrageUrl = anfrageBase + 'zhl-termin-anfrage.php?purpose=return&rid=' + encodeURIComponent(ridEl ? ridEl.value : '') + '&pt=' + anfragePt;
				returnWrap.innerHTML = '<div class="zhl-ueb-item req"><strong><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/></svg> Kein Rückgabetermin ab deinem Ausleihende frei</strong> <span class="zhl-muted zhl-small">' +
					(vm.earliestLabel ? 'Frühester Termin: ' + esc(vm.earliestLabel) + '.' : 'Aktuell ist kein Rückgabetermin verfügbar.') + ' Frag einen Wunschtermin für die Rückgabe an — das ZHL-Medien-Team schlägt dir konkrete Termine vor, du wählst einen aus und bekommst eine Kalendereinladung.</span>' +
					'<div style="margin-top:8px;"><a class="zhl-btn zhl-btn-ghost zhl-btn-sm" target="_blank" rel="noopener" href="' + esc(anfrageUrl) + '"><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg> Rückgabetermin anfragen</a></div></div>';
				return true;
			}
			returnWrap.innerHTML = '';
			return false;
		}
		var h = '<div class="zhl-einf-pick zhl-pickup"><div class="zhl-einf-head">Rückgabetermin wählen' + (mandatory ? ' <span class="zhl-req">*</span>' : '') + '</div>' +
			'<div class="zhl-muted zhl-small" style="margin-bottom:8px;">Nur Termine <strong>am oder nach</strong> deinem Ausleihende. <strong>Bis zum Rückgabetag bleibt das Gerät auf dich gebucht.</strong></div><div class="zhl-pickup-daybar">';
		vm.days.forEach(function (d, i) { h += '<button type="button" class="zhl-pickup-day' + (i === 0 ? ' active' : '') + '" data-day="' + esc(d.date) + '">' + esc(d.label) + '</button>'; });
		h += '</div>';
		vm.days.forEach(function (d, i) {
			h += '<div class="zhl-pickup-times" data-day="' + esc(d.date) + '"' + (i === 0 ? '' : ' style="display:none;"') + '>';
			(d.slots || []).forEach(function (s) { h += '<label class="zhl-pickup-pill"><input type="radio" name="return_slot" value="' + esc(s.slot_id) + '"' + (mandatory ? ' required' : '') + '><span>' + esc(s.timeLabel) + (s.memberName ? ' · ' + esc(s.memberName) : '') + '</span></label>'; });
			h += '</div>';
		});
		h += '</div>';
		returnWrap.innerHTML = h;
		return false;
	}
	function loadSlots(start, time, end) {
		if (!start || !ridEl) { return; }
		var einfActive = einfWrap && einfWrap.getAttribute('data-active') === '1' && einfWrap.getAttribute('data-required') === '1';
		var pickupMand = pickupWrap && pickupWrap.getAttribute('data-mandatory') === '1';
		var returnMand = returnWrap && returnWrap.getAttribute('data-mandatory') === '1';
		var token = ++fetchToken;
		if (pickupWrap) { pickupWrap.innerHTML = '<div class="zhl-muted zhl-small"><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg> Termine werden geladen …</div>'; }
		if (returnWrap) { returnWrap.innerHTML = '<div class="zhl-muted zhl-small"><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg> Termine werden geladen …</div>'; }
		if (einfWrap && einfWrap.getAttribute('data-active') === '1') { einfWrap.innerHTML = ''; }
		slotsLoading = (einfActive || pickupMand || returnMand);
		updateSubmitState();
		var url = window.location.pathname + '?ajax=slots&rid=' + encodeURIComponent(ridEl.value) + '&start=' + encodeURIComponent(start) + (time ? '&time=' + encodeURIComponent(time) : '') + (end ? '&end=' + encodeURIComponent(end) : '');
		fetch(url, { headers: { 'X-Requested-With': 'fetch' } })
			.then(function (r) { if (!r.ok) { throw new Error('http'); } return r.json(); })
			.then(function (j) {
				if (token !== fetchToken) { return; }
				if (!j || j.error) { throw new Error('data'); }
				pickupBlocked = renderPickup(j.pickup);
				einfBlocked = renderEinf(j.einf);
				returnBlocked = renderReturn(j.return);
				// Ablage-Datum mitziehen: der Floor wandert mit dem Ausleihende. Ein Datum, das
				// dadurch zu früh wäre, wird geleert statt still falsch stehen zu bleiben.
				if (returnPaneAblage && j.return && j.return.floorYmd) {
					var dd = returnPaneAblage.querySelector('input[name=return_drop_date]');
					if (dd) {
						dd.min = j.return.floorYmd;
						if (dd.value && dd.value < j.return.floorYmd) { dd.value = ''; }
					}
				}
				slotsLoading = false;
				applyFulfillment(); // ruft updateSubmitState() + deaktiviert pickup_slot/return_slot bei Hauspost
			})
			.catch(function () {
				if (token !== fetchToken) { return; }
				slotsLoading = false;
				if (einfActive) { einfBlocked = true; }
				if (pickupMand) { pickupBlocked = true; }
				if (returnMand) { returnBlocked = true; }
				updateSubmitState();
				if (pickupWrap && pickupWrap.innerHTML.indexOf('<svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>') !== -1) { pickupWrap.innerHTML = '<div class="zhl-muted zhl-small"><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg> Termine konnten nicht geladen werden — bitte Start erneut wählen.</div>'; }
				if (returnWrap && returnWrap.innerHTML.indexOf('<svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>') !== -1) { returnWrap.innerHTML = '<div class="zhl-muted zhl-small"><svg class="zhl-ic" style="width:1.05em;height:1.05em;vertical-align:-0.16em;flex:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg> Termine konnten nicht geladen werden — bitte Zeitraum erneut wählen.</div>'; }
			});
	}

	// --- Monats-Kalender (Tagesmodus): Spanne ganzer Tage anklicken → Termine zum START laden. ---
	// Blättern per AJAX (zhl-monthgrid.js): Start- und End-Tag dürfen in verschiedenen Monaten liegen.
	var mgrid = document.querySelector('.zhl-monthgrid');
	if (mgrid && window.ZhlMonthGrid) {
		var dStart = document.getElementById('dayStart'), dEnd = document.getElementById('dayEnd');
		var dLabel = document.getElementById('zhl-day-label'), dWknd = document.getElementById('zhl-day-wknd');
		var resName = mgrid.getAttribute('data-resource-name') || 'Das Gerät';
		var hasWeekend = function (lo, hi) {
			var d = new Date(lo + 'T12:00:00Z');
			for (var i = 0; i < 400; i++) {
				var ymd = d.toISOString().slice(0, 10);
				if (ymd > hi) { return false; }
				var wd = d.getUTCDay();
				if (wd === 0 || wd === 6) { return true; }
				d.setUTCDate(d.getUTCDate() + 1);
			}
			return false;
		};
		window.ZhlMonthGrid({
			grid: mgrid,
			nav: mgrid.previousElementSibling,
			selectable: ['free', 'alt', 'altx'],
			url: function (rd) {
				return window.location.pathname + '?ajax=month&rid=' + encodeURIComponent(ridEl ? ridEl.value : '') + '&rd=' + encodeURIComponent(rd);
			},
			titleFor: function (state) {
				if (state === 'alt') { return resName + ' ist an diesem Tag belegt — du bekommst ein anderes Exemplar desselben Modells.'; }
				if (state === 'altx') { return resName + ' ist an diesem Tag belegt. Frei ist nur ein ANDERES MODELL desselben Geräte-Typs — welches, siehst du vor dem Buchen.'; }
				return '';
			},
			onSelect: function (lo, hi, pending, message) {
				dStart.value = lo; dEnd.value = hi;
				if (dLabel) {
					var t = (lo === hi) ? ('Ausleihe: ' + lo) : ('Ausleihe: ' + lo + ' – ' + hi);
					if (message) { t = message + ' Neuer Start. ' + t; }
					if (pending) { t += ' · End-Tag anklicken (auch in einem anderen Monat)'; }
					dLabel.textContent = t;
				}
				if (dWknd) { dWknd.style.display = hasWeekend(lo, hi) ? '' : 'none'; }
				loadSlots(lo, '', hi); checkDurationLimit(); // Rückgabe-Floor braucht den End-Tag (SPEC-RUECKGABE)
			},
			onClear: function (message) {
				dStart.value = ''; dEnd.value = '';
				if (dLabel) { dLabel.textContent = message; }
				if (dWknd) { dWknd.style.display = 'none'; }
				checkDurationLimit();
			}
		});
	}

	// --- Fulfillment-Umschalter (C2) + „Zusammen/Getrennt"-Umschalter (Einführung+Abholung). ---
	var ffRadios = document.querySelectorAll('.zhl-ff-radio');
	var ffPickup = document.querySelector('.zhl-ff-pickup');
	var ffReturn = document.querySelector('.zhl-ff-return');
	var ffHauspost = document.querySelector('.zhl-ff-hauspost');
	var hpTitel = document.querySelector('.zhl-hp-titel');
	var projTitle = document.querySelector('input[name=projectTitle]');
	// --- Projekt-Titel über die Zeitraum-Navigation hinweg behalten ---
	// „‹ Zurück" / „Weiter ›" laden die Seite per GET neu; der getippte Titel
	// käme sonst nur aus POST und ginge verloren. Daher pro Gerät in
	// sessionStorage merken, nach dem Neuladen wiederherstellen, beim
	// Absenden der Buchung wieder verwerfen.
	if (projTitle && ridEl) {
		var titleKey = 'zhlBookTitle:' + ridEl.value;
		try {
			var savedTitle = sessionStorage.getItem(titleKey);
			if (savedTitle && projTitle.value === '') { projTitle.value = savedTitle; }
		} catch (e) { /* sessionStorage nicht verfügbar → ignorieren */ }
		projTitle.addEventListener('input', function () {
			try { sessionStorage.setItem(titleKey, projTitle.value); } catch (e) { /* ignorieren */ }
		});
		if (projTitle.form) {
			projTitle.form.addEventListener('submit', function () {
				try { sessionStorage.removeItem(titleKey); } catch (e) { /* ignorieren */ }
			});
		}
	}
	var hmRadios = document.querySelectorAll('.zhl-hm-radio');
	var combinedNote = document.querySelector('.zhl-combined-note');
	function curMode() { var v = 'getrennt'; hmRadios.forEach(function (r) { if (r.checked) { v = r.value; } }); return v; }
	// „Zusammen" aktiv? Dann steckt die Abholung im Einführungs-Slot → separater Abhol-Picker entfällt.
	function combinedActive() { return hmRadios && hmRadios.length > 0 && curMode() === 'zusammen' && !isDelivery(); }
	function applyEinfRequired() {
		if (!einfWrap) { return; }
		var req = combinedActive() || einfWrap.getAttribute('data-required') === '1';
		einfWrap.querySelectorAll('input[name=einf_slot]').forEach(function (el) { el.required = req; });
	}
	function applyFulfillment() {
		var isHp = isDelivery();
		var zusammen = combinedActive();
		var hidePickup = isHp || zusammen;
		var pMand = pickupWrap && pickupWrap.getAttribute('data-mandatory') === '1';
		var anfrage = pickupAnfrageActive();
		if (ffPickup) {
			ffPickup.style.display = hidePickup ? 'none' : '';
			// Mit „Termin mit dem Team vereinbaren" entfällt der Slot; der Wunschtext wird Pflicht.
			ffPickup.querySelectorAll('input[name=pickup_slot]').forEach(function (el) { el.disabled = hidePickup || anfrage; el.required = (!hidePickup && !anfrage && pMand); });
			if (pickupAnfrageBox) {
				pickupAnfrageBox.style.display = anfrage ? '' : 'none';
				pickupAnfrageBox.querySelectorAll('textarea').forEach(function (el) { el.disabled = !anfrage; el.required = anfrage; });
			}
			if (pickupWrap) { pickupWrap.style.opacity = anfrage ? '0.5' : ''; }
		}
		var ffKind = curFulfillment();
		document.querySelectorAll('.zhl-ff-txt-hauspost').forEach(function (el) { el.style.display = ffKind === 'hausdienst' ? 'none' : ''; });
		document.querySelectorAll('.zhl-ff-txt-hausdienst').forEach(function (el) { el.style.display = ffKind === 'hausdienst' ? '' : 'none'; });
		// Rückgabe: bei Hauspost ausblenden (Rückversand per Post), sonst den gewählten Weg zeigen.
		// Unabhängig von „Zusammen" (das betrifft nur Einführung+Abholung). Solange bei zwei Wegen
		// keiner gewählt ist, bleiben beide Bereiche zu — die Wahl ist der erste Schritt.
		if (ffReturn) {
			var rMode = curReturnMode();
			var terminActive = !isHp && rMode === 'termin';
			var ablageActive = !isHp && rMode === 'ablage';
			ffReturn.style.display = isHp ? 'none' : '';
			if (returnPaneTermin) { returnPaneTermin.style.display = terminActive ? '' : 'none'; }
			if (returnPaneAblage) { returnPaneAblage.style.display = ablageActive ? '' : 'none'; }
			// Ist der Termin-Weg aktiv, ist ein Slot Pflicht — und „kein Slot frei" sperrt den Submit.
			if (returnWrap) { returnWrap.setAttribute('data-mandatory', terminActive ? '1' : '0'); }
			ffReturn.querySelectorAll('input[name=return_slot]').forEach(function (el) { el.disabled = !terminActive; el.required = terminActive; });
			if (returnPaneAblage) {
				returnPaneAblage.querySelectorAll('input[name=return_location], input[name=return_drop_date], input[name=return_drop_time]').forEach(function (el) { el.disabled = !ablageActive; el.required = ablageActive; });
			}
			ffReturn.querySelectorAll('input[name=return_mode]').forEach(function (el) { if (el.type === 'radio') { el.disabled = isHp; el.required = !isHp; } });
			recomputeBlockedFromDom();
		}
		if (ffHauspost) { ffHauspost.style.display = isHp ? '' : 'none'; ffHauspost.querySelectorAll('input').forEach(function (el) { el.required = isHp; }); }
		if (isHp && hpTitel && projTitle && hpTitel.value === '') { hpTitel.value = projTitle.value; }
		if (combinedNote) { combinedNote.style.display = zusammen ? '' : 'none'; }
		applyEinfRequired();
		checkDurationLimit();
		updateSubmitState();
	}
	recomputeBlockedFromDom(); // Anfangszustand aus dem Server-Render übernehmen
	if (ffRadios.length) {
		ffRadios.forEach(function (r) { r.addEventListener('change', applyFulfillment); });
		if (projTitle) { projTitle.addEventListener('input', function () { if (hpTitel && hpTitel.value === '') { hpTitel.value = projTitle.value; } }); }
	}
	hmRadios.forEach(function (r) { r.addEventListener('change', applyFulfillment); });
	if (pickupAnfrageCb) { pickupAnfrageCb.addEventListener('change', applyFulfillment); }
	document.querySelectorAll('input[name=return_mode]').forEach(function (r) { r.addEventListener('change', applyFulfillment); });
	applyFulfillment(); // immer initial → Submit-Zustand + Modus-Sichtbarkeit setzen

	// --- Abhol-/Einführungs-Picker (AJAX-gerendert): Tag-Chip wählt Zeitliste (Event-Delegation). ---
	function bindDayChips(wrap) {
		if (!wrap) { return; }
		wrap.addEventListener('click', function (ev) {
			var btn = ev.target.closest('.zhl-pickup-day'); if (!btn) { return; }
			var day = btn.getAttribute('data-day');
			wrap.querySelectorAll('.zhl-pickup-day').forEach(function (b) { b.classList.toggle('active', b === btn); });
			wrap.querySelectorAll('.zhl-pickup-times').forEach(function (tl) { tl.style.display = (tl.getAttribute('data-day') === day) ? '' : 'none'; });
		});
	}
	bindDayChips(pickupWrap);
	bindDayChips(einfWrap);
	bindDayChips(returnWrap);
		[pickupWrap, einfWrap, returnWrap].forEach(function (w) { if (w) { w.addEventListener('change', checkDurationLimit); } });

	// --- Wochen-Raster (Slotmodus): freie Zeitspanne anklicken → Termine zum START laden. ---
	var grid = document.querySelector('.zhl-weekgrid');
	if (grid) {
		var anchor = null;
		var sD = document.getElementById('slotDay'), sB = document.getElementById('slotBegin'), sE = document.getElementById('slotEnd');
		var label = document.getElementById('zhl-sel-label');
		function clearSel() { grid.querySelectorAll('.zhl-wg-cell.sel').forEach(function (c) { c.classList.remove('sel'); }); }
		function setOne(td) {
			anchor = { td: td, row: td.parentElement };
			clearSel(); td.classList.add('sel');
			sD.value = td.getAttribute('data-day'); sB.value = td.getAttribute('data-b'); sE.value = td.getAttribute('data-e');
			if (label) { label.textContent = sD.value + '  ' + sB.value + '–' + sE.value; }
			loadSlots(sD.value, sB.value, sD.value); checkDurationLimit();
		}
		grid.addEventListener('click', function (ev) {
			var td = ev.target.closest('td.s-free, td.s-alt, td.s-altx'); if (!td) { return; }
			if (!anchor || anchor.row !== td.parentElement) { setOne(td); return; }
			var cells = Array.prototype.slice.call(td.parentElement.querySelectorAll('td.zhl-wg-cell'));
			var lo = Math.min(cells.indexOf(anchor.td), cells.indexOf(td));
			var hi = Math.max(cells.indexOf(anchor.td), cells.indexOf(td));
			for (var i = lo; i <= hi; i++) { if (!cells[i].classList.contains('s-free') && !cells[i].classList.contains('s-alt') && !cells[i].classList.contains('s-altx')) { setOne(td); return; } }
			clearSel();
			for (var j = lo; j <= hi; j++) { cells[j].classList.add('sel'); }
			sD.value = cells[lo].getAttribute('data-day'); sB.value = cells[lo].getAttribute('data-b'); sE.value = cells[hi].getAttribute('data-e');
			if (label) { label.textContent = sD.value + '  ' + sB.value + '–' + sE.value; }
			loadSlots(sD.value, sB.value, sD.value); checkDurationLimit();
			anchor = null;
		});
	}
})();
</script>

{include file='globalfooter.tpl'}
