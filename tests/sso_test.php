<?php
/**
 * SSO 로그인 테스트: 로그인 흐름, JWT 위조 거부, 세션 8시간, 권한, 로그아웃.
 * 모의 게이트웨이(tests/mock-sso/router.php)와 앱을 php -S로 띄워 쓴다. 실제 게이트웨이는 부르지 않는다.
 *
 *   php tests/sso_test.php
 */

if (PHP_SAPI !== 'cli') exit;

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/masternagios-ssotest-' . getmypid();
$dataDir = "$tmp/data";
$ssoDir = "$tmp/sso";
$work = "$tmp/www";
@mkdir($dataDir, 0750, true);
@mkdir($ssoDir, 0750, true);
@mkdir($work, 0750, true);

require $root . '/bootstrap.php';

$pass = 0;
$fail = 0;
function check(string $name, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ok   $name\n"; }
    else { $fail++; echo "  FAIL $name" . ($detail !== '' ? " -- $detail" : '') . "\n"; }
}
function section(string $t): void { echo "\n[$t]\n"; }
function freePort(): int {
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int)substr(strrchr(stream_socket_get_name($s, false), ':'), 1);
    fclose($s);
    return $port;
}
function startServer(int $port, string $docroot, ?string $router, string $log, array $env) {
    $cmd = [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $docroot];
    if ($router) $cmd[] = $router;
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, null, $env + getenv());
    for ($i = 0; $i < 50; $i++) {
        $s = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
        if ($s) { fclose($s); return $proc; }
        usleep(100000);
    }
    throw new RuntimeException("서버 시작 실패: $port");
}

/** 쿠키를 들고 다니는 브라우저 흉내. 리다이렉트는 직접 따라간다. */
class Browser {
    public array $cookies = [];   // name => [value, path]
    public array $setCookies = [];

    public function request(string $method, string $url, array $headers = [], ?string $body = null): array {
        $path = parse_url($url, PHP_URL_PATH) ?: '/';
        $send = [];
        foreach ($this->cookies as $n => [$v, $p]) {
            if (str_starts_with($path, $p)) $send[] = "$n=$v";
        }
        if ($send) $headers[] = 'Cookie: ' . implode('; ', $send);
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 30]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $raw = (string)curl_exec($ch);
        $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $head = substr($raw, 0, $hs);
        $this->setCookies = [];
        preg_match_all('/^Set-Cookie: ([^=]+)=([^;\r]*)(.*)$/mi', $head, $m, PREG_SET_ORDER);
        foreach ($m as [$line, $n, $v, $attrs]) {
            $this->setCookies[$n] = trim($line);
            preg_match('/path=([^;\r]+)/i', $attrs, $pm);
            if ($v === '' || $v === 'deleted') unset($this->cookies[$n]);
            else $this->cookies[$n] = [$v, trim($pm[1] ?? '/')];
        }
        preg_match('/^Location: (.*?)\r?$/mi', $head, $lm);
        return ['code' => curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'head' => $head, 'body' => substr($raw, $hs), 'location' => $lm[1] ?? ''];
    }

    /** 로그인 시작 → 게이트웨이 → 콜백까지. 콜백 응답을 돌려준다. */
    public function login(string $url): array {
        $r = $this->request('GET', $url);
        $r = $this->request('GET', $r['location']);
        return $this->request('GET', $r['location']);
    }
}

// 하위 경로 설치(/masternagios)를 흉내 낸다
symlink($root, "$work/masternagios");
$ssoPort = freePort();
$appPort = freePort();
$noSsoPort = freePort();
$host = "http://127.0.0.1:$appPort";
$app = "$host/masternagios";
$secret = 'test-secret-do-not-log-me';
foreach ([1, 2] as $n) {
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $pem);
    file_put_contents("$ssoDir/key$n.pem", $pem);
}
function gateway(string $mode = 'ok', array $claims = []): void {
    global $ssoDir, $app, $secret;
    file_put_contents("$ssoDir/config.json", json_encode(['client_id' => 'masternagios', 'client_secret' => $secret,
        'callback' => "$app/sso/callback", 'logged_out' => "$app/logged-out", 'mode' => $mode, 'claims' => $claims]));
}
gateway();

