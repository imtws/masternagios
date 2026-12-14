<?php
/**
 * masternagios - 원격 서버 관리 API (관리자 전용)
 * SSO 로그인 + config의 admin_users로 보호한다. README 참고.
 */

require_once dirname(__DIR__) . '/bootstrap.php';

Auth::requireApi();

// 원본 응답 저장은 9종 응답을 한 번에 받으므로 일반 요청보다 여유를 둔다.
ini_set('memory_limit', '1024M');
set_time_limit(60);

(new AdminController(new Request()))->dispatch();
