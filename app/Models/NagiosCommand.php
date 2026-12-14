<?php

class NagiosCommand {
    private string $cmdFile;

    public function __construct(string $cmdFile = '/var/spool/nagios/cmd/nagios.cmd') {
        $this->cmdFile = $cmdFile;
    }

    /**
     * Write raw command lines to nagios.cmd pipe
     */
    public function writeCommands(array $commands): array {
        if (!file_exists($this->cmdFile)) {
            return [
                'success' => false,
                'message' => 'Nagios command pipe not found: ' . $this->cmdFile
            ];
        }

        if (!is_writable($this->cmdFile)) {
            return [
                'success' => false,
                'message' => 'Nagios command pipe is not writable by web server user'
            ];
        }

        $now = time();
        $buffer = '';
        $executed = [];

        foreach ($commands as $cmd) {
            $cmd = trim($cmd);
            if ($cmd === '') continue;
            // Prepend timestamp if not present
            if ($cmd[0] !== '[') {
                $cmd = "[{$now}] {$cmd}";
            }
            $buffer .= $cmd . "\n";
            $executed[] = $cmd;
        }

        if ($buffer === '') {
            return ['success' => false, 'message' => 'No commands to execute'];
        }

        // Open pipe for writing (non-blocking if possible)
        $fp = @fopen($this->cmdFile, 'w');
        if (!$fp) {
            return [
                'success' => false,
                'message' => 'Failed to open Nagios command pipe for writing'
            ];
        }

        $bytes = fwrite($fp, $buffer);
        fclose($fp);
        if ($bytes !== strlen($buffer)) {
            return ['success' => false, 'message' => 'Nagios에 명령을 모두 전달하지 못했습니다. 현재 상태를 확인해 주세요.'];
        }

        return [
            'success' => true,
            'count' => count($executed),
            'bytes' => $bytes,
            'commands' => $executed
        ];
    }

    private function writeTargetMessage(array $targets, array $params, bool $memo): array {
        $author = $params['author'] ?? '';
        $message = $params['comment'] ?? '';
        $invalidField = static fn($value): bool => !is_string($value) || trim($value) === ''
            || preg_match('/[;\x00-\x1f\x7f]/', $value);
        if ($invalidField($author) || $invalidField($message)) {
            return ['success' => false, 'message' => '메시지를 확인해 주세요. 세미콜론과 줄바꿈은 사용할 수 없습니다.'];
        }
        if (mb_strlen($message) > 300) {
            return ['success' => false, 'message' => '메시지는 300자까지 입력할 수 있습니다.'];
        }
        if (!$targets) {
            return ['success' => false, 'message' => '호스트 또는 서비스를 선택해 주세요.'];
        }

        $commands = [];
        foreach ($targets as $target) {
            if (!is_array($target) || !in_array($target['type'] ?? '', ['host', 'service'], true)) {
                return ['success' => false, 'message' => '호스트와 서비스만 선택할 수 있습니다.'];
            }
            $host = $target['host_name'] ?? '';
            $service = $target['service_description'] ?? '';
            $isService = $target['type'] === 'service';
            if ($invalidField($host) || ($isService && $invalidField($service))) {
                return ['success' => false, 'message' => '대상의 호스트명과 서비스명을 확인해 주세요.'];
            }
            $verb = $memo
                ? ($isService ? 'ADD_SVC_COMMENT' : 'ADD_HOST_COMMENT')
                : ($isService ? 'SEND_CUSTOM_SVC_NOTIFICATION' : 'SEND_CUSTOM_HOST_NOTIFICATION');
            $targetFields = $isService ? "{$host};{$service}" : $host;
            $command = "{$verb};{$targetFields}";
            $option = $memo ? 1 : 0;
            $commands[$command] = "{$command};{$option};{$author};{$message}";
        }

        return $this->writeCommands($commands) + ['action_label' => $memo ? '메모 남기기' : '사용자 지정 알림'];
    }

