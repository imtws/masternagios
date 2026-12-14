<?php
/** 로그아웃 (POST): 서비스 세션을 지우고 게이트웨이 로그아웃으로 보낸다 */

require_once dirname(__DIR__, 2) . '/bootstrap.php';

Auth::handleLogout();
