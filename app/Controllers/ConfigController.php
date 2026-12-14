<?php

class ConfigController extends BaseController {
    public function notificationDeliveryStatus(): void {
        $channels = [];
        foreach (['email', 'telegram'] as $channel) {
            $raw = @file_get_contents("/var/lib/viewnagios-notifications/$channel.json", false, null, 0, 4096);
            $status = $raw === false ? null : json_decode($raw, true);
            $channels[$channel] = null;
            if (!is_array($status) || !is_int($status['updated_at'] ?? null)) continue;
            $channels[$channel] = [];
            foreach (['updated_at', 'pending', 'oldest_at', 'last_success_at', 'last_failure_at'] as $key) {
                $channels[$channel][$key] = is_int($status[$key] ?? null) ? $status[$key] : null;
            }
            $failure = $status['failure'] ?? '';
            $channels[$channel]['failure'] = is_string($failure)
                && preg_match('/^(sendmail_failed|telegram_(config|unavailable|[45][0-9]{2}))$/D', $failure) ? $failure : null;
            $channels[$channel]['recipient_filter'] = ($status['recipient_filter'] ?? false) === true;
        }
        $this->json(['success' => true, 'channels' => $channels]);
    }

    public function getHostgroupsConfig(): void {
        $groups = $this->configMgr->getHostgroupsConfig();
        $this->json([
            'success' => true,
            'hostgroups' => array_values($groups)
        ]);
    }

    public function saveHostgroup(): void {
        $input = $this->request->input();
        $isEdit = !empty($input['is_edit']);
        $name = trim($input['hostgroup_name'] ?? '');
        $res = $this->configMgr->saveHostgroup($input, $isEdit);

        if (!empty($res['success'])) {
            $this->audit->recordAction(
                $this->request->getUser(),
                'save_hostgroup',
                [['type' => 'hostgroup', 'name' => $name]],
                ['is_edit' => $isEdit, 'alias' => $input['alias'] ?? '', 'members_count' => count($input['members'] ?? [])]
            );
        }

        $this->json($res);
    }

    public function deleteHostgroup(): void {
        $input = $this->request->input();
        $name = $input['hostgroup_name'] ?? '';
        $res = $this->configMgr->deleteHostgroup($name);

        if (!empty($res['success'])) {
            $this->audit->recordAction(
                $this->request->getUser(),
                'delete_hostgroup',
                [['type' => 'hostgroup', 'name' => $name]],
                ['hostgroup_name' => $name]
            );
        }

        $this->json($res);
    }

    public function deleteConfigTargets(): void {
        $input = $this->request->input();
        if ($this->request->getMethod() !== 'POST' || empty($input['targets']) || !is_array($input['targets'])) {
            $this->error('삭제할 대상을 선택해 주세요.');
            return;
        }

        $targets = [];
        foreach ($input['targets'] as $item) {
            if (!is_array($item)) {
                $this->error('유효하지 않은 삭제 대상입니다.');
                return;
            }
            $type = $item['type'] ?? '';
            $key = $type === 'hostgroup' ? 'hostgroup_name' : 'host_name';
            $name = $item[$key] ?? '';
            $description = $item['service_description'] ?? '';
            if (!in_array($type, ['host', 'service', 'hostgroup'], true)
                || !is_string($name) || trim($name) === '' || preg_match('/[\r\n]/', $name)
                || ($type === 'service' && (!is_string($description) || trim($description) === '' || preg_match('/[\r\n]/', $description)))) {
                $this->error('유효하지 않은 삭제 대상입니다.');
                return;
            }
            $target = ['type' => $type, $key => trim($name)];
            if ($type === 'service') $target['service_description'] = trim($description);
            $targets[serialize($target)] = $target;
        }

        $result = $this->configMgr->deleteConfigTargets(array_values($targets));
        if ($result['success']) {
            $auditTargets = array_map(static function (array $target): array {
                $name = $target['hostgroup_name'] ?? $target['host_name'];
                if ($target['type'] === 'service') $name .= ' / ' . $target['service_description'];
                return ['type' => $target['type'], 'name' => $name];
            }, $targets);
            $this->audit->recordAction($this->request->getUser(), 'delete_config_targets', array_values($auditTargets), []);
        }
        $this->json($result);
    }

    public function applyHostgroupTimeperiod(): void {
        $input = $this->request->input();
        $hgName = trim($input['hostgroup_name'] ?? '');
        $checkPeriod = trim($input['check_period'] ?? '');
        $notificationPeriod = trim($input['notification_period'] ?? '');
        $applyServices = !empty($input['apply_services']);

        if (empty($hgName)) {
            $this->error('호스트그룹 이름이 지정되지 않았습니다.');
            return;
        }

        $res = $this->configMgr->applyHostgroupTimeperiod($hgName, $checkPeriod, $notificationPeriod, $applyServices);
        if (!empty($res['success'])) {
            $this->audit->recordAction(
                $this->request->getUser(),
                'apply_hostgroup_timeperiod',
                [['type' => 'hostgroup', 'name' => $hgName]],
                [
                    'hostgroup_name' => $hgName,
                    'check_period' => $checkPeriod,
                    'notification_period' => $notificationPeriod,
                    'apply_services' => $applyServices,
                    'updated_hosts' => $res['updated_hosts'] ?? 0
                ]
            );
        }

        $this->json($res);
    }

