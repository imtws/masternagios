<?php
/**
 * ViewNagios - API Front Controller
 */

require_once __DIR__ . '/bootstrap.php';

Auth::requireApi();

// 여러 원격 서버의 데이터를 합치므로 기본 128MB보다 여유를 둔다.
ini_set('memory_limit', '512M');

$request = new Request();
Router::dispatch($request);
