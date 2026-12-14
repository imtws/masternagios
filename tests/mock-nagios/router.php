<?php
/**
 * 수집기·관리 화면 테스트용 모의 JSON CGI 서버 (php -S 라우터).
 *
 * 주의: 여기서 내보내는 JSON은 수집기의 전송·저장·실패 처리만 시험하기 위한 가짜 데이터다.
 *       실제 Nagios 응답 형식이 아니므로 필드 매핑이나 fixture 모드에 쓰지 않는다.
 *
 * 환경변수 MOCK_DIR 아래 파일로 동작을 바꾼다.
 *   control.json  {"<prefix>": {"mode": "ok|fail500|slow|401|badjson|objfail", "program_start": 123, "sleep": 3}}
 *   requests.log  받은 요청 기록 (한 줄에 하나: prefix cgi query)
 * prefix는 URL 앞부분 (/a/nagios/cgi-bin/... 이면 "a").
 */

$dir = getenv('MOCK_DIR') ?: sys_get_temp_dir();
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (preg_match('#^/([a-z0-9]+)/nagios/cgi-bin/?$#', $path, $m)) {
    // base URL 자체를 브라우저로 열었을 때 안내 (실제 Nagios에는 없는 동작)
    header('Content-Type: text/plain; charset=utf-8');
    echo "masternagios 모의 Nagios ({$m[1]})\n\n"
        . "이 주소는 관리 화면의 base URL 칸에 넣는 값입니다. 페이지가 아닙니다.\n"
        . "계정 mock / 비밀번호 mockpass\n\n"
        . "응답 확인 예: {$path}" . (str_ends_with($path, '/') ? '' : '/') . "statusjson.cgi?query=programstatus\n";
    return true;
}
if (preg_match('#^/([a-z0-9]+)/nagios/cgi-bin/cmd\.cgi$#', $path, $m)) {
    mockCmd($dir, $m[1]);
    return true;
}
if (!preg_match('#^/([a-z0-9]+)/nagios/cgi-bin/(statusjson|objectjson)\.cgi$#', $path, $m)) {
    http_response_code(404);
    echo 'not found';
    return true;
}
[, $prefix, $cgi] = $m;
$query = $_GET['query'] ?? '';

$control = json_decode((string)@file_get_contents("{$dir}/control.json"), true) ?: [];
$c = $control[$prefix] ?? [];
$mode = $c['mode'] ?? 'ok';

file_put_contents("{$dir}/requests.log", "{$prefix} {$cgi} {$query}\n", FILE_APPEND | LOCK_EX);

if (($_SERVER['PHP_AUTH_USER'] ?? '') !== 'mock' || ($_SERVER['PHP_AUTH_PW'] ?? '') !== 'mockpass' || $mode === '401') {
    header('WWW-Authenticate: Basic realm="Nagios Access"');
    http_response_code(401);
    echo '<html>401</html>';
    return true;
}
if ($mode === 'slow') {
    sleep((int)($c['sleep'] ?? 3));
}
if ($mode === 'fail500') {
    http_response_code(500);
    echo 'internal error';
    return true;
}
if ($mode === 'objfail' && $cgi === 'objectjson') {
    http_response_code(500);
    echo 'object error';
    return true;
}
header('Content-Type: application/json');
if ($mode === 'badjson') {
    echo '{"broken":';
    return true;
}

$ps = (int)($c['program_start'] ?? 1000);
$data = match ($query) {
    'programstatus' => ['programstatus' => ['version' => 'mock-4', 'program_start' => $ps]],
    'hostlist' => ['hostlist' => ['h1' => ['mock' => true], 'h2' => ['mock' => true]]],
    'servicelist' => ['servicelist' => ['h1' => ['s1' => [], 's2' => []], 'h2' => ['s1' => []]]],
    default => [$query => []],
};
echo json_encode([
    'format_version' => 0,
    'result' => ['type_code' => 0, 'type_text' => 'Success', 'program_start' => $ps, 'mock' => true],
    'data' => $data,
]);
return true;

/**
 * cmd.cgi 흉내. 실서버(Nagios Core 4.4.5) 응답 모양을 따른다.
 *   GET  ?cmd_typ=N        명령 폼 (start_time 기본값 = 지금, date_format=us, 시간대 Asia/Seoul)
 *   POST cmd_mod=2 ...     cmd.log에 기록하고 성공 문구 반환
 * control.json의 cmd 값: "ok"(기본) | "unauthorized" | "noexternal"
 * host 이름이 "nohost"면 실서버처럼 권한 오류를 돌려준다.
 */
function mockCmd(string $dir, string $prefix): void {
    $control = json_decode((string)@file_get_contents("{$dir}/control.json"), true) ?: [];
    $mode = $control[$prefix]['cmd'] ?? 'ok';
    if (($_SERVER['PHP_AUTH_USER'] ?? '') !== 'mock' || ($_SERVER['PHP_AUTH_PW'] ?? '') !== 'mockpass') {
        header('WWW-Authenticate: Basic realm="Nagios Access"');
        http_response_code(401);
        echo '<html>401</html>';
        return;
    }
    header('Content-Type: text/html; charset=UTF-8');
    $err = static fn(string $msg) => print("<HTML><BODY><DIV CLASS='errorMessage'>{$msg}</DIV></BODY></HTML>");
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        $now = new DateTime('now', new DateTimeZone('Asia/Seoul'));
        $typ = (int)($_GET['cmd_typ'] ?? 0);
        echo "<HTML><BODY><P>You are requesting to schedule downtime for a particular host</P><FORM METHOD='post' ACTION='cmd.cgi'>"
            . "<INPUT TYPE='HIDDEN' NAME='cmd_typ' VALUE='{$typ}'><INPUT TYPE='HIDDEN' NAME='cmd_mod' VALUE='2'>"
            . "<INPUT TYPE='TEXT' NAME='com_author' VALUE='Nagios Admin' READONLY DISABLED>"
            . "<INPUT TYPE='TEXT' NAME='start_time' VALUE='" . $now->format('m-d-Y H:i:s') . "'>"
            . "<INPUT TYPE='TEXT' NAME='end_time' VALUE='" . $now->modify('+2 hours')->format('m-d-Y H:i:s') . "'>"
            . "</FORM></BODY></HTML>";
        return;
    }
    file_put_contents("{$dir}/cmd.log", json_encode(['prefix' => $prefix] + $_POST, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
    if ($mode === 'noexternal') {
        $err('Sorry, but Nagios is currently not checking for external commands, so your command will not be committed!');
        return;
    }
    if ($mode === 'unauthorized' || ($_POST['host'] ?? '') === 'nohost') {
        $err('Sorry, but you are not authorized to commit the specified command.');
        return;
    }
    echo "<HTML><BODY><DIV CLASS='infoMessage'>Your command request was successfully submitted to Nagios for processing.<BR><BR>"
        . "Note: It may take a while before the command is actually processed.<BR><BR></DIV></BODY></HTML>";
}
