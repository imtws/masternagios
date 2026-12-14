<?php
/**
 * 모의 SSO 게이트웨이 (테스트 전용). php -S로 띄운다.
 *   MOCK_SSO_DIR/config.json   client_id, client_secret, callback, logged_out, mode, claims
 *   MOCK_SSO_DIR/key1.pem, key2.pem
 * mode: ok | rotated | badsig | hs256 | none | badaud | badiss | expired | noexp | nosub | invalid_grant | invalid_client | error500
 */

$root = dirname(__DIR__, 2);
define('VIEWNAGIOS_ROOT', $root);
spl_autoload_register(static function ($c) use ($root) {
    if (str_starts_with($c, 'Firebase\\JWT\\')) require "$root/lib/php-jwt/" . substr($c, 13) . '.php';
});

use Firebase\JWT\JWT;

$dir = getenv('MOCK_SSO_DIR');
$cfg = json_decode(file_get_contents("$dir/config.json"), true);
$mode = $cfg['mode'] ?? 'ok';
$self = 'http://' . $_SERVER['HTTP_HOST'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$b64 = static fn($s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
$json = static function ($data, int $code = 200): never {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
};
file_put_contents("$dir/access.log", $_SERVER['REQUEST_METHOD'] . " $path\n", FILE_APPEND);

if ($path === '/login') {
    if (($_GET['client_id'] ?? '') !== $cfg['client_id'] || ($_GET['state'] ?? '') === '') $json(['error' => 'bad login'], 400);
    $code = bin2hex(random_bytes(16));
    touch("$dir/code-$code");
    header('Location: ' . $cfg['callback'] . '?' . http_build_query(['code' => $code, 'state' => $_GET['state']]), true, 302);
    exit;
}
if ($path === '/logout') {
    header('Location: ' . $cfg['logged_out'], true, 302);
    exit;
}
if ($path === '/.well-known/jwks.json') {
    $n = $mode === 'rotated' ? 2 : 1;
    $d = openssl_pkey_get_details(openssl_pkey_get_private(file_get_contents("$dir/key$n.pem")));
    $json(['keys' => [['kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => "key$n", 'n' => $b64($d['rsa']['n']), 'e' => $b64($d['rsa']['e'])]]]);
}
if ($path === '/token') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['CONTENT_TYPE'] ?? '') !== 'application/json') $json(['error' => 'invalid_request'], 415);
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    if ($mode === 'error500') $json(['error' => 'server_error'], 500);
    if ($mode === 'invalid_client' || ($in['client_id'] ?? '') !== $cfg['client_id'] || ($in['client_secret'] ?? '') !== $cfg['client_secret']) {
        $json(['error' => 'invalid_client'], 401);
    }
    $codeFile = "$dir/code-" . preg_replace('/[^0-9a-f]/', '', (string)($in['code'] ?? ''));
    if ($mode === 'invalid_grant' || !is_file($codeFile)) $json(['error' => 'invalid_grant'], 400);
    unlink($codeFile);

    $claims = array_filter(($cfg['claims'] ?? []) + [
        'iss' => $self, 'aud' => [$cfg['client_id']], 'sub' => 'works-user-1', 'email' => 'hong@example.com', 'name' => '홍길동',
        'department' => '개발팀', 'iat' => time(), 'exp' => time() + 300, 'jti' => bin2hex(random_bytes(8)),
    ], static fn($v) => $v !== null);
    if ($mode === 'badaud') $claims['aud'] = ['other-service'];
    if ($mode === 'badiss') $claims['iss'] = 'https://evil.example.com';
    if ($mode === 'expired') { $claims['iat'] -= 3600; $claims['exp'] -= 3600; }
    if ($mode === 'noexp') unset($claims['exp']);
    if ($mode === 'nosub') unset($claims['sub']);
    $pem = static fn(int $n) => file_get_contents("$dir/key$n.pem");
    $token = match ($mode) {
        'badsig' => JWT::encode($claims, $pem(2), 'RS256', 'key1'),
        'rotated' => JWT::encode($claims, $pem(2), 'RS256', 'key2'),
        // 공개키를 HMAC 비밀키로 쓰는 위조
        'hs256' => JWT::encode($claims, openssl_pkey_get_details(openssl_pkey_get_private($pem(1)))['key'], 'HS256', 'key1'),
        'none' => $b64(json_encode(['alg' => 'none', 'typ' => 'JWT', 'kid' => 'key1'])) . '.' . $b64(json_encode($claims)) . '.',
        default => JWT::encode($claims, $pem(1), 'RS256', 'key1'),
    };
    $json(['token' => $token]);
}
http_response_code(404);
