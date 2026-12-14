<?php

/**
 * 여러 원격 Nagios 인스턴스의 스냅샷을 하나의 getData() 결과로 합친다.
 *
 * - 인스턴스별 결과는 RemoteNagiosParser(= 기존 mergeData)로 만들고,
 *   스냅샷이 바뀔 때만 다시 계산한다 (data/cache/<instance_id>.json).
 * - 고객사마다 같은 호스트명·호스트그룹명이 있을 수 있으므로 내부 키를
 *   "instance_id::host_name", "instance_id::hostgroup_name"으로 바꾸고,
 *   모든 항목에 instance_id, instance_name, customer, target_key 필드를 붙인다.
 * - 마지막 수집 성공 후 stale_after_sec(기본 3분)가 지난 인스턴스는 stale:
 *   항목에 collect_stale=1을 붙이고, 전체 집계의 up/ok/problems에서 빼서 stale 항목으로 센다.
 *   인스턴스별 집계(instances[].tactical)는 마지막 값을 그대로 둔다.
 * - 반환 구조는 기존 NagiosParser::getData()와 같게 유지한다 (instances, stale 항목 추가).
 */
class MultiInstanceParser {
    public const SEP = '::';
    /** view.json 형식 버전. 변환 결과 구조를 바꾸면 올린다 (예전 view.json은 다시 만든다). */
    public const VIEW_FORMAT = 101; // 개발판: 본판 view.json(1)과 섞이지 않게

    private InstanceRepository $repo;
    private SnapshotStore $store;
    private string $cacheDir;
    private int $resultTtl;

    public function __construct(?InstanceRepository $repo = null, ?SnapshotStore $store = null, ?string $cacheDir = null, int $resultTtl = 3) {
        $this->repo = $repo ?? new InstanceRepository();
        $this->store = $store ?? new SnapshotStore();
        $this->cacheDir = $cacheDir ?? AppConfig::dataDir() . '/cache';
        $this->resultTtl = $resultTtl;
    }

    public static function key(string $instanceId, string $name): string {
        return $instanceId . self::SEP . $name;
    }

    /** "inst::name" → [instance_id, name]. 구분자가 없으면 [null, 원래 값] */
    public static function splitKey(string $key): array {
        $pos = strpos($key, self::SEP);
        return $pos === false ? [null, $key] : [substr($key, 0, $pos), substr($key, $pos + strlen(self::SEP))];
    }

    public function getData(): array {
        $now = time();
        $instances = $this->repo->enabled();

        // 짧은 결과 캐시: 스냅샷·stale 상태·인스턴스 목록이 같으면 재사용 (기존 2초 캐시와 같은 역할)
        $sig = [];
        $metas = [];
        foreach ($instances as $id => $inst) {
            $meta = SnapshotStore::withStaleFlag($this->store->readMeta($id), $now);
            $metas[$id] = $meta;
            $sig[] = [$id, $inst['updated_at'] ?? 0, $this->store->snapshotMtime($id), $meta['stale'], $meta['last_attempt'] ?? 0];
        }
        $sigHash = sha1(json_encode($sig));
        $resultFile = $this->cacheDir . '/combined' . (defined('MASTERNAGIOS_VARIANT') ? '-' . MASTERNAGIOS_VARIANT : '') . '.json';
        $cached = AtomicFile::readJson($resultFile);
        if ($cached && ($cached['_sig'] ?? '') === $sigHash && $now - (int)($cached['timestamp'] ?? 0) <= $this->resultTtl) {
            unset($cached['_sig']);
            return $cached;
        }

        $data = $this->combine($instances, $metas, $now);
        try {
            AtomicFile::writeJson($resultFile, $data + ['_sig' => $sigHash], 0640);
        } catch (Throwable $e) {
            // 캐시를 못 써도 화면은 동작해야 한다.
        }
        return $data;
    }

