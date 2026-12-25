<!DOCTYPE html>
<html lang="{$HtmlLang}" dir="{$HtmlTextDirection}">

<head>
    <title>{if isset($TitleKey) && $TitleKey neq ''}{translate key=$TitleKey args=$TitleArgs}{else}{$Title}{/if}</title>
    <meta http-equiv="Content-Type" content="text/html; charset={$Charset}" />
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex" />
    {if isset($ShouldLogout) && $ShouldLogout}
        <meta http-equiv="REFRESH"
            content="{$SessionTimeoutSeconds};URL={$Path}logout.php?{QueryStringKeys::REDIRECT}={$smarty.server.REQUEST_URI|urlencode}" />
    {/if}
    {if $FaviconUrl == 'favicon.svg'}
        {* PNG for browsers without SVG favicons; its `sizes` attribute keeps Chrome on the SVG *}
        <link rel="icon" href="{$Path}favicon.png" sizes="62x75" type="image/png" />
        <link rel="icon" href="{$Path}{$FaviconUrl}" type="image/svg+xml" />
    {else}
        <link rel="icon" href="{$Path}{$FaviconUrl}" />
    {/if}
    <!-- JavaScript -->
    {if isset($UseLocalJquery) && $UseLocalJquery}
        {vendor_js src="jquery/3.3.1/jquery-3.3.1.min.js"}
        {vendor_js src="jquery-migrate/3.6.0/jquery-migrate-3.6.0.min.js"}
        {vendor_js src="jquery-ui/1.14.2/js/jquery-ui.1.14.2.min.js"}
        {vendor_js src="bootstrap/5.3.3/js/bootstrap.bundle.min.js"}
    {else}
        <script src="https://code.jquery.com/jquery-3.3.1.min.js"
            integrity="sha256-FgpCb/KJQlLNfOu91ta32o/NMZxltwRo8QtmkMRdAu8=" crossorigin="anonymous"></script>
        <script src="https://code.jquery.com/jquery-migrate-3.6.0.min.js"
            integrity="sha256-LWwll4H5AAC/20gH21NFgk4rYMvZhvc1KD0c5iG7QvM=" crossorigin="anonymous"></script>
        <script src="https://code.jquery.com/ui/1.14.2/jquery-ui.min.js"
            integrity="sha256-mblSWfbYzaq/f+4akyMhE6XELCou4jbkgPv+JQPER2M=" crossorigin="anonymous"></script>
        <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"
            integrity="sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz" crossorigin="anonymous">
        </script>
    {/if}

    <!-- End JavaScript -->

    <!-- CSS -->
    {if isset($UseLocalJquery) && $UseLocalJquery}
        {vendor_css src="jquery-ui/1.14.2/css/jquery-ui.1.14.2.min.css"}
        {vendor_css src="bootstrap-icons/1.11.3/css/bootstrap-icons.min.css"}
        {vendor_css src="bootstrap/5.3.3/css/bootstrap.css"}
        {vendor_css src="flatpickr/4.6.13/css/flatpickr.min.css"}
        {if isset($Trumbowyg) && $Trumbowyg}
            {vendor_css src="trumbowyg/2.27.3/css/trumbowyg.min.css"}
        {/if}
        {if isset($DataTable) && $DataTable}
            {vendor_css src="datatables/3.0.1/css/dataTables.bootstrap5.min.css"}
            {vendor_css src="datatables-responsive/4.0.1/css/responsive.bootstrap5.min.css"}
            {vendor_css src="datatables-buttons/4.0.1/css/buttons.bootstrap5.min.css"}
        {/if}
    {else}
        <link rel="stylesheet" href="https://code.jquery.com/ui/1.14.2/themes/smoothness/jquery-ui.css" type="text/css" />
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"
            integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css">
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/flatpickr.min.css"
            integrity="sha384-RkASv+6KfBMW9eknReJIJ6b3UnjKOKC5bOUaNgIY778NFbQ8MtWq9Lr/khUgqtTt" crossorigin="anonymous">
        {if isset($Trumbowyg) && $Trumbowyg}
            <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/Trumbowyg/2.27.3/ui/trumbowyg.min.css"
                type="text/css" />
        {/if}
        {if isset($DataTable) && $DataTable}
            <link href="https://cdn.datatables.net/3.0.1/css/dataTables.bootstrap5.min.css" rel="stylesheet" integrity="sha384-OlHQFPrLwnmeXJfLPQ4jqFbOgPdCIW0hRoNKjPLyIZv7FxVwt3dythZstNHJQRtV" crossorigin="anonymous">
            <link href="https://cdn.datatables.net/responsive/4.0.1/css/responsive.bootstrap5.min.css" rel="stylesheet" integrity="sha384-IccFVZxMebKzou2YAT+5kHCpRTtvbJKtU1WS6PmGGeO3LvfGhMNgmeDE5k59j9Qk" crossorigin="anonymous">
            <link href="https://cdn.datatables.net/buttons/4.0.1/css/buttons.bootstrap5.min.css" rel="stylesheet" integrity="sha384-bYPwNBWmi1WFXmRpFZBo/GIeUEOJhbZ+Lcavx5JEeGMZVFxBtV7+FXUtsJZd/+yD" crossorigin="anonymous">
        {/if}
    {/if}
    {if isset($InlineEdit) && $InlineEdit}
        {vendor_css src="x-editable/1.5.1/css/bootstrap-editable.css"}
    {/if}
    {if isset($Select2) && $Select2}
        {if isset($UseLocalJquery) && $UseLocalJquery}
            {vendor_css src="select2/4.1.0/css/select2.min.css"}
        {else}
            <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0/dist/css/select2.min.css" rel="stylesheet" />
        {/if}
    {/if}

    {if isset($CssFontStylesheet) && $CssFontStylesheet neq ''}
        {cssfile src=$CssFontStylesheet}
    {/if}
    {cssfile src="librebooking.css"}
    {if isset($cssFiles) && $cssFiles neq ''}
        {assign var='CssFileList' value=$cssFiles|split:','}
        {foreach from=$CssFileList item=cssFile}
            {cssfile src=$cssFile}
        {/foreach}
    {/if}
    {if isset($CssUrl) && $CssUrl neq ''}
        {cssfile src=$CssUrl}
    {/if}
    {if isset($CssStylingFile) && $CssStylingFile neq ''}
        {cssfile src='styling-plugin.php'}
    {/if}
    {if isset($CssExtensionFile) && $CssExtensionFile neq ''}
        {cssfile src=$CssExtensionFile}
    {/if}
    {cssfile src='css/zhl-chrome.css'}

    {if isset($printCssFiles) && $printCssFiles neq ''}
        {assign var='PrintCssFileList' value=$printCssFiles|split:','}
        {foreach from=$PrintCssFileList item=cssFile}
            <link rel='stylesheet' type='text/css' href='{$Path}{$cssFile}' media='print' />
        {/foreach}
    {/if}

    <!-- End CSS -->
