<?php
/** SSO 로그인 콜백: 게이트웨이가 ?code=...&state=...로 돌려보내는 주소 */

require_once dirname(__DIR__, 2) . '/bootstrap.php';

Auth::handleCallback();
