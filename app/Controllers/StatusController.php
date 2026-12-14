<?php

class StatusController extends BaseController {
    public function tactical(): void {
        $data = $this->parser->getData();
        $hgList = $data['hostgroups'] ?? [];
        $hgTotal = count($hgList);
        $hgProblem = 0;
        $hgStale = 0;
        foreach ($hgList as $hg) {
            if (!empty($hg['collect_stale'])) {
                $hgStale++;
            } elseif (!empty($hg['counts']['has_problem'])) {
                $hgProblem++;
            }
        }
        $hgNormal = max(0, $hgTotal - $hgProblem - $hgStale);

        $tactical = $data['tactical'];
        $tactical['hostgroups'] = [
            'total' => $hgTotal,
            'normal' => $hgNormal,
            'problems' => $hgProblem,
            'stale' => $hgStale,
        ];

        $this->json([
            'success' => true,
            'tactical' => $tactical,
            'programstatus' => $data['programstatus'],
            'info' => $data['info'],
            'instances' => $data['instances'],
            'stale_after_sec' => (int)AppConfig::get('stale_after_sec'),
            'timestamp' => $data['timestamp'],
            'timestamp_str' => $data['timestamp_str']
        ]);
    }

    public function notificationSchedule(): void {
        $data = $this->parser->getData();
        [$fInstance, $fCustomer] = $this->instanceFilter();
        $weekdays = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];
        $meta = ['timeperiod_name', 'alias', 'instance_id', 'instance_name', 'customer', 'collect_stale'];
        $periods = [];
        foreach ($data['timeperiods'] as $key => $definition) {
            if (!self::matchInstance($definition, $fInstance, $fCustomer)) continue;
            $rules = array_diff_key($definition, array_flip($meta));
            $alwaysOpen = count($rules) === count($weekdays);
            foreach ($weekdays as $day) {
                $alwaysOpen = $alwaysOpen && ($rules[$day] ?? '') === '00:00-24:00';
            }
            if (!$alwaysOpen) {
                $periods[$key] = [
                    'key' => (string)$key,
                    'name' => (string)($definition['timeperiod_name'] ?? $key),
                    'alias' => $definition['alias'] ?? '',
                    'instance_id' => $definition['instance_id'] ?? '',
                    'instance_name' => $definition['instance_name'] ?? '',
                    'customer' => $definition['customer'] ?? '',
                    'rules' => $rules, 'groups' => [], 'hosts' => [], 'services' => [],
                ];
            }
        }
        foreach ($data['hosts'] as $host) {
            $pKey = MultiInstanceParser::key($host['instance_id'], $host['notification_period'] ?? '');
            $groups = array_combine($host['hostgroup_keys'] ?? [], $host['hostgroups'] ?? []) ?: [];
            if (isset($periods[$pKey])) {
                $periods[$pKey]['hosts'][] = ['key' => $host['target_key'], 'name' => $host['host_name']];
                $periods[$pKey]['groups'] += $groups;
            }
            foreach ($host['services'] as $service) {
                $pKey = MultiInstanceParser::key($host['instance_id'], $service['notification_period'] ?? '');
                if (!isset($periods[$pKey])) continue;
                $periods[$pKey]['services'][] = ['host_key' => $host['target_key'], 'host' => $host['host_name'], 'service' => $service['service_description']];
                $periods[$pKey]['groups'] += $groups;
            }
        }
        $periods = array_values(array_filter($periods, static fn($p) => $p['hosts'] || $p['services']));
        foreach ($periods as &$period) {
            $groups = [];
            foreach ($period['groups'] as $k => $n) $groups[] = ['key' => $k, 'name' => $n];
            $period['groups'] = $groups;
        }
        unset($period);

