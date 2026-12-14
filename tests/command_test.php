<?php
/**
 * 원격 명령(cmd.cgi) 테스트: 날짜 형식·시차 판별, 응답 판정, 명령 조합, 모의 cmd.cgi 전송, API 보호.
 * tests/mock-nagios/router.php의 cmd.cgi 흉내를 php -S로 띄워 쓴다. 실제 Nagios에는 보내지 않는다.
 *
 *   php tests/command_test.php
 */

if (PHP_SAPI !== 'cli') exit;

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/masternagios-cmdtest-' . getmypid();
$dataDir = "$tmp/data";
$mockDir = "$tmp/mock";
$keyFile = "$tmp/secret.key";
@mkdir($dataDir, 0750, true);
@mkdir($mockDir, 0750, true);

putenv("MASTERNAGIOS_DATA_DIR=$dataDir");
putenv("MASTERNAGIOS_KEY_FILE=$keyFile");
putenv('MASTERNAGIOS_ALLOW_HTTP=1');
putenv('MASTERNAGIOS_REQUEST_TIMEOUT=3');
putenv('MASTERNAGIOS_DEV_ADMIN_USER=tester');
putenv('MASTERNAGIOS_REFRESH_AFTER_COMMAND_SEC=0');
putenv("MOCK_DIR=$mockDir");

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
function cmdLog(): array {
    global $mockDir;
    $f = "$mockDir/cmd.log";
    return file_exists($f) ? array_map(static fn($l) => json_decode($l, true), file($f, FILE_IGNORE_NEW_LINES)) : [];
}
function clearCmdLog(): void { global $mockDir; @unlink("$mockDir/cmd.log"); }
function control(array $c): void { global $mockDir; file_put_contents("$mockDir/control.json", json_encode($c)); }
function post(string $url, $body, array $headers = ['Content-Type: application/json']): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => is_string($body) ? $body : json_encode($body), CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 20]);
    $out = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$code, json_decode($out, true) ?? $out];
}

$mockPort = freePort();
$mock = startServer($mockPort, $mockDir, __DIR__ . '/mock-nagios/router.php', "$tmp/mock-server.log");
$appPort = freePort();
$app = startServer($appPort, $root, null, "$tmp/app-server.log");
register_shutdown_function(static function () use ($mock, $app, $tmp) {
    foreach ([$mock, $app] as $p) {
        exec('pkill -TERM -P ' . (int)proc_get_status($p)['pid']);
        proc_terminate($p);
        proc_close($p);
    }
    AtomicFile::removeTree($tmp);
});