</head>

<body data-bs-theme='{$cssTheme}' data-font='{$CssFont|escape}'>

    <noscript>
        <div class="alert alert-warning text-center m-2" role="alert">
            {translate key="JavascriptRequired"}
        </div>
    </noscript>

    {* Alert everyone if `script.url` is unset or missing the required `/Web` suffix, as either will cause issues. *}
    {if !isset($ScriptUrl) || $ScriptUrl eq ''}
        <div id="script-url-warning" class="alert alert-danger text-center m-2" role="alert">
            {translate key="ScriptUrlNotConfigured"}
        </div>
    {elseif !empty($ScriptUrlMissingWebSuffix)}
        <div id="script-url-web-suffix-warning" class="alert alert-danger text-center m-2" role="alert">
            {translate key="ScriptUrlMissingWebSuffix"}
        </div>
    {/if}

    {if !isset($HideNavBar) || $HideNavBar == false}
        <nav class="navbar navbar-expand-lg zhl-navbar shadow-sm py-2 sticky-top zhl-navbar-brand-wrap">
            <div class="container-fluid">
                <a class="navbar-brand zhl-navbar-brand d-flex align-items-center" href="{$Path}zhl-dashboard.php">
                    <img src="{$Path}img/ZHL-Logo-Text_Side-Green-Background.png" alt="Medienausleihe ZHL" class="zhl-chrome-logo">
                </a>
                <a class="zhl-chrome-ubt d-flex align-items-center me-auto me-lg-3" href="https://www.uni-bayreuth.de/" target="_blank" rel="noopener">
                    <img src="{$Path}img/ubt-logo-white.svg" alt="Universität Bayreuth" height="32">
                </a>
                <button type="button" class="navbar-toggler" data-bs-toggle="collapse"
                    data-bs-target="#librebooking-navigation" aria-controls="librebooking-navigation" aria-expanded="false"
                    aria-label="{translate key=ShowHideNavigation}">
                    <span class="navbar-toggler-icon"></span>
                </button>
                <div class="collapse navbar-collapse" id="librebooking-navigation">
                    <ul class="navbar-nav me-auto mb-2 mb-lg-0">
                        {if isset($LoggedIn) && $LoggedIn}
                            <li class="nav-item" id="navDashboard"><a class="nav-link"
                                    href="{$Path}zhl-dashboard.php">{translate key="ZhlDevices"}</a></li>
                            <li class="nav-item" id="navMyBookings"><a class="nav-link"
                                    href="{$Path}zhl-bookings.php">{translate key="ZhlMyBookings"}</a></li>
                            <li class="nav-item" id="navAccount"><a class="nav-link"
                                    href="{$Path}zhl-account.php">{translate key="ZhlNavAccount"}</a></li>
                            {if isset($CanViewAdmin) && $CanViewAdmin}
                                <li class="nav-item dropdown" id="navApplicationManagementDropdown">
                                    <a href="#" class="nav-link link-primary dropdown-toggle" role="button"
                                        data-bs-toggle="dropdown">{translate key="ApplicationManagement"}</a>
                                    <ul class="dropdown-menu">
                                        <li id="navManageReservations"><a class="dropdown-item"
                                                href="{$Path}admin/manage_reservations.php">{translate key="ManageReservations"}</a>
                                        </li>
                                        <li id="navManageBlackouts"><a class="dropdown-item"
                                                href="{$Path}admin/manage_blackouts.php">{translate key="ManageBlackouts"}</a>
                                        </li>
                                        <li id="navManageQuotas"><a class="dropdown-item"
                                                href="{$Path}admin/manage_quotas.php">{translate key="ManageQuotas"}</a>
                                        </li>
                                        <li>
                                            <hr class="dropdown-divider">
                                        </li>
                                        <li id="navManageSchedules"><a class="dropdown-item"
                                                href="{$Path}admin/manage_schedules.php">{translate key="ManageSchedules"}</a>
                                        <li id="navManageResources"><a class="dropdown-item"
                                                href="{$Path}admin/manage_resources.php">{translate key="ManageResources"}</a>
                                        </li>
                                        <li id="navManageAccessories"><a class="dropdown-item"
                                                href="{$Path}admin/manage_accessories.php">{translate key="ManageAccessories"}</a>
                                        </li>

                                        <li>
                                            <hr class="dropdown-divider">
                                        </li>
                                        <li id="navManageUsers"><a class="dropdown-item"
                                                href="{$Path}admin/manage_users.php">{translate key="ManageUsers"}</a>
                                        </li>
                                        <li id="navManageGroups"><a class="dropdown-item"
                                                href="{$Path}admin/manage_groups.php">{translate key="ManageGroups"}</a>
                                        </li>

                                        <li id="navManageAnnouncements"><a class="dropdown-item"
                                                href="{$Path}admin/manage_announcements.php">{translate key="ManageAnnouncements"}</a>
                                        </li>
                                        <li class="divider"></li>
                                        {if isset($PaymentsEnabled) && $PaymentsEnabled}
                                            <li id="navManagePayments"><a class="dropdown-item"
                                                    href="{$Path}admin/manage_payments.php">{translate key="ManagePayments"}</a>
                                            </li>
                                        {/if}
                                        <li id="navManageAttributes"><a class="dropdown-item"
                                                href="{$Path}admin/manage_attributes.php">{translate key="CustomAttributes"}</a>
                                        </li>
                                    </ul>
                                </li>
                                {* ZHL 08.12.2026: alle Seiten des Ausleihbetriebs in einem eigenen Menü (vorher teils in
                                   „Anwendungsverwaltung“, teils gar nicht verlinkt). Markierung „wo bin ich“: Skript unten. *}
                                <li class="nav-item dropdown" id="navZhlBetriebDropdown">
                                    <a href="#" class="nav-link link-primary dropdown-toggle" role="button"
                                        data-bs-toggle="dropdown">{translate key="ZhlNavBetrieb"}</a>
                                    <ul class="dropdown-menu">
                                        <li><h6 class="dropdown-header">{translate key="ZhlNavSecDaily"}</h6></li>
                                        <li id="navZhlAusleihen"><a class="dropdown-item" href="{$Path}zhl-medienmanager-ausleihen.php">{translate key="ZhlNavAusleihen"}</a></li>
                                        <li id="navZhlRueckgaben"><a class="dropdown-item" href="{$Path}zhl-medienmanager.php">{translate key="ZhlNavRueckgaben"}</a></li>
                                        <li id="navZhlBestaetigung"><a class="dropdown-item" href="{$Path}zhl-bestaetigung.php">{translate key="ZhlNavBestaetigung"}</a></li>
                                        <li id="navZhlHandover"><a class="dropdown-item" href="{$Path}zhl-handover-admin.php">{translate key="ZhlNavHandovers"}</a></li>
                                        <li id="navZhlTermine"><a class="dropdown-item" href="{$Path}zhl-termine-admin.php">{translate key="ZhlNavTermine"}</a></li>
                                        <li id="navZhlTerminwuensche"><a class="dropdown-item" href="{$Path}zhl-termin-anfrage-admin.php">{translate key="ZhlNavTerminwuensche"}</a></li>
                                        <li id="navZhlBelegung"><a class="dropdown-item" href="{$Path}schedule.php?sid=8">{translate key="ZhlNavBelegung"}</a></li>
                                        <li><hr class="dropdown-divider"></li>
                                        <li><h6 class="dropdown-header">{translate key="ZhlNavSecSetup"}</h6></li>
                                        <li id="navZhlMatrix"><a class="dropdown-item" href="{$Path}zhl-uebergabe-admin.php">{translate key="ZhlNavMatrix"}</a></li>
                                        <li id="navZhlAblageorte"><a class="dropdown-item" href="{$Path}zhl-return-locations-admin.php">{translate key="ZhlNavAblageorte"}</a></li>
                                        <li id="navZhlCertificates"><a class="dropdown-item" href="{$Path}zhl-certificates-admin.php">{translate key="ZhlNavCertificates"}</a></li>
                                        <li id="navZhlBundles"><a class="dropdown-item" href="{$Path}zhl-bundles-admin.php">{translate key="ZhlNavBundles"}</a></li>
                                        <li id="navZhlTypeInfo"><a class="dropdown-item" href="{$Path}zhl-typeinfo-admin.php">{translate key="ZhlNavTypeInfo"}</a></li>
                                        <li id="navZhlSonderfreigaben"><a class="dropdown-item" href="{$Path}zhl-dauer-ausnahme-admin.php">{translate key="ZhlNavSonderfreigaben"}</a></li>
                                        <li id="navZhlMahnungen"><a class="dropdown-item" href="{$Path}zhl-mahnungen-admin.php">{translate key="ZhlNavMahnungen"}</a></li>
                                        <li id="navZhlReport"><a class="dropdown-item" href="{$Path}zhl-einfuehrung-report-admin.php">{translate key="ZhlNavReport"}</a></li>
                                        <li id="navZhlAudit"><a class="dropdown-item" href="{$Path}zhl-audit.php">{translate key="ZhlNavAudit"}</a></li>
                                    </ul>
                                </li>
                            {/if}
                            {if isset($CanViewResponsibilities) && $CanViewResponsibilities}
                                <li class="nav-item dropdown" id="navResponsibilitiesDropdown">
                                    <a href="#" class="nav-link link-primary dropdown-toggle" role="button"
                                        data-bs-toggle="dropdown">{translate key="Responsibilities"}</a>
                                    <ul class="dropdown-menu">
                                        {if isset($CanViewGroupAdmin) && $CanViewGroupAdmin}
                                            <li id="navResponsibilitiesGAUsers"><a class="dropdown-item"
                                                    href="{$Path}admin/manage_group_users.php">{translate key="ManageUsers"}</a>
                                            </li>
                                            <li id="navResponsibilitiesGAReservations"><a class="dropdown-item"
                                                    href="{$Path}admin/manage_group_reservations.php">{translate key="GroupReservations"}</a>
                                            </li>
                                            <li id="navResponsibilitiesGAGroups"><a class="dropdown-item"
                                                    href="{$Path}admin/manage_admin_groups.php">{translate key="ManageGroups"}</a>
                                            </li>
                                        {/if}
                                        {if (isset($CanViewResourceAdmin) && $CanViewResourceAdmin) || (isset($CanViewScheduleAdmin) && $CanViewScheduleAdmin)}
                                            <li id="navResponsibilitiesRAResources"><a class="dropdown-item"
                                                    href="{$Path}admin/manage_admin_resources.php">{translate key="ManageResources"}</a>
                                            </li>
                                            <li id="navResponsibilitiesRABlackouts"><a class="dropdown-item"
                                                    href="{$Path}admin/manage_blackouts.php">{translate key="ManageBlackouts"}</a>
                                            </li>
                                        {/if}
                                        {if isset($CanViewResourceAdmin) && $CanViewResourceAdmin}
                                            <li id="navResponsibilitiesRAReservations">
                                                <a class="dropdown-item"
                                                    href="{$Path}admin/manage_resource_reservations.php">{translate key="ResourceReservations"}</a>
                                            </li>
                                        {/if}
                                        {if isset($CanViewScheduleAdmin) && $CanViewScheduleAdmin}
                                            <li id="navResponsibilitiesSASchedules">
                                                <a class="dropdown-item"
                                                    href="{$Path}admin/manage_admin_schedules.php">{translate key="ManageSchedules"}</a>
                                            </li>
                                            <li id="navResponsibilitiesSAReservations">
                                                <a class="dropdown-item"
                                                    href="{$Path}admin/manage_schedule_reservations.php">{translate key="ScheduleReservations"}</a>
                                            </li>
                                        {/if}
                                        <li id="navResponsibilitiesAnnouncements">
                                            <a class="dropdown-item"
                                                href="{$Path}admin/manage_announcements.php">{translate key="ManageAnnouncements"}</a>
                                        </li>
                                    </ul>
                                </li>
                            {/if}
                            {if isset($CanViewReports) && $CanViewReports}
                                <li class="nav-item dropdown" id="navReportsDropdown">
                                    <a href="#" class="nav-link link-primary dropdown-toggle" role="button"
                                        data-bs-toggle="dropdown">{translate key="Reports"}</a>
                                    <ul class="dropdown-menu">
                                        <li id="navGenerateReport">
                                            <a class="dropdown-item"
                                                href="{$Path}reports/{Pages::REPORTS_GENERATE}">{translate key=GenerateReport}</a>
                                        </li>
                                        <li id="navSavedReports">
                                            <a class="dropdown-item"
                                                href="{$Path}reports/{Pages::REPORTS_SAVED}">{translate key=MySavedReports}</a>
                                        </li>
                                        <li id="navCommonReports">
                                            <a class="dropdown-item"
                                                href="{$Path}reports/{Pages::REPORTS_COMMON}">{translate key=CommonReports}</a>
                                        </li>
                                    </ul>
                                </li>
                            {/if}
                        {/if}

                    </ul>
                    <ul class="navbar-nav navbar-right">
                        {if isset($ShowScheduleLink) && $ShowScheduleLink}
                            <li class="nav-item dropdown" id="navScheduleDropdown">
                                <a href="#" class="nav-link link-primary dropdown-toggle" role="button"
                                    data-bs-toggle="dropdown">{translate key="Schedule"}</a>
                                <ul class="dropdown-menu">
                                    <li id="navViewSchedule"><a class="dropdown-item"
                                            href="view-schedule.php">{translate key='ViewSchedule'}</a>
                                    </li>
                                    <li id="navViewCalendar"><a class="dropdown-item"
                                            href="view-calendar.php">{translate key='ViewCalendar'}</a>
                                    </li>
                                </ul>
                            </li>
                        {/if}
                        {if isset($CanViewAdmin) && $CanViewAdmin}
                            <li class="nav-item dropdown" id="navHelpDropdown">
                                <a href="#" class="nav-link link-primary dropdown-toggle" role="button"
                                    data-bs-toggle="dropdown">
                                    <span class="visually-hidden">Configuration</span>
                                    <i class="bi bi-gear-fill"></i>
                                    {if isset($ShowNewVersion) && $ShowNewVersion}<span
                                            class="badge badge-new-version new-version"
                                        id="newVersionBadge">{translate key=NewVersion}</span>{/if}
                                </a>
                                <ul class="dropdown-menu dropdown-menu-end">
                                    {if isset($EnableConfigurationPage) && $EnableConfigurationPage}
                                        <li id="navManageConfiguration"><a class="dropdown-item"
                                                href="{$Path}admin/manage_configuration.php">{translate key="ManageConfiguration"}</a>
                                        </li>
                                    {/if}
                                    <li id="navEmailTemplates"><a class="dropdown-item"
                                            href="{$Path}admin/manage_email_templates.php">{translate key="ManageEmailTemplates"}</a>
                                    </li>
                                    <li id="navLookAndFeel"><a class="dropdown-item"
                                            href="{$Path}admin/manage_theme.php">{translate key="LookAndFeel"}</a>
                                    </li>
                                    <li id="navImport"><a class="dropdown-item"
                                            href="{$Path}admin/ics_import.php">{translate key="Import"}</a>
                                    </li>
                                    <li id="navServerSettings"><a class="dropdown-item"
                                            href="{$Path}admin/server_settings.php">{translate key="ServerSettings"}</a>
                                    </li>
                                    <li id="navDataCleanup"><a class="dropdown-item"
                                            href="{$Path}admin/data_cleanup.php">{translate key="DataCleanup"}</a>
                                    </li>
                                    {if isset($ShowNewVersion) && $ShowNewVersion}
                                        <li>
                                            <hr class="dropdown-divider">
                                        </li>
                                        <li id="navNewVersion" class="new-version">
                                            <a class="dropdown-item"
                                                href="https://github.com/LibreBooking/librebooking/releases">{translate key=WhatsNew}</a>
                                        </li>
                                    {/if}
                                </ul>
                            </li>
                        {/if}
                        {* ZHL: Sprachwahl als schlichte EN/DE-Pille (wie auf zhl-start.php),
                           statt Globus-Dropdown. Bei genau 2 Sprachen erscheint genau ein
                           Knopf, der auf die jeweils andere Sprache umschaltet. *}
                        {if isset($LoggedIn) && $LoggedIn && count($AvailableLanguages) > 1}
                            <li class="nav-item d-flex align-items-center" id="navLanguageToggle">
                                {foreach from=$AvailableLanguages item=lang}
                                    {if $CurrentLanguage != $lang->GetLanguageCode()}
                                        <button type="button" class="zhl-lang-toggle"
                                            data-lang-code="{$lang->GetLanguageCode()}"
                                            aria-label="{$lang->GetDisplayName()}"
                                            title="{$lang->GetDisplayName()}">{$lang->GetLanguageCode()|truncate:2:'':true|upper}</button>
                                    {/if}
                                {/foreach}
                            </li>
                        {/if}
                        {* ZHL: natives Help-Dropdown (LibreBooking-Wiki) entfernt — nicht gewünscht. *}
                        {if isset($LoggedIn) && $LoggedIn}
                            <li class="nav-item" id="navSignOut"><a class="nav-link link-primary"
                                    href="{$Path}logout.php">{translate key="SignOut"}</a></li>
                        {else}
                            <li class="nav-item" id="navLogIn"><a class="nav-link  link-primary"
                                    href="{$Path}index.php">{translate key="LogIn"}</a></li>
                        {/if}
                    </ul>
                </div>
            </div>
        </nav>
        {* ZHL 08.12.2026 „wo bin ich“: passenden Menüpunkt markieren; liegt er in einem Klappmenü oder ist die
           Seite eine Unterseite, zeigt eine Pfadzeile unter dem Balken, wo man ist. *}
        <style>
            .zhl-crumb { padding: 8px 16px 0; font-size: .9rem; color: #5b6b64; }
            .zhl-crumb a { color: #00744c; text-decoration: none; }
            .zhl-crumb a:hover { text-decoration: underline; }
            .zhl-crumb strong { color: #1f2937; font-weight: 600; }
            .zhl-crumb-sep { color: #9aa8a1; margin: 0 4px; }
        </style>
        <div class="zhl-crumb container-fluid d-none" id="zhlCrumb" aria-label="Pfad"></div>
        {literal}
        <script>
        (function () {
            var nav = document.getElementById('librebooking-navigation');
            if (!nav) { return; }
            var file = (location.pathname.split('/').pop() || '').toLowerCase();
            // Unterseiten ohne eigenen Menüpunkt: welcher Menüpunkt ist ihr Zuhause?
            var parent = {
                'zhl-book.php': 'zhl-dashboard.php', 'zhl-bundle-book.php': 'zhl-dashboard.php',
                'zhl-mehrfach-book.php': 'zhl-dashboard.php', 'zhl-paket-book.php': 'zhl-dashboard.php',
                'zhl-assistant.php': 'zhl-dashboard.php', 'zhl-termin-anfrage.php': 'zhl-dashboard.php',
                'zhl-dauer-ausnahme.php': 'zhl-dashboard.php',
                'zhl-booking-detail.php': 'zhl-bookings.php', 'zhl-resource-return.php': 'zhl-bookings.php',
                'profile.php': 'zhl-account.php', 'password.php': 'zhl-account.php',
                'zhl-ablage-pruefen.php': 'zhl-medienmanager.php',
                'zhl-buchung-admin.php': 'zhl-medienmanager-ausleihen.php',
                'zhl-geraet-admin.php': 'zhl-medienmanager-ausleihen.php',
                'zhl-handover-check.php': 'zhl-handover-admin.php', 'zhl-handover-select.php': 'zhl-handover-admin.php'
            };
            var target = parent[file] || file;
            var link = null;
            nav.querySelectorAll('a.nav-link, a.dropdown-item').forEach(function (a) {
                if (link) { return; }
                var href = (a.getAttribute('href') || '').split('?')[0].split('/').pop().toLowerCase();
                if (href && href === target) { link = a; }
            });
            if (!link) { return; }
            link.classList.add('active');
            link.setAttribute('aria-current', 'page');
            var parts = [];
            var dd = link.closest('.dropdown');
            if (dd) {
                var toggle = dd.querySelector('.dropdown-toggle');
                if (toggle) { toggle.classList.add('active'); parts.push(toggle.textContent.trim()); }
            }
            var isSub = target !== file;
            if (!dd && !isSub) { return; }
            var crumb = document.getElementById('zhlCrumb');
            var esc = function (t) { var d = document.createElement('span'); d.textContent = t; return d.innerHTML; };
            var html = parts.map(esc);
            var label = link.textContent.trim();
            html.push(isSub ? '<a href="' + link.getAttribute('href') + '">' + esc(label) + '</a>' : '<strong>' + esc(label) + '</strong>');
            if (isSub) {
                var dt = document.title, cut = dt.indexOf(' - ');
                var t = (cut >= 0 ? dt.slice(cut + 3) : dt).trim();
                if (t && t !== label) { html.push('<strong>' + esc(t) + '</strong>'); }
            }
            crumb.innerHTML = html.join(' <span class="zhl-crumb-sep">›</span> ');
            crumb.classList.remove('d-none');
        })();
        </script>
        {/literal}
    {/if}

<div id="main" class="container-fluid my-3" role="main">
