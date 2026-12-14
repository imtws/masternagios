<?php

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;

/**
 * SSO 게이트웨이 호출과 JWT 검증.
 * JWT는 로그인 순간에 한 번 검증하고 버린다. 예외 메시지에 code, JWT, client_secret을 넣지 않는다.
 */
class SsoClient {
    private const JWKS_TTL = 300;
    private const CLOCK_SKEW = 30;

    private string $url;
    private string $clientId;

    public function __construct() {
        $this->url = rtrim((string)AppConfig::get('sso_url'), '/');
        $this->clientId = (string)AppConfig::get('sso_client_id');
        if (!str_starts_with($this->url, 'https://') && !AppConfig::get('allow_insecure_http')) {
            throw new RuntimeException('sso_url은 https://로 시작해야 합니다.');
        }
    }

    public function loginUrl(string $state): string {
        return $this->url . '/login?' . http_build_query(['client_id' => $this->clientId, 'state' => $state]);
    }

    public function logoutUrl(): string {
        return $this->url . '/logout?' . http_build_query(['client_id' => $this->clientId]);
    }

    /** code를 JWT로 바꾸고 검증해 사용자 정보를 돌려준다. */
    public function login(#[\SensitiveParameter] string $code): array {
        [$status, $body] = $this->request('/token', [
            'code' => $code,
            'client_id' => $this->clientId,
            'client_secret' => (string)AppConfig::get('sso_client_secret'),
        ]);
        if ($status !== 200 || !is_string($body['token'] ?? null)) {
            $error = is_string($body['error'] ?? null) ? preg_replace('/[^a-z_]/', '', $body['error']) : '';
            throw new SsoException("/token 응답 HTTP {$status} {$error}", $error);
        }
        return self::userFromClaims($this->verify($body['token']));
    }

    /** 서명(JWKS, kid), alg(RS256), iss, aud, exp를 모두 확인한다. */
    private function verify(#[\SensitiveParameter] string $token): array {
        $keys = $this->keys();
        $header = json_decode((string)base64_decode(strtr(explode('.', $token)[0], '-_', '+/')), true);
        $kid = is_array($header) && is_string($header['kid'] ?? null) ? $header['kid'] : '';
        if ($kid === '') throw new RuntimeException('JWT에 kid가 없습니다.');
        if (!isset($keys[$kid])) $keys = $this->keys(true);   // 게이트웨이가 서명 키를 바꿨을 때

        JWT::$leeway = self::CLOCK_SKEW;
        $claims = (array)JWT::decode($token, $keys);
        if (($claims['iss'] ?? null) !== $this->url) throw new RuntimeException('JWT iss가 다릅니다.');
        if (!in_array($this->clientId, (array)($claims['aud'] ?? []), true)) throw new RuntimeException('JWT aud가 다릅니다.');
        if (!isset($claims['exp'])) throw new RuntimeException('JWT에 exp가 없습니다.');
        if (!is_string($claims['sub'] ?? null) || $claims['sub'] === '') throw new RuntimeException('JWT에 sub가 없습니다.');
        return $claims;
    }

    private static function userFromClaims(array $c): array {
        $str = static fn(string $k): string => is_string($c[$k] ?? null) ? trim($c[$k]) : '';
        $email = $str('email');
        return [
            'sub' => $c['sub'],
            'name' => $str('name') ?: ($email ?: $c['sub']),
            'email' => $email,
            'department' => $str('department'),   // 게이트웨이가 부서를 조회하지 못하면 없다
        ];
    }

    /** @return array<string, \Firebase\JWT\Key> RS256 공개키만 */
    private function keys(bool $refresh = false): array {
        $cacheFile = AppConfig::dataDir() . '/sso-jwks.json';
        $cache = $refresh ? null : AtomicFile::readJson($cacheFile);
        if (!is_array($cache) || ($cache['url'] ?? '') !== $this->url
            || abs(time() - (int)($cache['fetched_at'] ?? 0)) >= self::JWKS_TTL) {
            [$status, $body] = $this->request('/.well-known/jwks.json');
            if ($status !== 200 || !is_array($body['keys'] ?? null)) {
                throw new RuntimeException("JWKS 응답 HTTP {$status}");
            }
            $cache = ['url' => $this->url, 'fetched_at' => time(), 'keys' => $body['keys']];
            AtomicFile::writeJson($cacheFile, $cache);
        }
        $rsa = array_values(array_filter($cache['keys'], static fn($k) => is_array($k)
            && ($k['kty'] ?? '') === 'RSA' && ($k['alg'] ?? 'RS256') === 'RS256' && is_string($k['kid'] ?? null)));
        return JWK::parseKeySet(['keys' => $rsa], 'RS256');
    }

    /** @return array{0:int,1:array} HTTP 코드와 JSON 본문 */
    private function request(string $path, #[\SensitiveParameter] ?array $json = null): array {
        $ch = curl_init($this->url . $path);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ];
        if ($json !== null) {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = json_encode($json, JSON_THROW_ON_ERROR);
            $opts[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        if ($raw === false) throw new RuntimeException("{$path} 통신 오류: " . curl_error($ch));
        $body = json_decode((string)$raw, true);
        return [(int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), is_array($body) ? $body : []];
    }
}
