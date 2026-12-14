<?php

/**
 * 로그인 확인과 서비스 세션. 로그인 자체는 SSO 게이트웨이(NAVER WORKS)가 맡는다 (SsoClient).
 *
 * - 세션이 없으면 화면 요청은 게이트웨이로 보내고(requirePage), API 요청은 401을 돌려준다(requireApi).
 * - 세션은 로그인 시각부터 sso_session_sec(기본 8시간) 뒤에 끝난다. 쓰고 있어도 늘어나지 않는다.
 * - SSO 설정이 없으면 아무도 못 들어온다. 예외는 개발용 php -S에서 dev_admin_user를 지정했을 때뿐이다.
 * - 사용자 식별은 sub(NAVER WORKS 사용자 ID)로 한다. 이메일·이름·부서는 표시용이다.
 */
class Auth {
    private const COOKIE = 'masternagios_sid';

    private static ?array $user = null;
    private static bool $loaded = false;

    /** @return array{sub:string,name:string,email:string,department:string,dev?:bool}|null */
    public static function user(): ?array {
        if (!self::$loaded) {
            self::$loaded = true;
            self::$user = self::devUser() ?? self::sessionUser();
        }
        return self::$user;
    }

    /** 감사 로그에 남길 이름. 동명이인을 가리도록 이메일을 붙인다. */
    public static function label(array $user): string {
        return $user['email'] !== '' && $user['email'] !== $user['name']
            ? "{$user['name']} ({$user['email']})" : $user['name'];
    }

