<?php
/**
 * 이벤트 로그: 원격 Nagios들의 showlog.cgi(Nagios 3·4 공통 CGI)에서 nagios.log를 그때그때 받아 합친다.
 *
 * - 마스터에 로그를 쌓지 않는다. 같은 화면을 넘겨 볼 때 다시 받지 않도록 짧게만 캐시한다
 *   (서버·날짜 조각별: 오늘 60초, 지난 날짜 30분, 하루 지난 캐시 파일은 지움).
 * - showlog.cgi?archive=N 은 N번째 이전 로그 파일(일 단위 회전 기준 N일 전)이다.
 *   회전 주기가 다를 수 있으므로 받은 줄의 날짜로 다시 거른다.
 * - 로그 회전 때 찍히는 CURRENT HOST/SERVICE STATE(현재 상태 목록)는 받자마자 버린다.
 */
class RemoteLog {
    private const TODAY_TTL = 60;
    private const PAST_TTL = 1800;
    private const TOTAL_CONCURRENCY = 8;
    private const PER_INSTANCE_CONCURRENCY = 2;
    /** 연결·인증에 실패한 서버는 이 시간 동안 다시 묻지 않는다 (쪽을 넘길 때마다 연결 대기를 하지 않게) */
    private const FAIL_TTL = 120;

    /** 종류 (viewnagios 이벤트 로그와 같은 이름) */
    public const TYPES = ['SERVICE_ALERT', 'HOST_ALERT', 'NOTIFICATION', 'DOWNTIME_ALERT', 'FLAPPING', 'EXTERNAL_COMMAND', 'INFO'];

    private string $cacheDir;

    public function __construct(?string $dataDir = null) {
        $this->cacheDir = ($dataDir ?? AppConfig::dataDir()) . '/cache/nagios-log';
    }

    private static function tz(): DateTimeZone {
        return new DateTimeZone(date_default_timezone_get());
    }

    /**
     * 조회 기간 [시작, 끝] (viewnagios와 같은 규칙: 최근 24시간 / 최근 7일 / 기간 지정은 최근 90일 안에서 최대 31일)
     * @throws InvalidArgumentException
     */
    public static function range(string $period, string $from, string $to, int $now): array {
        if ($period === '24h') return [$now - 86400, $now];
        if ($period === '7d') return [$now - 7 * 86400, $now];
        if ($period === 'custom') return AlarmStats::range('custom', $now, $from, $to);
        throw new InvalidArgumentException('조회 기간을 확인하세요.');
    }

    /** 기간에 걸친 날짜(Y-m-d)와 archive 번호 (오늘 = 0) */
    public static function datesBetween(int $start, int $end, int $now): array {
        $tz = self::tz();
        $today = (new DateTimeImmutable('@' . $now))->setTimezone($tz)->setTime(0, 0);
        $d = (new DateTimeImmutable('@' . $start))->setTimezone($tz)->setTime(0, 0);
        $last = (new DateTimeImmutable('@' . min($end, $now)))->setTimezone($tz)->setTime(0, 0);
        $out = [];
        for (; $d <= $last; $d = $d->modify('+1 day')) {
            $out[$d->format('Y-m-d')] = (int)round(($today->getTimestamp() - $d->getTimestamp()) / 86400);
        }
        return $out;
    }

