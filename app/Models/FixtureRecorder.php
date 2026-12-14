<?php

/**
 * "원본 응답 저장": 수집기가 호출하는 JSON CGI 9종의 응답 본문을 가공하지 않고
 * data/fixtures/<instance_id>/ 에 저장한다. 필드 매핑 검증과 fixture 모드에 쓴다.
 *
 *   statusjson_programstatus.json, statusjson_hostlist.json, ... objectjson_timeperiodlist.json
 *   manifest.json  요청 URL(계정 정보 없음), HTTP 코드, 응답 시간, 크기, 오류
 *
 * 실패한 요청도 본문이 있으면 저장한다 (오류 응답 형식 확인용).
 */
class FixtureRecorder {
    private string $baseDir;

    public function __construct(?string $dataDir = null) {
        $this->baseDir = ($dataDir ?? AppConfig::dataDir()) . '/fixtures';
    }

    public function dir(string $instanceId): string {
        if (!InstanceRepository::isValidId($instanceId)) {
            throw new InvalidArgumentException("잘못된 instance_id: {$instanceId}");
        }
        return $this->baseDir . '/' . $instanceId;
    }

    public static function fileName(string $queryKey): string {
        // 'status.hostlist' -> 'statusjson_hostlist.json'
        // 내보내기 방식: 'export.status' -> 'status.dat', 'export.objects' -> 'objects.cache', 'export.info' -> 'export_info.json'
        $export = ['export.status' => 'status.dat', 'export.objects' => 'objects.cache', 'export.info' => 'export_info.json'];
        if (isset($export[$queryKey])) return $export[$queryKey];
        [$kind, $query] = explode('.', $queryKey, 2);
        return ($kind === 'status' ? 'statusjson' : 'objectjson') . '_' . $query . '.json';
    }

    public function readManifest(string $instanceId): ?array {
        return AtomicFile::readJson($this->dir($instanceId) . '/manifest.json');
    }

    public function record(array $instance, string $password, NagiosJsonClient $client): array {
        $id = $instance['instance_id'];
        $export = NagiosJsonClient::source($instance) === NagiosJsonClient::SOURCE_EXPORT;
        $queries = $export
            ? ['export.info' => NagiosJsonClient::EXPORT_INFO_QUERY] + NagiosJsonClient::EXPORT_STATUS_QUERIES + NagiosJsonClient::EXPORT_OBJECT_QUERIES
            : NagiosJsonClient::STATUS_QUERIES + NagiosJsonClient::OBJECT_QUERIES;
        $requests = [];
        foreach ($queries as $qk => [$cgi, $params]) {
            $requests[$qk] = NagiosJsonClient::requestFor($instance, $password, $cgi, $params);
        }
        $results = $client->fetchAll($requests);

        $dir = $this->dir($id);
        AtomicFile::ensureDir($dir);
        $files = [];
        foreach ($results as $qk => $r) {
            $file = self::fileName($qk);
            if ($r['bytes'] > 0) {
                AtomicFile::write($dir . '/' . $file, $r['body'], 0640);
            } elseif (is_file($dir . '/' . $file)) {
                @unlink($dir . '/' . $file); // 이전 응답이 남아 이번 결과로 오해되지 않게
            }
            $files[$qk] = [
                'file' => $r['bytes'] > 0 ? $file : null,
                'url' => $r['url'],
                'ok' => $r['ok'],
                'http_code' => $r['http_code'],
                'elapsed_ms' => $r['elapsed_ms'],
                'bytes' => $r['bytes'],
                'error' => $r['error'],
            ];
        }

        $manifest = [
            'instance_id' => $id,
            'instance_name' => $instance['name'],
            'customer' => $instance['customer'],
            'base_url' => $instance['base_url'],
            'saved_at' => time(),
            'saved_at_str' => date('Y-m-d H:i:s'),
            'source' => NagiosJsonClient::source($instance),
            'nagios_version' => $export
                ? (($results['export.info']['json']['nagios_version'] ?? '') ?: null)
                : NagiosJsonClient::extractVersion($results['status.programstatus']['json'] ?? null),
            'all_ok' => !in_array(false, array_column($files, 'ok'), true),
            'files' => $files,
        ];
        AtomicFile::writeJson($dir . '/manifest.json', $manifest, 0640, true);
        return $manifest + ['dir' => $dir];
    }
}
