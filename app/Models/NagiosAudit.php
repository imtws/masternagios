<?php

class NagiosAudit {
    private string $filePath;

    public function __construct(?string $filePath = null) {
        $this->filePath = $filePath ?? dirname(__DIR__, 2) . '/data/audit.json';
    }

    private function loadEntries(): array {
        if (!file_exists($this->filePath)) {
            return [];
        }
        $raw = file_get_contents($this->filePath);
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    private function saveEntries(array $entries): bool {
        if (count($entries) > 2000) {
            $entries = array_slice($entries, 0, 2000);
        }
        $dir = dirname($this->filePath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return (bool)file_put_contents(
            $this->filePath,
            json_encode($entries, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
        );
    }

    public static function recordTarget(string $type, string $idField, int $id, array $row = []): array {
        $target = ['type' => $type, $idField => $id];
        foreach (['host_name', 'service_description', 'entry_time', 'start_time', 'end_time'] as $key) {
            if (isset($row[$key])) $target[$key] = $row[$key];
        }
        $target['name'] = empty($target['host_name'])
            ? '대상 확인 불가'
            : $target['host_name'] . (empty($target['service_description']) ? '' : ' / ' . $target['service_description']);
        return $target;
    }

    public static function getSupportedRollbackActions(): array {
        return [
            'disable_notifications',
            'enable_notifications',
            'disable_check',
            'enable_check',
            'schedule_downtime',
            'acknowledge_problem',
            'remove_acknowledgement',
            'global_disable_notifications',
            'global_enable_notifications',
            'global_stop_checks',
            'global_start_checks'
        ];
    }

    public function recordAction(string $user, string $actionType, array $targets, array $params = [], array $extra = []): string {
        $entries = $this->loadEntries();
        $auditId = 'audit_' . time() . '_' . bin2hex(random_bytes(4));
        $now = time();

        $actionLabels = [
            'disable_notifications' => '알람 비활성화',
            'enable_notifications' => '알람 활성화',
            'schedule_downtime' => '다운타임 예약',
            'delete_downtime' => '다운타임 해제',
            'recheck' => '즉시 재점검',
            'custom_notification' => '사용자 지정 알림',
            'add_comment' => '메모 남기기',
            'disable_check' => '모니터링 체크 비활성화',
            'enable_check' => '모니터링 체크 활성화',
            'acknowledge_problem' => '장애 확인(Acknowledge)',
            'remove_acknowledgement' => '장애 확인(Ack) 해제',
            'add_comment' => '코멘트/메모 등록',
            'delete_comment' => '코멘트/메모 삭제',
            'global_disable_notifications' => '전역 알람 비활성화',
            'global_enable_notifications' => '전역 알람 활성화',
            'global_stop_checks' => '전역 체크 일시 중지',
            'global_start_checks' => '전역 체크 시작',
            'global_schedule_hostgroup_downtime' => '호스트그룹 다운타임 예약',
            'global_enable_flap_detection' => '플랩 감지 활성화',
            'global_disable_flap_detection' => '플랩 감지 비활성화',
            'save_host' => '새 호스트 등록',
            'edit_host' => '호스트 설정 편집',
            'add_service' => '서비스 등록',
            'edit_service' => '서비스 편집',
            'delete_service' => '서비스 삭제',
            'save_hostgroup' => '호스트그룹 설정 저장',
            'save_nagios_paths' => 'Nagios 설정 경로 저장',
            'delete_hostgroup' => '호스트그룹 삭제',
            'delete_config_targets' => '선택한 설정 삭제',
            'apply_hostgroup_intervals' => '호스트그룹 점검 주기 일괄 적용',
            'apply_hostgroup_timeperiod' => '호스트그룹 점검/알람 시간대 일괄 적용',
            'save_command' => '커맨드 설정 저장',
            'delete_command' => '커맨드 삭제',
            'save_timeperiod' => 'Timeperiod 설정 저장',
            'delete_timeperiod' => 'Timeperiod 삭제',
            // masternagios 원격 서버 관리
            'add_instance' => '원격 서버 등록',
            'edit_instance' => '원격 서버 수정',
            'delete_instance' => '원격 서버 삭제',
            'save_fixtures' => '원본 응답 저장'
        ];

        $entry = [
            'id' => $auditId,
            'timestamp' => $now,
            'datetime' => date('Y-m-d H:i:s', $now),
            'user' => $user ?: 'nagiosadmin',
            'action_type' => $actionType,
            'action_label' => $actionLabels[$actionType] ?? $actionType,
            'targets' => $targets,
            'target_count' => count($targets),
            'params' => $params,
            'extra' => $extra,
            'status' => 'applied', // applied | reverted
            'can_rollback' => in_array($actionType, self::getSupportedRollbackActions(), true),
            'reverted_at' => null,
            'reverted_by' => null
        ];

        array_unshift($entries, $entry);
        $this->saveEntries($entries);

        return $auditId;
    }

    public function getAuditLogs(int $limit = 50, int $page = 1, string $search = '', string $statusFilter = ''): array {
        $entries = $this->loadEntries();
        $supportedRollbacks = self::getSupportedRollbackActions();
        $knownTargets = [];
        foreach ($entries as $entry) {
            foreach ($entry['targets'] ?? [] as $target) {
                $field = isset($target['downtime_id']) ? 'downtime_id' : (isset($target['comment_id']) ? 'comment_id' : null);
                if ($field && !empty($target['host_name']) && !empty($target['entry_time'])) {
                    $key = $field . ':' . $target['type'] . ':' . $target[$field];
                    $knownTargets[$key][] = $target;
                }
            }
        }
        foreach ($entries as &$entry) {
            foreach ($entry['targets'] ?? [] as $index => $target) {
                $field = isset($target['downtime_id']) ? 'downtime_id' : (isset($target['comment_id']) ? 'comment_id' : null);
                if (!$field || !empty($target['host_name'])) continue;
                $key = $field . ':' . ($target['type'] ?? '') . ':' . $target[$field];
                $candidates = array_filter($knownTargets[$key] ?? [], static function (array $candidate) use ($entry): bool {
                    return (int) $candidate['entry_time'] <= (int) ($entry['timestamp'] ?? 0);
                });
                if ($candidates) {
                    $candidate = reset($candidates);
                    foreach ($candidates as $other) {
                        if (($other['host_name'] ?? '') !== ($candidate['host_name'] ?? '')
                            || ($other['service_description'] ?? '') !== ($candidate['service_description'] ?? '')) continue 2;
                    }
                    $entry['targets'][$index] = $candidate;
                }
            }
        }
        unset($entry);

        if ($search !== '' || $statusFilter !== '') {
            $sLower = mb_strtolower($search);
            $entries = array_values(array_filter($entries, function($item) use ($sLower, $statusFilter) {
                if ($statusFilter !== '' && ($item['status'] ?? 'applied') !== $statusFilter) {
                    return false;
                }
                if ($sLower === '') {
                    return true;
                }
                $userMatch = str_contains(mb_strtolower($item['user'] ?? ''), $sLower);
                $actionMatch = str_contains(mb_strtolower($item['action_label'] ?? ''), $sLower) ||
                               str_contains(mb_strtolower($item['action_type'] ?? ''), $sLower);
                $commentMatch = str_contains(mb_strtolower($item['params']['comment'] ?? ''), $sLower);
                $targetMatch = false;
                if (!empty($item['targets']) && is_array($item['targets'])) {
                    foreach ($item['targets'] as $t) {
                        if (str_contains(mb_strtolower($t['host_name'] ?? ''), $sLower) ||
                            str_contains(mb_strtolower($t['service_description'] ?? ''), $sLower) ||
                            str_contains(mb_strtolower($t['name'] ?? ''), $sLower)) {
                            $targetMatch = true;
                            break;
                        }
                    }
                }
                return $userMatch || $actionMatch || $commentMatch || $targetMatch
                    || str_contains(mb_strtolower($item['id'] ?? ''), $sLower)
                    || str_contains(mb_strtolower($item['params']['rollback_of'] ?? ''), $sLower);
            }));
        }

        $total = count($entries);
        $totalPages = max(1, (int)ceil($total / $limit));
        $page = max(1, min($page, $totalPages));
        $offset = ($page - 1) * $limit;
        $items = array_slice($entries, $offset, $limit);

        // Dynamically compute can_rollback for legacy entries
        foreach ($items as &$item) {
            $item['can_rollback'] = in_array($item['action_type'] ?? '', $supportedRollbacks, true);
        }
        unset($item);

        return [
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'total_pages' => $totalPages,
            'items' => $items
        ];
    }

    public function rollback(string $auditId, NagiosCommand $commander, string $user = 'system', ?NagiosParser $parser = null): array {
        $entries = $this->loadEntries();
        $targetIndex = null;
        $entry = null;

        foreach ($entries as $i => $item) {
            if (($item['id'] ?? '') === $auditId) {
                $targetIndex = $i;
                $entry = $item;
                break;
            }
        }

        if ($entry === null) {
            return ['success' => false, 'message' => '해당 감사 로그 항목을 찾을 수 없습니다.'];
        }

        if (($entry['status'] ?? '') === 'reverted') {
            return ['success' => false, 'message' => '이미 원복(롤백) 처리된 작업입니다.'];
        }

        $actionType = $entry['action_type'] ?? '';
        $targets = $entry['targets'] ?? [];

        // Special handling for schedule_downtime: Find and delete scheduled downtimes in Nagios
        if ($actionType === 'schedule_downtime') {
            if ($parser === null) {
                $parser = new NagiosParser();
            }
            $dtData = $parser->getData();
            $hostDts = $dtData['downtimes']['host'] ?? [];
            $svcDts = $dtData['downtimes']['service'] ?? [];
            $window = $entry['extra']['downtime'] ?? null;
            $auditComment = $entry['params']['comment'] ?? '';
            $matched = [];
            $recordKeys = [];
            foreach ($targets as $target) {
                $type = $target['type'] ?? 'host';
                $host = $target['host_name'] ?? '';
                if ($host === '') continue;
                $kinds = $type === 'host' && !empty($entry['params']['include_services']) ? ['host', 'service'] : [$type];
                foreach ($kinds as $kind) {
                    foreach ($kind === 'host' ? $hostDts : $svcDts as $downtime) {
                        if (($downtime['host_name'] ?? '') !== $host
                            || ($type === 'service' && ($downtime['service_description'] ?? '') !== ($target['service_description'] ?? ''))
                            || (!$window && $auditComment !== '' && ($downtime['comment'] ?? '') !== $auditComment)) {
                            continue;
                        }
                        if ($window) {
                            if ((int) ($downtime['start_time'] ?? 0) !== (int) $window['start_time']
                                || (int) ($downtime['end_time'] ?? 0) !== (int) $window['end_time']
                                || ($downtime['author'] ?? '') !== $window['author']
                                || ($downtime['comment'] ?? '') !== $window['comment']) continue;
                        } else {
                            $entryTime = (int) ($downtime['entry_time'] ?? 0);
                            if ($entryTime <= 0 || abs($entryTime - (int) $entry['timestamp']) > 5) continue;
                            $duration = (int) ($entry['params']['duration_minutes'] ?? 0);
                            if ($duration > 0 && (int) ($downtime['end_time'] ?? 0) - (int) ($downtime['start_time'] ?? 0) !== $duration * 60) continue;
                        }

                        $id = (int) ($downtime['downtime_id'] ?? 0);
                        if ($id <= 0) continue;
                        $key = serialize([$kind, $host, $downtime['service_description'] ?? '']);
                        if (isset($recordKeys[$key]) && $recordKeys[$key] !== $id) {
                            return ['success' => false, 'message' => '같은 조건의 다운타임이 여러 건 있습니다. 다운타임 관리에서 ID를 확인해 해제해 주세요.'];
                        }
                        $recordKeys[$key] = $id;
                        $matched[$kind . ':' . $id] = self::recordTarget($kind, 'downtime_id', $id, $downtime);
                    }
                }
            }

            if (!$matched) {
                return ['success' => false, 'message' => '이 예약과 일치하는 다운타임을 확인할 수 없습니다. 다운타임 관리에서 현재 상태를 확인해 주세요.'];
            }

            $deleted = [];
            $failed = 0;
            foreach ($matched as $target) {
                $result = $commander->deleteDowntime($target['type'], $target['downtime_id']);
                if (!empty($result['success'])) $deleted[] = $target;
                else $failed++;
            }
            $deletedCount = count($deleted);
            if ($failed) {
                if ($deleted) {
                    $this->recordAction($user, 'delete_downtime', $deleted, [
                        'rollback_of' => $auditId,
                        'comment' => "다운타임 일부 해제 요청 {$deletedCount}건, 실패 {$failed}건"
                    ]);
                }
                return ['success' => false, 'message' => "다운타임 해제 요청 {$deletedCount}건, 실패 {$failed}건입니다."];
            }

            $entries[$targetIndex]['status'] = 'reverted';
            $entries[$targetIndex]['reverted_at'] = time();
            $entries[$targetIndex]['reverted_by'] = $user;
            $this->saveEntries($entries);

            $this->recordAction(
                $user,
                'delete_downtime',
                $deleted ?: $targets,
                ['rollback_of' => $auditId, 'comment' => "감사로그 [{$auditId}] 다운타임 예약 원복" . ($deletedCount > 0 ? " ({$deletedCount}건)" : "")]
            );

            if ($deletedCount > 0) {
                return [
                    'success' => true,
                    'message' => "다운타임 예약을 원복했습니다. ({$deletedCount}건 해제)"
                ];
            } else {
                return [
                    'success' => true,
                    'message' => "다운타임 예약을 원복 처리했습니다. 해당 다운타임은 이미 종료되었거나 해제되었습니다."
                ];
            }
        }

        $reverseAction = '';

        switch ($actionType) {
            case 'disable_notifications':
                $reverseAction = 'enable_notifications';
                break;
            case 'enable_notifications':
                $reverseAction = 'disable_notifications';
                break;
            case 'disable_check':
                $reverseAction = 'enable_check';
                break;
            case 'enable_check':
                $reverseAction = 'disable_check';
                break;
            case 'acknowledge_problem':
                $reverseAction = 'remove_acknowledgement';
                break;
            case 'remove_acknowledgement':
                $reverseAction = 'acknowledge_problem';
                break;
            case 'global_disable_notifications':
                $reverseAction = 'global_enable_notifications';
                break;
            case 'global_enable_notifications':
                $reverseAction = 'global_disable_notifications';
                break;
            case 'global_stop_checks':
                $reverseAction = 'global_start_checks';
                break;
            case 'global_start_checks':
                $reverseAction = 'global_stop_checks';
                break;
            default:
                return ['success' => false, 'message' => '해당 작업 유형은 자동 원복을 지원하지 않습니다.'];
        }

        $revResult = null;
        if (str_starts_with($reverseAction, 'global_')) {
            $act = substr($reverseAction, 7);
            $revResult = $commander->executeGlobalAction($act);
        } else {
            $params = [];
            if ($reverseAction === 'acknowledge_problem') {
                $params = ['author' => $user, 'comment' => "감사로그 [{$auditId}] 작업 원복에 의한 재확인"];
            }
            $revResult = $commander->executeBulkAction($reverseAction, $targets, $params);
        }

        if (!empty($revResult['success'])) {
            $entries[$targetIndex]['status'] = 'reverted';
            $entries[$targetIndex]['reverted_at'] = time();
            $entries[$targetIndex]['reverted_by'] = $user;
            $this->saveEntries($entries);

            // Record the rollback as a new audit entry
            $this->recordAction(
                $user,
                $reverseAction,
                $targets,
                ['rollback_of' => $auditId, 'comment' => "감사로그 [{$auditId}] 작업 원복 실행"]
            );

            return [
                'success' => true,
                'message' => "작업이 성공적으로 원복되었습니다: {$entries[$targetIndex]['action_label']} -> 반대 조치 적용 완료"
            ];
        }

        return [
            'success' => false,
            'message' => '원복 커맨드 실행 실패: ' . ($revResult['message'] ?? '명령 파이프 오류')
        ];
    }
}
