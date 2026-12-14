<?php

/**
 * 원격 Nagios Core의 cmd.cgi로 명령을 보낸다.
 *
 * viewnagios는 로컬 nagios.cmd 파이프에 외부 명령을 썼지만, masternagios는 각 원격 서버의
 * cmd.cgi에 HTTP POST(cmd_mod=2)로 보낸다. 수집과 같은 base URL·계정·TLS 설정을 쓴다.
 *
 * cmd_typ 번호와 폼 필드는 Nagios Core 4.4.5 실서버의 cmd.cgi 폼(GET, 실행 안 함)에서 확인했다.
 *
 * 주의할 점 (실서버에서 확인)
 * - start_time/end_time 문자열은 원격 nagios.cfg의 date_format과 원격 서버 시간대로 해석된다.
 *   그래서 보내기 전에 cmd.cgi?cmd_typ=55 폼을 한 번 받아 기본 시작 시각 값으로 형식과 시차를 알아낸다.
 * - cgi.cfg의 lock_author_names=1(기본)이면 작성자(com_author)는 원격 계정의 연락처 이름으로 고정된다.
 *   누가 했는지 남기도록 com_data 앞에 "[masternagios 사용자]"를 붙인다.
 * - 명령 권한이 있는 계정이어야 한다 (authorized_for_all_host_commands, authorized_for_all_service_commands).
 *   authorized_for_read_only 계정은 거부된다.
 */
class RemoteCommand {
    /** cmd.cgi cmd_typ 번호 */
    public const CMD = [
        'ADD_HOST_COMMENT' => 1, 'DEL_HOST_COMMENT' => 2, 'ADD_SVC_COMMENT' => 3, 'DEL_SVC_COMMENT' => 4,
        'ENABLE_SVC_CHECK' => 5, 'DISABLE_SVC_CHECK' => 6, 'SCHEDULE_SVC_CHECK' => 7,
        'ENABLE_HOST_SVC_CHECKS' => 15, 'DISABLE_HOST_SVC_CHECKS' => 16, 'SCHEDULE_HOST_SVC_CHECKS' => 17,
        'ENABLE_SVC_NOTIFICATIONS' => 22, 'DISABLE_SVC_NOTIFICATIONS' => 23,
        'ENABLE_HOST_NOTIFICATIONS' => 24, 'DISABLE_HOST_NOTIFICATIONS' => 25,
        'ENABLE_HOST_SVC_NOTIFICATIONS' => 28, 'DISABLE_HOST_SVC_NOTIFICATIONS' => 29,
        'ACKNOWLEDGE_HOST_PROBLEM' => 33, 'ACKNOWLEDGE_SVC_PROBLEM' => 34,
        'ENABLE_HOST_CHECK' => 47, 'DISABLE_HOST_CHECK' => 48,
        'REMOVE_HOST_ACKNOWLEDGEMENT' => 51, 'REMOVE_SVC_ACKNOWLEDGEMENT' => 52,
        'SCHEDULE_HOST_DOWNTIME' => 55, 'SCHEDULE_SVC_DOWNTIME' => 56,
        'DEL_HOST_DOWNTIME' => 78, 'DEL_SVC_DOWNTIME' => 79,
        'SCHEDULE_HOST_SVC_DOWNTIME' => 86, 'SCHEDULE_HOST_CHECK' => 96,
        'SEND_CUSTOM_HOST_NOTIFICATION' => 159, 'SEND_CUSTOM_SVC_NOTIFICATION' => 160,
    ];

    public const ACTION_LABELS = [
        'disable_notifications' => '알람 비활성화',
        'enable_notifications' => '알람 활성화',
        'schedule_downtime' => '다운타임 예약',
        'recheck' => '즉시 재점검',
        'disable_check' => '점검 비활성화',
        'enable_check' => '점검 활성화',
        'acknowledge_problem' => '장애 확인(ACK)',
        'remove_acknowledgement' => '장애 확인(ACK) 해제',
        'add_comment' => '메모 남기기',
        'custom_notification' => '사용자 지정 알림',
        'delete_downtime' => '다운타임 해제',
        'delete_comment' => '메모 삭제',
    ];

