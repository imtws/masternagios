<?php
// 원격 Nagios 로그(showlog.cgi) 해석 단위 테스트: php tests/remotelog_test.php
if (PHP_SAPI !== 'cli') exit;
$tmp = sys_get_temp_dir() . '/mn-remotelog-test-' . getmypid();
@mkdir("$tmp/data", 0750, true);
putenv("MASTERNAGIOS_DATA_DIR=$tmp/data");
putenv("MASTERNAGIOS_KEY_FILE=$tmp/secret.key");
putenv('MASTERNAGIOS_ALLOW_HTTP=1');
putenv('MASTERNAGIOS_COLLECT_TIMEOUT=2');
require __DIR__ . '/../bootstrap.php';
date_default_timezone_set('Asia/Seoul');

$n = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void {
    global $n, $fail;
    $n++;
    if (!$ok) { $fail++; echo "FAIL $name" . ($detail !== '' ? " -- $detail" : '') . "\n"; }
}

$img = "<img align='left' src='/nagios/images/info.png' alt='x' title='x'>";
$html = "<html><body>\n"
    . "{$img}[12-07-2026 23:59:59]  SERVICE ALERT: web;cpu;CRITICAL;HARD;3;어제 줄<br clear='all'>\n"
    . "{$img}[12-08-2026 00:00:00]  LOG ROTATION: DAILY<br clear='all'>\n"
    . "{$img}[12-08-2026 00:00:00]  CURRENT SERVICE STATE: web;cpu;OK;HARD;1;CPU OK<br clear='all'>\n"
    . "{$img}[12-08-2026 02:00:44]  EXTERNAL COMMAND: SCHEDULE_SVC_DOWNTIME;NYJ-URL;youth;1796662840;1796677240;1;0;14400;nagiosadmin;점검 &amp; 배포<br clear='all'>\n"
    . "{$img}[12-08-2026 02:00:44]  SERVICE DOWNTIME ALERT: NYJ-URL;youth;STARTED; Service has entered a period of scheduled downtime<br clear='all'>\n"
    . "{$img}[12-08-2026 03:10:00]  SERVICE ALERT: web;cpu;WARNING;SOFT;1;load a;b<br clear='all'>\n"
    . "{$img}[12-08-2026 03:12:00]  SERVICE NOTIFICATION: admin;web;cpu;ACKNOWLEDGEMENT (CRITICAL);notify-by-email;CPU &lt;high&gt;<br clear='all'>\n"
    . "{$img}[12-08-2026 03:13:00]  HOST ALERT: db;DOWN;HARD;3;PING CRITICAL<br clear='all'>\n"
    . "{$img}[12-08-2026 03:14:00]  HOST NOTIFICATION: admin;db;DOWN;notify-host;PING CRITICAL<br clear='all'>\n"
    . "{$img}[12-08-2026 03:15:00]  HOST FLAPPING ALERT: db;STARTED; Host appears to have started flapping<br clear='all'>\n"
    . "{$img}[12-08-2026 06:00:40]  SERVICE DOWNTIME ALERT: NYJ-URL;youth;STOPPED; Service has exited<br clear='all'>\n"
    . "</body></html>";

