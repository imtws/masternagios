<?php
// 개발판 AlarmStats 단위 테스트 (원격 요청 없음): php dev/tests/alarmstats_test.php
require __DIR__ . '/../bootstrap.php';

$fail = 0;
$n = 0;
function check(string $name, bool $ok, string $detail = ''): void {
    global $fail, $n;
    $n++;
    if (!$ok) { $fail++; echo "FAIL {$name} {$detail}\n"; }
}

// 1. 날짜 조각: KST 자정 기준, 오늘은 지금까지, 지난 날은 완료 표시
$now = (new DateTimeImmutable('2026-12-08 11:30:15', new DateTimeZone('Asia/Seoul')))->getTimestamp();
$days = AlarmStats::days('7d', $now);
check('7일 = 7조각', count($days) === 7, json_encode(array_keys($days)));
check('첫날 12/02 0시', array_key_first($days) === '2026-12-02'
    && $days['2026-12-02'][0] === (new DateTimeImmutable('2026-12-02 00:00', new DateTimeZone('Asia/Seoul')))->getTimestamp());
check('지난 날은 23:59:59까지, 완료', $days['2026-12-07'][1] === (new DateTimeImmutable('2026-12-07 23:59:59', new DateTimeZone('Asia/Seoul')))->getTimestamp() && $days['2026-12-07'][2] === true);
check('오늘은 지금(분 단위)까지, 미완료', $days['2026-12-08'][1] === $now - $now % 60 && $days['2026-12-08'][2] === false);
check('오늘 = 1조각, 30일 = 30조각', count(AlarmStats::days('today', $now)) === 1 && count(AlarmStats::days('30d', $now)) === 30);

// 1-2. 기간 지정
$c = AlarmStats::days('custom', $now, '2026-11-20', '2026-11-25');
check('기간 지정: 6일, 모두 지난 날', count($c) === 6 && array_key_first($c) === '2026-11-20' && array_key_last($c) === '2026-11-25'
    && !in_array(false, array_column($c, 2), true), json_encode(array_keys($c)));
$c = AlarmStats::days('custom', $now, '2026-12-06', '2026-12-08');
check('기간 지정: 끝 날이 오늘이면 오늘은 지금까지', count($c) === 3 && $c['2026-12-08'][1] === $now - $now % 60 && $c['2026-12-08'][2] === false);
$err = static function (string $f, string $t) use ($now) {
    try { AlarmStats::customRange($f, $t, $now); return ''; } catch (InvalidArgumentException $e) { return $e->getMessage(); }
};
check('기간 지정: 31일 OK, 32일 거부', $err('2026-11-08', '2026-12-08') === '' && str_contains($err('2026-11-07', '2026-12-08'), '31일'));
check('기간 지정: 미래·역순·형식·90일 넘는 과거 거부', str_contains($err('2026-12-08', '2026-12-09'), '오늘') && str_contains($err('2026-12-05', '2026-12-01'), '뒤')
    && str_contains($err('2026/12/01', '2026-12-02'), '형식') && str_contains($err('2026-09-01', '2026-09-05'), '90일'));

