<?php

/**
 * 원격 수집 스냅샷(JSON CGI 응답)을 기존 parseStatusDat() / parseObjectsCache()가 돌려주던
 * 배열 형태로 바꾼 뒤, 공통 로직(NagiosStateMerger)으로 화면 데이터를 만든다.
 *
 * 필드 매핑은 실제 응답(Nagios Core 4.4.5, 2026-12-07 수집)으로 확인했다. docs/field-mapping.md 참고.
 *  - 상태값: 비트값. 호스트 1 PENDING / 2 UP / 4 DOWN / 8 UNREACHABLE
 *                   서비스 1 PENDING / 2 OK / 4 WARNING / 8 UNKNOWN / 16 CRITICAL
 *  - 시각: 밀리초 (status.dat은 초)
 *  - 참/거짓: JSON boolean (status.dat은 0/1)
 *  - 점검 활성: checks_enabled (status.dat은 active_checks_enabled)
 *  - 서비스 이름: description (status.dat은 service_description)
 *  - 호스트 이름: hostlist의 name (status.dat은 host_name)
 *  - 메모 종류: comment_type 1 호스트 / 2 서비스
 *  - 다운타임: 표본에 다운타임이 없어 실제 응답으로 확인하지 못했다 (service_description 유무로 구분).
 */
class RemoteNagiosParser {
    private const HOST_STATE = [1 => 0, 2 => 0, 4 => 1, 8 => 2];
    private const SERVICE_STATE = [1 => 0, 2 => 0, 4 => 1, 8 => 3, 16 => 2];
    private const PENDING = 1;
    private const DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    public function parseSnapshot(array $snapshot): array {
        // 내보내기 방식(Nagios 3.x): status.dat·objects.cache 원문을 viewnagios 원래 파서로 읽는다.
        if (($snapshot['source'] ?? '') === NagiosJsonClient::SOURCE_EXPORT) {
            $status = NagiosParser::parseStatusText((string)($snapshot['status']['status_dat'] ?? ''));
            $objects = NagiosParser::parseObjectsText((string)($snapshot['objects']['objects_cache'] ?? ''));
            return (new NagiosStateMerger())->merge($objects, $status);
        }
        $status = $this->convertStatus($snapshot['status'] ?? []);
        $objects = $this->convertObjects($snapshot['objects'] ?? []);
        return (new NagiosStateMerger())->merge($objects, $status);
    }

    /* ------------------------------------------------------------------ 변환 도구 */

    private static function data(array $resp, string $key): array {
        $d = $resp['data'][$key] ?? [];
        return is_array($d) ? $d : [];
    }

    /** 밀리초 → 초 (0/없음은 0) */
    private static function sec($ms): string {
        if (!is_numeric($ms)) return '0';
        return (string)intdiv((int)$ms, 1000);
    }

    /** JSON boolean/숫자 → status.dat 표기 '0' / '1' */
    private static function flag($v): string {
        return ($v === true || $v === 1 || $v === '1' || $v === 'true') ? '1' : '0';
    }

    private static function str($v): string {
        return is_scalar($v) ? (string)$v : '';
    }

    /* ------------------------------------------------------------------ status.dat 형태 */

