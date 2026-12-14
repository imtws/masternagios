<?php

/**
 * masternagios 설정값.
 *
 * 기본값은 아래 DEFAULTS. 운영 환경에서 바꿀 값은 프로젝트 루트의 config.local.php
 * (배열 반환, git 제외)에 적는다. 환경변수 MASTERNAGIOS_* 가 있으면 가장 우선한다.
 * (환경변수는 CLI 테스트용. PHP-FPM은 기본적으로 환경변수를 넘기지 않는다.)
 */
class AppConfig {
    private const DEFAULTS = [
        // 비밀번호 암호화 키 (웹 루트 밖, apache:apache 0600)
        'secret_key_file' => '/etc/masternagios/secret.key',
        // 런타임 데이터 디렉터리 (HTTP 접근 차단)
        'data_dir' => null, // null이면 VIEWNAGIOS_ROOT/data
        // 원격 요청 1건 타임아웃(초). 인스턴스의 요청은 병렬로 나가므로 인스턴스당 제한과 같다.
        'request_timeout' => 10,
        'connect_timeout' => 5,
        // 수집(상태·설정 조회) 요청 1건 타임아웃(초). 큰 서버는 statusjson servicelist가 10MB 가까이 되고
        // 압축 없이 내려와 회선 상태에 따라 10~20초 걸린다. 명령 전송은 request_timeout을 쓴다.
        'collect_timeout' => 30,
        // objectjson(설정 정보) 재수집 주기(초)
        'objects_refresh_sec' => 600,
        // 마지막 수집 성공 후 이 시간이 지나면 stale
        'stale_after_sec' => 180,
        // 응답 본문 최대 크기(바이트). 넘으면 실패 처리.
        'max_response_bytes' => 100 * 1024 * 1024,
        // true일 때만 http:// base URL 허용 (로컬 모의 서버 테스트 전용)
        'allow_insecure_http' => false,
        // SSO 게이트웨이(NAVER WORKS 로그인). client_id와 secret이 없으면 아무도 들어올 수 없다.
        'sso_url' => 'https://sso.example.com',
        'sso_client_id' => '',
        'sso_client_secret' => '',
        // 로그인 유지 시간(초). 로그인한 시각부터 센다.
        'sso_session_sec' => 8 * 3600,
        // 쿠키의 Secure 속성. 로컬 http 테스트에서만 끈다.
        'sso_cookie_secure' => true,
        // 관리 화면(admin/)에 들어올 수 있는 NAVER WORKS 사용자 ID(sub) 목록.
        // 권한 없는 사람이 admin/에 들어가면 자기 사용자 ID가 화면에 나온다.
        // 비어 있으면 아무도 들어올 수 없다 (config.local.php에서 지정).
        'admin_users' => [],
        // PHP 내장 웹 서버(php -S) 테스트 전용 관리자 이름. 다른 SAPI에서는 무시한다.
        'dev_admin_user' => '',
        // 뷰어에서 원격 Nagios 명령(다운타임·알람·점검·메모·ACK)을 보낼 수 있는 사용자 ID(sub) 목록.
        // null이면 뷰어에 로그인한 모든 사용자, 빈 배열이면 아무도 못 보낸다.
        'command_users' => null,
        // 명령 전송 뒤 이 초만큼 기다렸다가 해당 서버만 다시 수집한다 (0이면 끔).
        // Nagios가 상태 파일을 쓰는 주기(status_update_interval, 기본 10초)보다 길게.
        'refresh_after_command_sec' => 15,
        // 위 재수집에 쓰는 PHP CLI 경로 (웹 서버의 PHP_BINARY는 php-fpm일 수 있다)
        'php_cli' => PHP_BINDIR . '/php',
        // 알람 통계: 원격 알림 기록 조회 1건 타임아웃(초). 큰 서버의 30일 조회는 수십 초 걸린다.
        'alarm_stats_timeout' => 90,
    ];

    private const ENV_MAP = [
        'secret_key_file' => 'MASTERNAGIOS_KEY_FILE',
        'data_dir' => 'MASTERNAGIOS_DATA_DIR',
        'allow_insecure_http' => 'MASTERNAGIOS_ALLOW_HTTP',
        'request_timeout' => 'MASTERNAGIOS_REQUEST_TIMEOUT',
        'collect_timeout' => 'MASTERNAGIOS_COLLECT_TIMEOUT',
        'dev_admin_user' => 'MASTERNAGIOS_DEV_ADMIN_USER',
        'sso_url' => 'SSO_URL',
        'sso_client_id' => 'SSO_CLIENT_ID',
        'sso_client_secret' => 'SSO_CLIENT_SECRET',
        'sso_session_sec' => 'MASTERNAGIOS_SSO_SESSION_SEC',
        'sso_cookie_secure' => 'MASTERNAGIOS_SSO_COOKIE_SECURE',
        'refresh_after_command_sec' => 'MASTERNAGIOS_REFRESH_AFTER_COMMAND_SEC',
    ];

    private static ?array $values = null;

    public static function get(string $key) {
        if (self::$values === null) {
            self::load();
        }
        return self::$values[$key] ?? null;
    }

    public static function dataDir(): string {
        return rtrim((string)self::get('data_dir'), '/');
    }

    private static function load(): void {
        $values = self::DEFAULTS;
        $local = VIEWNAGIOS_ROOT . '/config.local.php';
        if (is_file($local)) {
            $override = require $local;
            if (is_array($override)) {
                $values = array_merge($values, array_intersect_key($override, self::DEFAULTS));
            }
        }
        foreach (self::ENV_MAP as $key => $env) {
            $v = getenv($env);
            if ($v === false || $v === '') continue;
            $values[$key] = match (gettype(self::DEFAULTS[$key])) {
                'boolean' => in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true),
                'integer' => (int)$v,
                default => $v,
            };
        }
        if (empty($values['data_dir'])) {
            $values['data_dir'] = VIEWNAGIOS_ROOT . '/data';
        }
        self::$values = $values;
    }
}