try {
    shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$root/bin/genkey.php") . ' ' . escapeshellarg($keyFile));
    $repo = new InstanceRepository();
    $box = new SecretBox();
    $mk = static fn(string $name, string $prefix) => $repo->create([
        'name' => $name, 'customer' => "Nagios-$prefix", 'base_url' => "http://127.0.0.1:$mockPort/$prefix/nagios/cgi-bin",
        'username' => 'mock', 'verify_tls' => false, 'enabled' => true,
    ], $box->encrypt('mockpass'));
    $a = $mk('서버A', 'a');
    $b = $mk('서버B', 'b');

    /* ------------------------------------------------------------ */
    section('날짜 형식 · 시차 판별 (cmd.cgi 폼 기본값)');
    $utc = gmmktime(9, 5, 5, 12, 7, 2026); // KST 18:05:05
    $c = RemoteCommand::parseClock('12-07-2026 18:05:05', $utc);
    check('us 형식 + KST(+9h) (실서버 값)', ($c['format'] ?? '') === 'us' && ($c['offset'] ?? null) === 32400, json_encode($c));
    $c = RemoteCommand::parseClock('07-12-2026 18:05:05', $utc);
    check('euro 형식 구분', ($c['format'] ?? '') === 'euro' && $c['offset'] === 32400, json_encode($c));
    $c = RemoteCommand::parseClock('2026-12-07 09:05:05', $utc);
    check('iso8601 + UTC', ($c['format'] ?? '') === 'iso8601' && $c['offset'] === 0, json_encode($c));
    $c = RemoteCommand::parseClock('2026-12-07T04:35:05', $utc);
    check('strict-iso8601 + 음수 반시간대(-4:30)', ($c['format'] ?? '') === 'strict-iso8601' && $c['offset'] === -16200, json_encode($c));
    check('같은 날·월(us/euro 모호)도 시각은 맞음',
        RemoteCommand::formatRemoteTime($u = gmmktime(0, 0, 0, 5, 5, 2026), RemoteCommand::parseClock('05-05-2026 09:00:00', $u)) === '05-05-2026 09:00:00');
    check('엉뚱한 값은 오류', isset(RemoteCommand::parseClock('hello', $utc)['error']));
    check('원격 시각 문자열', RemoteCommand::formatRemoteTime(gmmktime(9, 0, 0, 12, 7, 2026), ['format' => 'us', 'offset' => 32400]) === '12-07-2026 18:00:00');

    /* ------------------------------------------------------------ */
    section('cmd.cgi 응답 판정 (실서버 HTML 모양)');
    $ok = "<DIV CLASS='infoMessage'>Your command request was successfully submitted to Nagios for processing.<BR><BR></DIV>";
    check('성공 문구', RemoteCommand::interpret(200, $ok, '')['ok'] === true);
    $r = RemoteCommand::interpret(200, "<DIV CLASS='infoBoxTitle'>External Command Interface</DIV><DIV CLASS='errorMessage'>Sorry, but you are not authorized to commit the specified command.</DIV>", '');
    check('권한 오류 안내', !$r['ok'] && str_contains($r['error'], '권한 없음'), $r['error'] ?? '');
    check('401', RemoteCommand::interpret(401, '', '')['error'] === '인증 실패 (HTTP 401)');
    check('연결 실패', str_contains(RemoteCommand::interpret(0, '', 'timeout')['error'], 'timeout'));

    /* ------------------------------------------------------------ */
    section('명령 조합');
    $rc = new RemoteCommand($repo);
    $tH = ['instance_id' => $a['instance_id'], 'type' => 'host', 'host_name' => 'web01'];
    $tS = ['instance_id' => $a['instance_id'], 'type' => 'service', 'host_name' => 'web01', 'service_description' => 'HTTP'];
    $cmds = static fn($p) => array_map(static fn($j) => $j['cmd'], $p['jobs'] ?? []);
    check('호스트 알람 끄기 = 호스트 + 소속 서비스', $cmds($rc->planTargets('disable_notifications', [$tH], [], 'u')) === ['DISABLE_HOST_NOTIFICATIONS', 'DISABLE_HOST_SVC_NOTIFICATIONS']);
    check('서비스 점검 끄기', $cmds($rc->planTargets('disable_check', [$tS], [], 'u')) === ['DISABLE_SVC_CHECK']);
    check('즉시 재점검(호스트) = 호스트 + 서비스 강제 점검', $cmds($rc->planTargets('recheck', [$tH], [], 'u')) === ['SCHEDULE_HOST_CHECK', 'SCHEDULE_HOST_SVC_CHECKS']);
    $p = $rc->planTargets('schedule_downtime', [$tH, $tS], ['duration_minutes' => 90, 'include_services' => true, 'comment' => '점검'], 'kim');
    check('다운타임: 호스트+소속 서비스면 같은 호스트의 개별 서비스 다운타임은 생략', $cmds($p) === ['SCHEDULE_HOST_DOWNTIME', 'SCHEDULE_HOST_SVC_DOWNTIME'], json_encode($cmds($p)));
    check('다운타임 사유에 masternagios 사용자 표시', ($p['jobs'][0]['fields']['com_data'] ?? '') === '[kim] 점검');
    check('다운타임 90분 = 1시간 30분, fixed', ($p['jobs'][0]['fields']['hours'] ?? '') === '1' && $p['jobs'][0]['fields']['minutes'] === '30' && $p['jobs'][0]['fields']['fixed'] === '1');
    check('메모 세미콜론 거부', !$rc->planTargets('add_comment', [$tH], ['comment' => 'a;b'], 'u')['success']);
    check('메모 300자 초과 거부', !$rc->planTargets('add_comment', [$tH], ['comment' => str_repeat('가', 301)], 'u')['success']);
    check('instance_id 없는 대상 거부', !$rc->planTargets('recheck', [['type' => 'host', 'host_name' => 'x']], [], 'u')['success']);
    check('알 수 없는 작업 거부', !$rc->planTargets('reload_nagios', [$tH], [], 'u')['success']);
    check('다운타임 기간 검증', !$rc->planTargets('schedule_downtime', [$tH], ['duration_minutes' => 0], 'u')['success']);

    /* ------------------------------------------------------------ */
    section('모의 cmd.cgi로 전송');
    clearCmdLog();
    $plan = $rc->planTargets('schedule_downtime', [$tH, ['instance_id' => $b['instance_id'], 'type' => 'service', 'host_name' => 'db01', 'service_description' => 'MySQL']],
        ['duration_minutes' => 60, 'comment' => '작업'], 'kim');
    $res = $rc->send($plan['jobs']);
    $log = cmdLog();
    check('두 서버로 나눠 전송, 모두 성공', $res['ok'] === 2 && $res['failed'] === 0, json_encode($res, JSON_UNESCAPED_UNICODE));
    $byPrefix = array_column($log, null, 'prefix');
    check('서버A에는 호스트 다운타임(55)', ($byPrefix['a']['cmd_typ'] ?? '') === '55' && $byPrefix['a']['host'] === 'web01' && $byPrefix['a']['cmd_mod'] === '2');
    check('서버B에는 서비스 다운타임(56)', ($byPrefix['b']['cmd_typ'] ?? '') === '56' && $byPrefix['b']['service'] === 'MySQL');
    $kstNow = (new DateTime('now', new DateTimeZone('Asia/Seoul')));
    $sent = DateTime::createFromFormat('m-d-Y H:i:s', $byPrefix['a']['start_time'] ?? '', new DateTimeZone('Asia/Seoul'));
    check('start_time을 원격 형식·시간대로 변환', $sent && abs($sent->getTimestamp() - $kstNow->getTimestamp()) < 120, $byPrefix['a']['start_time'] ?? '');
    $end = DateTime::createFromFormat('m-d-Y H:i:s', $byPrefix['a']['end_time'] ?? '', new DateTimeZone('Asia/Seoul'));
    check('end_time = 시작 + 60분', $sent && $end && $end->getTimestamp() - $sent->getTimestamp() === 3600);

    clearCmdLog();
    $res = $rc->send($rc->planTargets('add_comment', [$tH, ['instance_id' => $a['instance_id'], 'type' => 'host', 'host_name' => 'nohost']], ['comment' => '메모'], 'kim')['jobs']);
    check('일부 실패는 건별로 보고', $res['ok'] === 1 && $res['failed'] === 1 && str_contains(implode(' ', $res['errors']), 'nohost'), json_encode($res, JSON_UNESCAPED_UNICODE));
    check('메모는 persistent', (cmdLog()[0]['persistent'] ?? '') === 'on');

    control(['b' => ['cmd' => 'noexternal']]);
    $res = $rc->send($rc->planTargets('recheck', [['instance_id' => $b['instance_id'], 'type' => 'service', 'host_name' => 'db01', 'service_description' => 'MySQL']], [], 'u')['jobs']);
    check('외부 명령 꺼진 서버 오류 전달', $res['failed'] === 1 && str_contains(implode(' ', $res['errors']), 'external commands'));
    control([]);

    $repo->update($b['instance_id'], ['enabled' => false] + $b, null);
    $res = $rc->send($rc->planTargets('recheck', [['instance_id' => $b['instance_id'], 'type' => 'host', 'host_name' => 'db01']], [], 'u')['jobs']);
    check('수집 꺼진 서버에는 안 보냄', $res['ok'] === 0 && str_contains(implode(' ', $res['errors']), '수집을 끈'));
    $repo->update($b['instance_id'], ['enabled' => true] + $b, null);

    $del = $rc->planDelete('comment', $a['instance_id'], 'service', 42, 'web01 / HTTP');
    clearCmdLog();
    $res = $rc->send($del['jobs']);
    check('메모 삭제(4, com_id)', $res['ok'] === 1 && (cmdLog()[0]['cmd_typ'] ?? '') === '4' && cmdLog()[0]['com_id'] === '42');

    /* ------------------------------------------------------------ */
    section('API (api.php?action=execute_command)');
    $api = "http://127.0.0.1:$appPort/api.php?action=execute_command";
    $body = ['action_type' => 'disable_notifications', 'targets' => [$tS + ['instance_name' => '서버A']], 'params' => []];
    $ch = curl_init($api);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true]);
    curl_exec($ch);
    check('GET 거부(405)', curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 405);
    [$code] = post($api, json_encode($body), ['Content-Type: text/plain']);
    check('JSON 아니면 거부(415)', $code === 415);
    [$code] = post($api, $body, ['Content-Type: application/json', 'Origin: http://evil.example']);
    check('다른 출처 거부(403)', $code === 403);
    clearCmdLog();
    [$code, $j] = post($api, $body, ['Content-Type: application/json', "Origin: http://127.0.0.1:$appPort"]);
    check('전송 성공', $code === 200 && ($j['success'] ?? false) && ($j['ok'] ?? 0) === 1, json_encode($j, JSON_UNESCAPED_UNICODE));
    check('원격에 서비스 알람 끄기(23)', (cmdLog()[0]['cmd_typ'] ?? '') === '23');
    $audit = (new NagiosAudit("$dataDir/audit.json"))->getAuditLogs(10, 1, '', '');
    $first = $audit['items'][0] ?? [];
    check('감사 로그에 사용자·서버 기록', ($first['action_type'] ?? '') === 'disable_notifications' && ($first['user'] ?? '') === 'tester'
        && str_contains($first['targets'][0]['name'] ?? '', '[서버A]'), json_encode($first, JSON_UNESCAPED_UNICODE));
    [$code, $j] = post($api, ['action_type' => 'add_comment', 'targets' => [['instance_id' => $a['instance_id'], 'type' => 'host', 'host_name' => 'nohost']], 'params' => ['comment' => 'x']]);
    check('모두 실패면 502 + 원인', $code === 502 && !$j['success'] && str_contains($j['message'], '권한 없음'), json_encode($j, JSON_UNESCAPED_UNICODE));
    [$code] = post("http://127.0.0.1:$appPort/api.php?action=global_action", ['global_action' => 'disable_notifications']);
    check('전역 제어는 여전히 막힘(403)', $code === 403);
    [$code, $j] = post("http://127.0.0.1:$appPort/api.php?action=delete_downtime", ['instance_id' => $a['instance_id'], 'type' => 'host', 'downtime_id' => 999]);
    check('수집 목록에 없는 다운타임 삭제 거부(404)', $code === 404, json_encode($j, JSON_UNESCAPED_UNICODE));

    /* ------------------------------------------------------------ */
    section('관리 화면 일괄 작업 (admin/api.php)');
    $adm = "http://127.0.0.1:$appPort/admin/api.php";
    $ah = ['Content-Type: application/json', 'X-Requested-With: masternagios', "Origin: http://127.0.0.1:$appPort"];
    [$code, $j] = post("$adm?action=set_enabled", ['action' => 'set_enabled', 'instance_ids' => [$a['instance_id'], $b['instance_id']], 'enabled' => false], $ah);
    check('수집 중지 2대', $code === 200 && ($j['changed'] ?? 0) === 2, json_encode($j, JSON_UNESCAPED_UNICODE));
    check('저장소에 반영', !(new InstanceRepository())->find($a['instance_id'])['enabled']);
    [$code, $j] = post("$adm?action=set_enabled", ['action' => 'set_enabled', 'instance_ids' => [$a['instance_id']], 'enabled' => true], $ah);
    check('수집 사용 1대 (비밀번호·URL 유지)', ($j['changed'] ?? 0) === 1 && (new InstanceRepository())->find($a['instance_id'])['password_enc'] === $a['password_enc']);
    [$code, $j] = post("$adm?action=set_enabled", ['action' => 'set_enabled', 'instance_ids' => ['inst_deadbeef'], 'enabled' => true], $ah);
    check('없는 서버는 거부(422)', $code === 422);
    [$code, $j] = post("$adm?action=set_enabled", ['action' => 'set_enabled', 'instance_ids' => [$a['instance_id']], 'enabled' => false], ['Content-Type: application/json']);
    check('X-Requested-With 없으면 거부(403)', $code === 403);
    [$code, $j] = post("$adm?action=collect_now", ['action' => 'collect_now', 'instance_ids' => [$a['instance_id']]], $ah);
    check('지금 수집: 선택한 서버 결과 반환', $code === 200 && count($j['results'] ?? []) === 1 && $j['results'][0]['instance_id'] === $a['instance_id'], json_encode($j, JSON_UNESCAPED_UNICODE));
    check('지금 수집: meta 갱신', (int)((new SnapshotStore())->readMeta($a['instance_id'])['last_attempt'] ?? 0) >= time() - 30);
    $logs = (new NagiosAudit("$dataDir/audit.json"))->getAuditLogs(20, 1, '', '');
    check('사용/중지 감사 로그', count(array_filter($logs['items'], static fn($i) => $i['action_type'] === 'edit_instance')) === 3);
} catch (Throwable $e) {
    check('예외 없이 끝남', false, $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
}

echo "\n결과: 성공 $pass, 실패 $fail\n";
exit($fail ? 1 : 0);
