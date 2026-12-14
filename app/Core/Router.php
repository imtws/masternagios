<?php

class Router {
    /** 조회 + 원격 명령(cmd.cgi) 라우트 */
    private static array $routes = [
        // Status & Tactical
        'tactical' => ['StatusController', 'tactical'],
        'status' => ['StatusController', 'tactical'],
        'problems' => ['StatusController', 'problems'],
        'notification_schedule' => ['StatusController', 'notificationSchedule'],
        'downtimes' => ['StatusController', 'downtimes'],

        // Hosts & Hostgroups
        'hostgroups' => ['HostController', 'hostgroups'],
        'hosts' => ['HostController', 'hosts'],

        // Services
        'services' => ['ServiceController', 'services'],

        // 개발판: 알람 통계
        'alarm_stats' => ['AlarmController', 'stats'],
        // 원격 Nagios 로그 (showlog.cgi)
        'logs' => ['LogController', 'index'],

        // 원격 Nagios 명령 (각 서버의 cmd.cgi로 전달)
        'execute_command' => ['CommandController', 'execute'],
        'delete_downtime' => ['CommandController', 'deleteDowntime'],
        'delete_comment' => ['CommandController', 'deleteComment'],
    ];

    /**
     * 원격에서 할 수 없거나 아직 붙이지 않은 기능.
     * (viewnagios에서는 로컬 설정 파일·nagios.log를 직접 다뤘다)
     */
    private static array $disabled = [
        // 전역 제어 (데몬 전체 알람·체크 켜고 끄기)
        'global_action',
        // 설정 편집 (로컬 .cfg 파일 수정 + nagios -v + reload)
        'notification_delivery_status',
        'get_hostgroups_config', 'save_hostgroup', 'delete_hostgroup', 'apply_hostgroup_intervals',
        'apply_hostgroup_timeperiod', 'get_commands_config', 'save_command', 'delete_command',
        'save_host', 'get_host_config', 'delete_config_targets', 'verify_config', 'reload_nagios',
        'get_templates', 'save_nagios_paths', 'get_monitor_dirs',
        'save_service', 'delete_service', 'get_services_for_host',
        'get_timeperiods', 'save_timeperiod', 'delete_timeperiod',
        // 가용성 (로컬 nagios.log 기반)
        'availability',
        // 감사 로그는 관리 화면(admin/)에서 조회
        'get_audit_logs', 'rollback_audit_action',
    ];

    public static function dispatch(Request $request): void {
        $action = $request->getAction();

        if (in_array($action, self::$disabled, true)) {
            Response::error('MasterNagios에서 쓸 수 없는 기능입니다: ' . $action, 403, ['disabled' => true]);
            return;
        }

        if (!isset(self::$routes[$action])) {
            Response::error("알 수 없는 API 액션입니다: {$action}", 404);
            return;
        }

        [$controllerClass, $method] = self::$routes[$action];

        if (!class_exists($controllerClass)) {
            Response::error("컨트롤러를 찾을 수 없습니다: {$controllerClass}", 500);
            return;
        }

        $controller = new $controllerClass($request);

        if (!method_exists($controller, $method)) {
            Response::error("컨트롤러 메서드를 찾을 수 없습니다: {$controllerClass}@{$method}", 500);
            return;
        }

        try {
            $controller->$method();
        } catch (\Throwable $e) {
            Response::error('내부 서버 오류: ' . $e->getMessage(), 500);
        }
    }
}