    /**
     * 여러 서버의 기간 로그를 합친다.
     * @param array<string,array> $instances instance_id => 등록 정보
     * @return array{entries:array, warnings:array, fetched_at:int, fetched:int, cached:int}
     */
    public function load(array $instances, int $start, int $end, bool $force = false): array {
        $now = time();
        $this->cleanup($now);
        $dates = self::datesBetween($start, $end, $now);
        $chunks = [];   // [id, date] => entries
        $jobs = [];
        $cachedN = 0;
        $warnings = [];
        foreach ($instances as $id => $inst) {
            $fail = AtomicFile::readJson($this->failFile($id));
            if (!$force && $fail && $now - (int)($fail['at'] ?? 0) < self::FAIL_TTL) {
                $warnings[$id] = ($inst['name'] ?? $id) . ': ' . ($fail['error'] ?? '읽기 실패');
                continue;
            }
            foreach ($dates as $date => $archive) {
                $file = $this->cacheFile($id, $date);
                $ttl = $archive === 0 ? self::TODAY_TTL : self::PAST_TTL;
                if (!$force && is_file($file) && $now - (int)@filemtime($file) < $ttl) {
                    $c = AtomicFile::readJson($file);
                    if (is_array($c['entries'] ?? null)) { $chunks[] = [$id, $c['entries']]; $cachedN++; continue; }
                }
                $jobs[] = [$id, $date, $archive];
            }
        }

        foreach ($this->fetch($instances, $jobs) as [$id, $date, $res]) {
            if (!$res['ok']) {
                $warnings[$id] = ($instances[$id]['name'] ?? $id) . ': ' . $res['error'];
                if (!empty($res['dead'])) {
                    AtomicFile::ensureDir(dirname($this->failFile($id)));
                    AtomicFile::writeJson($this->failFile($id), ['at' => $now, 'error' => $res['error']]);
                }
                continue;
            }
            $entries = self::parse($res['body'], $date);
            $file = $this->cacheFile($id, $date);
            AtomicFile::ensureDir(dirname($file));
            AtomicFile::writeJson($file, ['fetched_at' => $now, 'entries' => $entries]);
            $chunks[] = [$id, $entries];
        }

        $all = [];
        foreach ($chunks as [$id, $entries]) {
            foreach ($entries as $e) {
                if ($e['ts'] < $start || $e['ts'] > $end) continue;
                $e['instance_id'] = $id;
                $all[] = $e;
            }
        }
        usort($all, static fn($a, $b) => $b['ts'] <=> $a['ts'] ?: strcmp($a['instance_id'], $b['instance_id']));
        return ['entries' => $all, 'warnings' => array_values($warnings), 'fetched_at' => $now, 'fetched' => count($jobs), 'cached' => $cachedN];
    }

    private function failFile(string $id): string {
        return $this->cacheDir . '/' . $id . '/fail.json';
    }

    private function cacheFile(string $id, string $date): string {
        return $this->cacheDir . '/' . $id . '/' . $date . '.json';
    }

