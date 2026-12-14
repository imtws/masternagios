<?php

/**
 * 원격 Nagios 수집기. bin/collect.php가 cron(1분)으로 실행한다.
 *
 * 1차: 모든 인스턴스의 statusjson 5종 + (주기가 된 인스턴스만) objectjson 4종을 병렬 요청.
 * 2차: 1차에서 받은 programstatus의 프로그램 시작 시각이 저장된 설정 정보의 시작 시각과
 *      다르면(재시작·reload) objectjson을 바로 다시 요청.
 *
 * - 상태 정보 5종 중 하나라도 실패하면 그 인스턴스는 실패: snapshot은 그대로, meta만 갱신.
 * - 설정 정보 수집이 실패하면 마지막 성공본을 계속 쓴다(objects_error 기록, 다음 실행에 재시도).
 *   마지막 성공본이 없으면 호스트를 만들 수 없으므로 실패 처리.
 */
class Collector {
    private InstanceRepository $repo;
    private SnapshotStore $store;
    private NagiosJsonClient $client;
    private ?SecretBox $secretBox = null;
    private int $objectsRefreshSec;

    public function __construct(?InstanceRepository $repo = null, ?SnapshotStore $store = null, ?NagiosJsonClient $client = null) {
        $this->repo = $repo ?? new InstanceRepository();
        $this->store = $store ?? new SnapshotStore();
        $this->client = $client ?? new NagiosJsonClient((int)AppConfig::get('collect_timeout'));
        $this->objectsRefreshSec = (int)AppConfig::get('objects_refresh_sec');
    }

    /**
     * 실행 잠금. 이미 실행 중이면 null.
     * @return resource|null
     */
    public static function acquireLock(?string $dataDir = null) {
        $dataDir ??= AppConfig::dataDir();
        AtomicFile::ensureDir($dataDir);
        $lockFile = $dataDir . '/collector.lock';
        $fh = fopen($lockFile, 'c');
        if ($fh === false) {
            throw new RuntimeException("잠금 파일을 열 수 없습니다: {$lockFile}");
        }
        @chmod($lockFile, 0600);
        if (!flock($fh, LOCK_EX | LOCK_NB)) {
            fclose($fh);
            return null;
        }
        return $fh;
    }

    /**
     * @param string[]|null $onlyIds 지정하면 해당 인스턴스만 (사용 여부 무관)
     * @return array<string, array> instance_id => 결과 요약
     */
    public function run(?array $onlyIds = null, bool $forceObjects = false): array {
        $instances = $onlyIds === null
            ? $this->repo->enabled()
            : array_intersect_key($this->repo->all(), array_flip($onlyIds));

        $now = time();
        $ctx = [];       // instance_id => 작업 상태
        $requests = [];

        foreach ($instances as $id => $inst) {
            $c = [
                'instance' => $inst,
                'started' => microtime(true),
                'prev_snapshot' => $this->store->readSnapshot($id),
                'prev_meta' => $this->store->readMeta($id),
                'password' => null,
                'error' => null,
                'objects_requested' => false,
                'results' => [],
            ];
            try {
                $c['password'] = $this->secretBox()->decrypt((string)($inst['password_enc'] ?? ''));
            } catch (Throwable $e) {
                $c['error'] = '비밀번호 복호화 실패: ' . $e->getMessage();
                $ctx[$id] = $c;
                continue;
            }

            foreach (NagiosJsonClient::statusQueriesFor($inst) as $qk => [$cgi, $params]) {
                $requests["{$id}|{$qk}"] = NagiosJsonClient::requestFor($inst, $c['password'], $cgi, $params);
            }
            if ($forceObjects || $this->objectsDue($c['prev_snapshot'], $now)) {
                $c['objects_requested'] = true;
                $c['objects_reason'] = $forceObjects ? 'forced' : (empty($c['prev_snapshot']['objects']) ? 'initial' : 'interval');
                foreach (NagiosJsonClient::objectQueriesFor($inst) as $qk => [$cgi, $params]) {
                    $requests["{$id}|{$qk}"] = NagiosJsonClient::requestFor($inst, $c['password'], $cgi, $params);
                }
            }
            $ctx[$id] = $c;
        }

        // 1차 요청
        $this->dispatch($requests, $ctx);

        // 2차 요청: 재시작·reload 감지
        $requests = [];
        foreach ($ctx as $id => &$c) {
            if ($c['error'] !== null || $c['objects_requested']) continue;
            if (!$this->statusOk($c)) continue;
            $ps = $this->programStartOf($c);
            $objPs = $c['prev_snapshot']['objects_program_start'] ?? null;
            if ($ps !== null && $ps !== $objPs) {
                $c['objects_requested'] = true;
                $c['objects_reason'] = 'program_start_changed';
                foreach (NagiosJsonClient::objectQueriesFor($c['instance']) as $qk => [$cgi, $params]) {
                    $requests["{$id}|{$qk}"] = NagiosJsonClient::requestFor($c['instance'], $c['password'], $cgi, $params);
                }
            }
        }
        unset($c);
        if ($requests) {
            $this->dispatch($requests, $ctx);
        }

        $summary = [];
        foreach ($ctx as $id => $c) {
            $summary[$id] = $this->finalize($id, $c, $now);
        }
        return $summary;
    }

