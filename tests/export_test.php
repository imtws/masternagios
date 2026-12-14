<?php
/**
 * 내보내기 방식(Nagios 3.x) 테스트
 *  - tools/remote-export/masternagios-export.php를 php -S로 띄워 실제로 호출한다 (가짜 nagios.cfg·status.dat).
 *  - 수집기가 status.dat·objects.cache 원문을 받아 viewnagios 원래 파서로 화면 데이터를 만드는지 본다.
 *
 *   php tests/export_test.php
 */

if (PHP_SAPI !== 'cli') exit;

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/masternagios-exporttest-' . getmypid();
$dataDir = "$tmp/data";
$remote = "$tmp/remote";          // 원격 Nagios 서버 흉내
@mkdir($dataDir, 0750, true);
@mkdir("$remote/etc", 0750, true);
@mkdir("$remote/var", 0750, true);
@mkdir("$remote/www/nagios/cgi-bin", 0750, true);

putenv("MASTERNAGIOS_DATA_DIR=$dataDir");
putenv("MASTERNAGIOS_KEY_FILE=$tmp/secret.key");
putenv('MASTERNAGIOS_ALLOW_HTTP=1');
putenv('MASTERNAGIOS_REQUEST_TIMEOUT=5');
require $root . '/bootstrap.php';

$pass = 0;
$fail = 0;
function check(string $name, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ok   $name\n"; }
    else { $fail++; echo "  FAIL $name" . ($detail !== '' ? " -- $detail" : '') . "\n"; }
}
function section(string $t): void { echo "\n[$t]\n"; }

/* ---------------------------------------------------------------- 원격 서버 흉내 */

file_put_contents("$remote/etc/nagios.cfg", "status_file=$remote/var/status.dat\nobject_cache_file=$remote/var/objects.cache\nlog_file=$remote/var/nagios.log\nlog_archive_path=$remote/var/archives\n");
// 알림 로그: 현재 로그 + 보관 로그 1개 (+ 기간 밖 보관 로그 1개)
@mkdir("$remote/var/archives", 0750, true);
$tNow = time();
file_put_contents("$remote/var/archives/nagios-01-01-2020-00.log", "[1577836800] SERVICE NOTIFICATION: admin;web01;HTTP;CRITICAL;notify;오래된 기록\n");
touch("$remote/var/archives/nagios-01-01-2020-00.log", 1577840000);
file_put_contents("$remote/var/archives/nagios-old.log", implode("\n", [
    '[' . ($tNow - 2 * 86400) . '] LOG ROTATION: DAILY',
    '[' . ($tNow - 2 * 86400 + 10) . '] SERVICE NOTIFICATION: admin;web01;HTTP;CRITICAL;notify-service-by-email;HTTP CRITICAL - 응답 없음',
    '[' . ($tNow - 2 * 86400 + 10) . '] SERVICE NOTIFICATION: ops;web01;HTTP;CRITICAL;notify-service-by-email;HTTP CRITICAL - 응답 없음',
    '[' . ($tNow - 2 * 86400 + 20) . '] SERVICE ALERT: web01;HTTP;CRITICAL;HARD;3;HTTP CRITICAL',
]) . "\n");
touch("$remote/var/archives/nagios-old.log", $tNow - 86400);
file_put_contents("$remote/var/nagios.log", implode("\n", [
    '[' . ($tNow - 3600) . '] HOST NOTIFICATION: admin;db01;DOWN;notify-host-by-email;PING CRITICAL - Packet loss = 100%',
    '[' . ($tNow - 1800) . '] SERVICE NOTIFICATION: admin;web01;HTTP;ACKNOWLEDGEMENT (CRITICAL);notify-service-by-email;HTTP CRITICAL',
    '[' . ($tNow - 600) . '] SERVICE NOTIFICATION: admin;web01;HTTP;OK;notify-service-by-email;HTTP OK; 0.01초',
    '[' . ($tNow - 60) . '] HOST NOTIFICATION: admin;db01;UP;notify-host-by-email;PING OK',
]) . "\n");
file_put_contents("$remote/etc/cgi.cfg", "authorized_for_all_hosts=nagiosadmin\nauthorized_for_all_services=nagiosadmin\n");

