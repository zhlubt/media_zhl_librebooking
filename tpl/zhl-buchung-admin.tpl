{include file='globalheader.tpl'}
{cssfile src="css/zhl-landing.css"}

<main class="app-main">
  <div class="wrap-app">

    <div class="page-head">
      <span class="ph-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg></span>
      <div class="ph-text">
        <h1>{if $Title != ''}{$Title|escape}{else}Buchung{/if}</h1>
        <div class="ph-sub">Buchungsakte — Referenz {$Ref|escape}</div>
      </div>
      <div class="ph-actions">
        <a class="btn btn-light" href="{$Path}zhl-medienmanager-ausleihen.php">Ausleihen</a>
        <a class="btn btn-light" href="{$Path}zhl-medienmanager.php">Rückgaben</a>
        <a class="btn btn-light" href="{$Path}zhl-dashboard.php">Dashboard</a>
      </div>
    </div>

    {if $DoneFlash != ''}
      <div class="info-box" style="border-color:#bfe3d2">
        <span class="ib-ic"><svg viewBox="0 0 24 24" fill="none" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="16 10 10.5 15.5 8 13"/></svg></span>
        <span>
          {if $DoneFlash == 'beendet'}Ausleihe beendet — die Geräte sind wieder buchbar.
          {elseif $DoneFlash == 'verlaengert'}Ausleihe verlängert. Rückgabe-Fälligkeit und Benachrichtigungen sind angepasst.
          {elseif $DoneFlash == 'verlaengert_hinweis'}Ausleihe verlängert — <strong>aber der gebuchte Rückgabetermin muss im Terminplaner neu vereinbart werden</strong> (siehe „Übergabetermine" unten; Details stehen in der E-Mail ans Team).
          {elseif $DoneFlash == 'genehmigt'}Buchung genehmigt — eine Bestätigung an Ausleihende:n und Team wurde angestoßen.
          {elseif $DoneFlash == 'abgelehnt'}Buchungsanfrage abgelehnt — Geräte wieder frei, Termine abgesagt.
          {elseif $DoneFlash == 'abgelehnt_hinweis'}Buchungsanfrage abgelehnt — Geräte wieder frei. <strong>Mindestens ein Termin konnte nicht automatisch abgesagt werden</strong>, bitte im Terminplaner prüfen.
          {elseif $DoneFlash == 'storniert_hinweis'}Buchung storniert — Geräte wieder frei. <strong>Mindestens ein Termin konnte nicht automatisch abgesagt werden</strong>, bitte im Terminplaner prüfen.
          {else}Buchung storniert — Geräte wieder frei, Termine abgesagt.
          {/if}
        </span>
      </div>
    {/if}
    {if $EndedError}
      <div class="info-box" style="border-color:var(--err-bd)">
        <span>Die Aktion konnte nicht ausgeführt werden. Bitte erneut versuchen.</span>
      </div>
    {/if}
    {if $ActionErrors|@count > 0}
      <div class="info-box" style="border-color:var(--err-bd)">
        <div>
          {foreach from=$ActionErrors item=err}
            <div>{$err|escape|nl2br}</div>
          {/foreach}
        </div>
      </div>
    {/if}

    {if $Mode == 'cancelled'}
      <div class="info-box" style="border-color:var(--err-bd);margin-bottom:18px">
        <span>Diese Buchung wurde am {$CancelledLabel|escape} Uhr <strong>storniert</strong>. Angezeigt wird der gespeicherte Schnappschuss.</span>
      </div>
      <div class="card" style="margin-bottom:18px">
        <div class="card-head"><h2>Stornierte Buchung</h2></div>
        <div class="card-body" style="padding:0">
          <table class="ztable">
            <tbody>
              <tr><td class="muted" style="width:220px">Ausleihende:r</td><td>{if $Borrower != ''}{$Borrower|escape}{if $Email != ''} <span class="muted">· <a href="mailto:{$Email|escape}" style="color:inherit">{$Email|escape}</a></span>{/if}{else}<span class="muted">unbekannt</span>{/if}</td></tr>
              <tr><td class="muted">Zeitraum</td><td>{if $StartLabel != ''}{$StartLabel|escape} – {$EndLabel|escape} Uhr{else}<span class="muted">—</span>{/if}</td></tr>
              <tr><td class="muted">Geräte</td><td>{if $DeviceNames != ''}{$DeviceNames|escape}{else}<span class="muted">—</span>{/if}</td></tr>
              <tr><td class="muted">Storniert am</td><td>{$CancelledLabel|escape} Uhr</td></tr>
            </tbody>
          </table>
        </div>
      </div>
    {else}

      <div class="card" style="margin-bottom:18px">
        <div class="card-head">
          <span class="ch-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg></span>
          <h2>Eckdaten</h2>
          <span class="ch-right"><span class="badge {$BadgeClass|escape}">{$StateLabel|escape}</span></span>
        </div>
        <div class="card-body" style="padding:0">
          <table class="ztable">
            <tbody>
              <tr><td class="muted" style="width:220px">Ausleihende:r</td><td>{$Borrower|escape}{if $Email != ''} <span class="muted">· <a href="mailto:{$Email|escape}" style="color:inherit">{$Email|escape}</a></span>{/if}</td></tr>
              {if $Phone != ''}<tr><td class="muted">Telefon</td><td>{$Phone|escape}</td></tr>{/if}
              {if $Organization != ''}<tr><td class="muted">Organisation</td><td>{$Organization|escape}</td></tr>{/if}
              <tr><td class="muted">Zeitraum</td><td>{$StartLabel|escape} – {$EndLabel|escape} Uhr</td></tr>
              {if $ReturnedLabel != ''}<tr><td class="muted">Zurückgegeben</td><td>{$ReturnedLabel|escape} Uhr</td></tr>{/if}
              <tr><td class="muted">Gebucht am</td><td>{$CreatedLabel|escape} Uhr</td></tr>
              {if $Beschreibung != ''}<tr><td class="muted">Beschreibung</td><td>{$Beschreibung|sanitize_rich_text}</td></tr>{/if}
            </tbody>
          </table>
        </div>
      </div>

      {* --- Aktionen des Medien-Teams ------------------------------------------------------ *}
      <div class="card" style="margin-bottom:18px">
        <div class="card-head">
          <span class="ch-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg></span>
          <h2>Aktionen</h2>
          {if $IsPending}<span class="ch-right"><span class="badge badge-warn">wartet auf Genehmigung</span></span>{/if}
        </div>
        <div class="card-body">

          {if $IsPending}
            <div class="info-box" style="margin-bottom:14px">
              <span>Diese Buchung ist <strong>genehmigungspflichtig</strong> und noch nicht bestätigt. Die Geräte sind bereits blockiert, der/die Ausleihende hat aber noch keine Zusage.</span>
            </div>
            <form method="post" style="display:inline-block;margin:0 8px 12px 0">
              {csrf_token}
              <input type="hidden" name="zhl_action" value="genehmigen">
              <button type="submit" class="btn btn-primary btn-sm">Buchung genehmigen</button>
            </form>
          {/if}

          {if $CanExtend}
            <form method="post" style="margin:0 0 16px 0" onsubmit="return confirm('Ausleihe bis zum angegebenen Zeitpunkt verlängern? Bei einer Kollision mit einer anderen Buchung wird abgebrochen.');">
              {csrf_token}
              <input type="hidden" name="zhl_action" value="verlaengern">
              <label class="fw-bold" style="display:block;margin-bottom:6px">Ausleihe verlängern bis</label>
              <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
                <input type="date" name="end_date" value="{$EndDateInput|escape}" required
                       style="padding:8px 10px;border:1px solid var(--bd);border-radius:8px">
                <input type="time" name="end_time" value="{$EndTimeInput|escape}" required
                       style="padding:8px 10px;border:1px solid var(--bd);border-radius:8px">
                <button type="submit" class="btn btn-outline btn-sm">Verlängern</button>
              </div>
              <div class="muted" style="font-size:13px;margin-top:6px">
                Bisheriges Ende: {$EndLabel|escape} Uhr. Der Rückgabetermin wird mitgezogen, sofern er kein
                gebuchter Terminplaner-Termin ist. Ausleihende:r, Team und du bekommen eine E-Mail.
              </div>
            </form>
          {/if}

          <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-start">
            {if $CanEndLoan}
              <form method="post" onsubmit="return confirm('Diese Ausleihe jetzt als zurückgegeben markieren und beenden? Die Geräte werden sofort wieder buchbar.');">
                {csrf_token}
                <input type="hidden" name="zhl_action" value="beenden">
                <input type="hidden" name="ref" value="{$Ref|escape}">
                <button type="submit" class="btn btn-outline btn-sm">Ausleihe beenden</button>
              </form>
            {/if}
            <a class="btn btn-light btn-sm" href="{$Path}{$NativeEditUrl|escape}">Erweitert bearbeiten</a>
          </div>

          {if $CanCancel}
            <details style="margin-top:16px">
              <summary style="cursor:pointer">{if $IsPending}Genehmigung ablehnen{else}Buchung stornieren{/if}</summary>
              <form method="post" style="margin-top:10px"
                    onsubmit="return confirm('Buchung wirklich stornieren? Die Reservierung wird gelöscht und gebuchte Termine werden abgesagt.');">
                {csrf_token}
                <input type="hidden" name="zhl_action" value="{if $IsPending}ablehnen{else}stornieren{/if}">
                <label class="fw-bold" style="display:block;margin-bottom:6px">Begründung (geht an die/den Ausleihende:n)</label>
                <textarea name="grund" rows="2" style="width:100%;max-width:520px;padding:8px 10px;border:1px solid var(--bd);border-radius:8px">{$GrundInput|escape}</textarea>
                <div style="margin-top:8px">
                  <button type="submit" class="btn btn-outline btn-sm" style="border-color:var(--err-bd)">
                    {if $IsPending}Ablehnen und Geräte freigeben{else}Stornieren und Geräte freigeben{/if}
                  </button>
                </div>
              </form>
            </details>
          {/if}

        </div>
      </div>

      <div class="card" style="margin-bottom:18px">
        <div class="card-head">
          <span class="ch-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m7.5 4.27 9 5.15"/><path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16Z"/><path d="M3.3 7 12 12l8.7-5"/><path d="M12 22V12"/></svg></span>
          <h2>Geräte</h2>
          <span class="ch-right muted">{$Devices|@count}</span>
        </div>
        <div class="card-body" style="padding:0">
          <table class="ztable">
            <thead><tr><th>Gerät</th><th>Einführung</th></tr></thead>
            <tbody>
            {foreach from=$Devices item=dev}
              <tr>
                <td><a href="{$Path}zhl-geraet-admin.php?rid={$dev.resourceId}" style="color:inherit;text-decoration:underline"><strong>{$dev.name|escape}</strong></a></td>
                <td><span class="badge {$dev.einfBadge|escape}">{$dev.einfLabel|escape}</span></td>
              </tr>
            {/foreach}
            </tbody>
          </table>
        </div>
      </div>

      <div class="card" style="margin-bottom:18px">
        <div class="card-head">
          <span class="ch-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg></span>
          <h2>Übergabetermine</h2>
          <span class="ch-right muted">{$Termine|@count}</span>
        </div>
        <div class="card-body" style="padding:0">
          {if $Termine|@count > 0}
            <table class="ztable">
              <thead><tr><th>Art</th><th>Gerät</th><th>Termin</th><th>Status</th><th>Zuständig</th></tr></thead>
              <tbody>
              {foreach from=$Termine item=t}
                <tr>
                  <td>{$t.typeLabel|escape}</td>
                  <td style="font-size:13px">{if $t.resourceName != ''}{$t.resourceName|escape}{else}<span class="muted">ganze Buchung</span>{/if}</td>
                  <td style="font-size:13px">{if $t.terminLabel != ''}{$t.terminLabel|escape} Uhr{else}<span class="muted">—</span>{/if}</td>
                  <td><span class="badge {$t.statusBadge|escape}">{$t.statusLabel|escape}</span></td>
                  <td style="font-size:13px">{if $t.staff != ''}{$t.staff|escape}{else}<span class="muted">—</span>{/if}</td>
                </tr>
              {/foreach}
              </tbody>
            </table>
          {else}
            <div class="info-box" style="margin:14px">
              <span>Keine Übergabetermine hinterlegt.</span>
            </div>
          {/if}
        </div>
      </div>

    {/if}

  </div>
</main>

{include file='globalfooter.tpl'}
