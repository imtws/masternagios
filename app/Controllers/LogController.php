<?php

/** 이벤트 로그: 원격 Nagios 서버들의 nagios.log를 showlog.cgi에서 그때그때 읽어 합쳐 보여 준다 */
class LogController extends BaseController {
    public function index(): void {
        @set_time_limit(180);
        @ini_set('memory_limit', '512M');
        [$instance, $customer] = $this->instanceFilter();
        $now = time();
        try {
            [$start, $end] = RemoteLog::range((string)$this->request->get('period', '24h'),
                trim((string)$this->request->get('from', '')), trim((string)$this->request->get('to', '')), $now);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());
            return;
        }
        $type = (string)$this->request->get('type', 'all');
        if ($type !== 'all' && !in_array($type, RemoteLog::TYPES, true)) $type = 'all';
        $page = max(1, (int)$this->request->get('page', 1));
        $limit = min(200, max(10, (int)$this->request->get('limit', 100)));

        // 켜져 있는 서버 중 필터에 맞는 것만 읽는다
        $targets = array_filter((new InstanceRepository())->enabled(),
            static fn($r) => self::matchInstance($r, $instance, $customer));
        if (!$targets) {
            $this->json(['success' => true, 'items' => [], 'total' => 0, 'page' => 1, 'total_pages' => 1, 'limit' => $limit,
                'warnings' => ['조건에 맞는 Nagios 서버가 없습니다.'], 'start' => $start, 'end' => $end, 'servers' => 0, 'counts' => []]);
            return;
        }

        $t0 = microtime(true);
        $res = (new RemoteLog())->load($targets, $start, $end, (bool)$this->request->get('refresh', false));
        $counts = array_count_values(array_column($res['entries'], 'type'));
        // 다운타임에는 다운타임을 걸고 푼 외부 명령도 넣는다 (RemoteLog::query와 같은 기준)
        foreach ($res['entries'] as $x) {
            if ($x['type'] === 'EXTERNAL_COMMAND' && str_contains($x['state'], 'DOWNTIME')) $counts['DOWNTIME_ALERT'] = ($counts['DOWNTIME_ALERT'] ?? 0) + 1;
        }
        $q = RemoteLog::query($res['entries'], $type, (string)$this->request->get('search', ''), $page, $limit);
        foreach ($q['items'] as &$e) {
            $inst = $targets[$e['instance_id']];
            $e['datetime'] = date('Y-m-d H:i:s', $e['ts']);
            $e['instance_name'] = $inst['name'];
            $e['customer'] = $inst['customer'] ?? '';
            $e['host_key'] = $e['host'] !== '' ? MultiInstanceParser::key($e['instance_id'], $e['host']) : '';
        }
        unset($e);
        $this->json(['success' => true, 'start' => $start, 'end' => $end, 'servers' => count($targets),
            'warnings' => $res['warnings'], 'fetched_at' => $res['fetched_at'], 'fetched' => $res['fetched'], 'cached' => $res['cached'],
            'elapsed_ms' => (int)round((microtime(true) - $t0) * 1000), 'lines' => count($res['entries']), 'counts' => $counts]
            + $q + ['limit' => $limit]);
    }
}