    public static function requirePage(): array {
        $user = self::user();
        if ($user !== null) return $user;
        self::requireConfigured();
        if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
            self::message(401, '로그인이 필요합니다', '다시 로그인한 뒤 시도해 주세요.', '로그인');
        }
        self::startLogin((string)($_SERVER['REQUEST_URI'] ?? ''));
    }

    public static function requireApi(): array {
        $user = self::user();
        if ($user !== null) return $user;
        header('Cache-Control: no-store');
        // assets/js/common/auth.js가 이 헤더를 보고 로그인 화면으로 옮긴다.
        header('X-Login-Required: 1');
        Response::error('로그인이 필요합니다.', 401);
        exit;
    }

    /* ---------------------------------------------------------- 로그인·콜백·로그아웃 */

    private static function startLogin(string $returnTo): never {
        $state = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        self::setLoginCookie('sso_state', $state, time() + 600);
        self::setLoginCookie('sso_return', self::safeReturn($returnTo), time() + 600);
        self::redirect((new SsoClient())->loginUrl($state));
    }

    public static function handleCallback(): never {
        self::requireConfigured();
        $home = self::basePath() . '/';
        $code = is_string($_GET['code'] ?? null) ? $_GET['code'] : '';
        $state = is_string($_GET['state'] ?? null) ? $_GET['state'] : '';
        $expected = is_string($_COOKIE['sso_state'] ?? null) ? $_COOKIE['sso_state'] : '';
        $returnTo = self::safeReturn(is_string($_COOKIE['sso_return'] ?? null) ? $_COOKIE['sso_return'] : '');

        if ($code === '' || $state === '' || $expected === '' || !hash_equals($expected, $state)) {
            // 이미 로그인된 브라우저의 새로고침·뒤로 가기. 받은 code는 쓰지 않는다.
            if (self::user() !== null) self::redirect($home);
            self::message(400, '로그인을 마치지 못했습니다', '로그인 요청이 만료됐거나 다른 탭에서 새로 시작됐습니다. 다시 로그인해 주세요.', '다시 로그인');
        }
        self::setLoginCookie('sso_state', '', 1);
        self::setLoginCookie('sso_return', '', 1);

        try {
            $user = (new SsoClient())->login($code);
        } catch (Throwable $e) {
            // SsoClient의 예외에는 code, JWT, client_secret이 들어가지 않는다.
            error_log('masternagios SSO 로그인 실패: ' . $e->getMessage());
            if ($e instanceof SsoException && $e->error === 'invalid_grant') self::redirect($home);
            self::message(502, '로그인하지 못했습니다', '로그인 서버와 통신하는 중 문제가 생겼습니다. 잠시 뒤 다시 시도하고, 계속되면 관리자에게 알려 주세요.', '다시 로그인');
        }
        self::createSession($user);
        self::redirect($returnTo);
    }

    public static function handleLogout(): never {
        self::requireConfigured();
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST');
            self::message(405, '로그아웃은 화면의 로그아웃 버튼으로 할 수 있습니다', '', '처음으로');
        }
        if (self::hasSessionFile()) {
            self::openSession();
            $_SESSION = [];
            session_destroy();
        }
        self::expireSessionCookie();
        self::redirect((new SsoClient())->logoutUrl(), 303);
    }

    /* ---------------------------------------------------------- 세션 */

    private static function lifetime(): int {
        return max(60, (int)AppConfig::get('sso_session_sec'));
    }

    private static function sessionDir(): string {
        return AppConfig::dataDir() . '/sessions';
    }

    private static function openSession(bool $readOnly = false): void {
        AtomicFile::ensureDir(self::sessionDir(), 0700);
        session_name(self::COOKIE);
        session_set_cookie_params([
            'lifetime' => self::lifetime(),
            'path' => self::basePath() . '/',
            'secure' => (bool)AppConfig::get('sso_cookie_secure'),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $ok = session_start([
            'save_handler' => 'files',
            'save_path' => self::sessionDir(),   // 다른 PHP 앱의 세션 정리 주기에 영향받지 않게 따로 둔다
            'gc_maxlifetime' => self::lifetime(),
            'gc_probability' => 1,
            'gc_divisor' => 100,
            'use_strict_mode' => 1,
            'use_only_cookies' => 1,
            'read_and_close' => $readOnly,       // 동시에 오는 API 요청이 서로 기다리지 않게
        ]);
        if (!$ok) throw new RuntimeException('세션을 열 수 없습니다.');
    }

    /** 서버에 없는 세션 쿠키로는 세션을 만들지 않는다. */
    private static function hasSessionFile(): bool {
        $id = $_COOKIE[self::COOKIE] ?? null;
        return is_string($id) && preg_match('/^[A-Za-z0-9,-]{22,256}$/', $id)
            && is_file(self::sessionDir() . '/sess_' . $id);
    }

    private static function sessionUser(): ?array {
        if (PHP_SAPI === 'cli' || !self::isConfigured() || !self::hasSessionFile()) return null;
        self::openSession(true);
        $user = $_SESSION['user'] ?? null;
        $loginAt = (int)($_SESSION['login_at'] ?? 0);
        if (!is_array($user) || ($user['sub'] ?? '') === '' || $loginAt + self::lifetime() <= time()) return null;
        return $user;
    }

    private static function createSession(array $user): void {
        self::openSession();
        session_regenerate_id(true);   // 로그인할 때마다 새 세션 ID
        $_SESSION = ['user' => $user, 'login_at' => time()];
        session_write_close();
    }

    private static function expireSessionCookie(): void {
        setcookie(self::COOKIE, '', [
            'expires' => 1,
            'path' => self::basePath() . '/',
            'secure' => (bool)AppConfig::get('sso_cookie_secure'),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    private static function setLoginCookie(string $name, string $value, int $expires): void {
        setcookie($name, $value, [
            'expires' => $expires,
            'path' => self::basePath() . '/sso/callback',
            'secure' => (bool)AppConfig::get('sso_cookie_secure'),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /* ---------------------------------------------------------- 설정·경로 */

    public static function isConfigured(): bool {
        foreach (['sso_url', 'sso_client_id', 'sso_client_secret'] as $key) {
            if ((string)AppConfig::get($key) === '') return false;
        }
        return true;
    }

    private static function requireConfigured(): void {
        if (self::isConfigured()) return;
        error_log('masternagios: SSO 설정(sso_client_id, sso_client_secret)이 없어 요청을 거부했습니다.');
        self::message(503, '로그인 설정이 없습니다', '관리자가 config.local.php에 SSO 설정을 넣어야 합니다. README의 "SSO 로그인"을 참고하세요.');
    }

    /** 개발용 php -S: SSO 설정이 없고 dev_admin_user가 있으면 그 이름으로 들어온다 (tests/dev-server.sh). */
    private static function devUser(): ?array {
        if (PHP_SAPI !== 'cli-server' || self::isConfigured()) return null;
        $name = (string)AppConfig::get('dev_admin_user');
        return $name === '' ? null : ['sub' => $name, 'name' => $name, 'email' => '', 'department' => '', 'dev' => true];
    }

    /** 설치 URL 경로 (예: /masternagios, 도메인 루트에 설치했으면 빈 문자열) */
    public static function basePath(): string {
        static $base = null;
        if ($base !== null) return $base;
        $root = (string)realpath(VIEWNAGIOS_ROOT);
        $file = (string)realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
        $name = (string)($_SERVER['SCRIPT_NAME'] ?? '');
        if (str_starts_with($file, $root . '/')) {
            $rel = substr($file, strlen($root));
            // 웹 서버가 /sso/callback을 sso/callback/index.php로 연결하면 SCRIPT_NAME에 index.php가 없을 수 있다.
            foreach ([$rel, preg_replace('~/index\.php$~', '', $rel)] as $suffix) {
                if ($suffix !== '' && str_ends_with($name, $suffix)) {
                    return $base = substr($name, 0, -strlen($suffix));
                }
            }
        }
        throw new RuntimeException('설치 경로를 알 수 없습니다.');
    }

    /** 로그인 뒤 돌아갈 주소. 이 서비스 안의 경로가 아니면 첫 화면으로 보낸다. */
    public static function safeReturn(string $path): string {
        $home = self::basePath() . '/';
        if (!str_starts_with($path, $home) || strlen($path) > 2000
            || preg_match('~^/[/\\\\]|[\x00-\x20\x7f\\\\]~', $path)
            || str_starts_with($path, $home . 'sso/')) {
            return $home;
        }
        return $path;
    }

    private static function redirect(string $url, int $code = 302): never {
        header('Cache-Control: no-store');
        header('Location: ' . $url, true, $code);
        exit;
    }

    public static function message(int $status, string $title, string $text, string $linkLabel = ''): never {
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        $base = self::basePath();
        require __DIR__ . '/../Views/auth/message.php';
        exit;
    }
}
