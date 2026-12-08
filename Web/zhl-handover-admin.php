<?php

define('ROOT_DIR', '../');
require_once(ROOT_DIR . 'Pages/ZhlUebergabenPage.php');

$page = new ZhlUebergabenPage();
$page->PageLoadWithChrome();
