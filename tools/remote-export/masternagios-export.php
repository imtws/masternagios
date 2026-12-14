<?php
/**
 * MasterNagios 내보내기 스크립트 (JSON CGI가 없는 Nagios 3.x용)
 *
 * Nagios 웹 디렉터리(share)에 두면 Nagios 화면과 같은 basic auth가 걸린다.
 *   예) /usr/local/nagios/share/masternagios-export.php
 *       → http://<서버>/nagios/masternagios-export.php
 *
 *   ?what=info     Nagios 버전, 파일 위치·갱신 시각 (JSON)
 *   ?what=status   status.dat 원문
 *   ?what=objects  objects.cache 원문
 *   ?what=notifications&start=<epoch>&end=<epoch>
 *                  nagios.log(+보관 로그)의 알림 기록 (JSON, 최대 31일).
 *                  Nagios 4 archivejson.cgi?query=notificationlist와 같은 형식으로 낸다.
 *
 * 읽기 전용이다. 파일 경로는 nagios.cfg에서만 찾고 요청 값으로 받지 않는다.
 * PHP 5.3 이상에서 동작한다 (CentOS 6 기본 PHP).
 */

// nagios.cfg 위치.
// 먼저 지금 실행 중인 Nagios 프로세스(nagios -d <설정>)의 설정을 쓰고, 찾지 못하면 아래 후보를 차례로 본다.
// 둘 다 안 맞으면 아래 목록 맨 앞에 실제 경로를 넣는다.
$NAGIOS_CFG_CANDIDATES = array(
    '/usr/local/nagios/etc/nagios.cfg',
    '/etc/nagios/nagios.cfg',
    '/etc/nagios3/nagios.cfg',
);

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function mn_fail($code, $message) {
    header('Content-Type: application/json; charset=UTF-8', true, $code);
    echo json_encode(array('success' => false, 'message' => $message));
    exit;
}

// 1. 로그인 확인: Apache basic auth를 거친 사용자만
$user = '';
if (!empty($_SERVER['REMOTE_USER'])) $user = $_SERVER['REMOTE_USER'];
elseif (!empty($_SERVER['PHP_AUTH_USER'])) $user = $_SERVER['PHP_AUTH_USER'];
if ($user === '') mn_fail(401, 'basic auth가 걸린 경로(/nagios/ 아래)에 두어야 합니다.');

// 2. nagios.cfg에서 cgi.cfg·status.dat·objects.cache 위치 찾기

/** 실행 중인 nagios 프로세스의 설정 파일 (/proc/<pid>/cmdline). 못 찾으면 '' */
function mn_running_cfg() {
    $list = glob('/proc/[0-9]*/cmdline');
    if (!$list) return '';
    foreach ($list as $f) {
        $raw = @file_get_contents($f);
        if ($raw === false || $raw === '') continue;
        $args = explode("\0", rtrim($raw, "\0"));
        if (basename($args[0]) !== 'nagios') continue;
        // 마지막 .cfg 인자가 메인 설정 (nagios [-d] <nagios.cfg>)
        for ($i = count($args) - 1; $i > 0; $i--) {
            if (substr($args[$i], -4) === '.cfg' && is_readable($args[$i])) return $args[$i];
        }
    }
    return '';
}

$cfgFile = mn_running_cfg();
$cfgFrom = 'process';
if ($cfgFile === '') {
    $cfgFrom = 'candidates';
    foreach ($NAGIOS_CFG_CANDIDATES as $c) {
        if (is_readable($c)) { $cfgFile = $c; break; }
    }
}
if ($cfgFile === '') mn_fail(500, 'nagios.cfg를 찾지 못했습니다. 이 서버에서 Nagios가 실행 중인지 확인하거나, 스크립트 위쪽 후보 목록에 경로를 넣으세요.');

function mn_read_cfg($file) {
    $out = array();
    foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || $line[0] === ';') continue;
        $p = strpos($line, '=');
        if ($p === false) continue;
        $out[trim(substr($line, 0, $p))] = trim(substr($line, $p + 1));
    }
    return $out;
}

/** 로그 파일 첫 줄의 [epoch]. 못 읽으면 null */
function mn_first_ts($file) {
    $fh = @fopen($file, 'r');
    if (!$fh) return null;
    $line = fgets($fh);
    fclose($fh);
    return ($line !== false && preg_match('/^\[(\d+)\]/', $line, $m)) ? (int)$m[1] : null;
}