    public function convertStatus(array $st): array {
        $result = [
            'info' => [],
            'programstatus' => [],
            'hoststatus' => [],
            'servicestatus' => [],
            'hostdowntime' => [],
            'servicedowntime' => [],
            'hostcomment' => [],
            'servicecomment' => [],
        ];

        $ps = $st['programstatus']['data']['programstatus'] ?? [];
        if (is_array($ps) && $ps) {
            $result['info'] = ['version' => self::str($ps['version'] ?? '')];
            $result['programstatus'] = [
                'nagios_pid' => self::str($ps['nagios_pid'] ?? ''),
                'daemon_mode' => self::flag($ps['daemon_mode'] ?? false),
                'program_start' => self::sec($ps['program_start'] ?? 0),
                'last_log_rotation' => self::sec($ps['last_log_rotation'] ?? 0),
                'enable_notifications' => self::flag($ps['enable_notifications'] ?? false),
                'active_service_checks_enabled' => self::flag($ps['execute_service_checks'] ?? false),
                'passive_service_checks_enabled' => self::flag($ps['accept_passive_service_checks'] ?? false),
                'active_host_checks_enabled' => self::flag($ps['execute_host_checks'] ?? false),
                'passive_host_checks_enabled' => self::flag($ps['accept_passive_host_checks'] ?? false),
                'enable_event_handlers' => self::flag($ps['enable_event_handlers'] ?? false),
                'obsess_over_services' => self::flag($ps['obsess_over_services'] ?? false),
                'obsess_over_hosts' => self::flag($ps['obsess_over_hosts'] ?? false),
                'check_service_freshness' => self::flag($ps['check_service_freshness'] ?? false),
                'check_host_freshness' => self::flag($ps['check_host_freshness'] ?? false),
                'enable_flap_detection' => self::flag($ps['enable_flap_detection'] ?? false),
                'process_performance_data' => self::flag($ps['process_performance_data'] ?? false),
                // status.dat에는 없는 값: 원격 서버가 status.dat을 마지막으로 갱신한 시각
                'last_data_update' => self::sec($st['programstatus']['result']['last_data_update'] ?? 0),
            ];
        }

        foreach (self::data($st['hostlist'] ?? [], 'hostlist') as $key => $h) {
            if (!is_array($h)) continue;
            $name = self::str($h['name'] ?? $key);
            $bit = (int)($h['status'] ?? 0);
            $result['hoststatus'][$name] = [
                'host_name' => $name,
                'current_state' => (string)(self::HOST_STATE[$bit] ?? 3),
                'has_been_checked' => $bit === self::PENDING ? '0' : self::flag($h['has_been_checked'] ?? false),
            ] + $this->commonStatus($h);
        }

        foreach (self::data($st['servicelist'] ?? [], 'servicelist') as $hostKey => $svcs) {
            if (!is_array($svcs)) continue;
            foreach ($svcs as $descKey => $s) {
                if (!is_array($s)) continue;
                $host = self::str($s['host_name'] ?? $hostKey);
                $desc = self::str($s['description'] ?? $descKey);
                $bit = (int)($s['status'] ?? 0);
                $result['servicestatus'][$host][$desc] = [
                    'host_name' => $host,
                    'service_description' => $desc,
                    'current_state' => (string)(self::SERVICE_STATE[$bit] ?? 3),
                    'has_been_checked' => $bit === self::PENDING ? '0' : self::flag($s['has_been_checked'] ?? false),
                ] + $this->commonStatus($s);
            }
        }

        foreach (self::data($st['commentlist'] ?? [], 'commentlist') as $c) {
            if (!is_array($c)) continue;
            $row = [
                'host_name' => self::str($c['host_name'] ?? ''),
                'entry_type' => self::str($c['entry_type'] ?? ''),
                'comment_id' => self::str($c['comment_id'] ?? ''),
                'source' => self::str($c['source'] ?? ''),
                'persistent' => self::flag($c['persistent'] ?? false),
                'entry_time' => self::sec($c['entry_time'] ?? 0),
                'expires' => self::flag($c['expires'] ?? false),
                'expire_time' => self::sec($c['expire_time'] ?? 0),
                'author' => self::str($c['author'] ?? ''),
                'comment_data' => self::str($c['comment_data'] ?? ''),
            ];
            if ((int)($c['comment_type'] ?? 0) === 2) {
                $row = ['host_name' => $row['host_name'], 'service_description' => self::str($c['service_description'] ?? '')] + $row;
                $result['servicecomment'][] = $row;
            } else {
                $result['hostcomment'][] = $row;
            }
        }

        foreach (self::data($st['downtimelist'] ?? [], 'downtimelist') as $d) {
            if (!is_array($d)) continue;
            $svc = self::str($d['service_description'] ?? '');
            $row = [
                'host_name' => self::str($d['host_name'] ?? ''),
                'downtime_id' => self::str($d['downtime_id'] ?? ''),
                'entry_time' => self::sec($d['entry_time'] ?? 0),
                'start_time' => self::sec($d['start_time'] ?? 0),
                'end_time' => self::sec($d['end_time'] ?? 0),
                'triggered_by' => self::str($d['triggered_by'] ?? '0'),
                'fixed' => self::flag($d['fixed'] ?? false),
                'duration' => self::str($d['duration'] ?? '0'),
                'is_in_effect' => self::flag($d['is_in_effect'] ?? false),
                'author' => self::str($d['author'] ?? ''),
                'comment' => self::str($d['comment'] ?? ''),
            ];
            if ($svc !== '') {
                $result['servicedowntime'][] = ['host_name' => $row['host_name'], 'service_description' => $svc] + $row;
            } else {
                $result['hostdowntime'][] = $row;
            }
        }

        return $result;
    }