    public function applyHostgroupIntervals(): void {
        $data = $this->request->input();
        $name = $data['hostgroup_name'] ?? '';
        if ($this->request->getMethod() !== 'POST' || !is_string($name) || trim($name) === '') {
            $this->error('호스트그룹을 선택해 주세요.');
            return;
        }

        $result = $this->configMgr->applyHostgroupIntervals(trim($name), $data, !empty($data['apply_services']));
        if ($result['success']) {
            $this->audit->recordAction($this->request->getUser(), 'apply_hostgroup_intervals',
                [['type' => 'hostgroup', 'name' => $name]], [
                    'check_interval' => $data['check_interval'] ?? '',
                    'retry_interval' => $data['retry_interval'] ?? '',
                    'updated_hosts' => $result['updated_hosts'],
                    'updated_services' => $result['updated_services']
                ]);
        }
        $this->json($result);
    }

    public function getCommandsConfig(): void {
        $commands = $this->configMgr->getCommandsConfig();
        $this->json([
            'success' => true,
            'commands' => array_values($commands)
        ]);
    }

    public function saveCommand(): void {
        $input = $this->request->input();
        $isEdit = !empty($input['is_edit']);
        $name = trim($input['command_name'] ?? '');
        $res = $this->configMgr->saveCommand($input, $isEdit);

        if (!empty($res['success'])) {
            $this->audit->recordAction(
                $this->request->getUser(),
                'save_command',
                [['type' => 'command', 'name' => $name]],
                ['is_edit' => $isEdit, 'command_line' => $input['command_line'] ?? '']
            );
        }

        $this->json($res);
    }

    public function deleteCommand(): void {
        $input = $this->request->input();
        $name = $input['command_name'] ?? '';
        $res = $this->configMgr->deleteCommand($name);

        if (!empty($res['success'])) {
            $this->audit->recordAction(
                $this->request->getUser(),
                'delete_command',
                [['type' => 'command', 'name' => $name]],
                ['command_name' => $name]
            );
        }

        $this->json($res);
    }

    public function getTimeperiodsConfig(): void {
        $timeperiods = $this->configMgr->getTimeperiodsConfig();
        $this->json([
            'success' => true,
            'timeperiods' => array_values($timeperiods)
        ]);
    }

    public function saveTimeperiod(): void {
        $input = $this->request->input();
        $isEdit = !empty($input['is_edit']);
        $name = trim($input['timeperiod_name'] ?? '');
        $res = $this->configMgr->saveTimeperiod($input, $isEdit);

        if (!empty($res['success'])) {
            $this->audit->recordAction(
                $this->request->getUser(),
                'save_timeperiod',
                [['type' => 'timeperiod', 'name' => $name]],
                ['is_edit' => $isEdit, 'alias' => $input['alias'] ?? '']
            );
        }

        $this->json($res);
    }

    public function deleteTimeperiod(): void {
        $input = $this->request->input();
        $name = $input['timeperiod_name'] ?? '';
        $res = $this->configMgr->deleteTimeperiod($name);

        if (!empty($res['success'])) {
            $this->audit->recordAction(
                $this->request->getUser(),
                'delete_timeperiod',
                [['type' => 'timeperiod', 'name' => $name]],
                ['timeperiod_name' => $name]
            );
        }

        $this->json($res);
    }

    public function getMonitorDirs(): void {
        $dirs = $this->configMgr->getMonitorDirs();
        $this->json([
            'success' => true,
            'dirs' => $dirs,
            'paths' => $this->configMgr->getPathSettings()
        ]);
    }

    public function saveNagiosPaths(): void {
        if ($this->request->getMethod() !== 'POST') {
            $this->error('POST 요청이 필요합니다.', 405);
            return;
        }
        $before = $this->configMgr->getPathSettings();
        $result = $this->configMgr->savePathSettings($this->request->input());
        if ($result['success'] && $before !== $result['paths']) {
            $this->audit->recordAction($this->request->getUser(), 'save_nagios_paths', [], [
                'before' => $before, 'after' => $result['paths']
            ]);
        }
        $this->json($result);
    }

    public function getHostConfig(): void {
        $input = $this->request->input();
        $hostName = trim($input['host_name'] ?? '');
        if ($hostName === '') {
            $this->json(['success' => false, 'message' => '호스트명이 필요합니다.']);
            return;
        }
        $res = $this->configMgr->getHostConfig($hostName);
        $this->json($res);
    }

