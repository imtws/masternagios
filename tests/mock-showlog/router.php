<?php
// remotelog_test.php용 가짜 showlog.cgi: /<서버>/cgi-bin/showlog.cgi?archive=N
// a: 정상, b: 401, slow: 3초 뒤 응답. 날짜는 오늘 기준 N일 전으로 만든다.
date_default_timezone_set('Asia/Seoul');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
@file_put_contents(getenv('MOCK_LOG'), $path . ' ' . ($_GET['archive'] ?? '') . "\n", FILE_APPEND | LOCK_EX);
if (!preg_match('#^/(\w+)/cgi-bin/showlog\.cgi$#', $path, $m)) { http_response_code(404); exit; }
if ($m[1] === 'b') { http_response_code(401); exit; }
if ($m[1] === 'slow') sleep(3);
$n = (int)($_GET['archive'] ?? 0);
$day = (new DateTimeImmutable('today'))->modify("-$n day");
$prev = $day->modify('-1 day');
$img = "<img align='left' src='/nagios/images/info.png'>";
$line = static fn(DateTimeImmutable $d, string $t, string $msg) => $img . '[' . $d->format('m-d-Y') . " $t]  $msg<br clear='all'>\n";
echo "<html><body>\n";
echo $line($prev, '23:59:59', "SERVICE ALERT: {$m[1]}-web;cpu;CRITICAL;HARD;3;어제 줄");
echo $line($day, '00:00:00', 'LOG ROTATION: DAILY');
echo $line($day, '00:00:00', "CURRENT SERVICE STATE: {$m[1]}-web;cpu;OK;HARD;1;CPU OK");
echo $line($day, '00:00:01', "SERVICE ALERT: {$m[1]}-web;cpu;WARNING;HARD;3;새벽 경고");
echo $line($day, '00:00:02', "EXTERNAL COMMAND: SCHEDULE_HOST_DOWNTIME;{$m[1]}-web;1;2;1;0;60;admin;점검");
echo "</body></html>\n";