function writeStatus(string $remote, int $programStart, int $webState): void {
    $now = time();
    file_put_contents("$remote/var/status.dat", <<<DAT
info {
	created=$now
	version=3.5.1
	}

programstatus {
	nagios_pid=1234
	program_start=$programStart
	enable_notifications=1
	active_service_checks_enabled=1
	active_host_checks_enabled=1
	}

hoststatus {
	host_name=web01
	current_state=0
	last_check=$now
	last_state_change=$now
	plugin_output=PING OK
	notifications_enabled=1
	active_checks_enabled=1
	problem_has_been_acknowledged=0
	scheduled_downtime_depth=0
	}

hoststatus {
	host_name=db01
	current_state=1
	last_check=$now
	last_state_change=$now
	plugin_output=CRITICAL - Host Unreachable
	notifications_enabled=1
	active_checks_enabled=1
	problem_has_been_acknowledged=0
	scheduled_downtime_depth=0
	}

servicestatus {
	host_name=web01
	service_description=HTTP
	current_state=$webState
	last_check=$now
	last_state_change=$now
	plugin_output=HTTP check
	notifications_enabled=1
	active_checks_enabled=1
	problem_has_been_acknowledged=0
	scheduled_downtime_depth=0
	}

hostcomment {
	host_name=db01
	entry_type=1
	comment_id=7
	entry_time=$now
	author=nagiosadmin
	comment_data=점검 중
	}

DAT);
}

file_put_contents("$remote/var/objects.cache", <<<OBJ
define hostgroup {
	hostgroup_name	web-servers
	alias	웹 서버
	members	web01,db01
	}

define host {
	host_name	web01
	alias	Web 01
	address	10.0.0.1
	}

define host {
	host_name	db01
	alias	DB 01
	address	10.0.0.2
	}

define service {
	host_name	web01
	service_description	HTTP
	notification_period	24x7
	}

OBJ);
writeStatus($remote, 1000, 0);

// 스크립트의 nagios.cfg 후보 맨 앞에 가짜 경로를 넣는다
$script = file_get_contents($root . '/tools/remote-export/masternagios-export.php');
$script = str_replace("'/usr/local/nagios/etc/nagios.cfg',", "'$remote/etc/nagios.cfg',", $script);
// 테스트 서버에 실제 Nagios가 돌고 있어도 가짜 설정을 쓰게 한다 (실행 중 프로세스 찾기 끔)
$script = str_replace('$cfgFile = mn_running_cfg();', "\$cfgFile = '';", $script);
file_put_contents("$remote/www/nagios/masternagios-export.php", $script);

$s = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr(strrchr(stream_socket_get_name($s, false), ':'), 1);
fclose($s);
$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', "$remote/www"],
    [0 => ['pipe', 'r'], 1 => ['file', "$tmp/server.log", 'a'], 2 => ['file', "$tmp/server.log", 'a']], $pipes);
for ($i = 0; $i < 50; $i++) {
    $c = @fsockopen('127.0.0.1', $port, $e, $es, 0.1);
    if ($c) { fclose($c); break; }
    usleep(100000);
}
register_shutdown_function(static function () use ($proc, $tmp) {
    proc_terminate($proc);
    exec('rm -rf ' . escapeshellarg($tmp));
});

function get(string $url, ?string $user = 'nagiosadmin'): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]);
    if ($user !== null) curl_setopt($ch, CURLOPT_USERPWD, "$user:x");
    $body = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$code, $body];
}

$base = "http://127.0.0.1:$port/nagios";

/* ---------------------------------------------------------------- 스크립트 */