    public function saveHost(): void {
        $input = $this->request->input();
        $isEdit = !empty($input['is_edit']);
        $hostName = trim($input['host_name'] ?? '');
        $folder = trim($input['folder'] ?? 'viewnagios');
        $res = $this->configMgr->saveHost($input);

        if (!empty($res['success'])) {
            $this->audit->recordAction(
                $this->request->getUser(),
                $isEdit ? 'edit_host' : 'save_host',
                [['type' => 'host', 'name' => $hostName]],
                [
                    'host_name' => $hostName,
                    'is_edit' => $isEdit,
                    'folder' => $res['folder'] ?? $folder,
                    'address' => $input['address'] ?? '',
                    'alias' => $input['alias'] ?? '',
                    'check_interval' => $input['check_interval'] ?? '',
                    'retry_interval' => $input['retry_interval'] ?? ''
                ]
            );
        }

        $this->json($res);
    }

    public function verify(): void {
        $res = $this->configMgr->verify();
        $this->json($res);
    }

    public function reload(): void {
        $res = $this->configMgr->reload();
        $this->json($res);
    }

    public function getTemplates(): void {
        $content = file_exists('/etc/nagios/objects/templates.cfg')
            ? file_get_contents('/etc/nagios/objects/templates.cfg')
            : '';

        $hostTemplates = [];
        $serviceTemplates = [];
        $hostSettings = [];
        $resolve = static function (string $name, array $seen = []) use (&$resolve, &$hostSettings): array {
            if (isset($seen[$name]) || !isset($hostSettings[$name])) return [];
            $seen[$name] = true;
            $settings = $hostSettings[$name];
            $intervals = array_intersect_key($settings, ['check_interval' => true, 'retry_interval' => true]);
            foreach (explode(',', $settings['use'] ?? '') as $parent) {
                $intervals += $resolve(trim($parent), $seen);
            }
            return $intervals;
        };

        if (preg_match_all('/^[ 	]*define[ 	]+host\s*\{([^}]+)\}/m', $content, $m)) {
            foreach ($m[1] as $block) {
                preg_match_all('/^[ 	]*(name|use|check_interval|retry_interval|normal_check_interval|retry_check_interval)[ 	]+([^
;#]+)/m', $block, $fields, PREG_SET_ORDER);
                $settings = [];
                foreach ($fields as $field) {
                    $key = str_replace(['normal_check_interval', 'retry_check_interval'], ['check_interval', 'retry_interval'], $field[1]);
                    $settings[$key] = trim($field[2]);
                }
                if (isset($settings['name'])) $hostSettings[$settings['name']] = $settings;
            }
        }
        $hostTemplates = array_keys($hostSettings);
        $hostIntervals = [];
        foreach ($hostTemplates as $template) {
            $hostIntervals[$template] = $resolve($template === 'generic-host' ? 'linux-server' : $template);
        }

        if (preg_match_all("/define\s+service\s*\{([^}]+)\}/is", $content, $m)) {
            foreach ($m[1] as $block) {
                if (preg_match("/\bname\s+([a-zA-Z0-9_\-\.]+)/i", $block, $n)) {
                    $serviceTemplates[] = trim($n[1]);
                }
            }
        }

        $hostTemplates = array_values(array_unique($hostTemplates));
        $serviceTemplates = array_values(array_unique($serviceTemplates));
        sort($hostTemplates);
        sort($serviceTemplates);

        $this->json([
            'success' => true,
            'templates' => [
                'host_templates' => $hostTemplates,
                'host_intervals' => $hostIntervals,
                'service_templates' => $serviceTemplates
            ]
        ]);
    }

    // ─── 서비스 관리 ─────────────────────────────────────────────────

    public function saveService(): void {
        $input   = $this->request->input();
        $isEdit  = !empty($input['is_edit']);
        $res     = $this->configMgr->saveService($input, $isEdit);

        if ($res['success']) {
            $this->audit->recordAction(
                $this->request->getUser(),
                $isEdit ? 'edit_service' : 'add_service',
                [['type' => 'service', 'name' => ($input['host_name'] ?? '') . ' / ' . ($input['service_description'] ?? '')]],
                ['host_name' => $input['host_name'] ?? '', 'service_description' => $input['service_description'] ?? '', 'check_command' => $input['check_command'] ?? '']
            );
        }

        $this->json($res);
    }

    public function deleteService(): void {
        $input       = $this->request->input();
        $hostName    = trim($input['host_name'] ?? '');
        $serviceDesc = trim($input['service_description'] ?? '');
        $res         = $this->configMgr->deleteService($hostName, $serviceDesc);

        if ($res['success']) {
            $this->audit->recordAction(
                $this->request->getUser(),
                'delete_service',
                [['type' => 'service', 'name' => "{$hostName} / {$serviceDesc}"]],
                ['host_name' => $hostName, 'service_description' => $serviceDesc]
            );
        }

        $this->json($res);
    }

    public function getServicesForHost(): void {
        $hostName = trim($this->request->input()['host_name'] ?? '');
        if ($hostName === '') {
            $this->json(['success' => false, 'message' => '호스트명이 필요합니다.']);
            return;
        }
        $this->json($this->configMgr->getServicesForHost($hostName));
    }
}