$e = RemoteLog::parse($html, '2026-12-08');
check('어제 줄·현재 상태 목록은 빼고 9줄', count($e) === 9, (string)count($e));
check('시각 (KST)', $e[0]['ts'] === (new DateTimeImmutable('2026-12-08 00:00:00', new DateTimeZone('Asia/Seoul')))->getTimestamp());
$by = [];
foreach ($e as $x) $by[$x['type']][] = $x;
check('종류 분류', array_map('count', $by) == ['INFO' => 1, 'EXTERNAL_COMMAND' => 1, 'DOWNTIME_ALERT' => 2, 'SERVICE_ALERT' => 1, 'NOTIFICATION' => 2, 'HOST_ALERT' => 1, 'FLAPPING' => 1], json_encode(array_map('count', $by)));
$cmd = $by['EXTERNAL_COMMAND'][0];
check('외부 명령: 명령·호스트·서비스, HTML 엔티티 풀기', $cmd['state'] === 'SCHEDULE_SVC_DOWNTIME' && $cmd['host'] === 'NYJ-URL' && $cmd['service'] === 'youth' && str_ends_with($cmd['message'], '점검 & 배포'), json_encode($cmd, JSON_UNESCAPED_UNICODE));
$sa = $by['SERVICE_ALERT'][0];
check('서비스 알람: SOFT, 내용 속 ; 유지', $sa['state'] === 'WARNING' && $sa['state_type'] === 'SOFT' && $sa['message'] === 'load a;b', json_encode($sa, JSON_UNESCAPED_UNICODE));
$sn = $by['NOTIFICATION'][0];
check('서비스 발송: 담당자·ACK 종류·<> 풀기', $sn['contact'] === 'admin' && $sn['state'] === 'ACKNOWLEDGEMENT (CRITICAL)' && $sn['message'] === 'CPU <high>', json_encode($sn, JSON_UNESCAPED_UNICODE));
check('호스트 발송', $by['NOTIFICATION'][1]['host'] === 'db' && $by['NOTIFICATION'][1]['service'] === '' && $by['NOTIFICATION'][1]['state'] === 'DOWN');
check('다운타임 STARTED/STOPPED', $by['DOWNTIME_ALERT'][0]['state'] === 'STARTED' && $by['DOWNTIME_ALERT'][1]['state'] === 'STOPPED' && $by['DOWNTIME_ALERT'][0]['service'] === 'youth');
check('호스트 플래핑', $by['FLAPPING'][0]['host'] === 'db' && $by['FLAPPING'][0]['state'] === 'STARTED');

// ISO 날짜 형식(date_format=iso8601)
$iso = "{$img}[2026-12-08 01:02:03]  HOST ALERT: a;UP;HARD;1;ok<br clear='all'>";
check('ISO 날짜 형식', count(RemoteLog::parse($iso, '2026-12-08')) === 1);

// 거르기·쪽 나누기 (load()가 최신 것부터 정렬해 넘긴다)
$desc = array_reverse($e);
$q = RemoteLog::query($desc, 'all', '', 1, 3);
check('전체: 최신 것부터, 쪽 나누기', $q['total'] === 9 && $q['items'][0]['state'] === 'STOPPED' && $q['total_pages'] === 3, json_encode([$q['total'], $q['items'][0]['state']]));
$q = RemoteLog::query($desc, 'DOWNTIME_ALERT', '', 1, 10);
check('다운타임: 시작·끝 + 다운타임 외부 명령', $q['total'] === 3, (string)$q['total']);
$q = RemoteLog::query($desc, 'all', 'nyj-url', 1, 10);
check('검색 (대소문자 무시)', $q['total'] === 3, (string)$q['total']);
$q = RemoteLog::query($desc, 'all', '', 99, 4);
check('쪽 번호는 범위 안으로', $q['page'] === 3 && count($q['items']) === 1);

// 기간 (viewnagios와 같은 규칙)
$now = (new DateTimeImmutable('2026-12-08 12:00:00', new DateTimeZone('Asia/Seoul')))->getTimestamp();
check('최근 24시간', RemoteLog::range('24h', '', '', $now) === [$now - 86400, $now]);
check('최근 7일', RemoteLog::range('7d', '', '', $now) === [$now - 7 * 86400, $now]);
$err = static function (string $f, string $t) use ($now) { try { return RemoteLog::range('custom', $f, $t, $now); } catch (InvalidArgumentException $x) { return $x->getMessage(); } };
check('기간 지정 31일 OK', is_array($err('2026-11-08', '2026-12-08')));
check('기간 지정 32일·91일 전·거꾸로·형식 거부', is_string($err('2026-11-07', '2026-12-08')) && is_string($err('2026-09-08', '2026-09-09'))
    && is_string($err('2026-12-08', '2026-12-01')) && is_string($err('2026/12/01', '2026-12-02')));
$d = RemoteLog::datesBetween($now - 86400, $now, $now);
check('24시간 = 어제(archive 1)·오늘(0)', $d === ['2026-12-07' => 1, '2026-12-08' => 0], json_encode($d));

