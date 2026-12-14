<?php

/**
 * 알람 통계 (개발판): 원격 Nagios의 알림 기록을 그때그때 조회해 알람 최다 빈도 순위로 집계한다.
 *
 * 마스터에 알림 이력을 따로 쌓지 않는다. 원격 서버가 보관 중인 nagios.log를 읽는다.
 *   - Nagios 4 (jsoncgi): archivejson.cgi?query=notificationlist
 *   - Nagios 3 (export) : masternagios-export.php?what=notifications (v3 이상, 같은 형식)
 * 원격 조회가 무거워서(kt 30일 한 번에 > 120초) 하루 단위로 나눠 병렬로 받고, 날짜 조각별로 캐시한다.
 * 다 지난 날의 조각은 바뀌지 않으므로 다시 받지 않는다 (90일 지나면 지움). 오늘 조각만 5분마다 다시 받는다.
 *
 * notification_type 값 (Nagios archiveutils, 실서버 데이터로 확인)
 *   호스트: 1 DOWN, 2 UNREACHABLE, 4 복구(UP), 8 사용자 지정, 16 ACK, 32/64 플래핑
 *   서비스: 128 CRITICAL, 256 WARNING, 16384 UNKNOWN, 512 복구(OK), 1024 사용자 지정, 2048 ACK, 4096/8192 플래핑
 */
class AlarmStats {
    public const PERIODS = ['today' => '오늘', '7d' => '최근 7일', '30d' => '최근 30일', 'custom' => '기간 지정'];
    /** 기간 지정: 한 번에 볼 수 있는 최대 일수, 시작일을 고를 수 있는 가장 먼 과거(일) */
    public const CUSTOM_MAX_DAYS = 31;
    public const CUSTOM_MAX_AGE_DAYS = 90;

    private const PROBLEM = [1 => 'down', 2 => 'unreachable', 128 => 'critical', 256 => 'warning', 16384 => 'unknown'];
    /** 같은 장애의 같은 알림이 이 초 안에 또 찍히면(담당자별 발송) 한 번으로 본다 */
    private const DUP_WINDOW = 5;
    private const RECOVERY = [4 => true, 512 => true];

    private InstanceRepository $repo;
    private string $cacheDir;
    private int $cacheTtl;

    /** 서버 하나에 동시에 보내는 요청 수 (원격 서버 부하 제한) */
    private const PER_INSTANCE_CONCURRENCY = 4;
    /** 전체 동시 요청 수 */
    private const TOTAL_CONCURRENCY = 16;

    public function __construct(?InstanceRepository $repo = null, ?string $cacheDir = null, int $cacheTtl = 300) {
        $this->repo = $repo ?? new InstanceRepository();
        $this->cacheDir = $cacheDir ?? AppConfig::dataDir() . '/cache/alarm-stats';
        $this->cacheTtl = $cacheTtl;
    }

    private static function tz(): DateTimeZone {
        return new DateTimeZone(date_default_timezone_get());
    }

    /**
     * 기간을 날짜(KST) 단위 조각으로 나눈다. 오늘 = 0시~지금, 7일 = 오늘 + 앞선 6일, 30일 = 오늘 + 앞선 29일,
     * 기간 지정 = $from ~ $to (Y-m-d, 둘 다 포함).
     * @return array<string, array{0:int,1:int,2:bool}> 'Y-m-d' => [시작, 끝, 다 지난 날인지]
     */
    public static function days(string $period, int $now, string $from = '', string $to = ''): array {
        $today = (new DateTimeImmutable('@' . $now))->setTimezone(self::tz())->setTime(0, 0);
        if ($period === 'custom') {
            [$first, $last] = self::customRange($from, $to, $now);
            $n = (int)$first->diff($last)->days + 1;
            $offset = (int)$last->diff($today)->days;   // 끝 날이 오늘에서 며칠 전인지
        } else {
            $n = $period === '30d' ? 30 : ($period === '7d' ? 7 : 1);
            $offset = 0;
        }
        $out = [];
        for ($i = $n - 1 + $offset; $i >= $offset; $i--) {
            $d = $today->modify("-{$i} day");
            $s = $d->getTimestamp();
            $e = $d->modify('+1 day')->getTimestamp() - 1;
            $out[$d->format('Y-m-d')] = $i === 0 ? [$s, $now - $now % 60, false] : [$s, $e, true];
        }
        return $out;
    }

