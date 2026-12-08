<?php

define('ROOT_DIR', '../');
require_once(ROOT_DIR . 'Pages/ZhlGeraetAdminPage.php');

$page = new ZhlGeraetAdminPage();
$page->PageLoadWithChrome();