/** json_encode가 깨진 UTF-8에서 실패하지 않게 (PHP 5.3) */
function mn_utf8($s) {
    $s = (string)$s;
    if (preg_match('//u', $s)) return $s;
    $c = @iconv('CP949', 'UTF-8//IGNORE', $s);
    return $c !== false ? $c : @iconv('UTF-8', 'UTF-8//IGNORE', $s);
}

$cfg = mn_read_cfg($cfgFile);
$statusFile = isset($cfg['status_file']) ? $cfg['status_file'] : '';
$objectsFile = isset($cfg['object_cache_file']) ? $cfg['object_cache_file'] : '';
$logFile = isset($cfg['log_file']) ? $cfg['log_file'] : '';
$logArchiveDir = isset($cfg['log_archive_path']) ? rtrim($cfg['log_archive_path'], '/') : '';

// 3. 권한 확인: Nagios CGI와 같은 기준 (cgi.cfg의 authorized_for_all_hosts·services)
$cgiFile = dirname($cfgFile) . '/cgi.cfg';
if (!is_readable($cgiFile)) mn_fail(500, 'cgi.cfg를 읽지 못했습니다: ' . $cgiFile);
$cgi = mn_read_cfg($cgiFile);

function mn_allowed($cgi, $key, $user) {
    if (empty($cgi[$key])) return false;
    $list = array_map('trim', explode(',', $cgi[$key]));
    return in_array('*', $list, true) || in_array($user, $list, true);
}
if (!mn_allowed($cgi, 'authorized_for_all_hosts', $user) || !mn_allowed($cgi, 'authorized_for_all_services', $user)) {
    mn_fail(403, $user . ' 계정은 cgi.cfg의 authorized_for_all_hosts·authorized_for_all_services에 없습니다.');
}

// 4. 응답
$what = isset($_GET['what']) ? (string)$_GET['what'] : 'info';

if ($what === 'info') {
    $version = '';
    $fh = @fopen($statusFile, 'r');
    if ($fh) {
        for ($i = 0; $i < 30 && ($line = fgets($fh)) !== false; $i++) {
            if (preg_match('/^\s*version=(.+)$/', $line, $m)) { $version = trim($m[1]); break; }
        }
        fclose($fh);
    }
    $files = array();
    foreach (array('status' => $statusFile, 'objects' => $objectsFile, 'log' => $logFile) as $k => $f) {
        $files[$k] = array(
            'path' => $f,
            'readable' => $f !== '' && is_readable($f),
            'mtime' => ($f !== '' && file_exists($f)) ? filemtime($f) : null,
            'size' => ($f !== '' && file_exists($f)) ? filesize($f) : null,
        );
    }
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(array(
        'success' => true,
        'exporter' => 'masternagios-export',
        'exporter_version' => 3,
        'nagios_cfg' => $cfgFile,
        'nagios_cfg_from' => $cfgFrom,   // process = 실행 중인 Nagios에서 찾음, candidates = 후보 목록에서 찾음
        'nagios_version' => $version,
        'php_version' => PHP_VERSION,
        'server_time' => time(),
        'user' => $user,
        'files' => $files,
        'log_archive' => array('path' => $logArchiveDir, 'readable' => $logArchiveDir !== '' && is_readable($logArchiveDir)),
    ));
    exit;
}

