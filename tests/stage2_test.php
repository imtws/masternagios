<?php
/**
 * 2단계 테스트: 암호화, 인스턴스 저장소, 수집기, 원본 응답 저장, 관리 API.
 * 원격 Nagios 대신 tests/mock-nagios/router.php(가짜 응답)를 php -S로 띄워 쓴다.
 *
 *   php tests/stage2_test.php
 *
 * 임시 디렉터리만 쓰며 프로젝트의 data/나 /etc/masternagios는 건드리지 않는다.
 */

if (PHP_SAPI !== 'cli') exit;

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/masternagios-test-' . getmypid();
$dataDir = "$tmp/data";
$mockDir = "$tmp/mock";
$keyFile = "$tmp/secret.key";
@mkdir($dataDir, 0750, true);
@mkdir($mockDir, 0750, true);

putenv("MASTERNAGIOS_DATA_DIR=$dataDir");
putenv("MASTERNAGIOS_KEY_FILE=$keyFile");
putenv('MASTERNAGIOS_ALLOW_HTTP=1');
putenv('MASTERNAGIOS_REQUEST_TIMEOUT=2');
putenv('MASTERNAGIOS_COLLECT_TIMEOUT=2');
putenv('MASTERNAGIOS_DEV_ADMIN_USER=tester');
putenv("MOCK_DIR=$mockDir");
putenv('PHP_CLI_SERVER_WORKERS=8');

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
function startServer(int $port, string $docroot, ?string $router, string $log) {
    $cmd = [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $docroot];
    if ($router) $cmd[] = $router;
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes);
    for ($i = 0; $i < 50; $i++) {
        $s = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
        if ($s) { fclose($s); return $proc; }
        usleep(100000);
    }
    throw new RuntimeException("서버 시작 실패: $port");
}
function control(array $c): void {
    global $mockDir;
    file_put_contents("$mockDir/control.json", json_encode($c));
}
function requestLog(): array {
    global $mockDir;
    return file_exists("$mockDir/requests.log") ? file("$mockDir/requests.log", FILE_IGNORE_NEW_LINES) : [];
}
function clearLog(): void {
    global $mockDir;
    @unlink("$mockDir/requests.log");
}
function countReq(array $log, string $prefix, string $cgi): int {
    return count(array_filter($log, static fn($l) => str_starts_with($l, "$prefix $cgi ")));
}

$mockPort = freePort();
$mock = startServer($mockPort, $mockDir, __DIR__ . '/mock-nagios/router.php', "$tmp/mock-server.log");
$adminPort = freePort();
$admin = startServer($adminPort, $root, null, "$tmp/admin-server.log");

register_shutdown_function(static function () use ($mock, $admin, $tmp) {
    // PHP_CLI_SERVER_WORKERS를 쓰면 php -S가 워커를 자식 프로세스로 띄우므로 자식부터 끝낸다.
    foreach ([$mock, $admin] as $p) {
        $pid = proc_get_status($p)['pid'];
        exec('pkill -TERM -P ' . (int)$pid);
        proc_terminate($p);
        proc_close($p);
    }
    AtomicFile::removeTree($tmp);
});