    /**
     * 인스턴스 하나의 mergeData 결과.
     * 수집기가 만든 view.json이 마지막 성공 수집분이면 그대로 쓴다.
     * 없거나 오래됐으면(수집기 업그레이드 직후 등) 스냅샷에서 직접 변환한다.
     */
    private function instanceData(string $id, array $meta): ?array {
        $view = $this->store->readView($id);
        if ($view && ($view['_format'] ?? 0) === self::VIEW_FORMAT
            && (int)($view['_collected_at'] ?? -1) === (int)($meta['last_success'] ?? -2)) {
            return $view;
        }
        if ($this->store->snapshotMtime($id) === 0) return null;
        $snapshot = $this->store->readSnapshot($id);
        if (!$snapshot) return null;
        $data = (new RemoteNagiosParser())->parseSnapshot($snapshot);
        $data['_format'] = self::VIEW_FORMAT;
        $data['_collected_at'] = (int)($snapshot['collected_at'] ?? 0);
        unset($snapshot);
        try {
            if ($data['_collected_at'] === (int)($meta['last_success'] ?? -2)) {
                $this->store->writeView($id, $data);
            }
        } catch (Throwable $e) {
        }
        return $data;
    }

    private static function emptyTactical(): array {
        return [
            'hosts' => ['total' => 0, 'up' => 0, 'down' => 0, 'unreachable' => 0, 'pending' => 0, 'problems' => 0, 'stale' => 0],
            'services' => ['total' => 0, 'ok' => 0, 'warning' => 0, 'critical' => 0, 'unknown' => 0, 'pending' => 0, 'problems' => 0, 'stale' => 0],
            'problems' => [
                'total' => 0, 'total_hosts' => 0, 'total_services' => 0,
                'actionable_total' => 0, 'actionable_hosts' => 0, 'actionable_services' => 0,
                'muted_notif' => 0, 'check_off' => 0, 'in_downtime' => 0, 'acknowledged' => 0,
                'soft' => 0, 'out_of_period' => 0, 'global_off' => 0,
            ],
        ];
    }

