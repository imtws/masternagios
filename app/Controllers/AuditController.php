<?php

class AuditController extends BaseController {
    public function getLogs(): void {
        $page = max(1, (int)$this->request->get('page', 1));
        $limit = min(200, max(10, (int)$this->request->get('limit', 50)));
        $search = $this->request->get('search', '');
        $status = $this->request->get('status', '');

        $logs = $this->audit->getAuditLogs($limit, $page, $search, $status);
        $this->json(array_merge(['success' => true], $logs));
    }

    public function rollback(): void {
        $input = $this->request->input();
        $auditId = $input['audit_id'] ?? '';

        if (empty($auditId)) {
            $this->error('감사 로그 ID가 필요합니다.');
            return;
        }

        $res = $this->audit->rollback($auditId, $this->commander, $this->request->getUser(), $this->parser);
        $this->json($res);
    }
}
