<?php

class ServiceController extends BaseController {
    public function services(): void {
        $data = $this->parser->getData();
        $exactHost = $this->request->get('exact_host', '');
        $exactService = $this->request->get('exact_service', '');
        $page = max(1, (int)$this->request->get('page', 1));
        $limit = min(200, max(10, (int)$this->request->get('limit', 50)));
        $stateFilter = strtoupper(trim($this->request->get('state', 'ALL')));
        $alarmFilter = trim($this->request->get('alarm_filter', ''));
        $search = mb_strtolower(trim($this->request->get('search', '')));
        $hostFilter = mb_strtolower(trim($this->request->get('host', '')));
        $serviceFilter = trim($this->request->get('service', ''));
        $hgFilter = trim($this->request->get('hostgroup', ''));

        [$fInstance, $fCustomer] = $this->instanceFilter();

        // 서비스 메모 맵 (instance_id::host::service)
        $serviceCommentsMap = [];
        foreach (($data['comments']['service'] ?? []) as $sc) {
            $key = ($sc['host_target_key'] ?? '') . MultiInstanceParser::SEP . ($sc['service_description'] ?? '');
            $serviceCommentsMap[$key][] = $sc;
        }

        $hgMembers = null;
        if ($hgFilter !== '') {
            $hgMembers = [];
            foreach ($data['hostgroups'] as $hgInfo) {
                if (mb_stripos($hgInfo['hostgroup_name'], $hgFilter) !== false || mb_stripos($hgInfo['alias'] ?? '', $hgFilter) !== false) {
                    foreach ($hgInfo['hosts'] as $hh) {
                        $hgMembers[$hh['target_key']] = true;
                    }
                }
            }
        }

        $searchKeywords = array_filter(explode(' ', $search), fn($w) => $w !== '');

        $filtered = [];
        // exact_host: "instance_id::host_name"
        $isExact = is_string($exactHost) && $exactHost !== '';
        $hosts = $isExact ? array_intersect_key($data['hosts'], [$exactHost => true]) : $data['hosts'];
        if ($isExact) $hostFilter = '';
        foreach ($hosts as $hostKey => $h) {
            $hostName = $h['host_name'];
            if (!self::matchInstance($h, $fInstance, $fCustomer)) continue;
            if ($hostFilter !== '' && mb_stripos($hostName, $hostFilter) === false && mb_stripos($h['alias'] ?? '', $hostFilter) === false) {
                continue;
            }
            if ($hgMembers !== null && !isset($hgMembers[$hostKey])) continue;

            foreach ($h['services'] as $s) {
                if (is_string($exactService) && $exactService !== '' && $s['service_description'] !== $exactService) continue;
                if ($serviceFilter !== '' && mb_stripos($s['service_description'] ?? '', $serviceFilter) === false) {
                    continue;
                }
                $sKey = $s['target_key'];
                $sComments = $serviceCommentsMap[$sKey] ?? [];
                $s['comments'] = $sComments;
                $s['host_memos'] = $h['memos'] ?? [];
                $hasComments = !empty($sComments);

                if ($stateFilter === 'PROBLEMS') {
                    if ($s['state'] === 'OK') continue;
                } elseif ($stateFilter === 'UNHANDLED') {
                    if ($s['state'] === 'OK' || !empty($s['problem_has_been_acknowledged']) || !empty($s['scheduled_downtime_depth']) || !empty($s['is_flapping'])) {
                        continue;
                    }
                } elseif ($stateFilter === 'CHECK_OFF') {
                    if (!isset($s['active_checks_enabled']) || (int)$s['active_checks_enabled'] !== 0) {
                        continue;
                    }
                } elseif ($stateFilter === 'COMMENTED') {
                    if (!$hasComments) continue;
                } elseif ($stateFilter !== 'ALL' && $s['state'] !== $stateFilter) {
                    continue;
                }

                if ($alarmFilter === 'notif_off') {
                    if (!isset($s['notifications_enabled']) || (int)$s['notifications_enabled'] !== 0) continue;
                } elseif ($alarmFilter === 'downtime') {
                    if (empty($s['scheduled_downtime_depth']) || (int)$s['scheduled_downtime_depth'] <= 0) continue;
                } elseif ($alarmFilter === 'check_off') {
                    if (!isset($s['active_checks_enabled']) || (int)$s['active_checks_enabled'] !== 0) continue;
                } elseif ($alarmFilter === 'ack') {
                    if (empty($s['problem_has_been_acknowledged']) || (int)$s['problem_has_been_acknowledged'] <= 0) continue;
                }

                if (!empty($searchKeywords)) {
                    $commentText = '';
                    foreach ($sComments as $c) {
                        $commentText .= ' ' . ($c['comment_data'] ?? '') . ' ' . ($c['author'] ?? '');
                    }
                    $corpus = mb_strtolower(($s['host_name'] ?? '') . ' ' . ($h['alias'] ?? '') . ' ' . ($s['service_description'] ?? '') . ' ' . ($s['plugin_output'] ?? '') . ' ' . $commentText . self::instanceCorpus($s));

                    $allMatched = true;
                    foreach ($searchKeywords as $kw) {
                        if (mb_stripos($corpus, $kw) === false) {
                            $allMatched = false; break;
                        }
                    }
                    if (!$allMatched) continue;
                }

                $filtered[] = $s;
            }
        }

                // Sort by hostgroup first, then host_name, then service_description
        usort($filtered, function($a, $b) {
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

        $total = count($filtered);
        $offset = ($page - 1) * $limit;
        $items = array_slice($filtered, $offset, $limit);

        $this->json([
            'success' => true,
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'total_pages' => max(1, (int)ceil($total / $limit)),
            'services' => $items,
            'tactical' => $data['tactical'],
            'timestamp_str' => $data['timestamp_str']
        ]);
    }
}