section('내보내기 스크립트');
[$code] = get("$base/masternagios-export.php?what=info", null);
check('로그인 없으면 401', $code === 401, "HTTP $code");
[$code] = get("$base/masternagios-export.php?what=info", 'guest');
check('cgi.cfg 권한 없는 계정은 403', $code === 403, "HTTP $code");
[$code, $body] = get("$base/masternagios-export.php?what=info");
$info = json_decode($body, true);
check('info: 버전·파일 읽기 가능', $code === 200 && ($info['nagios_version'] ?? '') === '3.5.1'
    && !empty($info['files']['status']['readable']) && !empty($info['files']['objects']['readable']), $body);
[$code] = get("$base/masternagios-export.php?what=../../etc/passwd");
check('정해진 what 외에는 400', $code === 400, "HTTP $code");
[$code, $body] = get("$base/masternagios-export.php?what=status");
check('status: status.dat 원문', $code === 200 && str_contains($body, 'programstatus {'));
[$code, $body] = get("$base/masternagios-export.php?what=notifications&start=" . ($tNow - 7 * 86400) . "&end=$tNow");
$nl = json_decode($body, true)['data']['notificationlist'] ?? null;
$types = is_array($nl) ? array_map(static fn($r) => $r['notification_type'], $nl) : [];
check('notifications: 보관 로그 + 현재 로그, 기간 밖 제외', $code === 200 && $types === [128, 128, 1, 2048, 512, 4], $body);
check('notifications: archivejson 형식 (ms 시각, 호스트/서비스 이름, 세미콜론 든 출력 보존)', is_array($nl)
    && $nl[0]['timestamp'] === ($tNow - 2 * 86400 + 10) * 1000 && $nl[0]['host_name'] === 'web01' && $nl[0]['description'] === 'HTTP'
    && $nl[2]['name'] === 'db01' && $nl[4]['message'] === 'HTTP OK; 0.01초', $body);
[$code] = get("$base/masternagios-export.php?what=notifications&start=" . ($tNow - 40 * 86400) . "&end=$tNow");
check('notifications: 31일 넘는 기간은 400', $code === 400, "HTTP $code");
[$code, $body] = get("$base/masternagios-export.php?what=info");
check('info: exporter v3, 로그 파일 읽기 가능', (json_decode($body, true)['exporter_version'] ?? 0) === 3 && !empty(json_decode($body, true)['files']['log']['readable']), $body);

/* ---------------------------------------------------------------- 파서 */

section('viewnagios 파서 (텍스트 입력)');
$fromText = (new NagiosStateMerger())->merge(
    NagiosParser::parseObjectsText(file_get_contents("$remote/var/objects.cache")),
    NagiosParser::parseStatusText(file_get_contents("$remote/var/status.dat"))
);
$local = (new NagiosParser("$remote/var/status.dat", "$remote/var/objects.cache", "$tmp/vn-cache.json", 0))->getData();
unset($fromText['timestamp'], $fromText['timestamp_str'], $local['timestamp'], $local['timestamp_str']);
check('파일 파싱과 텍스트 파싱 결과가 같음', json_encode($fromText['tactical']) === json_encode($local['tactical'])
    && array_keys($fromText['hosts']) === array_keys($local['hosts']));

/* ---------------------------------------------------------------- 수집기 */

