<?php

/**
 * 뷰어에서 고른 대상에 원격 Nagios 명령을 보낸다 (RemoteCommand → 각 서버의 cmd.cgi).
 *
 *   execute_command  다운타임 예약, 알람·점검 켜고 끄기, 즉시 재점검, ACK, 메모, 사용자 지정 알림
 *   delete_downtime  다운타임 해제
 *   delete_comment   메모 삭제
 *
 * 설정 변경(호스트·그룹 등록 등)과 전역 제어는 다루지 않는다.
 */
class CommandController extends BaseController {
    private NagiosAudit $audit;
    private RemoteCommand $commander;

    public function __construct(Request $request) {
        parent::__construct($request);
        $this->audit = new NagiosAudit(AppConfig::dataDir() . '/audit.json');
        $this->commander = new RemoteCommand();
    }

    /** POST + JSON + 같은 출처에서 온 요청만 받는다 (다른 사이트에서 몰래 보내는 요청 차단). */
    private function guard(): bool {
        if ($this->request->getMethod() !== 'POST') {
            $this->error('POST로만 요청할 수 있습니다.', 405);
            return false;
        }
        $type = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
        if (!str_starts_with($type, 'application/json')) {
            $this->error('요청 형식이 올바르지 않습니다.', 415);
            return false;
        }
        $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
        if ($origin !== '') {
            $host = parse_url($origin, PHP_URL_HOST) . (parse_url($origin, PHP_URL_PORT) ? ':' . parse_url($origin, PHP_URL_PORT) : '');
            if (strcasecmp($host, (string)($_SERVER['HTTP_HOST'] ?? '')) !== 0) {
                $this->error('다른 사이트에서 온 요청은 처리하지 않습니다.', 403);
                return false;
            }
        }
        $allowed = AppConfig::get('command_users');
        if (is_array($allowed) && !in_array($this->request->getUserId(), $allowed, true)) {
            $this->error('명령을 보낼 권한이 없습니다. 관리자에게 command_users 등록을 요청하세요.', 403);
            return false;
        }
        return true;
    }

    public function execute(): void {
        if (!$this->guard()) return;
        $input = $this->request->input();
        $action = (string)($input['action_type'] ?? '');
        $targets = $input['targets'] ?? [];
        $params = is_array($input['params'] ?? null) ? $input['params'] : [];
        if ($action === '' || !is_array($targets) || !$targets) {
            $this->error('작업 유형 또는 대상 목록이 올바르지 않습니다.');
            return;
        }
        if (count($targets) > 2000) {
            $this->error('한 번에 2000개까지만 보낼 수 있습니다.');
            return;
        }

        $user = $this->request->getUserName();
        $plan = $this->commander->planTargets($action, $targets, $params, $user);
        if (!$plan['success']) {
            $this->error($plan['message']);
            return;
        }
        $this->runAndRespond($action, $plan['jobs'], self::auditTargets($targets), $params, ['downtime' => $plan['downtime']]);
    }

    public function deleteDowntime(): void {
        $this->deleteRecord('downtime');
    }

    public function deleteComment(): void {
        $this->deleteRecord('comment');
    }

    private function deleteRecord(string $kind): void {
        if (!$this->guard()) return;
        $input = $this->request->input();
        $type = (string)($input['type'] ?? '');
        $iid = (string)($input['instance_id'] ?? '');
        $idField = $kind . '_id';
        $id = (int)($input[$idField] ?? 0);

        // 수집한 목록에 있는 항목만 지운다 (ID는 서버마다 따로 매겨지므로 instance_id가 꼭 필요).
        $row = null;
        foreach ($this->parser->getData()[$kind === 'downtime' ? 'downtimes' : 'comments'][$type] ?? [] as $r) {
            if (($r['instance_id'] ?? '') === $iid && (int)($r[$idField] ?? 0) === $id) { $row = $r; break; }
        }
        if ($row === null) {
            $this->error(($kind === 'downtime' ? '다운타임' : '메모') . '을 찾지 못했습니다. 이미 해제됐을 수 있으니 새로고침해 주세요.', 404);
            return;
        }
        $label = $row['host_name'] . (!empty($row['service_description']) ? ' / ' . $row['service_description'] : '');
        $plan = $this->commander->planDelete($kind, $iid, $type, $id, $label);
        if (!$plan['success']) {
            $this->error($plan['message']);
            return;
        }
        $target = NagiosAudit::recordTarget($type, $idField, $id, $row);
        $target['instance_id'] = $iid;
        $target['instance_name'] = $row['instance_name'] ?? '';
        $target['name'] = '[' . ($row['instance_name'] ?? $iid) . '] ' . $target['name'];
        $this->runAndRespond('delete_' . $kind, $plan['jobs'], [$target], ['type' => $type, $idField => $id]);
    }

    private function runAndRespond(string $action, array $jobs, array $auditTargets, array $params, array $extra = []): void {
        $label = RemoteCommand::ACTION_LABELS[$action] ?? $action;
        $res = $this->commander->send($jobs);
        $sentTo = array_keys(array_filter($res['instances'], static fn($i) => $i['ok'] > 0));
        $refresh = $sentTo ? RemoteCommand::scheduleRefresh($sentTo) : false;

        if ($res['ok'] > 0) {
            unset($params['author']);
            $this->audit->recordAction($this->request->getUser(), $action, $auditTargets, $params, $extra + [
                'remote' => ['ok' => $res['ok'], 'failed' => $res['failed'], 'errors' => array_slice($res['errors'], 0, 20)],
            ]);
        }

        $total = $res['ok'] + $res['failed'];
        $delay = (int)AppConfig::get('refresh_after_command_sec');
        $when = $refresh ? "약 {$delay}초 뒤 화면에 반영됩니다." : '다음 수집(1분 이내) 때 화면에 반영됩니다.';
        $payload = [
            'success' => $res['failed'] === 0 && $res['ok'] > 0,
            'partial' => $res['failed'] > 0 && $res['ok'] > 0,
            'action' => $action,
            'action_label' => $label,
            'command_count' => $total,
            'ok' => $res['ok'],
            'failed' => $res['failed'],
            'errors' => array_slice($res['errors'], 0, 20),
            'instances' => $res['instances'],
            'refresh_after_sec' => $refresh ? $delay : null,
        ];
        if ($payload['success']) {
            $payload['message'] = "{$label} 요청을 원격 Nagios에 보냈습니다 (명령 {$res['ok']}건). {$when}";
        } elseif ($payload['partial']) {
            $payload['message'] = "{$label}: {$res['ok']}건 성공, {$res['failed']}건 실패. {$when}\n" . implode("\n", array_slice($res['errors'], 0, 5));
        } else {
            $payload['message'] = "{$label} 실패: " . implode("\n", array_slice($res['errors'], 0, 5));
        }
        $this->json($payload, $payload['success'] || $payload['partial'] ? 200 : 502);
    }

    private static function auditTargets(array $targets): array {
        $out = [];
        foreach ($targets as $t) {
            if (!is_array($t)) continue;
            $name = (string)($t['host_name'] ?? '') . (!empty($t['service_description']) ? ' / ' . $t['service_description'] : '');
            $out[] = [
                'type' => (string)($t['type'] ?? ''),
                'instance_id' => (string)($t['instance_id'] ?? ''),
                'host_name' => (string)($t['host_name'] ?? ''),
                'service_description' => (string)($t['service_description'] ?? ''),
                'name' => '[' . ($t['instance_name'] ?? $t['instance_id'] ?? '') . '] ' . $name,
            ];
        }
        return $out;
    }
}
