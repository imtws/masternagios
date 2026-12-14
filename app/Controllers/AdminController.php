<?php

/**
 * 원격 서버 관리 API (admin/api.php 전용. 기존 api.php의 Router에서는 호출할 수 없다).
 *
 * 접근 제어
 *  1) SSO로 로그인해야 한다 (Auth).
 *  2) 사용자 ID(sub)가 config의 admin_users에 있어야 한다 (비어 있으면 전부 거부).
 *  3) 상태를 바꾸는 요청은 POST + JSON + X-Requested-With 헤더를 요구한다 (CSRF 방지).
 */
class AdminController {
    private const ROUTES = [
        'list'          => ['GET', 'list'],
        'test'          => ['POST', 'test'],
        'save'          => ['POST', 'save'],
        'delete'        => ['POST', 'delete'],
        'save_fixtures' => ['POST', 'saveFixtures'],
        'set_enabled'   => ['POST', 'setEnabled'],
        'collect_now'   => ['POST', 'collectNow'],
        'audit_logs'    => ['GET', 'auditLogs'],
    ];

    private Request $request;
    private InstanceRepository $repo;
    private SnapshotStore $store;
    private NagiosAudit $audit;
    private string $user = '';

    public function __construct(Request $request) {
        $this->request = $request;
        $this->repo = new InstanceRepository();
        $this->store = new SnapshotStore();
        $this->audit = new NagiosAudit(AppConfig::dataDir() . '/audit.json');
    }

    /** 로그인한 사용자가 관리자면 감사 로그에 남길 이름을, 아니면 null을 돌려준다. */
    public static function currentAdmin(): ?string {
        $user = Auth::user();
        if ($user === null) return null;
        if (empty($user['dev']) && !in_array($user['sub'], (array)AppConfig::get('admin_users'), true)) return null;
        return Auth::label($user);
    }

    public function dispatch(): void {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');

        $user = self::currentAdmin();
        if ($user === null) {
            Response::error('관리자 권한이 없습니다. (사용자 ID가 config.local.php의 admin_users에 있어야 합니다)', 403);
            return;
        }
        $this->user = $user;

        $action = $this->request->getAction();
        if (!isset(self::ROUTES[$action])) {
            Response::error("알 수 없는 관리 액션입니다: {$action}", 404);
            return;
        }
        [$method, $handler] = self::ROUTES[$action];
        if ($this->request->getMethod() !== $method) {
            Response::error("{$method} 요청만 허용합니다.", 405);
            return;
        }
        if ($method === 'POST' && !$this->isSameOriginAjax()) {
            Response::error('허용되지 않은 요청입니다.', 403);
            return;
        }

        try {
            $this->$handler();
        } catch (InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        } catch (Throwable $e) {
            Response::error('처리 중 오류: ' . $e->getMessage(), 500);
        }
    }