    private function secretBox(): SecretBox {
        return $this->secretBox ??= new SecretBox();
    }

    private function objectsDue(?array $prevSnapshot, int $now): bool {
        if (empty($prevSnapshot['objects'])) return true;
        $age = $now - (int)($prevSnapshot['objects_collected_at'] ?? 0);
        return $age >= $this->objectsRefreshSec;
    }

    private function dispatch(array $requests, array &$ctx): void {
        foreach ($this->client->fetchAll($requests) as $key => $res) {
            [$id, $qk] = explode('|', $key, 2);
            // JSON CGI는 디코드한 json만 보관한다 (메모리 절약). 내보내기 원문은 본문이 곧 데이터다.
            if ($res['json'] !== null || !$res['ok']) unset($res['body']);
            $ctx[$id]['results'][$qk] = $res;
        }
    }

    private static function isExport(array $c): bool {
        return NagiosJsonClient::source($c['instance']) === NagiosJsonClient::SOURCE_EXPORT;
    }

    /** 내보내기 방식: 받은 status.dat 원문을 한 번만 파싱해 둔다. */
    private static function parsedStatus(array &$c): array {
        if (!isset($c['parsed_status'])) {
            $c['parsed_status'] = NagiosParser::parseStatusText((string)($c['results']['export.status']['body'] ?? ''));
        }
        return $c['parsed_status'];
    }

    /** 프로그램 시작 시각 (재시작·reload 감지용, 원래 단위 그대로) */
    private function programStartOf(array &$c): ?string {
        if (self::isExport($c)) {
            $v = self::parsedStatus($c)['programstatus']['program_start'] ?? null;
            return (is_scalar($v) && $v !== '') ? (string)$v : null;
        }
        return NagiosJsonClient::extractProgramStart($c['results']['status.programstatus']['json'] ?? null);
    }

    private function statusOk(array $c): bool {
        foreach (array_keys(NagiosJsonClient::statusQueriesFor($c['instance'])) as $qk) {
            if (empty($c['results'][$qk]['ok'])) return false;
        }
        return true;
    }

    /** 실패한 요청들의 오류 메시지를 "query: 오류" 형식으로 */
    private static function errorsOf(array $results, array $keys): array {
        $errs = [];
        foreach ($keys as $qk) {
            $r = $results[$qk] ?? null;
            if ($r === null) {
                $errs[] = "{$qk}: 응답 없음";
            } elseif (empty($r['ok'])) {
                $errs[] = "{$qk}: " . ($r['error'] ?? '알 수 없는 오류');
            }
        }
        return $errs;
    }

