<?php
/**
 * ViewNagios - Web Application Entry Point
 */

require_once __DIR__ . '/bootstrap.php';

Auth::requirePage();

$controller = new ViewController();
$controller->index();