        // 다운타임은 달력에 두지 않는다 (지난 다운타임은 이벤트 로그 화면, 지금 걸린 것은 다운타임 & 메모 현황)
        $this->json(['success' => true, 'periods' => $periods]);
    }

    public function problems(): void {
        $data = $this->parser->getData();
        $handledFilter = $this->request->get('handled', 'unhandled'); // unhandled, all, notif_off, downtime, ack, handled
        $typeFilter = $this->request->get('type', 'all'); // all, host, service
        $search = mb_strtolower(trim($this->request->get('search', '')));
        $filterHg = mb_strtolower(trim($this->request->get('hostgroup', '')));
        $filterHost = mb_strtolower(trim($this->request->get('host', '')));
        $filterSvc = mb_strtolower(trim($this->request->get('service', '')));
        [$fInstance, $fCustomer] = $this->instanceFilter();

        $hostProblems = [];
        $serviceProblems = [];

        foreach ($data['hosts'] as $hName => $h) {
            if (!self::matchInstance($h, $fInstance, $fCustomer)) continue;
            $hNameLower = mb_strtolower($h['host_name'] ?? '');
            $hAliasLower = mb_strtolower($h['alias'] ?? '');
            $hIpLower = mb_strtolower($h['address'] ?? '');
            $hHgLower = mb_strtolower($h['hostgroup_str'] ?? '');
            $hOutLower = mb_strtolower($h['plugin_output'] ?? '');
            $hInstLower = mb_strtolower(self::instanceCorpus($h));

            $isHostUp = ($h['state'] === 'UP');
            $isHostMuted = (isset($h['notifications_enabled']) && (int)$h['notifications_enabled'] === 0);
            $isHostDt = (!empty($h['scheduled_downtime_depth']) && (int)$h['scheduled_downtime_depth'] > 0);
            $isHostAck = (!empty($h['problem_has_been_acknowledged']) && (int)$h['problem_has_been_acknowledged'] > 0);
            $isHostCheckOff = (isset($h['active_checks_enabled']) && (int)$h['active_checks_enabled'] === 0);

            // Check if host itself has a problem
            if (!$isHostUp && $h['state'] !== 'PENDING') {
                $isHostFlapping = (!empty($h['is_flapping']));
                // 알람이 나지 않는 장애(알람 off·다운타임·ACK·플래핑·점검 off)는 미처리 장애가 아니다.
                $isHandled = ($isHostMuted || $isHostDt || $isHostAck || $isHostFlapping || $isHostCheckOff);
                // 개발판: 수집 시 계산한 판정(SOFT·알림 시간대·전역 알람 off 포함)을 그대로 쓴다
                if (array_key_exists('alarm_state', $h)) $isHandled = $h['alarm_state'] !== '';
                $includeHost = true;

                if ($handledFilter === 'unhandled' && $isHandled) $includeHost = false;
                if ($handledFilter === 'handled' && !$isHandled) $includeHost = false;
                if ($handledFilter === 'notif_off' && !$isHostMuted && !$isHostFlapping) $includeHost = false;
                if ($handledFilter === 'downtime' && !$isHostDt) $includeHost = false;
                if ($handledFilter === 'ack' && !$isHostAck) $includeHost = false;
                if ($handledFilter === 'check_off' && !$isHostCheckOff) $includeHost = false;
                if (in_array($handledFilter, ['soft', 'out_of_period', 'global_off'], true) && ($h['alarm_state'] ?? '') !== $handledFilter) $includeHost = false;

                if ($includeHost) {
                    if ($search !== '') {
                        $matched = (strpos($hNameLower, $search) !== false) ||
                                   (strpos($hAliasLower, $search) !== false) ||
                                   (strpos($hIpLower, $search) !== false) ||
                                   (strpos($hHgLower, $search) !== false) ||
                                   (strpos($hOutLower, $search) !== false) ||
                                   (strpos($hInstLower, $search) !== false);
                        if (!$matched) $includeHost = false;
                    }
                    if ($filterHg !== '' && strpos($hHgLower, $filterHg) === false) $includeHost = false;
                    if ($filterHost !== '' && strpos($hNameLower, $filterHost) === false && strpos($hAliasLower, $filterHost) === false) $includeHost = false;
                }

                if ($includeHost) {
                    $hostProblems[] = $h;
                }
            }

            // Check services of this host
            foreach ($h['services'] as $s) {
                if ($s['state'] !== 'OK' && $s['state'] !== 'PENDING') {
                    $isSvcMuted = (isset($s['notifications_enabled']) && (int)$s['notifications_enabled'] === 0);
                    $isSvcDt = (!empty($s['scheduled_downtime_depth']) && (int)$s['scheduled_downtime_depth'] > 0);
                    $isSvcAck = (!empty($s['problem_has_been_acknowledged']) && (int)$s['problem_has_been_acknowledged'] > 0);
                    $isSvcCheckOff = (isset($s['active_checks_enabled']) && (int)$s['active_checks_enabled'] === 0);
                    $isSvcFlapping = (!empty($s['is_flapping']) || !empty($h['is_flapping']));

                    // Combined handled status (service alert suppressed if service or host is muted/downtime/ack/flapping)
                    $isMuted = ($isSvcMuted || $isHostMuted || $isSvcFlapping);
                    $isDt = ($isSvcDt || $isHostDt);
                    $isAck = ($isSvcAck || $isHostAck);
                    // 서비스 자신의 점검이 꺼져 있으면 알람이 나지 않는다 (호스트 점검 off는 서비스 점검과 무관)
                    $isHandled = ($isMuted || $isDt || $isAck || $isSvcCheckOff);
                    if (array_key_exists('alarm_state', $s)) $isHandled = !in_array($s['alarm_state'], ['', 'host_down'], true);
                    $isCheckOff = ($isSvcCheckOff || $isHostCheckOff);

                    // In Nagios Core (tac.cgi), an unhandled service problem requires:
                    // 1) Host must be UP (if host is down, alerts are suppressed by host down)
                    // 2) Neither host nor service is muted, in downtime, acknowledged, or flapping
                    if ($handledFilter === 'unhandled') {
                        if (!$isHostUp || $isHandled) continue;
                    } elseif ($handledFilter === 'handled') {
                        if (!$isHandled) continue;
                    } elseif ($handledFilter === 'notif_off') {
                        if (!$isMuted) continue;
                    } elseif ($handledFilter === 'downtime') {
                        if (!$isDt) continue;
                    } elseif ($handledFilter === 'ack') {
                        if (!$isAck) continue;
                    } elseif ($handledFilter === 'check_off') {
                        if (!$isCheckOff) continue;
                    } elseif (in_array($handledFilter, ['soft', 'out_of_period', 'global_off'], true)) {
                        if (($s['alarm_state'] ?? '') !== $handledFilter) continue;
                    }

                    $sDescLower = mb_strtolower($s['service_description'] ?? '');
                    $sOutLower = mb_strtolower($s['plugin_output'] ?? '');
                    $sHgLower = mb_strtolower($s['hostgroup_str'] ?? $hHgLower);

                    // Search & advanced filters for service
                    if ($search !== '') {
                        $matched = (strpos($hNameLower, $search) !== false) ||
                                   (strpos($sDescLower, $search) !== false) ||
                                   (strpos($sOutLower, $search) !== false) ||
                                   (strpos($sHgLower, $search) !== false) ||
                                   (strpos($hInstLower, $search) !== false);
                        if (!$matched) continue;
                    }
                    if ($filterHg !== '' && strpos($sHgLower, $filterHg) === false) continue;
                    if ($filterHost !== '' && strpos($hNameLower, $filterHost) === false && strpos($hAliasLower, $filterHost) === false) continue;
                    if ($filterSvc !== '' && strpos($sDescLower, $filterSvc) === false) continue;

                    $serviceProblems[] = $s;
                }
            }
        }

        // Sort by hostgroup first, then host_name
        usort($hostProblems, function($a, $b) {
            $ic = strnatcasecmp(($a['customer'] ?? '') . ($a['instance_name'] ?? ''), ($b['customer'] ?? '') . ($b['instance_name'] ?? ''));
            if ($ic !== 0) return $ic;
            $hgA = $a['hostgroup_str'] ?? '';
            $hgB = $b['hostgroup_str'] ?? '';
            if ($hgA === '-' && $hgB !== '-') return 1;
            if ($hgA !== '-' && $hgB === '-') return -1;
            $cmp = strnatcasecmp($hgA, $hgB);
            if ($cmp !== 0) return $cmp;
            return strnatcasecmp($a['host_name'] ?? '', $b['host_name'] ?? '');
        });

        // Sort by hostgroup first, then host_name, then service_description
        usort($serviceProblems, function($a, $b) {
            $ic = strnatcasecmp(($a['customer'] ?? '') . ($a['instance_name'] ?? ''), ($b['customer'] ?? '') . ($b['instance_name'] ?? ''));
            if ($ic !== 0) return $ic;
            $hgA = $a['hostgroup_str'] ?? '';
            $hgB = $b['hostgroup_str'] ?? '';
            if ($hgA === '-' && $hgB !== '-') return 1;
            if ($hgA !== '-' && $hgB === '-') return -1;
            $cmp = strnatcasecmp($hgA, $hgB);
            if ($cmp !== 0) return $cmp;
            $hCmp = strnatcasecmp($a['host_name'] ?? '', $b['host_name'] ?? '');
            if ($hCmp !== 0) return $hCmp;
            return strnatcasecmp($a['service_description'] ?? '', $b['service_description'] ?? '');
        });

        $this->json([
            'success' => true,
            'host_problems_count' => count($hostProblems),
            'service_problems_count' => count($serviceProblems),
            'total_problems' => count($hostProblems) + count($serviceProblems),
            'tactical' => $data['tactical'],
            'hosts' => ($typeFilter === 'service') ? [] : $hostProblems,
            'services' => ($typeFilter === 'host') ? [] : $serviceProblems,
            'timestamp_str' => $data['timestamp_str']
        ]);
    }

    public function downtimes(): void {
        $data = $this->parser->getData();
        $this->json([
            'success' => true,
            'downtimes' => $data['downtimes'],
            'comments' => $data['comments'],
            'timestamp_str' => $data['timestamp_str']
        ]);
    }
}
