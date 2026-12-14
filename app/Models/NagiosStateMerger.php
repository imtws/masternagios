<?php

/**
 * status.dat / objects.cache 파싱 결과를 화면용 데이터로 합치는 공통 로직.
 *
 * 원래 NagiosParser::mergeData() / formatDuration()에 있던 코드를 그대로 옮겼다.
 * 상태 판정, 미처리 장애 집계, 플래핑·ACK·다운타임 처리 규칙을 바꾸지 않는다.
 * 로컬(NagiosParser)과 원격(RemoteNagiosParser)이 같이 쓴다.
 */
class NagiosStateMerger {
    public function merge(array $objects, array $status): array {
        return $this->mergeData($objects, $status);
    }

    public function formatDurationPublic(int $seconds): string {
        return $this->formatDuration($seconds);
    }

    private function mergeData(array $objects, array $status): array {
        $now = time();
        $hostsMap = [];
        $tactical = [
            'hosts' => ['total' => 0, 'up' => 0, 'down' => 0, 'unreachable' => 0, 'pending' => 0, 'problems' => 0],
            'services' => ['total' => 0, 'ok' => 0, 'warning' => 0, 'critical' => 0, 'unknown' => 0, 'pending' => 0, 'problems' => 0],
            'problems' => [
                'total' => 0,
                'total_hosts' => 0,
                'total_services' => 0,
                'actionable_total' => 0,
                'actionable_hosts' => 0,
                'actionable_services' => 0,
                'muted_notif' => 0,
                'check_off' => 0,       // 점검(active check)이 꺼져 있어 알람이 나지 않는 장애
                'in_downtime' => 0,
                'acknowledged' => 0,
                // 개발판: 알람이 아직/지금 나가지 않는 장애
                'soft' => 0,            // SOFT 상태 (재확인 중, 아직 알람 전)
                'out_of_period' => 0,   // notification_period 밖
                'global_off' => 0,      // 서버 전체 알람 발송 꺼짐
            ]
        ];

        // 개발판 미처리 판정에 쓰는 값
        $globalNotifOff = (string)($status['programstatus']['enable_notifications'] ?? '1') === '0';
        $periods = new TimeperiodEvaluator($objects['timeperiods'] ?? []);
        $isSoft = static fn(array $st) => isset($st['state_type']) && $st['state_type'] !== '' && (int)$st['state_type'] === 0;

        // Build host to hostgroups map
        $hostToHgMap = [];
        if (!empty($objects['hostgroups'])) {
            foreach ($objects['hostgroups'] as $hgName => $hgObj) {
                foreach ($hgObj['members_list'] ?? [] as $mHost) {
                    $hostToHgMap[$mHost][] = $hgName;
                }
            }
        }

        // Build flapping suppression maps from comments and status
        $flappingSvcMap = [];
        if (!empty($status['servicecomment'])) {
            foreach ($status['servicecomment'] as $sc) {
                if ((int)($sc['entry_type'] ?? 0) === 3 || stripos($sc['comment_data'] ?? '', 'flapping') !== false) {
                    $flappingSvcMap[($sc['host_name'] ?? '') . '::' . ($sc['service_description'] ?? '')] = true;
                }
            }
        }
        $flappingHostMap = [];
        if (!empty($status['hostcomment'])) {
            foreach ($status['hostcomment'] as $hc) {
                if ((int)($hc['entry_type'] ?? 0) === 3 || stripos($hc['comment_data'] ?? '', 'flapping') !== false) {
                    $flappingHostMap[$hc['host_name'] ?? ''] = true;
                }
            }
        }

        $memos = ['host' => [], 'service' => []];
        foreach (['host', 'service'] as $kind) {
            foreach ($status[$kind . 'comment'] as $note) {
                if ((int)($note['entry_type'] ?? 1) !== 1 || empty($note['host_name'])) continue;
                $entry = [
                    'comment_id' => (int)($note['comment_id'] ?? 0),
                    'author' => $note['author'] ?? '',
                    'comment_data' => $note['comment_data'] ?? '',
                    'entry_time' => (int)($note['entry_time'] ?? 0),
                ];
                if ($kind === 'host') $memos['host'][$note['host_name']][] = $entry;
                else $memos['service'][$note['host_name']][$note['service_description'] ?? ''][] = $entry;
            }
        }

        // Process hosts
        foreach ($objects['hosts'] as $hostName => $hostObj) {
            $hStatus = $status['hoststatus'][$hostName] ?? [];
            $hIsFlapping = (!empty($hStatus['is_flapping']) && (int)$hStatus['is_flapping'] === 1) || isset($flappingHostMap[$hostName]);
            $stateNum = isset($hStatus['current_state']) ? (int)$hStatus['current_state'] : 3;
            $hasBeenChecked = isset($hStatus['has_been_checked']) ? (int)$hStatus['has_been_checked'] : 1;
            if ($hasBeenChecked === 0) {
                $stateText = 'PENDING';
                $tactical['hosts']['pending']++;
            } elseif ($stateNum === 0) {
                $stateText = 'UP';
                $tactical['hosts']['up']++;
            } elseif ($stateNum === 1) {
                $stateText = 'DOWN';
                $tactical['hosts']['down']++;
                $tactical['hosts']['problems']++;
            } elseif ($stateNum === 2) {
                $stateText = 'UNREACHABLE';
                $tactical['hosts']['unreachable']++;
                $tactical['hosts']['problems']++;
            } else {
                $stateText = 'PENDING';
                $tactical['hosts']['pending']++;
            }
            $tactical['hosts']['total']++;

            $hNotifEnabled = (int)($hStatus['notifications_enabled'] ?? 1);
            $hDowntime = (int)($hStatus['scheduled_downtime_depth'] ?? 0);
            $hAck = (int)($hStatus['problem_has_been_acknowledged'] ?? 0);
            $hCheckOff = (int)($hStatus['active_checks_enabled'] ?? 1) === 0;

            // 개발판: 알람이 나지 않는 이유 하나 (''이면 실제 알람 = 미처리 장애)
            $hAlarmState = '';
            if ($stateNum === 1 || $stateNum === 2) {
                $tactical['problems']['total']++;
                $tactical['problems']['total_hosts']++;
                if ($hNotifEnabled === 0) {
                    $hAlarmState = 'notif_off';
                    $tactical['problems']['muted_notif']++;
                } elseif ($hDowntime > 0) {
                    $hAlarmState = 'downtime';
                    $tactical['problems']['in_downtime']++;
                } elseif ($hAck > 0) {
                    $hAlarmState = 'ack';
                    $tactical['problems']['acknowledged']++;
                } elseif ($hIsFlapping) {
                    $hAlarmState = 'flapping';
                    $tactical['problems']['muted_notif']++;
                } elseif ($hCheckOff) {
                    // MasterNagios: 점검이 꺼져 있으면 상태가 갱신되지 않아 알람이 나지 않는다 → 미처리 장애가 아님
                    $hAlarmState = 'check_off';
                    $tactical['problems']['check_off']++;
                } elseif ($globalNotifOff) {
                    $hAlarmState = 'global_off';
                    $tactical['problems']['global_off']++;
                } elseif ($isSoft($hStatus)) {
                    $hAlarmState = 'soft';
                    $tactical['problems']['soft']++;
                } elseif (!$periods->isActive((string)($hostObj['notification_period'] ?? ''), $now)) {
                    $hAlarmState = 'out_of_period';
                    $tactical['problems']['out_of_period']++;
                } else {
                    $tactical['problems']['actionable_total']++;
                    $tactical['problems']['actionable_hosts']++;
                }
            }

            $lastCheck = isset($hStatus['last_check']) ? (int)$hStatus['last_check'] : 0;
            $lastStateChange = isset($hStatus['last_state_change']) ? (int)$hStatus['last_state_change'] : $lastCheck;
            $durationSec = $lastStateChange > 0 ? max(0, $now - $lastStateChange) : 0;

            // Host services
            $servicesList = [];
            $svcCounts = ['ok' => 0, 'warning' => 0, 'critical' => 0, 'unknown' => 0, 'pending' => 0, 'total' => 0];

            if (isset($status['servicestatus'][$hostName])) {
                foreach ($status['servicestatus'][$hostName] as $svcDesc => $sStatus) {
                    $sStateNum = (int)($sStatus['current_state'] ?? 0);
                    $sChecked = (int)($sStatus['has_been_checked'] ?? 1);
                    if ($sChecked === 0) {
                        $sStateText = 'PENDING';
                        $svcCounts['pending']++;
                        $tactical['services']['pending']++;
                    } elseif ($sStateNum === 0) {
                        $sStateText = 'OK';
                        $svcCounts['ok']++;
                        $tactical['services']['ok']++;
                    } elseif ($sStateNum === 1) {
                        $sStateText = 'WARNING';
                        $svcCounts['warning']++;
                        $svcCounts['problems'] = ($svcCounts['problems'] ?? 0) + 1;
                        $tactical['services']['warning']++;
                        $tactical['services']['problems']++;
                    } elseif ($sStateNum === 2) {
                        $sStateText = 'CRITICAL';
                        $svcCounts['critical']++;
                        $svcCounts['problems'] = ($svcCounts['problems'] ?? 0) + 1;
                        $tactical['services']['critical']++;
                        $tactical['services']['problems']++;
                    } elseif ($sStateNum === 3) {
                        $sStateText = 'UNKNOWN';
                        $svcCounts['unknown']++;
                        $svcCounts['problems'] = ($svcCounts['problems'] ?? 0) + 1;
                        $tactical['services']['unknown']++;
                        $tactical['services']['problems']++;
                    } else {
                        $sStateText = 'PENDING';
                        $svcCounts['pending']++;
                        $tactical['services']['pending']++;
                    }
                    $svcCounts['total']++;
                    $tactical['services']['total']++;

                    $sNotifEnabled = (int)($sStatus['notifications_enabled'] ?? 1);
                    $sDowntime = (int)($sStatus['scheduled_downtime_depth'] ?? 0);
                    $sAck = (int)($sStatus['problem_has_been_acknowledged'] ?? 0);
                    $sCheckOff = (int)($sStatus['active_checks_enabled'] ?? 1) === 0;
                    $sKey = $hostName . '::' . $svcDesc;
                    $sIsFlapping = (!empty($sStatus['is_flapping']) && (int)$sStatus['is_flapping'] === 1) || isset($flappingSvcMap[$sKey]) || $hIsFlapping;

                    $sAlarmState = '';
                    if ($sStateNum === 1 || $sStateNum === 2 || $sStateNum === 3) {
                        $tactical['problems']['total']++;
                        $tactical['problems']['total_services']++;
                        if ($sNotifEnabled === 0 || $hNotifEnabled === 0) {
                            $sAlarmState = 'notif_off';
                            $tactical['problems']['muted_notif']++;
                        } elseif ($sDowntime > 0 || $hDowntime > 0) {
                            $sAlarmState = 'downtime';
                            $tactical['problems']['in_downtime']++;
                        } elseif ($sAck > 0 || $hAck > 0) {
                            $sAlarmState = 'ack';
                            $tactical['problems']['acknowledged']++;
                        } elseif ($sIsFlapping) {
                            // Suppressed by Nagios flapping detection -> alarms do NOT sound
                            $sAlarmState = 'flapping';
                            $tactical['problems']['muted_notif']++;
                        } elseif ($sCheckOff) {
                            // MasterNagios: 서비스 점검이 꺼져 있으면 알람이 나지 않는다 → 미처리 장애가 아님
                            $sAlarmState = 'check_off';
                            $tactical['problems']['check_off']++;
                        } elseif ($stateNum !== 0) {
                            // Host is not UP (DOWN/UNREACHABLE). In Nagios Core (tac.cgi),
                            // service problems on non-UP hosts are suppressed by the host failure.
                            // They are host problem collateral and not actionable unhandled service alerts.
                            $sAlarmState = 'host_down';
                        } elseif ($globalNotifOff) {
                            $sAlarmState = 'global_off';
                            $tactical['problems']['global_off']++;
                        } elseif ($isSoft($sStatus)) {
                            $sAlarmState = 'soft';
                            $tactical['problems']['soft']++;
                        } elseif (!$periods->isActive((string)($objects['services'][$hostName][$svcDesc] ?? ''), $now)) {
                            $sAlarmState = 'out_of_period';
                            $tactical['problems']['out_of_period']++;
                        } else {
                            $tactical['problems']['actionable_total']++;
                            $tactical['problems']['actionable_services']++;
                        }
                    }

                    $sLastCheck = (int)($sStatus['last_check'] ?? 0);
                    $sLastStateChange = (int)($sStatus['last_state_change'] ?? $sLastCheck);
                    $sDurationSec = $sLastStateChange > 0 ? max(0, $now - $sLastStateChange) : 0;

                    $servicesList[] = [
                        'host_name' => $hostName,
                        'service_description' => $svcDesc,
                        'memos' => $memos['service'][$hostName][$svcDesc] ?? [],
                        'notification_period' => $objects['services'][$hostName][$svcDesc] ?? '',
                        'state' => $sStateText,
                        'state_num' => $sStateNum,
                        'current_state' => $sStateNum,
                        'last_state_change' => $sLastStateChange,
                        'plugin_output' => $sStatus['plugin_output'] ?? '',
                        'last_check' => $sLastCheck,
                        'last_check_str' => $sLastCheck > 0 ? date('Y-m-d H:i:s', $sLastCheck) : 'Never',
                        'duration_sec' => $sDurationSec,
                        'duration_str' => $this->formatDuration($sDurationSec),
                        'current_attempt' => (int)($sStatus['current_attempt'] ?? 1),
                        'max_attempts' => (int)($sStatus['max_attempts'] ?? 3),
                        'hostgroups' => $hostToHgMap[$hostName] ?? [],
                        'hostgroup_str' => !empty($hostToHgMap[$hostName]) ? implode(', ', $hostToHgMap[$hostName]) : '-',
                        'notifications_enabled' => (int)($sStatus['notifications_enabled'] ?? 1),
                        'active_checks_enabled' => (int)($sStatus['active_checks_enabled'] ?? 1),
                        'problem_has_been_acknowledged' => (int)($sStatus['problem_has_been_acknowledged'] ?? 0),
                        'scheduled_downtime_depth' => (int)($sStatus['scheduled_downtime_depth'] ?? 0),
                        'is_flapping' => $sIsFlapping ? 1 : 0,
                        'state_type' => (string)($sStatus['state_type'] ?? ''),
                        'alarm_state' => $sAlarmState,
                    ];
                }
            }

            $hostsMap[$hostName] = [
                'host_name' => $hostName,
                'alias' => $hostObj['alias'] ?? $hostName,
                'memos' => $memos['host'][$hostName] ?? [],
                'notification_period' => $hostObj['notification_period'] ?? '',
                'address' => $hostObj['address'] ?? '',
                'state' => $stateText,
                'state_num' => $stateNum,
                'current_state' => $stateNum,
                'last_state_change' => $lastStateChange,
                'plugin_output' => $hStatus['plugin_output'] ?? '',
                'last_check' => $lastCheck,
                'last_check_str' => $lastCheck > 0 ? date('Y-m-d H:i:s', $lastCheck) : 'Never',
                'current_attempt' => isset($hStatus['current_attempt']) ? (int)$hStatus['current_attempt'] : null,
                'max_attempts' => isset($hStatus['max_attempts']) ? (int)$hStatus['max_attempts'] : null,
                'duration_sec' => $durationSec,
                'duration_str' => $this->formatDuration($durationSec),
                'hostgroups' => $hostToHgMap[$hostName] ?? [],
                'hostgroup_str' => !empty($hostToHgMap[$hostName]) ? implode(', ', $hostToHgMap[$hostName]) : '-',
                'notifications_enabled' => (int)($hStatus['notifications_enabled'] ?? 1),
                'active_checks_enabled' => (int)($hStatus['active_checks_enabled'] ?? 1),
                'problem_has_been_acknowledged' => (int)($hStatus['problem_has_been_acknowledged'] ?? 0),
                'scheduled_downtime_depth' => (int)($hStatus['scheduled_downtime_depth'] ?? 0),
                'is_flapping' => $hIsFlapping ? 1 : 0,
                'state_type' => (string)($hStatus['state_type'] ?? ''),
                'alarm_state' => $hAlarmState,
                'services_count' => $svcCounts,
                'services' => $servicesList
            ];
        }

        // Process hostgroups
        $hostgroupsList = [];
        foreach ($objects['hostgroups'] as $hgName => $hgObj) {
            $memberHosts = [];
            $hgCounts = [
                'hosts_total' => 0,
                'hosts_up' => 0,
                'hosts_down' => 0,
                'hosts_unreachable' => 0,
                'hosts_pending' => 0,
                'services_total' => 0,
                'services_ok' => 0,
                'services_warning' => 0,
                'services_critical' => 0,
                'services_unknown' => 0,
                'services_pending' => 0,
                'has_problem' => false,
                'notif_off' => 0,
                'downtime' => 0,
                'ack' => 0
            ];

            foreach ($hgObj['members_list'] as $mHost) {
                if (isset($hostsMap[$mHost])) {
                    $hInfo = $hostsMap[$mHost];
                    $memberHosts[] = $hInfo;
                    $hgCounts['hosts_total']++;

                    if ($hInfo['notifications_enabled'] === 0) $hgCounts['notif_off']++;
                    if ($hInfo['scheduled_downtime_depth'] > 0) $hgCounts['downtime']++;
                    if ($hInfo['problem_has_been_acknowledged'] > 0) $hgCounts['ack']++;

                    if ($hInfo['state'] === 'UP') $hgCounts['hosts_up']++;
                    elseif ($hInfo['state'] === 'DOWN') { $hgCounts['hosts_down']++; $hgCounts['has_problem'] = true; }
                    elseif ($hInfo['state'] === 'UNREACHABLE') { $hgCounts['hosts_unreachable']++; $hgCounts['has_problem'] = true; }
                    else $hgCounts['hosts_pending']++;

                    $sCounts = $hInfo['services_count'];
                    $hgCounts['services_total'] += $sCounts['total'];
                    $hgCounts['services_ok'] += $sCounts['ok'];
                    $hgCounts['services_warning'] += $sCounts['warning'];
                    $hgCounts['services_critical'] += $sCounts['critical'];
                    $hgCounts['services_unknown'] += $sCounts['unknown'];
                    $hgCounts['services_pending'] += $sCounts['pending'];

                    foreach ($hInfo['services'] as $svcItem) {
                        if ($svcItem['notifications_enabled'] === 0) $hgCounts['notif_off']++;
                        if ($svcItem['scheduled_downtime_depth'] > 0) $hgCounts['downtime']++;
                        if ($svcItem['problem_has_been_acknowledged'] > 0) $hgCounts['ack']++;
                    }

                    if ($sCounts['warning'] > 0 || $sCounts['critical'] > 0 || $sCounts['unknown'] > 0) {
                        $hgCounts['has_problem'] = true;
                    }
                }
            }

            $hostgroupsList[$hgName] = [
                'hostgroup_name' => $hgName,
                'alias' => $hgObj['alias'] ?? $hgName,
                'notes' => $hgObj['notes'] ?? '',
                'counts' => $hgCounts,
                'hosts' => $memberHosts
            ];
        }

                $hostDowntimes = $status['hostdowntime'];
        foreach ($hostDowntimes as &$dt) {
            $dt['hostgroups'] = $hostToHgMap[$dt['host_name']] ?? [];
            $dt['hostgroup_str'] = !empty($dt['hostgroups']) ? implode(', ', $dt['hostgroups']) : '-';
        }
        unset($dt);

        $serviceDowntimes = $status['servicedowntime'];
        foreach ($serviceDowntimes as &$dt) {
            $dt['hostgroups'] = $hostToHgMap[$dt['host_name']] ?? [];
            $dt['hostgroup_str'] = !empty($dt['hostgroups']) ? implode(', ', $dt['hostgroups']) : '-';
        }
        unset($dt);

        $hostComments = $status['hostcomment'];
        foreach ($hostComments as &$cm) {
            $cm['hostgroups'] = $hostToHgMap[$cm['host_name']] ?? [];
            $cm['hostgroup_str'] = !empty($cm['hostgroups']) ? implode(', ', $cm['hostgroups']) : '-';
        }
        unset($cm);

        $serviceComments = $status['servicecomment'];
        foreach ($serviceComments as &$cm) {
            $cm['hostgroups'] = $hostToHgMap[$cm['host_name']] ?? [];
            $cm['hostgroup_str'] = !empty($cm['hostgroups']) ? implode(', ', $cm['hostgroups']) : '-';
        }
        unset($cm);

        return [
            'tactical' => $tactical,
            'programstatus' => $status['programstatus'],
            'info' => $status['info'],
            'hosts' => $hostsMap,
            'hostgroups' => $hostgroupsList,
            'downtimes' => [
                'host' => $hostDowntimes,
                'service' => $serviceDowntimes
            ],
            'comments' => [
                'host' => $hostComments,
                'service' => $serviceComments
            ],
            'commands' => $objects['commands'],
            'contacts' => $objects['contacts'],
            'contactgroups' => $objects['contactgroups'],
            'timeperiods' => $objects['timeperiods'],
            'timestamp' => $now,
            'timestamp_str' => date('Y-m-d H:i:s', $now)
        ];
    }

    private function formatDuration(int $seconds): string {
        if ($seconds <= 0) return '0s';
        $d = floor($seconds / 86400);
        $h = floor(($seconds % 86400) / 3600);
        $m = floor(($seconds % 3600) / 60);
        $s = $seconds % 60;

        $parts = [];
        if ($d > 0) $parts[] = "{$d}d";
        if ($h > 0) $parts[] = "{$h}h";
        if ($m > 0 && $d == 0) $parts[] = "{$m}m";
        if ($s > 0 && $d == 0 && $h == 0) $parts[] = "{$s}s";

        return implode(' ', array_slice($parts, 0, 2)) ?: "{$s}s";
    }
}