    /**
     * 기간 지정 값 검사. 잘못되면 InvalidArgumentException (화면에 그대로 보여 줄 문구)
     * @return array{0:DateTimeImmutable,1:DateTimeImmutable} 첫날·끝날 0시
     */
    public static function customRange(string $from, string $to, int $now): array {
        $tz = self::tz();
        $parse = static function (string $v) use ($tz) {
            $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v, $tz);
            return $d && $d->format('Y-m-d') === $v ? $d : null;
        };
        $first = $parse($from);
        $last = $parse($to);
        if (!$first || !$last) throw new InvalidArgumentException('시작일과 종료일을 YYYY-MM-DD 형식으로 고르세요.');
        $today = (new DateTimeImmutable('@' . $now))->setTimezone($tz)->setTime(0, 0);
        if ($last > $today) throw new InvalidArgumentException('종료일은 오늘 이전이어야 합니다.');
        if ($first > $last) throw new InvalidArgumentException('시작일이 종료일보다 뒤입니다.');
        if ((int)$first->diff($last)->days + 1 > self::CUSTOM_MAX_DAYS) {
            throw new InvalidArgumentException('기간은 최대 ' . self::CUSTOM_MAX_DAYS . '일까지 볼 수 있습니다.');
        }
        if ((int)$first->diff($today)->days > self::CUSTOM_MAX_AGE_DAYS) {
            throw new InvalidArgumentException('시작일은 오늘부터 ' . self::CUSTOM_MAX_AGE_DAYS . '일 전까지 고를 수 있습니다.');
        }
        return [$first, $last];
    }

    /** [start, end] (epoch) */
    public static function range(string $period, int $now, string $from = '', string $to = ''): array {
        $days = self::days($period, $now, $from, $to);
        return [reset($days)[0], end($days)[1]];
    }

    /**
     * 서버·날짜 조각별로 캐시를 보고, 없거나 오래된 조각만 원격에서 받는다.
     * 다 지난 날의 기록은 바뀌지 않으므로 오래 두고(31일 지나면 지움), 오늘 조각은 5분마다 다시 받는다.
     *
     * @return array{instances: array, rows: array} rows는 [ts, inst, host, svc, kind, output] (중복 제거, 시각순)
     */
    public function load(string $period, string $instanceFilter = '', bool $force = false, string $from = '', string $to = ''): array {
        if (!isset(self::PERIODS[$period])) $period = '7d';
        $now = time();
        $days = self::days($period, $now, $from, $to);
        [$start, $end] = [reset($days)[0], end($days)[1]];
        $instances = $this->repo->enabled();
        if ($instanceFilter !== '') $instances = array_intersect_key($instances, [$instanceFilter => 1]);

        $chunks = [];   // [id, date] => cached data or null
        $jobs = [];
        foreach ($instances as $id => $inst) {
            // 연결부터 안 되는 서버(방화벽 등)·예전 스크립트는 5분 동안 다시 묻지 않는다 (매번 시간 초과를 기다리지 않게)
            $down = $force ? null : AtomicFile::readJson($this->cacheDir . '/' . $id . '/_unreachable.json');
            if ($down && $now - (int)($down['at'] ?? 0) < $this->cacheTtl) {
                foreach ($days as $date => $_) {
                    $old = AtomicFile::readJson($this->cacheFile($id, $date));
                    $chunks[$id][$date] = $old
                        ? ['ok' => true, 'rows' => $old['rows'], 'elapsed_ms' => 0, 'cached' => true, 'fetched_at' => $old['fetched_at'], 'stale_error' => $down['error']]
                        : ['ok' => false, 'error' => $down['error'], 'rows' => [], 'elapsed_ms' => 0, 'cached' => true];
                }
                continue;
            }
            foreach ($days as $date => [$s, $e, $complete]) {
                $c = AtomicFile::readJson($this->cacheFile($id, $date));
                $fresh = $c && ($complete
                    ? !empty($c['complete'])                                   // 지난 날: 하루가 끝난 뒤 받은 것이면 그대로
                    : ($now - (int)($c['fetched_at'] ?? 0) < $this->cacheTtl)); // 오늘: 5분
                if ($fresh && !($force && !$complete)) {
                    $chunks[$id][$date] = ['ok' => true, 'rows' => $c['rows'], 'elapsed_ms' => 0, 'cached' => true, 'fetched_at' => $c['fetched_at']];
                } else {
                    $jobs[] = [$id, $date, $s, $e, $complete];
                }
            }
        }

        $fetched = $this->fetchChunks($instances, $jobs, $dead);
        foreach ($dead as $id => $error) {
            try {
                AtomicFile::writeJson($this->cacheDir . '/' . $id . '/_unreachable.json', ['at' => $now, 'error' => $error], 0640);
            } catch (Throwable $e) {
            }
        }
        foreach ($fetched as [$id, $date, $complete, $res]) {
            if ($res['ok']) {
                try {
                    AtomicFile::writeJson($this->cacheFile($id, $date), [
                        'fetched_at' => $now, 'complete' => $complete, 'rows' => $res['rows'],
                    ], 0640);
                } catch (Throwable $e) {
                }
                $chunks[$id][$date] = $res + ['cached' => false, 'fetched_at' => $now];
                continue;
            }
            // 실패: 이전에 받은 같은 날 조각이 있으면 그것으로 보여 주고 실패를 알린다
            $old = AtomicFile::readJson($this->cacheFile($id, $date));
            $chunks[$id][$date] = $old
                ? ['ok' => true, 'rows' => $old['rows'], 'elapsed_ms' => $res['elapsed_ms'], 'cached' => true, 'fetched_at' => $old['fetched_at'], 'stale_error' => $res['error']]
                : $res + ['cached' => false];
        }

        $status = [];
        $rows = [];
        foreach ($instances as $id => $inst) {
            $list = $chunks[$id] ?? [];
            $failed = array_filter($list, static fn($c) => !$c['ok']);
            $stale = array_filter($list, static fn($c) => !empty($c['stale_error']));
            $fetchedAt = array_filter(array_column($list, 'fetched_at'));
            $st = [
                'ok' => count($failed) < count($days),          // 하루라도 받았으면 표시
                'error' => $failed ? reset($failed)['error'] : null,
                'failed_days' => count($failed),
                'days' => count($days),
                'elapsed_ms' => max(array_merge([0], array_column($list, 'elapsed_ms'))),
                'fetched_at' => $fetchedAt ? min($fetchedAt) : null,
                'stale_error' => $stale ? reset($stale)['stale_error'] : null,
            ];
            if (!$st['ok']) $st['failed_days'] = count($days);
            $status[$id] = $st;
            foreach ($list as $c) {
                if ($c['ok']) foreach ($c['rows'] as $r) $rows[] = $r;
            }
        }
        $this->cleanup($now);

        usort($rows, static fn($a, $b) => $a[0] <=> $b[0]);
        return ['period' => $period, 'range' => [$start, $end], 'instances' => $instances, 'status' => $status, 'rows' => $rows,
            'label' => $period === 'custom' ? array_key_first($days) . ' ~ ' . array_key_last($days) : self::PERIODS[$period]];
    }

    private function cacheFile(string $id, string $date): string {
        return $this->cacheDir . '/' . $id . '/' . $date . '.json';
    }

    /** 기간 지정으로 고를 수 있는 날(90일)보다 오래된 날짜 조각 캐시를 지운다 (하루 한 번 정도만 실제로 돈다) */
    private function cleanup(int $now): void {
        $mark = $this->cacheDir . '/.cleanup';
        if (is_file($mark) && $now - (int)@filemtime($mark) < 86400) return;
        $limit = (new DateTimeImmutable('@' . ($now - (self::CUSTOM_MAX_AGE_DAYS + 2) * 86400)))->setTimezone(self::tz())->format('Y-m-d');
        foreach ((array)glob($this->cacheDir . '/inst_*/*.json') as $f) {
            if (basename($f, '.json') < $limit) @unlink($f);
        }
        @touch($mark);
    }

    /** 원격 요청 URL (조회 전용 GET) */
    public static function requestUrl(array $inst, int $start, int $end): string {
        if (NagiosJsonClient::source($inst) === NagiosJsonClient::SOURCE_EXPORT) {
            return NagiosJsonClient::exportBase((string)$inst['base_url']) . '/masternagios-export.php?'
                . http_build_query(['what' => 'notifications', 'start' => $start, 'end' => $end]);
        }
        return rtrim((string)$inst['base_url'], '/') . '/archivejson.cgi?'
            . http_build_query(['query' => 'notificationlist', 'starttime' => $start, 'endtime' => $end]);
    }

    /**
     * 날짜 조각 요청들을 병렬로 보낸다. 서버당 PER_INSTANCE_CONCURRENCY건, 전체 TOTAL_CONCURRENCY건까지.
     * 한 서버가 연결부터 안 되면 그 서버의 남은 조각은 보내지 않는다.
     * @return list<array{0:string,1:string,2:bool,3:array}>
     */
    private function fetchChunks(array $instances, array $jobs, ?array &$dead = []): array {
        $dead = [];
        if (!$jobs) return [];
        $box = new SecretBox();
        $timeout = (int)(AppConfig::get('alarm_stats_timeout') ?: 90);
        $connect = (int)AppConfig::get('connect_timeout');
        $passwords = [];
        $out = [];
        $queue = [];
        foreach ($jobs as $job) {
            $id = $job[0];
            if (!array_key_exists($id, $passwords)) {
                try {
                    $passwords[$id] = $box->decrypt((string)($instances[$id]['password_enc'] ?? ''));
                } catch (Throwable $e) {
                    $passwords[$id] = null;
                }
            }
            if ($passwords[$id] === null) {
                $out[] = [$id, $job[1], $job[4], ['ok' => false, 'error' => '비밀번호를 복호화하지 못했습니다.', 'rows' => [], 'elapsed_ms' => 0, 'truncated' => false]];
                continue;
            }
            // 최근 날짜부터 받는다 (오늘이 가장 궁금하다)
            array_unshift($queue, $job);
        }

        $mh = curl_multi_init();
        $active = [];      // (int)handle => [job, ch]
        $perInst = [];
        $start = function () use (&$queue, &$active, &$perInst, &$dead, &$out, $mh, $instances, $passwords, $timeout, $connect) {
            foreach ($queue as $k => $job) {
                if (count($active) >= self::TOTAL_CONCURRENCY) return;
                [$id, $date, $s, $e, $complete] = $job;
                if (isset($dead[$id])) {
                    $out[] = [$id, $date, $complete, ['ok' => false, 'error' => $dead[$id], 'rows' => [], 'elapsed_ms' => 0, 'truncated' => false]];
                    unset($queue[$k]);
                    continue;
                }
                if (($perInst[$id] ?? 0) >= self::PER_INSTANCE_CONCURRENCY) continue;
                $inst = $instances[$id];
                $ch = curl_init(self::requestUrl($inst, $s, $e));
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_USERPWD => $inst['username'] . ':' . $passwords[$id],
                    CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
                    CURLOPT_TIMEOUT => $timeout,
                    CURLOPT_CONNECTTIMEOUT => $connect,
                    CURLOPT_SSL_VERIFYPEER => !empty($inst['verify_tls']),
                    CURLOPT_SSL_VERIFYHOST => !empty($inst['verify_tls']) ? 2 : 0,
                    CURLOPT_ENCODING => '',
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                    CURLOPT_HTTPHEADER => ['Accept: application/json'],
                ]);
                curl_multi_add_handle($mh, $ch);
                $active[(int)$ch] = [$job, $ch];
                $perInst[$id] = ($perInst[$id] ?? 0) + 1;
                unset($queue[$k]);
            }
        };

        $start();
        while ($active) {
            curl_multi_exec($mh, $running);
            while ($info = curl_multi_info_read($mh)) {
                $ch = $info['handle'];
                [[$id, $date, , , $complete]] = $active[(int)$ch];
                $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                $err = $info['result'] !== CURLE_OK ? (curl_error($ch) ?: curl_strerror($info['result'])) : '';
                $res = self::interpret($id, $instances[$id], $code, (string)curl_multi_getcontent($ch), $err)
                    + ['elapsed_ms' => (int)(curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000)];
                if ($code === 0 && in_array($info['result'], [CURLE_COULDNT_CONNECT, CURLE_OPERATION_TIMEDOUT, CURLE_COULDNT_RESOLVE_HOST], true)
                    && (int)curl_getinfo($ch, CURLINFO_CONNECT_TIME) === 0) {
                    $dead[$id] = $res['error'];
                }
                if (in_array($code, [401, 403, 404], true) || !empty($res['outdated'])) $dead[$id] = $res['error'];
                $out[] = [$id, $date, $complete, $res];
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
                unset($active[(int)$ch]);
                $perInst[$id]--;
                $start();
            }
            if ($active) curl_multi_select($mh, 1.0);
        }
        curl_multi_close($mh);
        return $out;
    }

    public static function interpret(string $id, array $inst, int $code, string $body, string $curlErr): array {
        $fail = static fn(string $m) => ['ok' => false, 'error' => $m, 'rows' => [], 'truncated' => false];
        $export = NagiosJsonClient::source($inst) === NagiosJsonClient::SOURCE_EXPORT;
        if ($code === 0) return $fail('연결 실패: ' . $curlErr);
        $j = json_decode($body, true);
        if ($code === 401) return $fail('인증 실패 (HTTP 401)');
        if ($code === 404) {
            return $fail($export ? '내보내기 스크립트가 없습니다 (HTTP 404)' : 'archivejson.cgi가 없습니다 (HTTP 404)');
        }
        if ($export && $code === 400 && is_array($j) && str_contains((string)($j['message'] ?? ''), 'what은')) {
            return $fail('내보내기 스크립트가 예전 버전입니다. v3 이상으로 바꿔 주세요.') + ['outdated' => true];
        }
        if ($code !== 200) return $fail("HTTP {$code}" . (is_array($j) && !empty($j['message']) ? ': ' . $j['message'] : ''));
        if (!is_array($j) || !is_array($j['data']['notificationlist'] ?? null)) {
            return $fail('알림 기록 응답 형식이 올바르지 않습니다.');
        }
        return ['ok' => true, 'error' => null, 'rows' => self::normalize($id, $j['data']['notificationlist']),
            'truncated' => !empty($j['result']['truncated'])];
    }

    /**
     * archivejson 행 → [ts, inst, host, svc, kind, output]
     * 같은 알림이 담당자 수만큼 기록되므로 (시각, 대상, 종류)가 같으면 1건으로 센다.
     */
    public static function normalize(string $id, array $list): array {
        $rows = [];
        $seen = [];
        foreach ($list as $n) {
            if (!is_array($n)) continue;
            $type = (int)($n['notification_type'] ?? 0);
            $isSvc = (int)($n['object_type'] ?? 0) === 2;
            $host = (string)($isSvc ? ($n['host_name'] ?? '') : ($n['name'] ?? $n['host_name'] ?? ''));
            $svc = $isSvc ? (string)($n['description'] ?? '') : '';
            if ($host === '') continue;
            $kind = self::PROBLEM[$type] ?? (isset(self::RECOVERY[$type]) ? 'recovery' : 'other');
            $ts = intdiv((int)($n['timestamp'] ?? 0), 1000);
            $key = $ts . "\0" . $host . "\0" . $svc . "\0" . $type;
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $msg = (string)($n['message'] ?? '');
            $msg = preg_replace('/^\[[^\]]{0,40}\]\s*/', '', $msg) ?? $msg;
            $rows[] = [$ts, $id, $host, $svc, $kind, mb_substr($msg, 0, 300)];
        }
        return $rows;
    }

    /**
     * 화면용 집계.
     * $hosts: MultiInstanceParser 결과의 hosts (현재 상태·호스트그룹을 붙이는 데 쓴다)
     */
    public static function summarize(array $loaded, array $hosts, int $top): array {
        $top = max(5, min(100, $top));
        $tz = new DateTimeZone(date_default_timezone_get());
        [$start, $end] = $loaded['range'];

        $perInst = [];
        foreach ($loaded['instances'] as $id => $inst) {
            $perInst[$id] = ['instance_id' => $id, 'name' => $inst['name'], 'alarms' => 0, 'incidents' => 0, 'recoveries' => 0, 'others' => 0,
                'hosts' => 0, 'services' => 0, 'source' => NagiosJsonClient::source($inst)] + ($loaded['status'][$id] ?? []);
        }
        // 날짜 목록 (KST)
        $days = [];
        for ($t = $start; $t <= $end; $t += 86400) {
            $days[(new DateTimeImmutable('@' . $t))->setTimezone($tz)->format('Y-m-d')] = [];
        }
        $days[(new DateTimeImmutable('@' . $end))->setTimezone($tz)->format('Y-m-d')] ??= [];
        $hourly = array_fill(0, 24, 0);

        $svcAgg = [];
        $hostAgg = [];
        $kinds = ['down' => 0, 'unreachable' => 0, 'critical' => 0, 'warning' => 0, 'unknown' => 0];

        // 1) 실제로 나간 알림을 센다 (순위·그래프 기준).
        //    담당자별로 1~2초 차이를 두고 같은 알림이 찍힌 것만 한 번으로 본다.
        //    함께, 복구 알림이 올 때까지 이어진 알림을 장애 1건으로 묶어 참고용 장애 건수·지속 시간을 만든다.
        $rows = $loaded['rows'];
        usort($rows, static fn($a, $b) => $a[0] <=> $b[0]);
        $episodes = [];
        $open = [];
        $lastSent = [];
        foreach ($rows as [$ts, $id, $host, $svc, $kind, $msg]) {
            if (!isset($perInst[$id])) continue;
            $k = $id . "\0" . $host . "\0" . $svc;
            if ($kind === 'recovery') {
                $perInst[$id]['recoveries']++;
                if (isset($open[$k])) { $episodes[$open[$k]]['end'] = $ts; unset($open[$k]); }
                continue;
            }
            if ($kind === 'other') { $perInst[$id]['others']++; continue; }
            if (isset($lastSent[$k]) && $lastSent[$k][1] === $kind && $ts - $lastSent[$k][0] <= self::DUP_WINDOW) continue;
            $lastSent[$k] = [$ts, $kind];

            $perInst[$id]['alarms']++;
            $kinds[$kind]++;
            $dt = (new DateTimeImmutable('@' . $ts))->setTimezone($tz);
            $day = $dt->format('Y-m-d');
            $days[$day][$id] = ($days[$day][$id] ?? 0) + 1;
            $hourly[(int)$dt->format('G')]++;

            if (!isset($open[$k])) {
                $open[$k] = count($episodes);
                $episodes[] = ['id' => $id, 'host' => $host, 'svc' => $svc, 'start' => $ts, 'end' => null, 'kinds' => [], 'last_ts' => $ts, 'last_output' => $msg];
            }
            $e = &$episodes[$open[$k]];
            $e['kinds'][$kind] = ($e['kinds'][$kind] ?? 0) + 1;
            $e['last_ts'] = $ts;
            $e['last_output'] = $msg;
            unset($e);
        }

        // 복구 알림이 안 나간 채 이미 정상으로 돌아온 장애(알림 설정·flapping 등)는
        // 조회 범위가 지금까지일 때만 현재 상태로 판단해 마지막 알림 시각에 끝난 것으로 본다.
        if ($end >= time() - 900) {
            foreach ($episodes as &$e) {
                if ($e['end'] !== null) continue;
                $h = $hosts[MultiInstanceParser::key($e['id'], $e['host'])] ?? null;
                if ($h === null) continue;
                $state = $h['state'] ?? null;
                if ($e['svc'] !== '') {
                    $state = null;
                    foreach ($h['services'] ?? [] as $hs) {
                        if (($hs['service_description'] ?? '') === $e['svc']) { $state = $hs['state'] ?? null; break; }
                    }
                }
                if ($state === 'OK' || $state === 'UP') $e['end'] = $e['last_ts'];
            }
            unset($e);
        }

        // 2) 호스트·서비스별로 모은다. total = 알림 수, incidents = 장애 건수(참고)
        foreach ($episodes as $e) {
            ['id' => $id, 'host' => $host, 'svc' => $svc, 'start' => $ts] = $e;
            $n = array_sum($e['kinds']);
            $ongoing = $e['end'] === null;
            $dur = max(0, ($e['end'] ?? $end) - $ts);
            $perInst[$id]['incidents']++;

            $hKey = MultiInstanceParser::key($id, $host);
            $h = &$hostAgg[$hKey];
            $h ??= ['instance_id' => $id, 'host' => $host, 'total' => 0, 'incidents' => 0, 'host_alarms' => 0, 'service_alarms' => 0, 'services' => [],
                'duration' => 0, 'last_ts' => 0];
            $h['total'] += $n;
            $h['incidents']++;
            $h['duration'] += $dur;
            $h['last_ts'] = max($h['last_ts'], $e['last_ts']);
            if ($svc === '') {
                $h['host_alarms'] += $n;
                $h['last_output'] = $e['last_output'];
            } else {
                $h['service_alarms'] += $n;
                $h['services'][$svc] = ($h['services'][$svc] ?? 0) + $n;
                $sKey = $hKey . MultiInstanceParser::SEP . $svc;
                $s = &$svcAgg[$sKey];
                $s ??= ['instance_id' => $id, 'host' => $host, 'service' => $svc, 'total' => 0, 'incidents' => 0,
                    'critical' => 0, 'warning' => 0, 'unknown' => 0, 'duration' => 0, 'ongoing' => false,
                    'first_ts' => $ts, 'last_ts' => 0, 'last_output' => ''];
                $s['total'] += $n;
                $s['incidents']++;
                foreach ($e['kinds'] as $kk => $kn) $s[$kk] = ($s[$kk] ?? 0) + $kn;
                $s['duration'] += $dur;
                $s['ongoing'] = $s['ongoing'] || $ongoing;
                if ($e['last_ts'] >= $s['last_ts']) { $s['last_ts'] = $e['last_ts']; $s['last_output'] = $e['last_output']; }
                unset($s);
            }
            unset($h);
        }

        $rank = static function (array $agg) use ($top) {
            uasort($agg, static fn($a, $b) => [$b['total'], $b['last_ts']] <=> [$a['total'], $a['last_ts']]);
            return array_slice($agg, 0, $top, true);
        };
        $topSvc = [];
        foreach ($rank($svcAgg) as $key => $s) {
            $hKey = MultiInstanceParser::key($s['instance_id'], $s['host']);
            $h = $hosts[$hKey] ?? null;
            $cur = null;
            foreach ($h['services'] ?? [] as $hs) {
                if ($hs['service_description'] === $s['service']) { $cur = $hs; break; }
            }
            $topSvc[] = $s + ['target_key' => $key, 'host_target_key' => $hKey,
                'hostgroups' => $h['hostgroups'] ?? [], 'hostgroup_keys' => $h['hostgroup_keys'] ?? [],
                'current_state' => $cur['state'] ?? null, 'alarm_state' => $cur['alarm_state'] ?? null,
                'exists' => $cur !== null];
        }
        $topHosts = [];
        foreach ($rank($hostAgg) as $key => $hh) {
            $h = $hosts[$key] ?? null;
            arsort($hh['services']);
            $hh['top_services'] = array_slice($hh['services'], 0, 3, true);
            $hh['service_count'] = count($hh['services']);
            unset($hh['services']);
            $topHosts[] = $hh + ['target_key' => $key, 'address' => $h['address'] ?? '',
                'hostgroups' => $h['hostgroups'] ?? [], 'hostgroup_keys' => $h['hostgroup_keys'] ?? [],
                'current_state' => $h['state'] ?? null, 'exists' => $h !== null];
        }
        foreach ($hostAgg as $hh) {
            $perInst[$hh['instance_id']]['hosts']++;
            $perInst[$hh['instance_id']]['services'] += count($hh['services']);
        }
        usort($perInst, static fn($a, $b) => $b['alarms'] <=> $a['alarms'] ?: strcmp($a['name'], $b['name']));

        $daily = [];
        foreach ($days as $day => $byInst) $daily[] = ['date' => $day, 'total' => array_sum($byInst), 'by_instance' => $byInst];

        return [
            'period' => $loaded['period'],
            'period_label' => $loaded['label'] ?? self::PERIODS[$loaded['period']],
            'range' => [$start, $end],
            'totals' => [
                'alarms' => array_sum(array_column($perInst, 'alarms')),
                'incidents' => array_sum(array_column($perInst, 'incidents')),
                'recoveries' => array_sum(array_column($perInst, 'recoveries')),
                'hosts' => count($hostAgg),
                'services' => count($svcAgg),
                'kinds' => $kinds,
            ],
            'instances' => $perInst,
            'daily' => $daily,
            'hourly' => $hourly,
            'top_services' => $topSvc,
            'top_hosts' => $topHosts,
            'top' => $top,
        ];
    }
}