    private function finalize(string $id, array $c, int $now): array {
        $statusKeys = array_keys(NagiosJsonClient::statusQueriesFor($c['instance']));
        $objectKeys = array_keys(NagiosJsonClient::objectQueriesFor($c['instance']));
        $export = self::isExport($c);
        $prevMeta = $c['prev_meta'];
        $prevSnap = $c['prev_snapshot'];
        $durationMs = (int)round((microtime(true) - $c['started']) * 1000);
        $results = $c['results'];

        $meta = array_merge($prevMeta, [
            'instance_id' => $id,
            'last_attempt' => $now,
            'last_duration_ms' => $durationMs,
        ]);

        $error = $c['error'];
        if ($error === null) {
            $errs = self::errorsOf($results, $statusKeys);
            if (!$errs && $export && empty(self::parsedStatus($c)['programstatus'])) {
                $errs[] = 'export.status: status.dat에 programstatus가 없습니다.';
            }
            if ($errs) $error = implode("\n", $errs);
        }

        $objects = null;
        $objectsCollectedAt = null;
        $objectsProgramStart = null;
        $objectsError = null;
        $objectsFresh = false;  // 이번 실행에서 설정 정보를 새로 받았는지
        $programStart = null;

        if ($error === null) {
            $programStart = $this->programStartOf($c);

            if ($c['objects_requested']) {
                $oerrs = self::errorsOf($results, $objectKeys);
                if (!$oerrs) {
                    $objects = [];
                    if ($export) {
                        $objects['objects_cache'] = $results['export.objects']['body'];
                    } else {
                        foreach ($objectKeys as $qk) {
                            $objects[substr($qk, strlen('object.'))] = $results[$qk]['json'];
                        }
                    }
                    $objectsCollectedAt = $now;
                    $objectsProgramStart = $programStart;
                    $objectsFresh = true;
                } else {
                    $objectsError = implode("\n", $oerrs);
                }
            }
            if ($objects === null) {
                if (!empty($prevSnap['objects'])) {
                    $objects = $prevSnap['objects'];
                    $objectsCollectedAt = $prevSnap['objects_collected_at'] ?? null;
                    $objectsProgramStart = $prevSnap['objects_program_start'] ?? null;
                } else {
                    $error = '설정 정보(' . ($export ? 'objects.cache' : 'objectjson') . ') 수집 실패, 이전 값 없음' . ($objectsError ? "\n" . $objectsError : '');
                }
            }
        }

        if ($error !== null) {
            $meta['last_error'] = $error;
            $meta['last_error_at'] = $now;
            $meta['consecutive_failures'] = (int)($prevMeta['consecutive_failures'] ?? 0) + 1;
            $this->store->writeMeta($id, $meta);
            return ['ok' => false, 'error' => $error, 'duration_ms' => $durationMs, 'objects_refreshed' => false];
        }

        $status = [];
        if ($export) {
            $status['status_dat'] = $results['export.status']['body'];
        } else {
            foreach ($statusKeys as $qk) {
                $status[substr($qk, strlen('status.'))] = $results[$qk]['json'];
            }
        }

        $snapshot = [
            'format' => SnapshotStore::FORMAT,
            'source' => NagiosJsonClient::source($c['instance']),
            'instance_id' => $id,
            'collected_at' => $now,
            'status' => $status,
            'objects' => $objects,
            'objects_collected_at' => $objectsCollectedAt,
            'objects_program_start' => $objectsProgramStart,
        ];
        $this->store->writeSnapshot($id, $snapshot);

        // 화면용 변환은 여기(CLI)서 미리 해 둔다. 웹 요청이 큰 원본 스냅샷을 디코딩하지 않게 하기 위해서다.
        $viewError = null;
        try {
            $view = (new RemoteNagiosParser())->parseSnapshot($snapshot);
            $view['_format'] = MultiInstanceParser::VIEW_FORMAT;
            $view['_collected_at'] = $now;
            $this->store->writeView($id, $view);
            unset($view);
        } catch (Throwable $e) {
            $viewError = '화면용 변환 실패: ' . $e->getMessage();
        }

        $objectsRefreshed = $objectsFresh;
        $meta = array_merge($meta, [
            'last_success' => $now,
            'last_error' => null,
            'consecutive_failures' => 0,
            'nagios_version' => $export
                ? ((self::parsedStatus($c)['info']['version'] ?? null) ?: null)
                : NagiosJsonClient::extractVersion($status['programstatus']),
            'source' => NagiosJsonClient::source($c['instance']),
            'program_start' => $programStart,
            'objects_collected_at' => $objectsCollectedAt,
            'objects_error' => $objectsError,
            'view_error' => $viewError,
            'objects_error_at' => $objectsError !== null ? $now : ($prevMeta['objects_error_at'] ?? null),
            'objects_refresh_reason' => $objectsRefreshed ? ($c['objects_reason'] ?? 'interval') : ($prevMeta['objects_refresh_reason'] ?? null),
            'counts' => $export ? self::exportCounts(self::parsedStatus($c)) : self::roughCounts($status),
            'response_ms' => array_map(static fn($r) => $r['elapsed_ms'] ?? null, $results),
        ]);
        if ($objectsError === null) {
            $meta['objects_error_at'] = null;
        }
        $this->store->writeMeta($id, $meta);

        return [
            'ok' => true,
            'error' => null,
            'duration_ms' => $durationMs,
            'objects_refreshed' => $objectsRefreshed,
            'objects_error' => $objectsError,
        ];
    }

    private static function exportCounts(array $parsed): array {
        $svc = 0;
        foreach ($parsed['servicestatus'] ?? [] as $perHost) $svc += count($perHost);
        return ['hosts' => count($parsed['hoststatus'] ?? []), 'services' => $svc];
    }

    /**
     * 관리 화면 표시용 대략 건수 (잠정).
     * hostlist·servicelist의 data 아래가 이름을 키로 한 맵이라는 가정. 실제 응답 확인 후 확정하고,
     * 화면 집계는 다음 단계의 RemoteNagiosParser 결과를 쓴다.
     */
    private static function roughCounts(array $status): array {
        $hosts = $status['hostlist']['data']['hostlist'] ?? null;
        $svcs = $status['servicelist']['data']['servicelist'] ?? null;
        $svcCount = null;
        if (is_array($svcs)) {
            $svcCount = 0;
            foreach ($svcs as $perHost) {
                $svcCount += is_array($perHost) ? count($perHost) : 0;
            }
        }
        return [
            'hosts' => is_array($hosts) ? count($hosts) : null,
            'services' => $svcCount,
        ];
    }
}