// 2. 정규화: 종류 매핑, 담당자 중복 제거, 메시지 앞 [시각] 제거
$list = [
    ['timestamp' => 1000000, 'object_type' => 2, 'host_name' => 'web', 'description' => 'cpu', 'contact' => 'a', 'notification_type' => 128, 'message' => '[2026-12-01 11:01:48] CPU CRITICAL'],
    ['timestamp' => 1000000, 'object_type' => 2, 'host_name' => 'web', 'description' => 'cpu', 'contact' => 'b', 'notification_type' => 128, 'message' => 'CPU CRITICAL'],
    ['timestamp' => 1060000, 'object_type' => 2, 'host_name' => 'web', 'description' => 'cpu', 'contact' => 'a', 'notification_type' => 256, 'message' => 'CPU WARNING'],
    ['timestamp' => 1120000, 'object_type' => 2, 'host_name' => 'web', 'description' => 'cpu', 'contact' => 'a', 'notification_type' => 512, 'message' => 'CPU OK'],
    ['timestamp' => 1130000, 'object_type' => 2, 'host_name' => 'web', 'description' => 'disk', 'contact' => 'a', 'notification_type' => 16384, 'message' => 'UNKNOWN'],
    ['timestamp' => 1140000, 'object_type' => 1, 'name' => 'db', 'contact' => 'a', 'notification_type' => 1, 'message' => 'PING CRITICAL'],
    ['timestamp' => 1150000, 'object_type' => 1, 'name' => 'db', 'contact' => 'a', 'notification_type' => 4, 'message' => 'PING OK'],
    ['timestamp' => 1160000, 'object_type' => 2, 'host_name' => 'web', 'description' => 'cpu', 'contact' => 'a', 'notification_type' => 1024, 'message' => 'custom'],
];
$rows = AlarmStats::normalize('inst_a', $list);
check('담당자 중복 1건으로', count($rows) === 7, (string)count($rows));
check('종류 매핑', array_column($rows, 4) === ['critical', 'warning', 'recovery', 'unknown', 'down', 'recovery', 'other'], json_encode(array_column($rows, 4)));
check('메시지 앞 [시각] 제거', $rows[0][5] === 'CPU CRITICAL', $rows[0][5]);
check('호스트 알림은 서비스 빈칸', $rows[4][2] === 'db' && $rows[4][3] === '');

// 3. 응답 해석
$inst = ['source' => 'export', 'base_url' => 'http://x/nagios/cgi-bin'];
check('예전 내보내기 스크립트 안내', str_contains(AlarmStats::interpret('i', $inst, 400, '{"success":false,"message":"what은 info, status, objects 중 하나여야 합니다."}', '')['error'], 'v3'));
check('export URL', AlarmStats::requestUrl($inst, 1, 2) === 'http://x/nagios/masternagios-export.php?what=notifications&start=1&end=2');
check('jsoncgi URL', AlarmStats::requestUrl(['base_url' => 'http://y/nagios/cgi-bin'], 1, 2) === 'http://y/nagios/cgi-bin/archivejson.cgi?query=notificationlist&starttime=1&endtime=2');
check('401', AlarmStats::interpret('i', [], 401, '', '')['error'] === '인증 실패 (HTTP 401)');

// 4. 집계: 실제로 나간 알림 수 기준, 장애 건수·지속 시간은 참고, 복구·기타는 따로
//    web/cpu: CRIT(1000) → WARN(1060) → OK(1120) = 알림 2 (CRIT 1, WARN 1), 장애 1건, 120초
//    web/disk: UNKNOWN(1130) 계속 = 장애 1건, 범위 끝(1200)까지 70초
//    db: DOWN(1140) → UP(1150) = 장애 1건
$loaded = [
    'period' => '7d', 'range' => [900, 1200],
    'instances' => ['inst_a' => ['name' => 'A', 'source' => 'jsoncgi']],
    'status' => ['inst_a' => ['ok' => true]],
    'rows' => $rows,
];
$hosts = ['inst_a::web' => ['state' => 'UP', 'address' => '10.0.0.1', 'hostgroups' => ['g1'], 'hostgroup_keys' => ['inst_a::g1'],
    'services' => [['service_description' => 'cpu', 'state' => 'OK', 'alarm_state' => '']]]];
$sum = AlarmStats::summarize($loaded, $hosts, 10);
check('알림 4, 장애 3건, 복구 2', $sum['totals']['alarms'] === 4 && $sum['totals']['incidents'] === 3 && $sum['totals']['recoveries'] === 2, json_encode($sum['totals']));
$cpu = array_values(array_filter($sum['top_services'], fn($r) => $r['service'] === 'cpu'))[0] ?? [];
check('web/cpu: 알림 2 (CRIT 1, WARN 1), 장애 1건, 120초, 끝남', ($cpu['total'] ?? 0) === 2 && $cpu['critical'] === 1 && $cpu['warning'] === 1
    && $cpu['incidents'] === 1 && $cpu['duration'] === 120 && $cpu['ongoing'] === false, json_encode($cpu));
