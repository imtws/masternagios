<?php
/**
 * masternagios - 원격 서버 관리 화면 (관리자 전용)
 */

require_once dirname(__DIR__) . '/bootstrap.php';

header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');

$user = Auth::requirePage();
if (AdminController::currentAdmin() === null) {
    Auth::message(403, '관리자 권한이 없습니다',
        "config.local.php의 admin_users에 아래 사용자 ID를 추가해야 합니다.\n" . $user['sub'], '모니터링 화면으로');
}

$adminView = ($_GET['view'] ?? '') === 'audit' ? 'audit' : 'instances';
require VIEWNAGIOS_APP . '/Views/admin/layout.php';