    private function combine(array $instances, array $metas, int $now): array {
        $merger = new NagiosStateMerger();
        $tactical = self::emptyTactical();
        $out = [
            'hosts' => [], 'hostgroups' => [],
            'downtimes' => ['host' => [], 'service' => []],
            'comments' => ['host' => [], 'service' => []],
            'timeperiods' => [], 'instances' => [],
            'programstatus' => [], 'info' => [],
        ];

        uasort($instances, static fn($a, $b) => [$a['customer'], $a['name']] <=> [$b['customer'], $b['name']]);

        foreach ($instances as $id => $inst) {
            $meta = $metas[$id];
            $stale = (bool)$meta['stale'];
            $data = $this->instanceData($id, $meta);
            $tag = [
                'instance_id' => $id,
                'instance_name' => (string)$inst['name'],
                'customer' => (string)$inst['customer'],
                'collect_stale' => $stale ? 1 : 0,
            ];

            $out['instances'][] = [
                'instance_id' => $id,
                'name' => $inst['name'],
                'customer' => $inst['customer'],
                'color' => (string)($inst['color'] ?? ''),
                'short_name' => (string)($inst['short_name'] ?? ''),
                'stale' => $stale,
                'has_data' => $data !== null,
                'last_success' => $meta['last_success'] ?? null,
                'last_attempt' => $meta['last_attempt'] ?? null,
                'last_error' => $meta['last_error'] ?? null,
                'objects_error' => $meta['objects_error'] ?? null,
                'objects_collected_at' => $meta['objects_collected_at'] ?? null,
                'consecutive_failures' => (int)($meta['consecutive_failures'] ?? 0),
                'last_duration_ms' => $meta['last_duration_ms'] ?? null,
                'nagios_version' => $data['info']['version'] ?? ($meta['nagios_version'] ?? null),
                'collected_at' => $data['_collected_at'] ?? null,
                'hosts' => $data ? count($data['hosts']) : 0,
                'services' => $data ? $data['tactical']['services']['total'] : 0,
                'hostgroups' => $data ? count($data['hostgroups']) : 0,
                'tactical' => $data['tactical'] ?? null,
                'programstatus' => ($data['programstatus'] ?? [])
                    // Nagios 3.x status.dat에는 last_data_update가 없다. status.dat을 쓴 시각으로 대신한다.
                    + (!empty($data['info']['created']) ? ['last_data_update' => $data['info']['created']] : []),
                'source' => $meta['source'] ?? NagiosJsonClient::SOURCE_JSONCGI,
            ];
            if ($data === null) continue;

            // 집계 합산 (stale 인스턴스는 stale 항목으로만)
            if ($stale) {
                $tactical['hosts']['total'] += $data['tactical']['hosts']['total'];
                $tactical['hosts']['stale'] += $data['tactical']['hosts']['total'];
                $tactical['services']['total'] += $data['tactical']['services']['total'];
                $tactical['services']['stale'] += $data['tactical']['services']['total'];
            } else {
                foreach (['hosts', 'services', 'problems'] as $sec) {
                    foreach ($data['tactical'][$sec] as $k => $v) {
                        $tactical[$sec][$k] = ($tactical[$sec][$k] ?? 0) + (int)$v;
                    }
                }
            }

            $hgKeysByName = [];
            foreach ($data['hostgroups'] as $hgName => $_) {
                $hgKeysByName[$hgName] = self::key($id, (string)$hgName);
            }

            // 호스트·서비스
            $hostsByName = [];
            foreach ($data['hosts'] as $hostName => $h) {
                $hostName = (string)$hostName;
                $hKey = self::key($id, $hostName);
                $h = $tag + $h;
                $h['target_key'] = $hKey;
                $h['hostgroup_keys'] = array_map(static fn($n) => $hgKeysByName[$n] ?? self::key($id, (string)$n), $h['hostgroups'] ?? []);
                // 지속 시간은 캐시 시점이 아니라 지금 기준으로 다시 계산
                $h['duration_sec'] = $h['last_state_change'] > 0 ? max(0, $now - (int)$h['last_state_change']) : 0;
                $h['duration_str'] = $merger->formatDurationPublic($h['duration_sec']);
                foreach ($h['services'] as &$s) {
                    $s = $tag + $s;
                    $s['host_target_key'] = $hKey;
                    $s['target_key'] = $hKey . self::SEP . $s['service_description'];
                    $s['hostgroup_keys'] = $h['hostgroup_keys'];
                    $s['duration_sec'] = $s['last_state_change'] > 0 ? max(0, $now - (int)$s['last_state_change']) : 0;
                    $s['duration_str'] = $merger->formatDurationPublic($s['duration_sec']);
                }
                unset($s);
                $out['hosts'][$hKey] = $h;
                $hostsByName[$hostName] = $hKey;
            }

            // 호스트그룹: 소속 호스트는 위에서 태그를 붙인 호스트로 다시 채운다
            foreach ($data['hostgroups'] as $hgName => $hg) {
                $hgKey = $hgKeysByName[$hgName];
                $hg = $tag + $hg;
                $hg['hostgroup_key'] = $hgKey;
                $members = [];
                foreach ($hg['hosts'] as $mh) {
                    $k = $hostsByName[$mh['host_name']] ?? null;
                    if ($k !== null) $members[] = $out['hosts'][$k];
                }
                $hg['hosts'] = $members;
                if ($stale) $hg['counts']['stale'] = true;
                $out['hostgroups'][$hgKey] = $hg;
            }

            foreach (['downtimes', 'comments'] as $sec) {
                foreach (['host', 'service'] as $kind) {
                    foreach ($data[$sec][$kind] as $row) {
                        $row = $tag + $row;
                        $row['host_target_key'] = self::key($id, (string)($row['host_name'] ?? ''));
                        $row['hostgroup_keys'] = array_map(static fn($n) => $hgKeysByName[$n] ?? self::key($id, (string)$n), $row['hostgroups'] ?? []);
                        $out[$sec][$kind][] = $row;
                    }
                }
            }

            foreach ($data['timeperiods'] as $tpName => $tp) {
                $out['timeperiods'][self::key($id, (string)$tpName)] = $tag + $tp;
            }

            if (!$out['programstatus']) {
                $out['programstatus'] = $data['programstatus'];
                $out['info'] = $data['info'];
            }
        }

        $out['tactical'] = $tactical;
        $out['commands'] = [];
        $out['contacts'] = [];
        $out['contactgroups'] = [];
        $out['timestamp'] = $now;
        $out['timestamp_str'] = date('Y-m-d H:i:s', $now);
        return $out;
    }
}