    /**
     * Execute a bulk action on selected items
     * $targets = [
     *   ['type' => 'host', 'host_name' => 'h1'],
     *   ['type' => 'service', 'host_name' => 'h1', 'service_description' => 'Current load'],
     *   ...
     * ]
     */
    public function executeBulkAction(string $action, array $targets, array $params = []): array {
        if (in_array($action, ['custom_notification', 'add_comment'], true)) {
            return $this->writeTargetMessage($targets, $params, $action === 'add_comment');
        }

        $now = time();
        $author = !empty($params['author']) ? preg_replace('/[;\n\r]/', '', $params['author']) : 'nagiosadmin';
        $comment = !empty($params['comment']) ? preg_replace('/[;\n\r]/', '', $params['comment']) : 'Action from ViewNagios';
        $commands = [];
        $targetSummaries = [];

        $downtime = null;
        $expandedHosts = [];
        if ($action === 'schedule_downtime') {
            $durationMinutes = filter_var($params['duration_minutes'] ?? 120, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX - $now, 60)]]);
            $startTime = !empty($params['start_time']) ? strtotime($params['start_time']) : $now;
            if ($durationMinutes === false || $startTime === false || $startTime <= 0
                || $durationMinutes > intdiv(PHP_INT_MAX - $startTime, 60)) {
                return ['success' => false, 'message' => '다운타임 시작 시간과 지속 시간을 확인해 주세요.'];
            }
            $duration = $durationMinutes * 60;
            $endTime = $startTime + $duration;
            $downtime = ['start_time' => $startTime, 'end_time' => $endTime, 'author' => $author, 'comment' => $comment];
            if (!empty($params['include_services'])) {
                foreach ($targets as $target) {
                    if (($target['type'] ?? 'host') === 'host' && !empty($target['host_name'])) {
                        $expandedHosts[preg_replace('/[;\n\r]/', '', $target['host_name'])] = true;
                    }
                }
            }
        }

        foreach ($targets as $target) {
            $type = $target['type'] ?? 'host';
            $host = preg_replace('/[;\n\r]/', '', $target['host_name'] ?? '');
            $service = preg_replace('/[;\n\r]/', '', $target['service_description'] ?? '');

            if ($host === '') continue;

            if ($type === 'host') {
                $targetSummaries[] = "호스트: {$host}";
                switch ($action) {
                    case 'disable_notifications':
                        $commands[] = "[{$now}] DISABLE_HOST_NOTIFICATIONS;{$host}";
                        $commands[] = "[{$now}] DISABLE_HOST_SVC_NOTIFICATIONS;{$host}";
                        break;
                    case 'enable_notifications':
                        $commands[] = "[{$now}] ENABLE_HOST_NOTIFICATIONS;{$host}";
                        $commands[] = "[{$now}] ENABLE_HOST_SVC_NOTIFICATIONS;{$host}";
                        break;
                    case 'recheck':
                        $commands[] = "[{$now}] SCHEDULE_FORCED_HOST_CHECK;{$host};{$now}";
                        $commands[] = "[{$now}] SCHEDULE_HOST_SVC_CHECKS;{$host};{$now}";
                        break;
                    case 'disable_check':
                        $commands[] = "[{$now}] DISABLE_HOST_CHECK;{$host}";
                        $commands[] = "[{$now}] DISABLE_HOST_SVC_CHECKS;{$host}";
                        break;
                    case 'enable_check':
                        $commands[] = "[{$now}] ENABLE_HOST_CHECK;{$host}";
                        $commands[] = "[{$now}] ENABLE_HOST_SVC_CHECKS;{$host}";
                        break;
                    case 'schedule_downtime':
                        $fixed = 1;
                        $triggerId = 0;
                        $commands[] = "[{$now}] SCHEDULE_HOST_DOWNTIME;{$host};{$startTime};{$endTime};{$fixed};{$triggerId};{$duration};{$author};{$comment}";
                        if (!empty($params['include_services'])) {
                            $commands[] = "[{$now}] SCHEDULE_HOST_SVC_DOWNTIME;{$host};{$startTime};{$endTime};{$fixed};{$triggerId};{$duration};{$author};{$comment}";
                        }
                        break;
                    case 'acknowledge_problem':
                        $sticky = 1;
                        $notify = 0;
                        $persistent = 1;
                        $commands[] = "[{$now}] ACKNOWLEDGE_HOST_PROBLEM;{$host};{$sticky};{$notify};{$persistent};{$author};{$comment}";
                        break;
                    case 'remove_acknowledgement':
                        $commands[] = "[{$now}] REMOVE_HOST_ACKNOWLEDGEMENT;{$host}";
                        break;
                }
            } elseif ($type === 'service') {
                if ($action === 'schedule_downtime' && isset($expandedHosts[$host])) {
                    $targetSummaries[] = "서비스: {$host} / {$service}";
                    continue;
                }
                $targetSummaries[] = "서비스: {$host} / {$service}";
                switch ($action) {
                    case 'disable_notifications':
                        $commands[] = "[{$now}] DISABLE_SVC_NOTIFICATIONS;{$host};{$service}";
                        break;
                    case 'enable_notifications':
                        $commands[] = "[{$now}] ENABLE_SVC_NOTIFICATIONS;{$host};{$service}";
                        break;
                    case 'recheck':
                        $commands[] = "[{$now}] SCHEDULE_FORCED_SVC_CHECK;{$host};{$service};{$now}";
                        break;
                    case 'disable_check':
                        $commands[] = "[{$now}] DISABLE_SVC_CHECK;{$host};{$service}";
                        break;
                    case 'enable_check':
                        $commands[] = "[{$now}] ENABLE_SVC_CHECK;{$host};{$service}";
                        break;
                    case 'schedule_downtime':
                        $fixed = 1;
                        $triggerId = 0;
                        $commands[] = "[{$now}] SCHEDULE_SVC_DOWNTIME;{$host};{$service};{$startTime};{$endTime};{$fixed};{$triggerId};{$duration};{$author};{$comment}";
                        break;
                    case 'acknowledge_problem':
                        $sticky = 1;
                        $notify = 0;
                        $persistent = 1;
                        $commands[] = "[{$now}] ACKNOWLEDGE_SVC_PROBLEM;{$host};{$service};{$sticky};{$notify};{$persistent};{$author};{$comment}";
                        break;
                    case 'remove_acknowledgement':
                        $commands[] = "[{$now}] REMOVE_SVC_ACKNOWLEDGEMENT;{$host};{$service}";
                        break;
                }
            }
        }

        if (empty($commands)) {
            return [
                'success' => false,
                'message' => '지정된 대상에 적용할 명령어가 없습니다.'
            ];
        }

        $commands = array_values(array_unique($commands));
        $res = $this->writeCommands($commands);
        if (!$res['success']) {
            return $res;
        }

        $actionNames = [
            'disable_notifications' => '알람 비활성화',
            'enable_notifications' => '알람 활성화',
            'schedule_downtime' => '다운타임 예약',
            'recheck' => '즉시 재점검',
            'disable_check' => '모니터링 체크 비활성화',
            'enable_check' => '모니터링 체크 활성화',
            'acknowledge_problem' => '장애 확인(Acknowledge)'
        ];

        $actionLabel = $actionNames[$action] ?? $action;

        return [
            'success' => true,
            'action' => $action,
            'action_label' => $actionLabel,
            'target_count' => count($targets),
            'command_count' => count($commands),
            'targets' => $targetSummaries,
            'downtime' => $downtime,
            'message' => "{$actionLabel} 요청을 Nagios에 전달했습니다. (대상: " . count($targets) . "개 항목)"
        ];
    }

    /**
     * Delete scheduled downtime
     */
    public function deleteDowntime(string $type, int $downtimeId): array {
        $now = time();
        $cmdName = ($type === 'host') ? 'DEL_HOST_DOWNTIME' : 'DEL_SVC_DOWNTIME';
        $cmd = "[{$now}] {$cmdName};{$downtimeId}";
        return $this->writeCommands([$cmd]);
    }

    /**
     * Delete comment
     */
    public function deleteComment(string $type, int $commentId): array {
        $now = time();
        $cmdName = ($type === 'host') ? 'DEL_HOST_COMMENT' : 'DEL_SVC_COMMENT';
        $cmd = "[{$now}] {$cmdName};{$commentId}";
        return $this->writeCommands([$cmd]);
    }

    /**
     * Execute global Nagios daemon actions
     */
    public function executeGlobalAction(string $action, array $params = []): array {
        $now = time();
        $cmd = '';
        $label = '';

        switch ($action) {
            case 'disable_notifications':
            case 'global_disable_notifications':
                $cmd = "DISABLE_NOTIFICATIONS";
                $label = '전역 알람 비활성화';
                break;
            case 'enable_notifications':
            case 'global_enable_notifications':
                $cmd = "ENABLE_NOTIFICATIONS";
                $label = '전역 알람 활성화';
                break;
            case 'stop_checks':
            case 'global_stop_checks':
                $cmd = "STOP_EXECUTING_SVC_CHECKS\n[{$now}] STOP_EXECUTING_HOST_CHECKS";
                $label = '전역 호스트/서비스 체크 일시 중지';
                break;
            case 'start_checks':
            case 'global_start_checks':
                $cmd = "START_EXECUTING_SVC_CHECKS\n[{$now}] START_EXECUTING_HOST_CHECKS";
                $label = '전역 호스트/서비스 체크 시작';
                break;
            case 'enable_event_handlers':
                $cmd = "ENABLE_EVENT_HANDLERS";
                $label = '이벤트 핸들러 활성화';
                break;
            case 'disable_event_handlers':
                $cmd = "DISABLE_EVENT_HANDLERS";
                $label = '이벤트 핸들러 비활성화';
                break;
            case 'enable_flap_detection':
                $cmd = "ENABLE_FLAP_DETECTION";
                $label = '플랩 감지 활성화';
                break;
            case 'disable_flap_detection':
                $cmd = "DISABLE_FLAP_DETECTION";
                $label = '플랩 감지 비활성화';
                break;
            case 'schedule_hostgroup_downtime':
                $hg = trim($params['hostgroup'] ?? '');
                if ($hg === '') {
                    return ['success' => false, 'message' => '호스트그룹을 지정해주세요.'];
                }
                $duration = max(300, (int)($params['duration_seconds'] ?? 7200));
                $start = $now;
                $end = $start + $duration;
                $comment = trim($params['comment'] ?? 'Hostgroup Scheduled Maintenance');
                $author = trim($params['author'] ?? 'nagiosadmin');
                $cmd = "SCHEDULE_HOSTGROUP_HOST_DOWNTIME;{$hg};{$start};{$end};1;0;{$duration};{$author};{$comment}\n" .
                       "[{$now}] SCHEDULE_HOSTGROUP_SVC_DOWNTIME;{$hg};{$start};{$end};1;0;{$duration};{$author};{$comment}";
                $label = "호스트그룹 '{$hg}' 전체 다운타임 예약";
                break;
            default:
                return ['success' => false, 'message' => '알 수 없는 전역 명령입니다: ' . $action];
        }

        $res = $this->writeCommands(explode("\n", $cmd));
        if ($res['success']) {
            $res['message'] = "{$label} 작업이 성공적으로 실행되었습니다.";
            $res['action_label'] = $label;
        }
        return $res;
    }
}
