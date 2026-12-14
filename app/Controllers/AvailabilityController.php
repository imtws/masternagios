<?php

class AvailabilityController extends BaseController {
    public function report(): void {
        $type = $this->request->get('type', 'host');
        $target = $this->request->get('target', '');
        $range = $this->request->get('range', '7d');
        $page = max(1, (int)$this->request->get('page', 1));
        $limit = min(200, max(10, (int)$this->request->get('limit', 50)));
        $startDate = $this->request->get('start_date', '');
        $endDate = $this->request->get('end_date', '');
        $host = $this->request->get('host', '');
        $service = $this->request->get('service', '');
        $hostgroup = $this->request->get('hostgroup', '');
        $state = $this->request->get('state', 'all');

        $report = $this->availability->getReport($type, $target, $range, $page, $limit, $startDate, $endDate, $host, $service, $hostgroup, $state);
        $this->json($report);
    }
}