$env = [
    'MASTERNAGIOS_DATA_DIR' => $dataDir, 'MASTERNAGIOS_KEY_FILE' => "$tmp/none.key", 'MASTERNAGIOS_ALLOW_HTTP' => '1',
    'MASTERNAGIOS_DEV_ADMIN_USER' => 'tester', 'MASTERNAGIOS_SSO_COOKIE_SECURE' => '1',
    'SSO_URL' => "http://127.0.0.1:$ssoPort", 'SSO_CLIENT_ID' => 'masternagios', 'SSO_CLIENT_SECRET' => $secret,
];
$procs = [
    startServer($ssoPort, $ssoDir, "$root/tests/mock-sso/router.php", "$tmp/sso.log", ['MOCK_SSO_DIR' => $ssoDir]),
    startServer($appPort, $work, null, "$tmp/app.log", $env),
    startServer($noSsoPort, $root, null, "$tmp/nosso.log", ['MASTERNAGIOS_DATA_DIR' => $dataDir, 'MASTERNAGIOS_DEV_ADMIN_USER' => '']),
];
$sessions = static fn() => glob("$dataDir/sessions/sess_*") ?: [];

try {
    section('로그인 전');
    $b = new Browser();
    $r = $b->request('GET', "$app/?x=1");
    check('화면은 게이트웨이로 302', $r['code'] === 302 && str_starts_with($r['location'], "http://127.0.0.1:$ssoPort/login?client_id=masternagios&state="), $r['location']);
    check('redirect_uri를 보내지 않음', !str_contains($r['location'], 'redirect_uri'));
    foreach (['sso_state', 'sso_return'] as $c) {
        $sc = strtolower($b->setCookies[$c] ?? '');
        check("$c 쿠키 속성", str_contains($sc, 'path=/masternagios/sso/callback') && str_contains($sc, 'httponly')
            && str_contains($sc, 'secure') && str_contains($sc, 'samesite=lax'), $sc);
    }
    $s1 = $b->cookies['sso_state'][0];
    $b->request('GET', "$app/");
    check('state는 요청마다 새로 만듦', $s1 !== $b->cookies['sso_state'][0]);
    foreach (['api.php?action=tactical', 'admin/api.php?action=list', 'dev/api.php?action=tactical', 'dev/admin/api.php?action=list'] as $u) {
        if (str_starts_with($u, 'dev/') && !is_dir("$root/dev")) continue;
        $r = $b->request('GET', "$app/$u");
        check("$u 는 401", $r['code'] === 401 && stripos($r['head'], 'X-Login-Required: 1') !== false && json_decode($r['body'], true)['success'] === false, (string)$r['code']);
    }
    foreach (['index.php', 'admin/', 'dev/', 'dev/admin/'] as $u) {
        if (str_starts_with($u, 'dev/') && !is_dir("$root/dev")) continue;
        check("$u 는 로그인으로", $b->request('GET', "$app/$u")['code'] === 302);
    }
    $r = (new Browser())->request('GET', "$app/", ['Cookie: masternagios_sid=' . str_repeat('a', 32)]);
    check('서버에 없는 세션 쿠키는 무시', $r['code'] === 302 && !$sessions());

    section('로그인');
    $b = new Browser();
    $r = $b->login("$app/?page=2&q=a%20b");
    check('원래 페이지로 돌아감', $r['code'] === 302 && $r['location'] === '/masternagios/?page=2&q=a%20b', $r['code'] . ' ' . $r['location']);
    $sc = strtolower($b->setCookies['masternagios_sid'] ?? '');
    check('세션 쿠키 HttpOnly·Secure·SameSite=Lax', str_contains($sc, 'httponly') && str_contains($sc, 'secure') && str_contains($sc, 'samesite=lax') && str_contains($sc, 'path=/masternagios/'), $sc);
    check('세션 쿠키 수명 8시간', str_contains($sc, 'max-age=28800'), $sc);
    check('로그인 쿠키를 지움', !isset($b->cookies['sso_state'], $b->cookies['sso_return']));
    $page = $b->request('GET', $host . $r['location']);
    check('화면에 부서와 이름', $page['code'] === 200 && preg_match('~user-dept">개발팀</span>\s*<span class="user-name">홍길동</span>~', $page['body']) === 1);
    check('로그아웃 버튼', str_contains($page['body'], 'action="/masternagios/sso/logout/"'));
    check('API 사용 가능', $b->request('GET', "$app/api.php?action=tactical")['code'] === 200);
    $sid1 = $b->cookies['masternagios_sid'][0];
    $b->cookies['sso_state'] = ['zzz', '/masternagios/sso/callback'];
    $again = $b->request('GET', "$app/sso/callback?code=x&state=y");
    check('로그인된 채 콜백 새로고침은 첫 화면으로', $again['code'] === 302 && $again['location'] === '/masternagios/');
    $b2 = new Browser();
    $b2->cookies = ['masternagios_sid' => [$sid1, '/masternagios/sso']];   // 첫 화면에서는 안 보내 다시 로그인하게
    $b2->login("$app/");
    check('로그인마다 새 세션 ID, 이전 세션 삭제', $b2->cookies['masternagios_sid'][0] !== $sid1 && !is_file("$dataDir/sessions/sess_$sid1"));

    section('state·원래 경로');
    $b = new Browser();
    $r = $b->request('GET', "$app/");
    $cb = $b->request('GET', $r['location'])['location'];
    check('쿠키 없는 브라우저에서는 400', (new Browser())->request('GET', $cb)['code'] === 400);
    check('state가 다르면 400', $b->request('GET', preg_replace('/state=[^&]+/', 'state=bad', $cb))['code'] === 400);
    check('state가 배열이어도 400', $b->request('GET', "$app/sso/callback?code[]=a&state[]=b")['code'] === 400);
    foreach (['//evil.com', '/\\evil.com', 'https://evil.com', '/other', "/masternagios/\r\nX: 1", '/masternagios/sso/logout', ''] as $bad) {
        $b = new Browser();
        $r = $b->request('GET', "$app/");
        $cb = $b->request('GET', $r['location'])['location'];
        $b->cookies['sso_return'][0] = rawurlencode($bad);
        $r = $b->request('GET', $cb);
        check('거부하고 첫 화면으로: ' . json_encode($bad, JSON_UNESCAPED_SLASHES), $r['code'] === 302 && $r['location'] === '/masternagios/', $r['location']);
    }

    section('JWT 검증');
    foreach (['badsig' => '서명이 다름', 'hs256' => 'HS256 위조', 'none' => 'alg=none', 'badaud' => '다른 서비스용(aud)', 'badiss' => '다른 발급자(iss)',
        'expired' => '만료', 'noexp' => 'exp 없음', 'nosub' => 'sub 없음', 'invalid_client' => 'invalid_client', 'error500' => '게이트웨이 500'] as $mode => $label) {
        gateway($mode);
        $b = new Browser();
        $r = $b->login("$app/");
        check("거부: $label", $r['code'] === 502 && !isset($b->cookies['masternagios_sid']), (string)$r['code']);
    }
    gateway('invalid_grant');
    $b = new Browser();
    $r = $b->login("$app/");
    check('invalid_grant는 첫 화면에서 다시 시작', $r['code'] === 302 && $r['location'] === '/masternagios/' && !isset($b->cookies['masternagios_sid']));
    gateway('rotated');
    $b = new Browser();
    $b->login("$app/");
    check('서명 키 교체: JWKS를 다시 받아 성공', isset($b->cookies['masternagios_sid']));
    gateway();
    $before = substr_count(file_get_contents("$ssoDir/access.log"), 'jwks.json');
    (new Browser())->login("$app/");
    (new Browser())->login("$app/");
    check('JWKS 캐시 사용', substr_count(file_get_contents("$ssoDir/access.log"), 'jwks.json') - $before === 1);

    section('부서가 없거나 이상한 이름');
    gateway('ok', ['department' => null]);
    $b = new Browser();
    $b->login("$app/");
    $page = $b->request('GET', "$app/");
    check('부서가 없으면 이름만', $page['code'] === 200 && !str_contains($page['body'], 'user-dept') && str_contains($page['body'], 'user-name">홍길동<'));
    gateway('ok', ['name' => '<script>x</script>', 'department' => '"><img>']);
    $b = new Browser();
    $b->login("$app/");
    $page = $b->request('GET', "$app/");
    check('HTML 이스케이프', !str_contains($page['body'], '<script>x') && !str_contains($page['body'], '"><img>'));
    gateway();

    section('권한');
    $b = new Browser();
    $b->login("$app/");
    $r = $b->request('GET', "$app/admin/");
    check('admin_users에 없으면 403 + 자기 ID 안내', $r['code'] === 403 && str_contains($r['body'], 'works-user-1'));
    check('관리 API 403', $b->request('GET', "$app/admin/api.php?action=list")['code'] === 403);
    $r = $b->request('GET', "$app/admin/", ['Remote-User: tester']);
    check('SSO 설정이 있으면 dev_admin_user 우회 안 됨', $r['code'] === 403);

    section('세션 만료');
    $file = "$dataDir/sessions/sess_" . $b->cookies['masternagios_sid'][0];
    $raw = file_get_contents($file);
    $age = static fn(int $sec) => file_put_contents($file, preg_replace('/login_at\|i:\d+/', 'login_at|i:' . (time() - $sec), $raw));
    $age(8 * 3600 - 60);
    check('7시간 59분: 유지', $b->request('GET', "$app/api.php?action=tactical")['code'] === 200);
    $age(8 * 3600 + 1);
    check('8시간 지남: API 401', $b->request('GET', "$app/api.php?action=tactical")['code'] === 401);
    check('8시간 지남: 화면은 로그인으로', $b->request('GET', "$app/")['code'] === 302);

    section('로그아웃');
    $b = new Browser();
    $b->login("$app/");
    $sid = $b->cookies['masternagios_sid'][0];
    check('GET은 405', $b->request('GET', "$app/sso/logout")['code'] === 405 && is_file("$dataDir/sessions/sess_$sid"));
    $r = $b->request('POST', "$app/sso/logout/");
    check('POST는 게이트웨이 /logout으로 303', $r['code'] === 303 && $r['location'] === "http://127.0.0.1:$ssoPort/logout?client_id=masternagios", $r['code'] . $r['location']);
    clearstatcache();
    check('세션 파일과 쿠키 삭제', !is_file("$dataDir/sessions/sess_$sid") && !isset($b->cookies['masternagios_sid']));
    $r = $b->request('GET', $b->request('GET', $r['location'])['location']);
    check('로그아웃 화면은 로그인 없이 열림', $r['code'] === 200 && str_contains($r['body'], '로그아웃되었습니다'));

    section('설정 없음');
    $r = (new Browser())->request('GET', "http://127.0.0.1:$noSsoPort/");
    check('SSO 설정이 없으면 화면 503', $r['code'] === 503);
    check('SSO 설정이 없으면 API 401', (new Browser())->request('GET', "http://127.0.0.1:$noSsoPort/api.php")['code'] === 401);

    section('로그');
    $logs = file_get_contents("$tmp/app.log");
    check('실패 원인을 남김', str_contains($logs, 'SSO 로그인 실패'));
    check('JWT·secret을 남기지 않음', !str_contains($logs, 'eyJ') && !str_contains($logs, $secret));
    check('PHP 경고 없음', preg_match('/PHP (Warning|Notice|Deprecated|Fatal)/', $logs) === 0, (string)(preg_match('/PHP (Warning|Notice|Deprecated|Fatal).*/', $logs, $m) ? $m[0] : ''));
} finally {
    foreach ($procs as $p) { proc_terminate($p); proc_close($p); }
    unlink("$work/masternagios");
    AtomicFile::removeTree($tmp);
}

echo "\n결과: 성공 $pass, 실패 $fail\n";
exit($fail ? 1 : 0);