try {
    /* ------------------------------------------------------------ */
    section('암호화 키');
    $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$root/bin/genkey.php") . ' ' . escapeshellarg($keyFile) . ' 2>&1');
    check('genkey 생성', is_file($keyFile), (string)$out);
    check('키 파일 권한 600', (fileperms($keyFile) & 0777) === 0600, decoct(fileperms($keyFile) & 0777));
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$root/bin/genkey.php") . ' ' . escapeshellarg($keyFile) . ' 2>&1', $o, $rc);
    check('기존 키 덮어쓰기 거부', $rc === 1);

    $box = new SecretBox();
    $enc = $box->encrypt('mockpass');
    check('암복호화 왕복', $box->decrypt($enc) === 'mockpass');
    check('암호문에 평문 없음', !str_contains($enc, 'mockpass'));
    chmod($keyFile, 0644);
    try { new SecretBox(); check('넓은 키 권한 거부', false); } catch (RuntimeException $e) { check('넓은 키 권한 거부', true); }
    chmod($keyFile, 0600);

    /* ------------------------------------------------------------ */
    section('인스턴스 저장소');
    $repo = new InstanceRepository();
    $base = "http://127.0.0.1:$mockPort";
    try {
        $repo->normalize(['name' => '', 'customer' => 'x', 'base_url' => 'ftp://a', 'username' => 'a:b', 'password' => ''], null);
        check('잘못된 입력 거부', false);
    } catch (InvalidArgumentException $e) {
        check('잘못된 입력 거부', substr_count($e->getMessage(), "\n") >= 3, $e->getMessage());
    }
    $fa = $repo->normalize(['name' => 'A 서버', 'customer' => '고객A', 'base_url' => "$base/a/nagios/cgi-bin/", 'username' => 'mock', 'password' => 'mockpass', 'verify_tls' => true, 'enabled' => true], null);
    check('base URL 끝 / 제거', $fa['base_url'] === "$base/a/nagios/cgi-bin");
    $a = $repo->create($fa, $box->encrypt($fa['password']));
    $fb = $repo->normalize(['name' => 'B 서버', 'customer' => '고객B', 'base_url' => "$base/b/nagios/cgi-bin", 'username' => 'mock', 'password' => 'mockpass'], null);
    $b = $repo->create($fb, $box->encrypt($fb['password']));
    check('instance_id 형식', InstanceRepository::isValidId($a['instance_id']) && $a['instance_id'] !== $b['instance_id']);
    try {
        $repo->normalize(['name' => 'dup', 'customer' => 'x', 'base_url' => "$base/a/nagios/cgi-bin", 'username' => 'mock', 'password' => 'p'], null);
        check('중복 base URL 거부', false);
    } catch (InvalidArgumentException $e) { check('중복 base URL 거부', true); }
    check('instances.json 권한 600', (fileperms("$dataDir/instances.json") & 0777) === 0600);
    check('instances.json에 평문 비밀번호 없음', !str_contains(file_get_contents("$dataDir/instances.json"), 'mockpass'));
    check('publicView에서 암호문 제거', !isset(InstanceRepository::publicView($a)['password_enc']) && InstanceRepository::publicView($a)['has_password'] === true);
    $ia = $a['instance_id'];
    $ib = $b['instance_id'];

    /* ------------------------------------------------------------ */
    section('수집기: 최초 수집');
    control(['a' => ['program_start' => 1000], 'b' => ['program_start' => 2000]]);
    clearLog();
    $store = new SnapshotStore();
    $r = (new Collector())->run();
    $log = requestLog();
    check('두 인스턴스 성공', $r[$ia]['ok'] && $r[$ib]['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));
    check('최초 수집 시 설정 정보 요청 (인스턴스당 4건)', countReq($log, 'a', 'objectjson') === 4 && countReq($log, 'b', 'objectjson') === 4);
    check('상태 정보 요청 (인스턴스당 5건)', countReq($log, 'a', 'statusjson') === 5);
    $snapA = $store->readSnapshot($ia);
    check('snapshot 구조', isset($snapA['status']['programstatus'], $snapA['status']['hostlist'], $snapA['objects']['timeperiodlist']));
    $metaA = $store->readMeta($ia);
    check('meta: 성공 시각·버전·program_start', $metaA['last_success'] > 0 && $metaA['nagios_version'] === 'mock-4' && $metaA['program_start'] === '1000', json_encode($metaA));
    check('meta: 갱신 사유 initial', $metaA['objects_refresh_reason'] === 'initial');
    check('meta: 대략 건수', ($metaA['counts']['hosts'] ?? null) === 2 && ($metaA['counts']['services'] ?? null) === 3);
    check('snapshot 권한 640', (fileperms("$dataDir/instances/$ia/snapshot.json") & 0777) === 0640);
    check('임시 파일 남지 않음', !glob("$dataDir/instances/$ia/.*.tmp"));

    section('수집기: 10분 안에는 설정 정보 재요청 안 함');
    clearLog();
    (new Collector())->run();
    $log = requestLog();
    check('objectjson 요청 없음', countReq($log, 'a', 'objectjson') === 0 && countReq($log, 'b', 'objectjson') === 0, implode(',', $log));

    section('수집기: 재시작(program_start 변경) 즉시 재수집');
    control(['a' => ['program_start' => 1111], 'b' => ['program_start' => 2000]]);
    clearLog();
    $r = (new Collector())->run();
    $log = requestLog();
    check('A만 objectjson 재요청', countReq($log, 'a', 'objectjson') === 4 && countReq($log, 'b', 'objectjson') === 0, implode(',', $log));
    check('A objects_refreshed', $r[$ia]['objects_refreshed'] === true);
    $metaA = $store->readMeta($ia);
    check('갱신 사유 program_start_changed', $metaA['objects_refresh_reason'] === 'program_start_changed');
    check('snapshot의 objects_program_start 갱신', $store->readSnapshot($ia)['objects_program_start'] === '1111');

    section('수집기: 10분 경과 시 재수집');
    $snap = $store->readSnapshot($ib);
    $snap['objects_collected_at'] -= 601;
    $store->writeSnapshot($ib, $snap);
    clearLog();
    (new Collector())->run();
    check('B objectjson 재요청', countReq(requestLog(), 'b', 'objectjson') === 4);
    check('갱신 사유 interval', $store->readMeta($ib)['objects_refresh_reason'] === 'interval');

    section('수집기: 상태 수집 실패 시 이전 스냅샷 유지');
    $before = file_get_contents("$dataDir/instances/$ib/snapshot.json");
    control(['a' => ['program_start' => 1111], 'b' => ['mode' => 'fail500']]);
    $r = (new Collector())->run();
    check('B 실패, A 성공', !$r[$ib]['ok'] && $r[$ia]['ok']);
    check('B snapshot 그대로', file_get_contents("$dataDir/instances/$ib/snapshot.json") === $before);
    $metaB = $store->readMeta($ib);
    check('B meta 오류 기록', str_contains((string)$metaB['last_error'], 'HTTP 500') && $metaB['consecutive_failures'] === 1, (string)$metaB['last_error']);
    check('B meta 마지막 성공 시각 유지', $metaB['last_success'] > 0 && $metaB['last_attempt'] >= $metaB['last_success']);

    control(['a' => ['program_start' => 1111], 'b' => ['mode' => '401']]);
    $r = (new Collector())->run();
    check('401 인증 실패 메시지', str_contains((string)$r[$ib]['error'], '401'), (string)$r[$ib]['error']);
    check('연속 실패 횟수 증가', $store->readMeta($ib)['consecutive_failures'] === 2);

    control(['a' => ['program_start' => 1111], 'b' => ['mode' => 'badjson']]);
    $r = (new Collector())->run();
    check('JSON 아님 오류', str_contains((string)$r[$ib]['error'], 'JSON'), (string)$r[$ib]['error']);

    section('수집기: 타임아웃 (collect_timeout=2초, 응답 4초)');
    control(['a' => ['program_start' => 1111], 'b' => ['mode' => 'slow', 'sleep' => 4]]);
    $t0 = microtime(true);
    $r = (new Collector())->run();
    $elapsed = microtime(true) - $t0;
    check('B 시간 초과', !$r[$ib]['ok'] && str_contains((string)$r[$ib]['error'], '시간 초과'), (string)$r[$ib]['error']);
    check('A는 영향 없이 성공', $r[$ia]['ok']);
    check('전체 소요가 타임아웃 근처 (병렬)', $elapsed < 3.5, sprintf('%.2fs', $elapsed));

    section('수집기: 설정 정보만 실패 시 마지막 성공본 유지');
    control(['a' => ['program_start' => 1111, 'mode' => 'objfail'], 'b' => ['program_start' => 2000]]);
    $objBefore = $store->readSnapshot($ia)['objects'];
    $r = (new Collector())->run([$ia], true);
    check('A 성공 처리 (상태 정보는 새로)', $r[$ia]['ok'], (string)$r[$ia]['error']);
    check('objects_error 기록', !empty($r[$ia]['objects_error']) && !empty($store->readMeta($ia)['objects_error']));
    check('이전 objects 유지', $store->readSnapshot($ia)['objects'] === $objBefore);
    check('--instance 지정 시 B는 수집 안 함', !isset($r[$ib]));

    section('수집기: 설정 정보 이전 값도 없으면 실패');
    $fc = $repo->normalize(['name' => 'C', 'customer' => '고객C', 'base_url' => "$base/c/nagios/cgi-bin", 'username' => 'mock', 'password' => 'mockpass'], null);
    $c = $repo->create($fc, $box->encrypt('mockpass'));
    control(['a' => ['program_start' => 1111], 'b' => ['program_start' => 2000], 'c' => ['mode' => 'objfail']]);
    $r = (new Collector())->run([$c['instance_id']]);
    check('C 실패 + snapshot 없음', !$r[$c['instance_id']]['ok'] && $store->readSnapshot($c['instance_id']) === null, (string)$r[$c['instance_id']]['error']);

    section('수집기: 사용 안 함 인스턴스 제외');
    $repo->update($c['instance_id'], ['enabled' => false] + $fc, null);
    $r = (new Collector())->run();
    check('disabled 제외', !isset($r[$c['instance_id']]) && isset($r[$ia]));

    section('stale 판정');
    check('최근 성공 → 정상', SnapshotStore::withStaleFlag(['last_success' => time() - 60])['stale'] === false);
    check('3분 초과 → stale', SnapshotStore::withStaleFlag(['last_success' => time() - 181])['stale'] === true);
    check('성공 기록 없음 → stale', SnapshotStore::withStaleFlag([])['stale'] === true);

    section('bin/collect.php: 잠금·종료 코드');
    control(['a' => ['program_start' => 1111], 'b' => ['program_start' => 2000]]);
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$root/bin/collect.php");
    exec("$cmd -v 2>&1", $out1, $rc1);
    check('전부 성공 시 종료 코드 0', $rc1 === 0, implode("\n", $out1));
    check('collector-status.json 기록', (AtomicFile::readJson("$dataDir/collector-status.json")['failed'] ?? -1) === 0);
    $lock = Collector::acquireLock();
    exec("$cmd 2>&1", $out2, $rc2);
    check('실행 중이면 종료 코드 3', $rc2 === 3, implode("\n", $out2));
    flock($lock, LOCK_UN);
    fclose($lock);
    control(['a' => ['program_start' => 1111], 'b' => ['mode' => 'fail500']]);
    exec("$cmd 2>&1", $out3, $rc3);
    check('일부 실패 시 종료 코드 1', $rc3 === 1);

    /* ------------------------------------------------------------ */
    section('원본 응답 저장');
    control(['a' => ['program_start' => 1111], 'b' => ['program_start' => 2000]]);
    $m = (new FixtureRecorder())->record($repo->find($ia), 'mockpass', new NagiosJsonClient());
    $files = glob("$dataDir/fixtures/$ia/*.json");
    check('9종 + manifest 저장', count($files) === 10, implode(',', array_map('basename', $files)));
    check('manifest all_ok', $m['all_ok'] === true);
    check('원본 그대로 저장', file_get_contents("$dataDir/fixtures/$ia/statusjson_programstatus.json") === json_encode(['format_version' => 0, 'result' => ['type_code' => 0, 'type_text' => 'Success', 'program_start' => 1111, 'mock' => true], 'data' => ['programstatus' => ['version' => 'mock-4', 'program_start' => 1111]]]));
    check('manifest URL에 비밀번호 없음', !str_contains(file_get_contents("$dataDir/fixtures/$ia/manifest.json"), 'mockpass'));

    /* ------------------------------------------------------------ */
    section('관리 API');
    $adminBase = "http://127.0.0.1:$adminPort/admin/api.php";
    $call = static function (string $action, ?array $body = null, array $headers = ['X-Requested-With: masternagios']) use ($adminBase): array {
        $ch = curl_init("$adminBase?action=$action");
        $h = ['Accept: application/json'];
        if ($body !== null) {
            $h[] = 'Content-Type: application/json';
            $h = array_merge($h, $headers);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['action' => $action] + $body));
        }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 20]);
        $raw = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$code, json_decode((string)$raw, true), (string)$raw];
    };

    [$code, $j, $raw] = $call('list');
    check('list 200', $code === 200 && $j['success'] === true, $raw);
    check('list에 비밀번호·암호문 없음', !str_contains($raw, 'password_enc') && !str_contains($raw, 'mockpass') && !str_contains($raw, 'v1:'));
    check('list에 수집 상태·stale 포함', isset($j['instances'][0]['collect']['stale']));
    check('키 상태 정상', $j['key']['ok'] === true);

    [$code, $j] = $call('test', ['name' => 'D', 'customer' => '고객D', 'base_url' => "$base/d/nagios/cgi-bin", 'username' => 'mock', 'password' => 'wrong']);
    check('연결 테스트 실패 (401)', $code === 200 && $j['test']['ok'] === false && str_contains($j['test']['error'], '401'), json_encode($j, JSON_UNESCAPED_UNICODE));

    [$code, $j] = $call('save', ['name' => 'D', 'customer' => '고객D', 'base_url' => "$base/d/nagios/cgi-bin", 'username' => 'mock', 'password' => 'wrong']);
    check('테스트 실패 시 저장 거부', $code === 422 && count($repo->all()) === 3, json_encode($j, JSON_UNESCAPED_UNICODE));

    [$code, $j] = $call('test', ['name' => 'D', 'customer' => '고객D', 'base_url' => "$base/d/nagios/cgi-bin", 'username' => 'mock', 'password' => 'mockpass']);
    check('연결 테스트 성공 + 버전 + 응답 시간', $j['test']['ok'] === true && $j['test']['nagios_version'] === 'mock-4' && is_int($j['test']['elapsed_ms']));

    [$code, $j] = $call('save', ['name' => 'D', 'customer' => '고객D', 'base_url' => "$base/d/nagios/cgi-bin", 'username' => 'mock', 'password' => 'mockpass'], []);
    check('X-Requested-With 없으면 403', $code === 403);

    [$code, $j, $raw] = $call('save', ['name' => 'D', 'customer' => '고객D', 'base_url' => "$base/d/nagios/cgi-bin", 'username' => 'mock', 'password' => 'mockpass', 'verify_tls' => false, 'enabled' => true]);
    check('저장 성공', $code === 200 && $j['success'] === true, $raw);
    $idD = $j['instance']['instance_id'] ?? '';
    check('저장 응답에 암호문 없음', !str_contains($raw, 'v1:'));

    [$code, $j] = $call('test', ['instance_id' => $idD, 'name' => 'D', 'customer' => '고객D', 'base_url' => "$base/d/nagios/cgi-bin", 'username' => 'mock', 'password' => '']);
    check('편집 시 비밀번호 비우면 저장된 값으로 테스트', $j['test']['ok'] === true, json_encode($j, JSON_UNESCAPED_UNICODE));

    [$code, $j] = $call('test', ['instance_id' => $idD, 'name' => 'D', 'customer' => '고객D', 'base_url' => "$base/e/nagios/cgi-bin", 'username' => 'mock', 'password' => '']);
    check('URL 바꾸면서 비밀번호 비우면 거부', $code === 422 && str_contains($j['message'], '비밀번호를 다시'), json_encode($j, JSON_UNESCAPED_UNICODE));

    [$code, $j] = $call('save', ['instance_id' => $idD, 'name' => 'D2', 'customer' => '고객D', 'base_url' => "$base/d/nagios/cgi-bin", 'username' => 'mock', 'password' => '', 'verify_tls' => false, 'enabled' => true]);
    check('편집 저장 (비밀번호 유지)', $code === 200 && $repo->find($idD)['name'] === 'D2' && $box->decrypt($repo->find($idD)['password_enc']) === 'mockpass');

    [$code, $j, $raw] = $call('save_fixtures', ['instance_id' => $idD]);
    check('원본 응답 저장 API', $code === 200 && $j['manifest']['all_ok'] === true, $raw);

    [$code, $j] = $call('delete', ['instance_id' => $idD]);
    check('삭제', $code === 200 && $repo->find($idD) === null && !is_dir("$dataDir/instances/$idD"));

    [$code, $j] = $call('list', null);
    [$code, $j, $raw] = $call('audit_logs');
    $types = array_column($j['items'], 'action_type');
    check('감사 로그: 등록·수정·원본 저장·삭제', $types === ['delete_instance', 'save_fixtures', 'edit_instance', 'add_instance'], json_encode($types));
    check('감사 로그에 비밀번호 없음', !str_contains($raw, 'mockpass') && !str_contains($raw, 'v1:'));
    check('감사 로그: 비밀번호 변경 여부만 기록 안 함(유지 시)', !isset($j['items'][2]['params']['changes']['password']));
    check('감사 로그: 변경 항목 기록', ($j['items'][2]['params']['changes']['name']['to'] ?? '') === 'D2');

    [$code] = $call('execute_command');
    check('관리 API에 없는 액션 404', $code === 404);

    $ch = curl_init("http://127.0.0.1:$adminPort/api.php?action=save");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    $raw = curl_exec($ch);
    check('기존 api.php에서는 관리 액션 불가', str_contains((string)$raw, '알 수 없는 API 액션'), (string)$raw);
    curl_close($ch);

    $ch = curl_init("http://127.0.0.1:$adminPort/admin/index.php");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    $html = (string)curl_exec($ch);
    check('관리 화면 렌더링', curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200 && str_contains($html, 'instanceDialog') && str_contains($html, 'tester'));
    curl_close($ch);
} catch (Throwable $e) {
    $fail++;
    echo "  FAIL 예외: " . get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n";
}

echo "\n결과: 성공 $pass, 실패 $fail\n";
exit($fail > 0 ? 1 : 0);