    /** date_format별 PHP date() 형식 */
    private const DATE_FORMATS = [
        'us' => 'm-d-Y H:i:s',
        'euro' => 'd-m-Y H:i:s',
        'iso8601' => 'Y-m-d H:i:s',
        'strict-iso8601' => 'Y-m-d\TH:i:s',
    ];

    private const CONCURRENCY = 6;

    private InstanceRepository $repo;
    private ?SecretBox $box = null;
    /** 테스트에서 현재 시각을 고정할 때 */
    private $clock;

    public function __construct(?InstanceRepository $repo = null, ?callable $clock = null) {
        $this->repo = $repo ?? new InstanceRepository();
        $this->clock = $clock ?? static fn(): int => time();
    }

    private function now(): int {
        return ($this->clock)();
    }

    /** 명령 문자열에 넣을 수 없는 문자(제어 문자). 세미콜론은 Nagios 외부 명령 구분자라 메시지에서 막는다. */
    public static function invalidText(string $value): bool {
        return trim($value) === '' || (bool)preg_match('/[;\x00-\x1f\x7f]/u', $value);
    }

    private static function clean(string $value): string {
        return trim((string)preg_replace('/[;\x00-\x1f\x7f]/u', ' ', $value));
    }

    /**
     * 체크박스로 고른 대상에 대한 명령 목록을 만든다.
     *
     * @param array $targets [['instance_id','type'=>'host'|'service','host_name','service_description'], ...]
     * @return array{success:bool, message?:string, jobs?:array}
     *   jobs: [['instance_id','cmd'=>이름,'fields'=>[...],'target'=>표시 이름, 'time'=>bool], ...]
     */
    public function planTargets(string $action, array $targets, array $params, string $user): array {
        if (!isset(self::ACTION_LABELS[$action]) || in_array($action, ['delete_downtime', 'delete_comment'], true)) {
            return ['success' => false, 'message' => '지원하지 않는 작업입니다: ' . $action];
        }
        if (!$targets) {
            return ['success' => false, 'message' => '호스트 또는 서비스를 선택해 주세요.'];
        }

        $message = '';
        if (in_array($action, ['add_comment', 'custom_notification', 'acknowledge_problem', 'schedule_downtime'], true)) {
            $message = (string)($params['comment'] ?? '');
            if (in_array($action, ['add_comment', 'custom_notification'], true)) {
                if (self::invalidText($message)) {
                    return ['success' => false, 'message' => '메시지를 확인해 주세요. 세미콜론과 줄바꿈은 사용할 수 없습니다.'];
                }
                if (mb_strlen($message) > 300) {
                    return ['success' => false, 'message' => '메시지는 300자까지 입력할 수 있습니다.'];
                }
            }
            $message = self::clean($message) ?: ($action === 'acknowledge_problem' ? '장애 확인' : '정기 작업');
            $message = '[' . self::clean($user ?: 'unknown') . '] ' . $message;
        }

        $start = $end = $duration = 0;
        if ($action === 'schedule_downtime') {
            $now = $this->now();
            $minutes = filter_var($params['duration_minutes'] ?? 60, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 525600]]);
            if ($minutes === false) {
                return ['success' => false, 'message' => '다운타임 지속 시간은 1분 ~ 365일 사이로 입력해 주세요.'];
            }
            $start = $now;
            $duration = $minutes * 60;
            $end = $start + $duration;
        }
        $includeServices = $action === 'schedule_downtime' && !empty($params['include_services']);

        $jobs = [];
        $seen = [];
        $hostsWithServices = [];
        foreach ($targets as $t) {
            if (!is_array($t)) return ['success' => false, 'message' => '대상 형식이 올바르지 않습니다.'];
            $iid = (string)($t['instance_id'] ?? '');
            $type = (string)($t['type'] ?? '');
            $host = (string)($t['host_name'] ?? '');
            $svc = (string)($t['service_description'] ?? '');
            if (!InstanceRepository::isValidId($iid) || !in_array($type, ['host', 'service'], true)) {
                return ['success' => false, 'message' => '호스트와 서비스만 선택할 수 있습니다.'];
            }
            if ($host === '' || preg_match('/[\x00-\x1f\x7f]/', $host . $svc) || ($type === 'service' && $svc === '')) {
                return ['success' => false, 'message' => '대상의 호스트명과 서비스명을 확인해 주세요.'];
            }
            if ($type === 'host' && $includeServices) $hostsWithServices[$iid . '::' . $host] = true;

            foreach (self::commandsFor($action, $type, $includeServices) as $cmd) {
                $f = ['host' => $host];
                if ($type === 'service') $f['service'] = $svc;
                $needsTime = false;
                switch ($action) {
                    case 'recheck':
                        $f['force_check'] = 'on';
                        $needsTime = true; // start_time = 지금
                        break;
                    case 'schedule_downtime':
                        $f += ['com_data' => $message, 'trigger' => '0', 'fixed' => '1',
                            'hours' => (string)intdiv($duration, 3600), 'minutes' => (string)intdiv($duration % 3600, 60)];
                        if ($cmd === 'SCHEDULE_HOST_DOWNTIME') $f['childoptions'] = '0';
                        $needsTime = true;
                        break;
                    case 'acknowledge_problem':
                        $f += ['sticky_ack' => 'on', 'persistent' => 'on', 'com_data' => $message];
                        break;
                    case 'add_comment':
                        $f += ['persistent' => 'on', 'com_data' => $message];
                        break;
                    case 'custom_notification':
                        $f['com_data'] = $message;
                        break;
                }
                $label = $host . ($type === 'service' ? ' / ' . $svc : '');
                $dedupe = $iid . "\0" . $cmd . "\0" . $label;
                if (isset($seen[$dedupe])) continue;
                $seen[$dedupe] = true;
                $jobs[] = ['instance_id' => $iid, 'cmd' => $cmd, 'fields' => $f, 'target' => $label,
                    'time' => $needsTime, 'start' => $start, 'end' => $end];
            }
        }
        // 호스트+소속 서비스 다운타임을 걸었으면 같은 호스트의 개별 서비스 다운타임은 중복이라 뺀다.
        if ($hostsWithServices) {
            $jobs = array_values(array_filter($jobs, static fn($j) => $j['cmd'] !== 'SCHEDULE_SVC_DOWNTIME'
                || !isset($hostsWithServices[$j['instance_id'] . '::' . $j['fields']['host']])));
        }

        return ['success' => true, 'jobs' => $jobs,
            'downtime' => $action === 'schedule_downtime' ? ['start_time' => $start, 'end_time' => $end, 'comment' => $message] : null];
    }

    /** 다운타임·메모 삭제 */
    public function planDelete(string $kind, string $instanceId, string $type, int $id, string $label): array {
        if (!InstanceRepository::isValidId($instanceId) || !in_array($type, ['host', 'service'], true) || $id <= 0) {
            return ['success' => false, 'message' => '삭제할 항목이 올바르지 않습니다.'];
        }
        $cmd = $kind === 'downtime'
            ? ($type === 'host' ? 'DEL_HOST_DOWNTIME' : 'DEL_SVC_DOWNTIME')
            : ($type === 'host' ? 'DEL_HOST_COMMENT' : 'DEL_SVC_COMMENT');
        $field = $kind === 'downtime' ? 'down_id' : 'com_id';
        return ['success' => true, 'jobs' => [[
            'instance_id' => $instanceId, 'cmd' => $cmd, 'fields' => [$field => (string)$id],
            'target' => $label, 'time' => false, 'start' => 0, 'end' => 0,
        ]]];
    }

    /** 작업 하나가 원격에서 어떤 명령들이 되는지 (viewnagios NagiosCommand와 같은 조합) */
    private static function commandsFor(string $action, string $type, bool $includeServices): array {
        $host = $type === 'host';
        return match ($action) {
            'disable_notifications' => $host ? ['DISABLE_HOST_NOTIFICATIONS', 'DISABLE_HOST_SVC_NOTIFICATIONS'] : ['DISABLE_SVC_NOTIFICATIONS'],
            'enable_notifications' => $host ? ['ENABLE_HOST_NOTIFICATIONS', 'ENABLE_HOST_SVC_NOTIFICATIONS'] : ['ENABLE_SVC_NOTIFICATIONS'],
            'recheck' => $host ? ['SCHEDULE_HOST_CHECK', 'SCHEDULE_HOST_SVC_CHECKS'] : ['SCHEDULE_SVC_CHECK'],
            'disable_check' => $host ? ['DISABLE_HOST_CHECK', 'DISABLE_HOST_SVC_CHECKS'] : ['DISABLE_SVC_CHECK'],
            'enable_check' => $host ? ['ENABLE_HOST_CHECK', 'ENABLE_HOST_SVC_CHECKS'] : ['ENABLE_SVC_CHECK'],
            'schedule_downtime' => $host
                ? ($includeServices ? ['SCHEDULE_HOST_DOWNTIME', 'SCHEDULE_HOST_SVC_DOWNTIME'] : ['SCHEDULE_HOST_DOWNTIME'])
                : ['SCHEDULE_SVC_DOWNTIME'],
            'acknowledge_problem' => [$host ? 'ACKNOWLEDGE_HOST_PROBLEM' : 'ACKNOWLEDGE_SVC_PROBLEM'],
            'remove_acknowledgement' => [$host ? 'REMOVE_HOST_ACKNOWLEDGEMENT' : 'REMOVE_SVC_ACKNOWLEDGEMENT'],
            'add_comment' => [$host ? 'ADD_HOST_COMMENT' : 'ADD_SVC_COMMENT'],
            'custom_notification' => [$host ? 'SEND_CUSTOM_HOST_NOTIFICATION' : 'SEND_CUSTOM_SVC_NOTIFICATION'],
            default => [],
        };
    }

    /**
     * 계획한 명령을 서버별로 보낸다.
     * @return array{ok:int, failed:int, instances:array, errors:string[]}
     */
    public function send(array $jobs): array {
        $byInstance = [];
        foreach ($jobs as $i => $job) $byInstance[$job['instance_id']][$i] = $job;

        $result = ['ok' => 0, 'failed' => 0, 'instances' => [], 'errors' => []];
        $requests = [];
        foreach ($byInstance as $iid => $list) {
            $inst = $this->repo->find($iid);
            $name = $inst['name'] ?? $iid;
            $result['instances'][$iid] = ['name' => $name, 'ok' => 0, 'failed' => 0];
            $fail = function (string $msg) use (&$result, $iid, $name, $list) {
                $result['instances'][$iid]['failed'] += count($list);
                $result['failed'] += count($list);
                $result['errors'][] = "{$name}: {$msg}";
            };
            if (!$inst) { $fail('등록되지 않은 수집 서버입니다.'); continue; }
            if (empty($inst['enabled'])) { $fail('수집을 끈 서버에는 명령을 보내지 않습니다.'); continue; }
            try {
                $password = $this->secretBox()->decrypt((string)($inst['password_enc'] ?? ''));
            } catch (Throwable $e) {
                $fail('저장된 비밀번호를 풀지 못했습니다: ' . $e->getMessage());
                continue;
            }

            $clock = null;
            if (array_filter($list, static fn($j) => $j['time'])) {
                $clock = $this->detectClock($inst, $password);
                if (isset($clock['error'])) { $fail($clock['error']); continue; }
            }
            foreach ($list as $i => $job) {
                $fields = ['cmd_typ' => (string)self::CMD[$job['cmd']], 'cmd_mod' => '2'] + $job['fields'];
                if ($job['time']) {
                    $start = $job['start'] ?: $this->now();
                    $fields['start_time'] = self::formatRemoteTime($start, $clock);
                    if ($job['end']) $fields['end_time'] = self::formatRemoteTime($job['end'], $clock);
                }
                $requests[$i] = ['instance' => $inst, 'password' => $password, 'fields' => $fields, 'job' => $job];
            }
        }

        foreach ($this->postAll($requests) as $i => $res) {
            $iid = $requests[$i]['instance']['instance_id'];
            if ($res['ok']) {
                $result['ok']++;
                $result['instances'][$iid]['ok']++;
            } else {
                $result['failed']++;
                $result['instances'][$iid]['failed']++;
                $result['errors'][] = $requests[$i]['instance']['name'] . ' · ' . $requests[$i]['job']['target'] . ': ' . $res['error'];
            }
        }
        return $result;
    }

    private function secretBox(): SecretBox {
        return $this->box ??= new SecretBox();
    }

    private static function curlOptions(array $inst, string $password): array {
        return [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERPWD => $inst['username'] . ':' . $password,
            CURLOPT_TIMEOUT => (int)AppConfig::get('request_timeout'),
            CURLOPT_CONNECTTIMEOUT => (int)AppConfig::get('connect_timeout'),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => AppConfig::get('allow_insecure_http') ? (CURLPROTO_HTTPS | CURLPROTO_HTTP) : CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => !empty($inst['verify_tls']),
            CURLOPT_SSL_VERIFYHOST => !empty($inst['verify_tls']) ? 2 : 0,
            CURLOPT_USERAGENT => 'masternagios-command/1.0',
            CURLOPT_NOSIGNAL => true,
        ];
    }

    private static function cmdUrl(array $inst, array $query = []): string {
        return rtrim((string)$inst['base_url'], '/') . '/cmd.cgi' . ($query ? '?' . http_build_query($query) : '');
    }

    /**
     * 원격 cmd.cgi가 기대하는 날짜 형식과 원격 서버 시차를 알아낸다.
     * cmd_typ=55 폼(GET, 실행 안 함)의 start_time 기본값 = 원격 서버의 "지금"(원격 시간대, date_format 형식).
     * 응답 Date 헤더(UTC)와 비교해 시차를 15분 단위로 구한다.
     */
    public function detectClock(array $inst, string $password): array {
        $ch = curl_init(self::cmdUrl($inst, ['cmd_typ' => self::CMD['SCHEDULE_HOST_DOWNTIME']]));
        $headers = [];
        curl_setopt_array($ch, self::curlOptions($inst, $password) + [
            CURLOPT_HEADERFUNCTION => static function ($ch, $line) use (&$headers) {
                if (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $headers[strtolower(trim($k))] = trim($v);
                }
                return strlen($line);
            },
        ]);
        $before = $this->now();
        $body = (string)curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($code === 0) return ['error' => 'cmd.cgi 연결 실패: ' . $err];
        if ($code === 401) return ['error' => 'cmd.cgi 인증 실패 (HTTP 401)'];
        if ($code !== 200) return ['error' => "cmd.cgi 응답 오류 (HTTP {$code})"];
        if (!preg_match("/NAME=['\"]?start_time['\"]?\\s+VALUE=['\"]([^'\"]+)['\"]/i", $body, $m)) {
            $msg = self::errorMessage($body);
            return ['error' => 'cmd.cgi 다운타임 폼에서 시작 시각을 찾지 못했습니다' . ($msg ? ": {$msg}" : '.')];
        }
        $serverNow = isset($headers['date']) ? (int)strtotime($headers['date']) : 0;
        return self::parseClock(trim($m[1]), $serverNow ?: $before);
    }

    /** 폼 기본값 문자열 + 그 순간의 UTC epoch → ['format'=>..., 'offset'=>초] */
    public static function parseClock(string $value, int $utcNow): array {
        $best = null;
        foreach (self::DATE_FORMATS as $name => $fmt) {
            $dt = DateTimeImmutable::createFromFormat('!' . $fmt, $value, new DateTimeZone('UTC'));
            if (!$dt || $dt->format($fmt) !== $value) continue;
            $diff = $dt->getTimestamp() - $utcNow;
            $offset = (int)(round($diff / 900) * 900);
            // 시간대는 -12h ~ +14h, 15분 단위. 응답 지연을 감안해 2분까지 허용.
            if ($offset < -12 * 3600 || $offset > 14 * 3600 || abs($diff - $offset) > 120) continue;
            if ($best === null || abs($diff - $offset) < abs($best['diff'] - $best['offset'])) {
                $best = ['format' => $name, 'offset' => $offset, 'diff' => $diff];
            }
        }
        if ($best === null) {
            return ['error' => "원격 서버의 날짜 형식을 알아내지 못했습니다 (폼 값: {$value})"];
        }
        unset($best['diff']);
        return $best;
    }

    public static function formatRemoteTime(int $epoch, array $clock): string {
        return gmdate(self::DATE_FORMATS[$clock['format']], $epoch + $clock['offset']);
    }

    /** cmd.cgi HTML 응답에서 오류 문구를 뽑는다. */
    public static function errorMessage(string $html): string {
        if (preg_match("/<DIV CLASS=['\"]?errorMessage['\"]?>(.*?)<\\/DIV>/is", $html, $m)) {
            return trim((string)preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($m[1]))));
        }
        return '';
    }

    /** cmd.cgi 응답 판정 */
    public static function interpret(int $code, string $body, string $curlErr): array {
        if ($code === 0) return ['ok' => false, 'error' => '연결 실패: ' . $curlErr];
        if ($code === 401) return ['ok' => false, 'error' => '인증 실패 (HTTP 401)'];
        if ($code !== 200) return ['ok' => false, 'error' => "HTTP {$code}"];
        if (stripos($body, 'successfully submitted') !== false) return ['ok' => true];
        $msg = self::errorMessage($body);
        if ($msg === '') {
            $msg = mb_substr(trim((string)preg_replace('/\s+/', ' ', strip_tags($body))), 0, 200) ?: '알 수 없는 응답';
        }
        if (stripos($msg, 'not authorized') !== false) {
            $msg = "권한 없음 - 등록한 계정에 명령 권한이 없거나 대상이 원격 Nagios에 없습니다. ({$msg})";
        }
        return ['ok' => false, 'error' => $msg];
    }

    /** POST를 동시에 최대 CONCURRENCY개씩 보낸다. */
    private function postAll(array $requests): array {
        $results = [];
        $queue = $requests;
        $mh = curl_multi_init();
        $active = [];
        $start = function () use (&$queue, &$active, $mh) {
            while (count($active) < self::CONCURRENCY && $queue) {
                $i = array_key_first($queue);
                $r = $queue[$i];
                unset($queue[$i]);
                $ch = curl_init(self::cmdUrl($r['instance']));
                curl_setopt_array($ch, self::curlOptions($r['instance'], $r['password']) + [
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => http_build_query($r['fields']),
                ]);
                curl_multi_add_handle($mh, $ch);
                $active[(int)$ch] = [$i, $ch];
            }
        };
        $start();
        do {
            $status = curl_multi_exec($mh, $running);
            while ($info = curl_multi_info_read($mh)) {
                $ch = $info['handle'];
                [$i] = $active[(int)$ch];
                $err = $info['result'] !== CURLE_OK ? (curl_error($ch) ?: curl_strerror($info['result'])) : '';
                $results[$i] = self::interpret($info['result'] === CURLE_OK ? (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE) : 0,
                    (string)curl_multi_getcontent($ch), $err);
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
                unset($active[(int)$ch]);
                $start();
                $running = $running || $active;
            }
            if ($running) curl_multi_select($mh, 1.0);
        } while (($running || $active) && $status === CURLM_OK);
        curl_multi_close($mh);
        ksort($results);
        return $results;
    }

    /**
     * 명령 뒤 화면 반영을 앞당기려고, 잠시 뒤 해당 서버만 다시 수집하도록 백그라운드로 띄운다.
     * 수집기가 이미 돌고 있으면(cron) 잠금 때문에 바로 끝나고, 다음 cron 수집에서 반영된다.
     */
    public static function scheduleRefresh(array $instanceIds): bool {
        $delay = (int)AppConfig::get('refresh_after_command_sec');
        $ids = array_values(array_filter($instanceIds, [InstanceRepository::class, 'isValidId']));
        if ($delay <= 0 || !$ids || !function_exists('exec')) return false;
        $php = escapeshellarg((string)AppConfig::get('php_cli'));
        $script = escapeshellarg(VIEWNAGIOS_ROOT . '/bin/collect.php');
        $args = implode(' ', array_map(static fn($id) => '--instance=' . escapeshellarg($id), $ids));
        exec(sprintf('(sleep %d; %s %s %s) >/dev/null 2>&1 &', $delay, $php, $script, $args));
        return true;
    }
}
