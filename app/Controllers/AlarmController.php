<?php

/** 알람 통계 (개발판): 원격 Nagios 알림 기록으로 알람 최다 빈도 순위를 낸다 */
class AlarmController extends BaseController {
    public function stats(): void {
        $period = (string)$this->request->get('period', '7d');
        $instance = trim((string)$this->request->get('instance', ''));
        $top = (int)$this->request->get('top', 20);
        $force = $this->request->get('refresh', '') === '1';
        if ($instance !== '' && !InstanceRepository::isValidId($instance)) {
            $this->error('Nagios 서버 값이 올바르지 않습니다.');
            return;
        }
        @set_time_limit(180);
        $from = trim((string)$this->request->get('from', ''));
        $to = trim((string)$this->request->get('to', ''));
        if ($period === 'custom') {
            try {
                AlarmStats::customRange($from, $to, time());
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());
                return;
            }
        }
        $stats = new AlarmStats();
        $loaded = $stats->load($period, $instance, $force, $from, $to);
        $data = $this->parser->getData();
        $this->json(['success' => true] + AlarmStats::summarize($loaded, $data['hosts'] ?? [], $top) + [
            'generated_at' => time(),
        ]);
    }
}
