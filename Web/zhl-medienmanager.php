<?php

define('ROOT_DIR', '../');
require_once(ROOT_DIR . 'Pages/ZhlRueckgabenPage.php');

$page = new ZhlRueckgabenPage();
$page->PageLoadWithChrome();