if ($what === 'notifications') {
    $now = time();
    $end = isset($_GET['end']) ? (int)$_GET['end'] : $now;
    $start = isset($_GET['start']) ? (int)$_GET['start'] : $end - 86400;
    if ($end <= 0 || $end > $now + 3600) $end = $now;
    if ($start < $end - 31 * 86400 - 3600) mn_fail(400, '조회 기간은 31일까지입니다.');
    if ($start >= $end) mn_fail(400, 'start가 end보다 앞이어야 합니다.');
    if ($logFile === '' || !is_readable($logFile)) mn_fail(500, '로그 파일을 읽을 수 없습니다: ' . $logFile . ' (웹 서버 계정의 읽기 권한 확인)');

    // 읽을 파일: 보관 로그 중 기간에 걸치는 것 + 현재 로그
    // 보관 로그는 교체 시각(≈ 파일 수정 시각)까지의 기록을 담는다.
    $files = array();
    if ($logArchiveDir !== '' && is_readable($logArchiveDir)) {
        foreach ((array)glob($logArchiveDir . '/nagios-*.log') as $f) {
            if (!is_readable($f) || filemtime($f) < $start) continue;
            $first = mn_first_ts($f);
            if ($first !== null && $first > $end) continue;
            $files[$f] = filemtime($f);
        }
        asort($files);
        $files = array_keys($files);
    }
    $files[] = $logFile;

    // Nagios 로그의 알림 상태 문자열 → archivejson notification_type 값
    $hostTypes = array('DOWN' => 1, 'UNREACHABLE' => 2, 'UP' => 4, 'CUSTOM' => 8, 'ACKNOWLEDGEMENT' => 16, 'FLAPPINGSTART' => 32, 'FLAPPINGSTOP' => 64);
    $svcTypes = array('CRITICAL' => 128, 'WARNING' => 256, 'OK' => 512, 'CUSTOM' => 1024, 'ACKNOWLEDGEMENT' => 2048, 'FLAPPINGSTART' => 4096, 'FLAPPINGSTOP' => 8192, 'UNKNOWN' => 16384);
    $rows = array();
    $limit = 200000;
    $truncated = false;
    foreach ($files as $f) {
        $fh = @fopen($f, 'r');
        if (!$fh) continue;
        while (($line = fgets($fh)) !== false) {
            if (strpos($line, ' NOTIFICATION: ') === false) continue;
            // [1733650000] SERVICE NOTIFICATION: contact;host;service;CRITICAL;command;output
            // [1733650000] HOST NOTIFICATION: contact;host;DOWN;command;output
            if (!preg_match('/^\[(\d+)\] (HOST|SERVICE) NOTIFICATION: (.*)$/', rtrim($line, "\r\n"), $m)) continue;
            $ts = (int)$m[1];
            if ($ts < $start || $ts > $end) continue;
            $isSvc = $m[2] === 'SERVICE';
            $parts = explode(';', $m[3], $isSvc ? 6 : 5);
            if (count($parts) < ($isSvc ? 5 : 4)) continue;
            $stateText = $isSvc ? $parts[3] : $parts[2];
            $key = strtoupper(trim(preg_replace('/\s*\(.*$/', '', $stateText)));   // "ACKNOWLEDGEMENT (CRITICAL)" → ACKNOWLEDGEMENT
            $map = $isSvc ? $svcTypes : $hostTypes;
            $row = array(
                'timestamp' => $ts * 1000,
                'object_type' => $isSvc ? 2 : 1,
                'contact' => mn_utf8($parts[0]),
                'notification_type' => isset($map[$key]) ? $map[$key] : 0,
                'state_text' => mn_utf8($stateText),
                'method' => mn_utf8($isSvc ? $parts[4] : $parts[3]),
                'message' => mn_utf8($isSvc ? (isset($parts[5]) ? $parts[5] : '') : (isset($parts[4]) ? $parts[4] : '')),
            );
            if ($isSvc) { $row['host_name'] = mn_utf8($parts[1]); $row['description'] = mn_utf8($parts[2]); }
            else { $row['name'] = mn_utf8($parts[1]); }
            $rows[] = $row;
            if (count($rows) >= $limit) { $truncated = true; break 2; }
        }
        fclose($fh);
    }

    $body = json_encode(array(
        'success' => true,
        'result' => array('type_text' => 'Success', 'files' => count($files), 'truncated' => $truncated),
        'data' => array('selectors' => array('starttime' => $start * 1000, 'endtime' => $end * 1000), 'notificationlist' => $rows),
    ));
    @ini_set('zlib.output_compression', '0');
    header('Content-Type: application/json; charset=UTF-8');
    if (isset($_SERVER['HTTP_ACCEPT_ENCODING']) && strpos($_SERVER['HTTP_ACCEPT_ENCODING'], 'gzip') !== false && function_exists('gzencode')) {
        header('Content-Encoding: gzip');
        header('Vary: Accept-Encoding');
        echo gzencode($body, 6);
    } else {
        echo $body;
    }
    exit;
}

if ($what === 'status') $file = $statusFile;
elseif ($what === 'objects') $file = $objectsFile;
else mn_fail(400, 'what은 info, status, objects, notifications 중 하나여야 합니다.');

if ($file === '' || !is_readable($file)) mn_fail(500, '파일을 읽을 수 없습니다: ' . $file . ' (웹 서버 계정의 읽기 권한 확인)');

// 원문 그대로 보낸다. 받는 쪽이 gzip을 받으면 압축 (status.dat는 수 MB일 수 있음).
@ini_set('zlib.output_compression', '0');
header('Content-Type: text/plain; charset=UTF-8');
header('X-Masternagios-Mtime: ' . filemtime($file));
$gzip = isset($_SERVER['HTTP_ACCEPT_ENCODING']) && strpos($_SERVER['HTTP_ACCEPT_ENCODING'], 'gzip') !== false
    && function_exists('gzencode');
if ($gzip) {
    header('Content-Encoding: gzip');
    header('Vary: Accept-Encoding');
    echo gzencode(file_get_contents($file), 6);
} else {
    readfile($file);
}
