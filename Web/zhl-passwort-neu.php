<?php
/**
 * ZHL: Pflicht-Passwortwechsel nach dem Login (siehe Pages/ZhlPasswordUpgradePage.php).
 */

define('ROOT_DIR', '../');

require_once(ROOT_DIR . 'Pages/ZhlPasswordUpgradePage.php');

$page = new ZhlPasswordUpgradePage();
$page->PageLoad();