    private function isSameOriginAjax(): bool {
        if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'masternagios') return false;
        if (!str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) return false;
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        if ($origin !== '') {
            $host = $_SERVER['HTTP_HOST'] ?? '';
            if (parse_url($origin, PHP_URL_HOST) . (parse_url($origin, PHP_URL_PORT) ? ':' . parse_url($origin, PHP_URL_PORT) : '') !== $host) {
                return false;
            }
        }
        return true;
    }

    /* ------------------------------------------------------------------ */

    private function list(): void {
        $keyStatus = ['ok' => true, 'message' => ''];
        try {
            new SecretBox();
        } catch (Throwable $e) {
            $keyStatus = ['ok' => false, 'message' => $e->getMessage()];
        }

        $fixtures = new FixtureRecorder();
        $rows = [];
        $now = time();
        foreach ($this->repo->all() as $id => $row) {
            $meta = SnapshotStore::withStaleFlag($this->store->readMeta($id), $now);
            $manifest = $fixtures->readManifest($id);
            $rows[] = InstanceRepository::publicView($row) + [
                'collect' => $meta,
                'fixtures' => $manifest ? [
                    'saved_at' => $manifest['saved_at'] ?? null,
                    'all_ok' => $manifest['all_ok'] ?? false,
                ] : null,
            ];
        }
        usort($rows, static fn($a, $b) => [$a['customer'], $a['name']] <=> [$b['customer'], $b['name']]);

        Response::json([
            'success' => true,
            'user' => $this->user,
            'now' => $now,
            'key' => $keyStatus,
            'collector' => AtomicFile::readJson(AppConfig::dataDir() . '/collector-status.json'),
            'stale_after_sec' => (int)AppConfig::get('stale_after_sec'),
            'instances' => $rows,
        ]);
    }

    /** 폼 입력 + (수정 시) 저장된 비밀번호로 연결 테스트용 인스턴스 정보를 만든다. */
    private function resolveForm(): array {
        $input = $this->request->input();
        $id = trim((string)($input['instance_id'] ?? ''));
        $existing = null;
        if ($id !== '') {
            $existing = $this->repo->find($id);
            if ($existing === null) throw new InvalidArgumentException("등록되지 않은 인스턴스입니다: {$id}");
        }
        $fields = $this->repo->normalize($input, $existing);
        if ($existing !== null && $fields['password'] === '') {
            // 저장된 비밀번호가 다른 서버로 전송되지 않도록, 접속 대상이 바뀌면 다시 입력받는다.
            $sameTarget = strcasecmp($fields['base_url'], (string)$existing['base_url']) === 0
                && $fields['username'] === $existing['username'];
            if (!$sameTarget) {
                throw new InvalidArgumentException('base URL이나 계정을 바꿀 때는 비밀번호를 다시 입력하세요.');
            }
        }
        $password = $fields['password'] !== ''
            ? $fields['password']
            : (new SecretBox())->decrypt((string)$existing['password_enc']);
        return [$existing, $fields, $password];
    }

    private static function connectionTest(array $fields, string $password): array {
        $client = new NagiosJsonClient();
        [$cgi, $params] = NagiosJsonClient::testQueryFor($fields);
        $r = $client->fetchAll(['t' => NagiosJsonClient::requestFor($fields, $password, $cgi, $params)])['t'];
        $export = NagiosJsonClient::source($fields) === NagiosJsonClient::SOURCE_EXPORT;
        $version = null;
        if ($r['ok']) {
            $version = $export ? (($r['json']['nagios_version'] ?? '') ?: null) : NagiosJsonClient::extractVersion($r['json']);
        }
        // 내보내기 스크립트가 status.dat·objects.cache를 못 읽으면 수집도 안 되므로 실패로 본다.
        if ($r['ok'] && $export) {
            foreach (['status' => 'status.dat', 'objects' => 'objects.cache'] as $k => $label) {
                $f = $r['json']['files'][$k] ?? [];
                if (empty($f['readable'])) {
                    $r['ok'] = false;
                    $r['error'] = "원격 서버에서 {$label}을 읽을 수 없습니다: " . ($f['path'] ?? '경로 없음') . ' (웹 서버 계정의 읽기 권한 확인)';
                    break;
                }
            }
        }
        return [
            'ok' => $r['ok'],
            'nagios_version' => $version,
            'elapsed_ms' => $r['elapsed_ms'],
            'http_code' => $r['http_code'],
            'error' => $r['error'],
            'url' => $r['url'],
        ];
    }

    private function test(): void {
        [, $fields, $password] = $this->resolveForm();
        Response::json(['success' => true, 'test' => self::connectionTest($fields, $password)]);
    }

    private function save(): void {
        [$existing, $fields, $password] = $this->resolveForm();

        // 저장 직전 서버에서 다시 테스트한다. 실패하면 저장하지 않고 결과를 돌려준다.
        // 화면에서 '연결 실패해도 저장'을 한 번 더 확인하면 force=true로 다시 보낸다 (방화벽 허용 전 미리 등록 등).
        $force = (bool)$this->request->post('force', false);
        $test = self::connectionTest($fields, $password);
        if (!$test['ok'] && !$force) {
            Response::error('연결 테스트에 실패했습니다: ' . $test['error'], 422, ['test' => $test, 'can_force' => true]);
            return;
        }

        $passwordEnc = $fields['password'] !== '' ? (new SecretBox())->encrypt($fields['password']) : null;
        $auditFields = ['name', 'customer', 'base_url', 'source', 'color', 'short_name', 'username', 'verify_tls', 'enabled'];
        $auditExtra = ['nagios_version' => $test['nagios_version']];
        if (!$test['ok']) $auditExtra['note'] = '연결 테스트 실패 상태로 저장: ' . $test['error'];

        if ($existing === null) {
            $row = $this->repo->create($fields, (string)$passwordEnc);
            $params = array_intersect_key($row, array_flip($auditFields));
            $this->audit->recordAction($this->user, 'add_instance', [self::auditTarget($row)], $params, $auditExtra);
        } else {
            $row = $this->repo->update($existing['instance_id'], $fields, $passwordEnc);
            $changes = [];
            foreach ($auditFields as $k) {
                if (($existing[$k] ?? null) !== $row[$k]) {
                    $changes[$k] = ['from' => $existing[$k] ?? null, 'to' => $row[$k]];
                }
            }
            if ($passwordEnc !== null) $changes['password'] = '변경됨';
            $this->audit->recordAction($this->user, 'edit_instance', [self::auditTarget($row)], ['changes' => $changes], $auditExtra);
        }

        Response::json(['success' => true, 'instance' => InstanceRepository::publicView($row), 'test' => $test]);
    }

    private function delete(): void {
        $id = trim((string)$this->request->post('instance_id', ''));
        $row = $this->repo->find($id);
        if ($row === null) throw new InvalidArgumentException("등록되지 않은 인스턴스입니다: {$id}");
        $this->repo->delete($id);
        $this->store->delete($id);
        $this->audit->recordAction($this->user, 'delete_instance', [self::auditTarget($row)], [
            'base_url' => $row['base_url'],
            'username' => $row['username'],
        ]);
        Response::json(['success' => true]);
    }

    private function saveFixtures(): void {
        $id = trim((string)$this->request->post('instance_id', ''));
        $row = $this->repo->find($id);
        if ($row === null) throw new InvalidArgumentException("등록되지 않은 인스턴스입니다: {$id}");
        $password = (new SecretBox())->decrypt((string)$row['password_enc']);
        $manifest = (new FixtureRecorder())->record($row, $password, new NagiosJsonClient());
        $this->audit->recordAction($this->user, 'save_fixtures', [self::auditTarget($row)], [
            'all_ok' => $manifest['all_ok'],
            'files' => count(array_filter(array_column($manifest['files'], 'file'))),
        ]);
        // 서버 내부 경로는 화면에 표시해 운영자가 파일을 찾을 수 있게 한다 (관리자 전용 화면).
        Response::json(['success' => true, 'manifest' => $manifest]);
    }

    /** 선택한 서버 id 목록 (체크박스 일괄 작업) */
    private function selectedIds(): array {
        $ids = $this->request->post('instance_ids', []);
        if (!is_array($ids) || !$ids) throw new InvalidArgumentException('서버를 선택하세요.');
        $all = $this->repo->all();
        $out = [];
        foreach ($ids as $id) {
            $id = (string)$id;
            if (!isset($all[$id])) throw new InvalidArgumentException("등록되지 않은 인스턴스입니다: {$id}");
            $out[$id] = $all[$id];
        }
        return $out;
    }

    /** 수집 사용 / 중지 (연결 정보는 그대로라 연결 테스트 없이 바꾼다) */
    private function setEnabled(): void {
        $enabled = (bool)$this->request->post('enabled', false);
        $changed = 0;
        foreach ($this->selectedIds() as $id => $row) {
            if ((bool)$row['enabled'] === $enabled) continue;
            $this->repo->update($id, ['enabled' => $enabled] + $row, null);
            $this->audit->recordAction($this->user, 'edit_instance', [self::auditTarget($row)], [
                'changes' => ['enabled' => ['from' => (bool)$row['enabled'], 'to' => $enabled]],
            ]);
            $changed++;
        }
        Response::json(['success' => true, 'changed' => $changed]);
    }

    /** 선택한 서버를 지금 수집 (상태 + 설정 정보). cron 수집이 돌고 있으면 끝날 때까지 잠시 기다린다. */
    private function collectNow(): void {
        @set_time_limit(180); // 큰 서버는 수집에 수십 초 걸린다 (collect_timeout)
        $rows = $this->selectedIds();
        $lock = null;
        for ($i = 0; $i < 40 && $lock === null; $i++) {
            $lock = Collector::acquireLock();
            if ($lock === null) usleep(500000);
        }
        if ($lock === null) {
            Response::error('다른 수집이 20초 넘게 진행 중입니다. 잠시 뒤 다시 시도하세요.', 409);
            return;
        }
        try {
            $summary = (new Collector())->run(array_keys($rows), true);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $result = [];
        foreach ($rows as $id => $row) {
            $r = $summary[$id] ?? [];
            $result[] = ['instance_id' => $id, 'name' => $row['name'], 'ok' => !empty($r['ok']), 'error' => $r['error'] ?? null];
        }
        Response::json(['success' => true, 'results' => $result]);
    }

    private function auditLogs(): void {
        $page = max(1, (int)$this->request->get('page', 1));
        $limit = min(200, max(10, (int)$this->request->get('limit', 20)));
        $search = (string)$this->request->get('search', '');
        Response::json(['success' => true] + $this->audit->getAuditLogs($limit, $page, $search, ''));
    }

    private static function auditTarget(array $row): array {
        return [
            'type' => 'instance',
            'instance_id' => $row['instance_id'],
            'name' => $row['name'] . ' (' . $row['customer'] . ')',
        ];
    }
}