/* ---- 여러 서버 합치기: 가짜 showlog.cgi ---- */
function freePort(): int {
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int)substr(strrchr(stream_socket_get_name($s, false), ':'), 1);
    fclose($s);
    return $port;
}
$port = freePort();
$reqLog = "$tmp/requests.log";
putenv("MOCK_LOG=$reqLog");
putenv('PHP_CLI_SERVER_WORKERS=12');
$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/mock-showlog/router.php'], [0 => ['pipe', 'r'], 1 => ['file', "$tmp/srv.log", 'a'], 2 => ['file', "$tmp/srv.log", 'a']], $pipes);
for ($i = 0; $i < 50 && !($s = @fsockopen('127.0.0.1', $port, $en, $es, 0.1)); $i++) usleep(100000);
register_shutdown_function(static function () use ($proc, $tmp) {
    exec('pkill -TERM -P ' . (int)proc_get_status($proc)['pid']);
    proc_terminate($proc);
    proc_close($proc);
    AtomicFile::removeTree($tmp);
});
file_put_contents("$tmp/secret.key", SecretBox::generateKey());
chmod("$tmp/secret.key", 0600);
$pw = (new SecretBox())->encrypt('pw');
$mk = static fn(string $id, string $path) => ['instance_id' => $id, 'name' => strtoupper($id), 'base_url' => "http://127.0.0.1:$port/$path/cgi-bin",
    'username' => 'u', 'password_enc' => $pw, 'verify_tls' => false, 'enabled' => true];
$deadPort = freePort();
$insts = ['inst_a' => $mk('inst_a', 'a'), 'inst_b' => $mk('inst_b', 'b'), 'inst_slow' => $mk('inst_slow', 'slow'),
    'inst_dead' => ['base_url' => "http://127.0.0.1:$deadPort/cgi-bin"] + $mk('inst_dead', 'x')];

$realNow = time();
$from = date('Y-m-d', strtotime('-3 day', $realNow));
$to = date('Y-m-d', $realNow);
[$start, $end] = RemoteLog::range('custom', $from, $to, $realNow);
$log = new RemoteLog();
$t0 = microtime(true);
$r = $log->load($insts, $start, $end);
$sec = microtime(true) - $t0;
$byInst = array_count_values(array_column($r['entries'], 'instance_id'));
// 날짜당 3줄(로그 회전, 서비스 알람, 다운타임 명령) × 4일, 현재 상태 목록·전날 줄은 빠진다
check('정상 서버: 4일 × 3줄', ($byInst['inst_a'] ?? 0) === 12, json_encode($byInst));
check('인증 실패·연결 실패·시간 초과 서버는 경고', count($r['warnings']) === 3 && !isset($byInst['inst_b']) && !isset($byInst['inst_dead']), json_encode($r['warnings'], JSON_UNESCAPED_UNICODE));
check('합친 결과는 최신 것부터', $r['entries'][0]['ts'] >= end($r['entries'])['ts']);
check('병렬로 읽음 (시간 초과 서버 4일 × 2초를 다 기다리지 않음)', $sec < 6, sprintf('%.1fs', $sec));
$reqs = file($reqLog, FILE_IGNORE_NEW_LINES);
check('401 서버는 나머지 날짜를 건너뜀', count(array_filter($reqs, static fn($l) => str_starts_with($l, '/b/'))) <= 2, json_encode($reqs));

file_put_contents($reqLog, '');
$r2 = $log->load(['inst_a' => $insts['inst_a']], $start, $end);
check('두 번째는 캐시 (원격 요청 없음)', trim(file_get_contents($reqLog)) === '' && $r2['cached'] === 4 && count($r2['entries']) === 12, file_get_contents($reqLog));
$t0 = microtime(true);
$r4 = $log->load($insts, $start, $end);
check('실패한 서버는 잠시 다시 묻지 않음 (경고는 유지)', microtime(true) - $t0 < 1 && count($r4['warnings']) === 3 && trim(file_get_contents($reqLog)) === '',
    sprintf('%.1fs %s', microtime(true) - $t0, file_get_contents($reqLog)));
$r3 = $log->load(['inst_a' => $insts['inst_a']], $start, $end, true);
check('새로고침은 다시 읽음', $r3['fetched'] === 4);
$q = RemoteLog::query($r2['entries'], 'DOWNTIME_ALERT', '', 1, 100);
check('다운타임 종류에 SCHEDULE_HOST_DOWNTIME 포함', $q['total'] === 4, (string)$q['total']);

echo $n - $fail, '/', $n, " passed\n";
exit($fail ? 1 : 0);
