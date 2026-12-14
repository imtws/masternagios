<?php
/**
 * masternagios 수집기 (cron 1분, apache 계정으로 실행)
 *
 *   php bin/collect.php                 사용 중인 인스턴스 전체 수집 (출력 없음)
 *   php bin/collect.php -v              결과 요약 출력
 *   php bin/collect.php --instance=ID   해당 인스턴스만 (사용 여부 무관, 여러 번 지정 가능)
 *   php bin/collect.php --force-objects 설정 정보(objectjson)도 지금 다시 수집
 *
 * 종료 코드: 0 = 전부 성공, 1 = 일부 실패, 2 = 실행 오류, 3 = 이미 실행 중
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/bootstrap.php';

// 대형 Nagios의 servicelist 응답은 수십 MB가 될 수 있다.
ini_set('memory_limit', '1024M');

$opts = getopt('vh', ['instance:', 'force-objects', 'help']);
if (isset($opts['h']) || isset($opts['help'])) {
    echo file_get_contents(__FILE__, false, null, 0, 600), "\n";
    exit(0);
}
$verbose = isset($opts['v']);
$only = isset($opts['instance']) ? (array)$opts['instance'] : null;
$force = isset($opts['force-objects']);

if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    fwrite(STDERR, "경고: root로 실행 중입니다. 만들어지는 파일을 웹 프로세스가 읽지 못할 수 있습니다. "
        . "운영에서는 'sudo -u apache php bin/collect.php'로 실행하세요.\n");
}

try {
    $lock = Collector::acquireLock();
    if ($lock === null) {
        if ($verbose) fwrite(STDERR, "이전 수집이 아직 실행 중이라 건너뜁니다.\n");
        exit(3);
    }
    $started = microtime(true);
    $summary = (new Collector())->run($only, $force);
} catch (Throwable $e) {
    fwrite(STDERR, '수집기 오류: ' . $e->getMessage() . "\n");
    exit(2);
}

$failed = count(array_filter($summary, static fn($r) => !$r['ok']));
try {
    AtomicFile::writeJson(AppConfig::dataDir() . '/collector-status.json', [
        'started_at' => (int)$started,
        'finished_at' => time(),
        'duration_ms' => (int)round((microtime(true) - $started) * 1000),
        'instances' => count($summary),
        'failed' => $failed,
    ], 0640);
} catch (Throwable $e) {
    fwrite(STDERR, '수집 상태 파일 저장 실패: ' . $e->getMessage() . "\n");
}

foreach ($summary as $id => $r) {
    if (!$verbose) continue;
    $line = sprintf("%-16s %-4s %6dms", $id, $r['ok'] ? 'OK' : 'FAIL', $r['duration_ms']);
    if ($r['ok']) {
        $line .= $r['objects_refreshed'] ? '  설정 정보 갱신' : '';
        if (!empty($r['objects_error'])) $line .= '  [설정 정보 실패, 이전 값 사용] ' . str_replace("\n", ' | ', $r['objects_error']);
    } else {
        $line .= '  ' . str_replace("\n", ' | ', (string)$r['error']);
    }
    echo $line, "\n";
}
if ($verbose) {
    printf("인스턴스 %d개, 실패 %d개, %.2f초\n", count($summary), $failed, microtime(true) - $started);
}
exit($failed > 0 ? 1 : 0);