    /**
     * showlog.cgi 병렬 조회. 연결이 안 되는 서버는 나머지 날짜를 건너뛴다.
     * @return list<array{0:string,1:string,2:array}> [id, date, {ok, error, body}]
     */
    private function fetch(array $instances, array $jobs): array {
        if (!$jobs) return [];
        $out = [];
        $passwords = [];
        $box = new SecretBox();
        foreach ($jobs as $k => [$id]) {
            if (array_key_exists($id, $passwords)) continue;
            try {
                $passwords[$id] = $box->decrypt((string)($instances[$id]['password_enc'] ?? ''));
            } catch (Throwable $e) {
                $passwords[$id] = null;
            }
        }
        $queue = [];
        foreach ($jobs as $job) {
            if ($passwords[$job[0]] === null) $out[] = [$job[0], $job[1], ['ok' => false, 'error' => '비밀번호를 복호화하지 못했습니다.', 'body' => '']];
            else $queue[] = $job;
        }

        $timeout = (int)(AppConfig::get('collect_timeout') ?: 30);
        $connect = (int)AppConfig::get('connect_timeout');
        $mh = curl_multi_init();
        $active = [];
        $perInst = [];
        $dead = [];
        $start = function () use (&$queue, &$active, &$perInst, &$dead, &$out, $mh, $instances, $passwords, $timeout, $connect) {
            foreach ($queue as $k => [$id, $date, $archive]) {
                if (count($active) >= self::TOTAL_CONCURRENCY) return;
                if (isset($dead[$id])) {
                    $out[] = [$id, $date, ['ok' => false, 'error' => $dead[$id], 'body' => '']];
                    unset($queue[$k]);
                    continue;
                }
                if (($perInst[$id] ?? 0) >= self::PER_INSTANCE_CONCURRENCY) continue;
                $inst = $instances[$id];
                // showlog.cgi는 등록한 cgi-bin 주소 아래에 있다 (내보내기 스크립트 방식 서버도 같다)
                $ch = curl_init(rtrim((string)$inst['base_url'], '/') . '/showlog.cgi?' . http_build_query(['archive' => $archive]));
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
                    CURLOPT_USERAGENT => 'masternagios-log/1.0',
                ]);
                curl_multi_add_handle($mh, $ch);
                $active[(int)$ch] = [$id, $date, $ch];
                $perInst[$id] = ($perInst[$id] ?? 0) + 1;
                unset($queue[$k]);
            }
        };
        $start();
        while ($active) {
            curl_multi_exec($mh, $running);
            while ($info = curl_multi_info_read($mh)) {
                $ch = $info['handle'];
                [$id, $date] = $active[(int)$ch];
                $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $err = $info['result'] !== CURLE_OK ? curl_error($ch) : '';
                if ($err !== '') {
                    $dead[$id] = '연결 실패: ' . $err;
                    $out[] = [$id, $date, ['ok' => false, 'error' => $dead[$id], 'body' => '', 'dead' => true]];
                } elseif ($code !== 200) {
                    $msg = $code === 401 ? '인증 실패 (HTTP 401)' : "HTTP $code";
                    if ($code === 401 || $code === 403) $dead[$id] = $msg;
                    $out[] = [$id, $date, ['ok' => false, 'error' => $msg, 'body' => '', 'dead' => isset($dead[$id])]];
                } else {
                    $out[] = [$id, $date, ['ok' => true, 'error' => null, 'body' => (string)curl_multi_getcontent($ch)]];
                }
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
                unset($active[(int)$ch]);
                $perInst[$id]--;
                $start();
            }
            if ($active) curl_multi_select($mh, 0.2);
        }
        curl_multi_close($mh);
        return $out;
    }

    /**
     * showlog.cgi HTML → 로그 항목. $date(Y-m-d)인 줄만 남긴다.
     * 날짜 표기는 nagios.cfg date_format(us·euro·iso8601·strict-iso8601)에 따라 다르다.
     */
    public static function parse(string $html, string $date): array {
        $out = [];
        $tz = self::tz();
        // 한 줄 = "<img ...>[날짜] 내용<br clear='all'>"
        if (!preg_match_all('/\[(\d{2}[-\/]\d{2}[-\/]\d{4}|\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})\]\s*(.*?)<br/s', $html, $m, PREG_SET_ORDER)) {
            return [];
        }
        $euro = str_contains($html, 'date_format=euro'); // 거의 없음: 기본은 us(MM-DD-YYYY)
        foreach ($m as [, $d, $t, $msg]) {
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $x)) $ymd = "$x[1]-$x[2]-$x[3]";
            else {
                [$a, $b, $y] = preg_split('/[-\/]/', $d);
                $ymd = $euro ? "$y-$b-$a" : "$y-$a-$b";
            }
            if ($ymd !== $date) continue;
            $line = html_entity_decode(trim(strip_tags($msg)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (str_starts_with($line, 'CURRENT HOST STATE:') || str_starts_with($line, 'CURRENT SERVICE STATE:')) continue;
            $out[] = self::classify((new DateTimeImmutable("$ymd $t", $tz))->getTimestamp(), $line);
        }
        usort($out, static fn($a, $b) => $a['ts'] <=> $b['ts']);
        return $out;
    }

    /** 로그 한 줄 → 항목 */
    public static function classify(int $ts, string $line): array {
        $e = ['ts' => $ts, 'type' => 'INFO', 'host' => '', 'service' => '', 'state' => '', 'state_type' => '', 'contact' => '', 'message' => $line];
        $pos = strpos($line, ': ');
        $head = $pos === false ? $line : substr($line, 0, $pos);
        $p = $pos === false ? [] : explode(';', substr($line, $pos + 2));
        switch ($head) {
            case 'SERVICE ALERT':
                return ['type' => 'SERVICE_ALERT', 'host' => $p[0] ?? '', 'service' => $p[1] ?? '', 'state' => $p[2] ?? '', 'state_type' => $p[3] ?? '', 'message' => implode(';', array_slice($p, 5))] + $e;
            case 'HOST ALERT':
                return ['type' => 'HOST_ALERT', 'host' => $p[0] ?? '', 'state' => $p[1] ?? '', 'state_type' => $p[2] ?? '', 'message' => implode(';', array_slice($p, 4))] + $e;
            case 'SERVICE NOTIFICATION':
                return ['type' => 'NOTIFICATION', 'contact' => $p[0] ?? '', 'host' => $p[1] ?? '', 'service' => $p[2] ?? '', 'state' => $p[3] ?? '', 'message' => implode(';', array_slice($p, 5))] + $e;
            case 'HOST NOTIFICATION':
                return ['type' => 'NOTIFICATION', 'contact' => $p[0] ?? '', 'host' => $p[1] ?? '', 'state' => $p[2] ?? '', 'message' => implode(';', array_slice($p, 4))] + $e;
            case 'SERVICE DOWNTIME ALERT':
                return ['type' => 'DOWNTIME_ALERT', 'host' => $p[0] ?? '', 'service' => $p[1] ?? '', 'state' => $p[2] ?? '', 'message' => trim(implode(';', array_slice($p, 3)))] + $e;
            case 'HOST DOWNTIME ALERT':
                return ['type' => 'DOWNTIME_ALERT', 'host' => $p[0] ?? '', 'state' => $p[1] ?? '', 'message' => trim(implode(';', array_slice($p, 2)))] + $e;
            case 'SERVICE FLAPPING ALERT':
                return ['type' => 'FLAPPING', 'host' => $p[0] ?? '', 'service' => $p[1] ?? '', 'state' => $p[2] ?? '', 'message' => trim(implode(';', array_slice($p, 3)))] + $e;
            case 'HOST FLAPPING ALERT':
                return ['type' => 'FLAPPING', 'host' => $p[0] ?? '', 'state' => $p[1] ?? '', 'message' => trim(implode(';', array_slice($p, 2)))] + $e;
            case 'EXTERNAL COMMAND':
                // EXTERNAL COMMAND: SCHEDULE_SVC_DOWNTIME;host;svc;...
                $cmd = $p[0] ?? '';
                $svcCmd = preg_match('/_SVC_|SERVICE/', $cmd) && !str_contains($cmd, 'HOST_SVC');
                return ['type' => 'EXTERNAL_COMMAND', 'state' => $cmd, 'host' => $p[1] ?? '', 'service' => $svcCmd ? ($p[2] ?? '') : '', 'message' => substr($line, $pos + 2)] + $e;
        }
        return $e;
    }

    /**
     * 화면용 거르기·쪽 나누기 (entries는 최신 것부터 정렬돼 있다).
     * 다운타임에는 다운타임 시작·끝 기록과 함께 다운타임을 걸고 푼 외부 명령도 넣는다.
     * @return array{items:array, total:int, page:int, total_pages:int}
     */
    public static function query(array $entries, string $type, string $search, int $page, int $limit): array {
        $q = mb_strtolower(trim($search));
        $rows = array_values(array_filter($entries, static function ($e) use ($type, $q) {
            if ($type !== 'all') {
                $isDowntimeCmd = $e['type'] === 'EXTERNAL_COMMAND' && str_contains($e['state'], 'DOWNTIME');
                if (!($e['type'] === $type || ($type === 'DOWNTIME_ALERT' && $isDowntimeCmd))) return false;
            }
            if ($q === '') return true;
            return str_contains(mb_strtolower($e['host'] . ' ' . $e['service'] . ' ' . $e['state'] . ' ' . $e['contact'] . ' ' . $e['message']), $q);
        }));
        $total = count($rows);
        $pages = max(1, (int)ceil($total / $limit));
        $page = min(max(1, $page), $pages);
        return ['items' => array_slice($rows, ($page - 1) * $limit, $limit), 'total' => $total, 'page' => $page, 'total_pages' => $pages];
    }

    /** 하루 넘은 캐시는 지운다 (로그를 마스터에 쌓지 않는다) */
    private function cleanup(int $now): void {
        $mark = $this->cacheDir . '/.cleanup';
        if (is_file($mark) && $now - (int)@filemtime($mark) < 3600) return;
        foreach ((array)glob($this->cacheDir . '/*/*.json') as $f) {
            if ($now - (int)@filemtime($f) > 86400) @unlink($f);
        }
        AtomicFile::ensureDir($this->cacheDir);
        @touch($mark);
    }
}