    /** 호스트·서비스 공통 상태 필드 */
    private function commonStatus(array $x): array {
        return [
            'plugin_output' => self::str($x['plugin_output'] ?? ''),
            'long_plugin_output' => self::str($x['long_plugin_output'] ?? ''),
            'performance_data' => self::str($x['perf_data'] ?? ''),
            'current_attempt' => self::str($x['current_attempt'] ?? '1'),
            'max_attempts' => self::str($x['max_attempts'] ?? '3'),
            'state_type' => self::str($x['state_type'] ?? ''),
            'last_check' => self::sec($x['last_check'] ?? 0),
            'next_check' => self::sec($x['next_check'] ?? 0),
            'last_state_change' => self::sec($x['last_state_change'] ?? 0),
            'last_hard_state_change' => self::sec($x['last_hard_state_change'] ?? 0),
            'last_hard_state' => self::str($x['last_hard_state'] ?? ''),
            'last_notification' => self::sec($x['last_notification'] ?? 0),
            'current_notification_number' => self::str($x['current_notification_number'] ?? '0'),
            'notifications_enabled' => self::flag($x['notifications_enabled'] ?? false),
            'active_checks_enabled' => self::flag($x['checks_enabled'] ?? false),
            'passive_checks_enabled' => self::flag($x['accept_passive_checks'] ?? false),
            'event_handler_enabled' => self::flag($x['event_handler_enabled'] ?? false),
            'flap_detection_enabled' => self::flag($x['flap_detection_enabled'] ?? false),
            'problem_has_been_acknowledged' => self::flag($x['problem_has_been_acknowledged'] ?? false),
            'acknowledgement_type' => self::str($x['acknowledgement_type'] ?? '0'),
            'is_flapping' => self::flag($x['is_flapping'] ?? false),
            'percent_state_change' => self::str($x['percent_state_change'] ?? '0'),
            'scheduled_downtime_depth' => self::str($x['scheduled_downtime_depth'] ?? '0'),
            'latency' => self::str($x['latency'] ?? '0'),
            'execution_time' => self::str($x['execution_time'] ?? '0'),
        ];
    }

    /* ------------------------------------------------------------------ objects.cache 형태 */

