<?php
// 개발판 TimeperiodEvaluator 단위 테스트: php dev/tests/timeperiod_test.php
require __DIR__ . '/../bootstrap.php';
$tz = new DateTimeZone('Asia/Seoul');
$at = static fn(string $s) => (new DateTimeImmutable($s, $tz))->getTimestamp();
$periods = [
    '24x7' => ['timeperiod_name' => '24x7'] + array_fill_keys(['sunday','monday','tuesday','wednesday','thursday','friday','saturday'], '00:00-24:00'),
    'work' => ['timeperiod_name' => 'work', 'monday' => '09:00-12:00,13:00-18:00', 'tuesday' => '09:00-18:00'],
    'none' => ['timeperiod_name' => 'none'],
    'holidays' => ['timeperiod_name' => 'holidays', 'december 25' => '00:00-24:00', 'thursday 4 november' => '00:00-24:00', 'monday -1 may' => '00:00-24:00', '2026-12-08' => '00:00-24:00'],
    '24x7_no_hol' => ['timeperiod_name' => '24x7_no_hol', 'exclude' => 'holidays', 'december 25' => '00:00-00:00'] + array_fill_keys(['sunday','monday','tuesday','wednesday','thursday','friday','saturday'], '00:00-24:00'),
    'xmas_morning' => ['timeperiod_name' => 'xmas_morning', 'december 25' => '06:00-09:00', 'friday' => '00:00-24:00', 'day -1' => '10:00-11:00'],
];
$e = new TimeperiodEvaluator($periods, $tz);
$cases = [
    ['24x7', '2026-12-08 03:00', true],
    ['', '2026-12-08 03:00', true],             // 비어 있으면 유효
    ['unknown', '2026-12-08 03:00', true],      // 모르면 유효
    ['none', '2026-12-08 03:00', false],
    ['work', '2026-12-07 10:00', true],         // 월
    ['work', '2026-12-07 12:30', false],        // 월 점심
    ['work', '2026-12-07 18:00', false],        // 끝 시각은 포함 안 함
    ['work', '2026-12-09 10:00', false],        // 수 (규칙 없음)
    ['holidays', '2026-12-25 10:00', true],
    ['holidays', '2026-11-26 10:00', true],     // 11월 넷째 목요일
    ['holidays', '2026-11-19 10:00', false],
    ['holidays', '2026-05-25 10:00', true],     // 5월 마지막 월요일
    ['holidays', '2026-05-18 10:00', false],
    ['holidays', '2026-12-08 00:00', true],     // ISO 날짜
    ['24x7_no_hol', '2026-12-25 10:00', false], // 날짜 규칙 00:00-00:00 + exclude
    ['24x7_no_hol', '2026-11-26 10:00', false], // exclude(holidays)
    ['24x7_no_hol', '2026-11-27 10:00', true],
    ['xmas_morning', '2026-12-25 07:00', true], // 2026-12-25는 금요일: 날짜 규칙이 요일보다 앞섬
    ['xmas_morning', '2026-12-25 12:00', false],
    ['xmas_morning', '2026-12-31 10:30', true], // day -1 (목요일)
    ['xmas_morning', '2026-12-30 10:30', false],
];
$fail = 0;
foreach ($cases as [$name, $time, $want]) {
    $got = $e->isActive($name, $at($time));
    if ($got !== $want) { $fail++; echo "FAIL {$name} @ {$time}: got " . var_export($got, true) . "\n"; }
}
echo count($cases) - $fail, '/', count($cases), " passed\n";
exit($fail ? 1 : 0);