check('서비스 현재 상태·호스트그룹', $cpu['current_state'] === 'OK' && $cpu['hostgroups'] === ['g1']);
$disk = array_values(array_filter($sum['top_services'], fn($r) => $r['service'] === 'disk'))[0] ?? [];
check('web/disk: 계속 중, 범위 끝까지 70초', ($disk['ongoing'] ?? null) === true && $disk['duration'] === 70);
check('알림 많은 서비스가 위', $sum['top_services'][0]['service'] === 'cpu');
check('호스트 1위 web 알림 3 (서비스만)', $sum['top_hosts'][0]['host'] === 'web' && $sum['top_hosts'][0]['total'] === 3 && $sum['top_hosts'][0]['host_alarms'] === 0);
check('호스트 db: 호스트 알림 1, 설정에 없음', $sum['top_hosts'][1]['host'] === 'db' && $sum['top_hosts'][1]['host_alarms'] === 1 && $sum['top_hosts'][1]['exists'] === false);
check('서버별 합계', $sum['instances'][0]['alarms'] === 4 && $sum['instances'][0]['incidents'] === 3 && $sum['instances'][0]['others'] === 1);
check('시간대 합 = 알림 수', array_sum($sum['hourly']) === 4);

// 5. 1분마다 재알림, 담당자별 2초 차이 중복, 복구 후 재발
$r = [];
for ($i = 0; $i < 10; $i++) $r[] = [2000 + $i * 60, 'inst_a', 'x', 'load', 'warning', 'W'];
$r[] = [2002, 'inst_a', 'x', 'load', 'warning', 'W'];          // 2초 뒤 같은 알림 (다른 담당자)
$r[] = [2700, 'inst_a', 'x', 'load', 'recovery', 'OK'];
$r[] = [3000, 'inst_a', 'x', 'load', 'critical', 'C'];
$r[] = [3060, 'inst_a', 'x', 'load', 'recovery', 'OK'];
$sum = AlarmStats::summarize(['rows' => $r] + $loaded, [], 10);
$x = $sum['top_services'][0];
check('재알림 10번 + 2초 뒤 중복 + 재발 1번 = 알림 11, 장애 2건', $x['total'] === 11 && $x['incidents'] === 2 && $x['warning'] === 10 && $x['critical'] === 1, json_encode($x));
check('지속 시간 합 = 700 + 60초', $x['duration'] === 760);

// 6. 복구 알림 없이 지금 정상이면 마지막 알림 때 끝난 것으로 (범위가 지금까지일 때만)
$t = time();
$r = [[$t - 600, 'inst_a', 'web', 'cpu', 'warning', 'W'], [$t - 540, 'inst_a', 'web', 'cpu', 'warning', 'W'], [$t - 300, 'inst_a', 'web', 'disk', 'critical', 'C']];
$hosts['inst_a::web']['services'][] = ['service_description' => 'disk', 'state' => 'CRITICAL'];
$sum = AlarmStats::summarize(['rows' => $r, 'range' => [$t - 3600, $t]] + $loaded, $hosts, 10);
$by = array_column($sum['top_services'], null, 'service');
check('지금 OK: 계속 중 아님, 60초', $by['cpu']['ongoing'] === false && $by['cpu']['duration'] === 60, json_encode($by['cpu']));
check('지금 CRITICAL: 계속 중', $by['disk']['ongoing'] === true && $by['disk']['duration'] === 300);
$sum = AlarmStats::summarize(['rows' => [[1000, 'inst_a', 'web', 'cpu', 'warning', 'W']]] + $loaded, $hosts, 10);
check('지난 기간은 현재 상태와 무관하게 기간 끝까지', $sum['top_services'][0]['ongoing'] === true && $sum['top_services'][0]['duration'] === 200);

echo $n - $fail, '/', $n, " passed\n";
exit($fail ? 1 : 0);
