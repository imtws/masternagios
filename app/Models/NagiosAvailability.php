<?php

class NagiosAvailability {
    private NagiosParser $parser;
    private NagiosLog $log;

    public function __construct(NagiosParser $parser, NagiosLog $log) {
        $this->parser = $parser;
        $this->log = $log;
    }

    public function getReport(
        string $type = 'host',
        string $target = '',
        string $range = '7d',
        int $page = 1,
        int $limit = 50,
        string $startDate = '',
        string $endDate = '',
        string $host = '',
        string $service = '',
        string $hostgroup = '',
        string $stateFilter = 'all'
    ): array {
        $data = $this->parser->getData();
        $now = time();

        $host = trim($host);
        $service = trim($service);
        $target = trim($target);
        $hostgroup = trim($hostgroup);
        $stateFilter = trim($stateFilter);

        // Prepare hostgroup member hosts if specified
        $hgHostNames = null;
        if ($hostgroup !== '') {
            $hg = $data['hostgroups'][$hostgroup] ?? null;
            if ($hg && !empty($hg['hosts'])) {
                $hgHostNames = array_flip(array_column($hg['hosts'], 'host_name'));
            } else {
                $hgHostNames = [];
            }
        }

        if ($range === 'custom' && !empty($startDate) && !empty($endDate)) {
            $startTime = strtotime($startDate . ' 00:00:00');
            $endTime = strtotime($endDate . ' 23:59:59');
            if ($startTime === false || $endTime === false || $startTime > $endTime) {
                $startTime = $now - 86400 * 7;
                $endTime = $now;
            }
            $seconds = max(60, $endTime - $startTime);
        } else {
            $seconds = match ($range) {
                '24h' => 86400,
                '7d'  => 86400 * 7,
                '30d' => 86400 * 30,
                default => 86400 * 7
            };
            $startTime = $now - $seconds;
            $endTime = $now;
        }

        $results = [];
        $totalAvailableSeconds = 0;
        $totalTotalSeconds = 0;

        if ($type === 'host' || $type === 'all') {
            $hosts = $data['hosts'] ?? [];
            foreach ($hosts as $name => $h) {
                // Hostgroup filter
                if ($hgHostNames !== null && !isset($hgHostNames[$name])) {
                    continue;
                }
                // Specified host filter
                if ($host !== '' && strcasecmp($name, $host) !== 0) {
                    continue;
                }
                // Text search keyword filter
                if ($target !== '' && stripos($name, $target) === false && stripos($h['alias'] ?? '', $target) === false) {
                    continue;
                }

                // State: 0=UP, 1=DOWN, 2=UNREACHABLE, 3=PENDING
                $state = isset($h['current_state']) ? (int)$h['current_state'] : (isset($h['state_num']) ? (int)$h['state_num'] : ($h['state'] === 'UP' ? 0 : 1));

                // State filter: normal(UP) vs problem(DOWN/UNREACHABLE)
                if ($stateFilter === 'normal' && $state !== 0) {
                    continue;
                }
                if ($stateFilter === 'problem' && $state === 0) {
                    continue;
                }
                $durationSec = (int)($h['duration_sec'] ?? 0);
                $lastChange = (int)($h['last_state_change'] ?? 0);
                if ($lastChange === 0 && $durationSec > 0) {
                    $lastChange = $now - $durationSec;
                }

                // If in current state for the whole window (or no change recorded)
                if ($lastChange === 0 || $lastChange <= $startTime) {
                    $upSec = ($state === 0) ? $seconds : 0;
                    $downSec = ($state === 1) ? $seconds : 0;
                    $unreachSec = ($state === 2) ? $seconds : 0;
                } else {
                    $inCurrentState = min($seconds, max(0, $now - $lastChange));
                    $priorTime = max(0, $seconds - $inCurrentState);

                    if ($state === 0) { // Currently UP
                        $upSec = $inCurrentState;
                        $downSec = $priorTime;
                        $unreachSec = 0;
                    } elseif ($state === 1) { // Currently DOWN
                        $downSec = $inCurrentState;
                        $upSec = $priorTime;
                        $unreachSec = 0;
                    } else { // Currently UNREACHABLE
                        $unreachSec = $inCurrentState;
                        $upSec = $priorTime;
                        $downSec = 0;
                    }
                }

                $availPct = $seconds > 0 ? round(($upSec / $seconds) * 100, 2) : 100.0;
                $availPct = max(0.0, min(100.0, $availPct));

                $totalAvailableSeconds += $upSec;
                $totalTotalSeconds += $seconds;

                $currentStateStr = match ($state) {
                    0 => 'UP',
                    1 => 'DOWN',
                    2 => 'UNREACHABLE',
                    default => 'PENDING'
                };

                $results[] = [
                    'type' => 'host',
                    'name' => $name,
                    'alias' => $h['alias'] ?? '',
                    'address' => $h['address'] ?? '',
                    'current_state' => $currentStateStr,
                    'avail_pct' => $availPct,
                    'up_pct' => round(($upSec / $seconds) * 100, 2),
                    'down_pct' => round(($downSec / $seconds) * 100, 2),
                    'unreach_pct' => round(($unreachSec / $seconds) * 100, 2),
                    'plugin_output' => $h['plugin_output'] ?? ''
                ];
            }
        }

        if ($type === 'service') {
            $hosts = $data['hosts'] ?? [];
            foreach ($hosts as $hostName => $h) {
                // Hostgroup filter
                if ($hgHostNames !== null && !isset($hgHostNames[$hostName])) {
                    continue;
                }
                // Specified host filter
                if ($host !== '' && strcasecmp($hostName, $host) !== 0) {
                    continue;
                }

                $hostSvcs = $h['services'] ?? [];
                foreach ($hostSvcs as $s) {
                    $desc = $s['service_description'] ?? '';

                    // Specified service filter
                    if ($service !== '' && strcasecmp($desc, $service) !== 0) {
                        continue;
                    }

                    // Text search keyword filter
                    if ($target !== '' && stripos($hostName, $target) === false && stripos($desc, $target) === false) {
                        continue;
                    }

                    // State: 0=OK, 1=WARN, 2=CRIT, 3=UNKNOWN
                    $state = isset($s['current_state']) ? (int)$s['current_state'] : (isset($s['state_num']) ? (int)$s['state_num'] : ($s['state'] === 'OK' ? 0 : 2));

                    // State filter: normal(OK) vs problem(WARN/CRIT/UNKNOWN)
                    if ($stateFilter === 'normal' && $state !== 0) {
                        continue;
                    }
                    if ($stateFilter === 'problem' && $state === 0) {
                        continue;
                    }
                    $durationSec = (int)($s['duration_sec'] ?? 0);
                    $lastChange = (int)($s['last_state_change'] ?? 0);
                    if ($lastChange === 0 && $durationSec > 0) {
                        $lastChange = $now - $durationSec;
                    }

                    if ($lastChange === 0 || $lastChange <= $startTime) {
                        $okSec = ($state === 0) ? $seconds : 0;
                        $warnSec = ($state === 1) ? $seconds : 0;
                        $critSec = ($state === 2) ? $seconds : 0;
                        $unkSec  = ($state === 3) ? $seconds : 0;
                    } else {
                        $inCurrentState = min($seconds, max(0, $now - $lastChange));
                        $priorTime = max(0, $seconds - $inCurrentState);

                        if ($state === 0) {
                            $okSec = $inCurrentState;
                            $critSec = $priorTime;
                            $warnSec = 0;
                            $unkSec = 0;
                        } elseif ($state === 1) {
                            $warnSec = $inCurrentState;
                            $okSec = $priorTime;
                            $critSec = 0;
                            $unkSec = 0;
                        } elseif ($state === 2) {
                            $critSec = $inCurrentState;
                            $okSec = $priorTime;
                            $warnSec = 0;
                            $unkSec = 0;
                        } else {
                            $unkSec = $inCurrentState;
                            $okSec = $priorTime;
                            $critSec = 0;
                            $warnSec = 0;
                        }
                    }

                    $availPct = $seconds > 0 ? round(($okSec / $seconds) * 100, 2) : 100.0;
                    $availPct = max(0.0, min(100.0, $availPct));

                    $totalAvailableSeconds += $okSec;
                    $totalTotalSeconds += $seconds;

                    $currentStateStr = match ($state) {
                        0 => 'OK',
                        1 => 'WARNING',
                        2 => 'CRITICAL',
                        default => 'UNKNOWN'
                    };

                    $results[] = [
                        'type' => 'service',
                        'host_name' => $hostName,
                        'service_description' => $desc,
                        'current_state' => $currentStateStr,
                        'avail_pct' => $availPct,
                        'ok_pct' => round(($okSec / $seconds) * 100, 2),
                        'crit_pct' => round(($critSec / $seconds) * 100, 2),
                        'warn_pct' => round(($warnSec / $seconds) * 100, 2),
                        'unk_pct' => round(($unkSec / $seconds) * 100, 2),
                        'plugin_output' => $s['plugin_output'] ?? ''
                    ];
                }
            }
        }

        $overallPct = ($totalTotalSeconds > 0)
            ? round(($totalAvailableSeconds / $totalTotalSeconds) * 100, 2)
            : 100.0;

        $totalItems = count($results);
        $totalPages = max(1, (int)ceil($totalItems / $limit));
        $page = max(1, min($page, $totalPages));
        $offset = ($page - 1) * $limit;
        $pageItems = array_slice($results, $offset, $limit);

        return [
            'success' => true,
            'range' => $range,
            'type' => $type,
            'selected_host' => $host,
            'selected_service' => $service,
            'selected_hostgroup' => $hostgroup,
            'selected_state' => $stateFilter,
            'start_datetime' => date('Y-m-d H:i:s', $startTime),
            'end_datetime' => date('Y-m-d H:i:s', $endTime),
            'overall_avail_pct' => $overallPct,
            'total_items' => $totalItems,
            'page' => $page,
            'total_pages' => $totalPages,
            'limit' => $limit,
            'items' => $pageItems
        ];
    }
}
