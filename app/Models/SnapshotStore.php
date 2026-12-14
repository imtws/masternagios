<?php

/**
 * 인스턴스별 수집 결과 저장소.
 *
 *   data/instances/<instance_id>/snapshot.json  원격 JSON CGI 응답(디코드한 값 그대로)
 *   data/instances/<instance_id>/view.json      snapshot을 화면용으로 변환한 결과 (RemoteNagiosParser)
 *   data/instances/<instance_id>/meta.json      수집 상태(마지막 성공·시도 시각, 오류, 버전 등)
 *
 * 두 파일 모두 AtomicFile로 교체 저장한다. 수집 실패 시에는 meta.json만 갱신하고
 * snapshot.json은 이전 것을 그대로 둔다.
 */
class SnapshotStore {
    public const FORMAT = 1;

    private string $baseDir;

    public function __construct(?string $dataDir = null) {
        $this->baseDir = ($dataDir ?? AppConfig::dataDir()) . '/instances';
    }

    public function dir(string $instanceId): string {
        if (!InstanceRepository::isValidId($instanceId)) {
            throw new InvalidArgumentException("잘못된 instance_id: {$instanceId}");
        }
        return $this->baseDir . '/' . $instanceId;
    }

    public function readSnapshot(string $instanceId): ?array {
        return AtomicFile::readJson($this->dir($instanceId) . '/snapshot.json');
    }

    public function writeSnapshot(string $instanceId, array $snapshot): void {
        AtomicFile::writeJson($this->dir($instanceId) . '/snapshot.json', $snapshot, 0640);
    }

    /** 화면용 변환 결과 (RemoteNagiosParser 결과). 수집기가 snapshot과 함께 만든다. */
    public function readView(string $instanceId): ?array {
        return AtomicFile::readJson($this->dir($instanceId) . '/' . self::viewFile());
    }

    public function writeView(string $instanceId, array $view): void {
        AtomicFile::writeJson($this->dir($instanceId) . '/' . self::viewFile(), $view, 0640);
    }

    /** 개발판(/dev)은 판정 기준이 다를 수 있어 화면용 캐시를 따로 쓴다. */
    private static function viewFile(): string {
        return defined('MASTERNAGIOS_VARIANT') ? 'view-' . MASTERNAGIOS_VARIANT . '.json' : 'view.json';
    }

    public function readMeta(string $instanceId): array {
        return AtomicFile::readJson($this->dir($instanceId) . '/meta.json') ?? [];
    }

    public function writeMeta(string $instanceId, array $meta): void {
        AtomicFile::writeJson($this->dir($instanceId) . '/meta.json', $meta, 0640, true);
    }

    public function snapshotMtime(string $instanceId): int {
        $f = $this->dir($instanceId) . '/snapshot.json';
        clearstatcache(true, $f);
        return is_file($f) ? (int)filemtime($f) : 0;
    }

    public function delete(string $instanceId): void {
        AtomicFile::removeTree($this->dir($instanceId));
    }

    /** meta에 stale 판정을 붙여 돌려준다 (화면 표시용). */
    public static function withStaleFlag(array $meta, ?int $now = null): array {
        $now ??= time();
        $staleAfter = (int)AppConfig::get('stale_after_sec');
        $last = (int)($meta['last_success'] ?? 0);
        $meta['stale'] = $last === 0 || ($now - $last) > $staleAfter;
        $meta['stale_after_sec'] = $staleAfter;
        return $meta;
    }
}
