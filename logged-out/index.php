<?php
/** 로그아웃 후 화면 (로그인 없이 열린다) */

require_once dirname(__DIR__) . '/bootstrap.php';

Auth::message(200, '로그아웃되었습니다', '', '다시 로그인');