    public function convertObjects(array $ob): array {
        $result = [
            'hosts' => [],
            'services' => [],
            'hostgroups' => [],
            'commands' => [],
            'contacts' => [],
            'contactgroups' => [],
            'timeperiods' => [],
        ];

        foreach (self::data($ob['hostlist'] ?? [], 'hostlist') as $key => $h) {
            if (!is_array($h)) continue;
            $name = self::str($h['name'] ?? $key);
            $result['hosts'][$name] = [
                'host_name' => $name,
                'display_name' => self::str($h['display_name'] ?? ''),
                'alias' => self::str($h['alias'] ?? $name),
                'address' => self::str($h['address'] ?? ''),
                'check_command' => self::str($h['check_command'] ?? ''),
                'check_period' => self::str($h['check_period'] ?? ''),
                'notification_period' => self::str($h['notification_period'] ?? ''),
                'check_interval' => self::str($h['check_interval'] ?? ''),
                'retry_interval' => self::str($h['retry_interval'] ?? ''),
                'max_check_attempts' => self::str($h['max_attempts'] ?? ''),
                'notes' => self::str($h['notes'] ?? ''),
                'notes_url' => self::str($h['notes_url'] ?? ''),
                'action_url' => self::str($h['action_url'] ?? ''),
            ];
        }

        // parseObjectsCache()와 같이 서비스는 notification_period 문자열만 보관한다.
        foreach (self::data($ob['servicelist'] ?? [], 'servicelist') as $hostKey => $svcs) {
            if (!is_array($svcs)) continue;
            foreach ($svcs as $descKey => $s) {
                if (!is_array($s)) continue;
                $host = self::str($s['host_name'] ?? $hostKey);
                $desc = self::str($s['description'] ?? $descKey);
                $result['services'][$host][$desc] = self::str($s['notification_period'] ?? '');
            }
        }

        foreach (self::data($ob['hostgrouplist'] ?? [], 'hostgrouplist') as $key => $g) {
            if (!is_array($g)) continue;
            $name = self::str($g['group_name'] ?? $key);
            $members = array_values(array_filter(array_map([self::class, 'str'], (array)($g['members'] ?? [])), 'strlen'));
            $result['hostgroups'][$name] = [
                'hostgroup_name' => $name,
                'alias' => self::str($g['alias'] ?? $name),
                'notes' => self::str($g['notes'] ?? ''),
                'notes_url' => self::str($g['notes_url'] ?? ''),
                'action_url' => self::str($g['action_url'] ?? ''),
                'members' => implode(',', $members),
                'members_list' => $members,
            ];
        }

        foreach (self::data($ob['timeperiodlist'] ?? [], 'timeperiodlist') as $key => $t) {
            if (!is_array($t)) continue;
            $name = self::str($t['name'] ?? $key);
            $row = ['timeperiod_name' => $name, 'alias' => self::str($t['alias'] ?? $name)];
            $days = is_array($t['days'] ?? null) ? $t['days'] : [];
            foreach (self::DAYS as $day) {
                if (!empty($days[$day]) && is_array($days[$day])) {
                    $row[strtolower($day)] = self::ranges($days[$day]);
                }
            }
            foreach ((array)($t['exceptions'] ?? []) as $ex) {
                if (is_array($ex)) {
                    $row[self::exceptionKey($ex)] = self::ranges((array)($ex['times'] ?? []));
                }
            }
            $result['timeperiods'][$name] = $row;
        }

        return $result;
    }

    /** [{range_start: "08:10:00", range_end: "19:50:00"}, ...] → "08:10-19:50,..." */
    private static function ranges(array $list): string {
        $out = [];
        foreach ($list as $r) {
            if (!is_array($r)) continue;
            $out[] = substr(self::str($r['range_start'] ?? ''), 0, 5) . '-' . substr(self::str($r['range_end'] ?? ''), 0, 5);
        }
        return implode(',', $out);
    }

    /**
     * 예외 규칙을 objects.cache의 날짜 표기로 바꾼다 (예: "december 25", "thursday 4 november").
     * 확인한 형식: DATERANGE_MONTH_DATE, DATERANGE_MONTH_WEEK_DAY. 그 밖의 형식은 값을 나열한다.
     */
    private static function exceptionKey(array $ex): string {
        $type = self::str($ex['type'] ?? '');
        $month = strtolower(self::str($ex['month'] ?? ''));
        return match ($type) {
            'DATERANGE_MONTH_DATE' => trim("{$month} " . self::str($ex['day'] ?? '')),
            'DATERANGE_MONTH_WEEK_DAY' => trim(strtolower(self::str($ex['weekday'] ?? '')) . ' ' . self::str($ex['weekdayoffset'] ?? '') . " {$month}"),
            default => strtolower(trim(implode(' ', array_map(
                static fn($v) => is_scalar($v) ? (string)$v : '',
                array_diff_key($ex, ['times' => 1, 'type' => 1])
            )))) ?: strtolower($type),
        };
    }
}