section('수집기 (source=export)');
$repo = new InstanceRepository();
$fields = $repo->normalize([
    'name' => 'nagios3', 'customer' => 'legacy', 'base_url' => "$base/cgi-bin", 'source' => 'export',
    'username' => 'nagiosadmin', 'password' => 'x', 'verify_tls' => false, 'enabled' => true,
], null);
check('source 저장값', $fields['source'] === 'export');
try {
    $repo->normalize(['name' => 'a', 'customer' => 'b', 'base_url' => "$base/cgi-bin", 'source' => 'bogus', 'username' => 'u', 'password' => 'p'], null);
    check('잘못된 source 거부', false);
} catch (InvalidArgumentException $e) {
    check('잘못된 source 거부', str_contains($e->getMessage(), '수집 방식'));
}
// 키 파일 생성
$key = sodium_crypto_secretbox_keygen();
file_put_contents("$tmp/secret.key", base64_encode($key));
chmod("$tmp/secret.key", 0600);
$row = $repo->create($fields, (new SecretBox())->encrypt('x'));
$id = $row['instance_id'];
check('publicView에 source', InstanceRepository::publicView($row)['source'] === 'export');
check('exportBase', NagiosJsonClient::exportBase("$base/cgi-bin") === $base);

$store = new SnapshotStore();
$res = (new Collector())->run([$id]);
$meta = $store->readMeta($id);
check('1회차 성공 + 설정 정보 수집', !empty($res[$id]['ok']) && !empty($res[$id]['objects_refreshed']), json_encode($res));
check('meta: 버전·건수·방식', ($meta['nagios_version'] ?? '') === '3.5.1' && ($meta['counts']['hosts'] ?? 0) === 2
    && ($meta['counts']['services'] ?? 0) === 1 && ($meta['source'] ?? '') === 'export', json_encode($meta));
$view = $store->readView($id);
check('화면 데이터: 호스트·그룹·메모', count($view['hosts'] ?? []) === 2 && isset($view['hostgroups']['web-servers'])
    && count($view['comments']['host'] ?? []) === 1, json_encode(array_keys($view ?? [])));
check('화면 데이터: 집계', ($view['tactical']['hosts']['down'] ?? -1) === 1);

$res = (new Collector())->run([$id]);
check("2회차: 설정 정보 다시 받지 않음", !empty($res[$id]["ok"]) && empty($res[$id]["objects_refreshed"]), json_encode($res[$id]) . " meta=" . json_encode(array_intersect_key($store->readMeta($id), array_flip(["objects_refresh_reason","program_start","objects_collected_at"]))));

writeStatus($remote, 2000, 2);
$res = (new Collector())->run([$id]);
check('재시작(program_start 변경) 감지 → 설정 정보 재수집', !empty($res[$id]['ok']) && !empty($res[$id]['objects_refreshed']));
$view = $store->readView($id);
check('바뀐 서비스 상태 반영', ($view['tactical']['services']['critical'] ?? 0) === 1);

$mp = (new MultiInstanceParser(null, null, "$tmp/mcache", 0))->getData();
$inst = array_values(array_filter($mp['instances'], static fn($i) => $i['instance_id'] === $id))[0] ?? [];
check('통합 화면: 수집 방식·상태 갱신 시각', ($inst['source'] ?? '') === 'export' && !empty($inst['programstatus']['last_data_update']));
check('통합 화면: 호스트 키에 instance_id', isset($mp['hosts'][MultiInstanceParser::key($id, 'web01')]));

unlink("$remote/www/nagios/masternagios-export.php");
$res = (new Collector())->run([$id]);
check('스크립트가 없으면 404 안내', empty($res[$id]['ok']) && str_contains((string)$res[$id]['error'], '내보내기 스크립트'), (string)$res[$id]['error']);

/* ---------------------------------------------------------------- 원본 응답 저장 */

file_put_contents("$remote/www/nagios/masternagios-export.php", $script);
section('원본 응답 저장');
$m = (new FixtureRecorder())->record($row, 'x', new NagiosJsonClient());
check('info·status.dat·objects.cache 저장', $m['all_ok'] && $m['nagios_version'] === '3.5.1'
    && is_file($m['dir'] . '/status.dat') && is_file($m['dir'] . '/objects.cache') && is_file($m['dir'] . '/export_info.json'), json_encode($m['files'] ?? []));

echo "\n결과: 성공 $pass, 실패 $fail\n";
exit($fail ? 1 : 0);
