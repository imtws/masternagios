<?php

/**
 * 원격 Nagios 계정 비밀번호 암호화 (libsodium secretbox: XSalsa20-Poly1305).
 *
 * 키 파일: base64로 인코딩한 32바이트 키 한 줄. bin/genkey.php로 만든다.
 * 암호문 형식: "v1:" . base64(nonce(24) . ciphertext)
 */
class SecretBox {
    private const PREFIX = 'v1:';

    private string $key;

    public function __construct(?string $keyFile = null) {
        if (!function_exists('sodium_crypto_secretbox')) {
            throw new RuntimeException('PHP sodium 확장이 없습니다 (php-sodium 패키지 설치 필요).');
        }
        $keyFile ??= (string)AppConfig::get('secret_key_file');
        $this->key = self::loadKey($keyFile);
    }

    public static function loadKey(string $keyFile): string {
        clearstatcache(true, $keyFile);
        if (!is_file($keyFile)) {
            throw new RuntimeException("암호화 키 파일이 없습니다: {$keyFile} (README의 '암호화 키 생성' 참고)");
        }
        if (!is_readable($keyFile)) {
            throw new RuntimeException("암호화 키 파일을 읽을 권한이 없습니다: {$keyFile}");
        }
        $perms = @fileperms($keyFile);
        if ($perms !== false && ($perms & 0o077) !== 0) {
            throw new RuntimeException("암호화 키 파일 권한이 너무 넓습니다 (600 이어야 함): {$keyFile}");
        }
        $key = base64_decode(trim((string)file_get_contents($keyFile)), true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new RuntimeException("암호화 키 형식이 올바르지 않습니다: {$keyFile}");
        }
        return $key;
    }

    public static function generateKey(): string {
        return base64_encode(sodium_crypto_secretbox_keygen());
    }

    public function encrypt(string $plain): string {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox($plain, $nonce, $this->key);
        return self::PREFIX . base64_encode($nonce . $cipher);
    }

    public function decrypt(string $encoded): string {
        if (!str_starts_with($encoded, self::PREFIX)) {
            throw new RuntimeException('지원하지 않는 암호문 형식입니다.');
        }
        $raw = base64_decode(substr($encoded, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new RuntimeException('암호문이 손상되었습니다.');
        }
        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, $this->key);
        if ($plain === false) {
            throw new RuntimeException('비밀번호를 복호화할 수 없습니다 (암호화 키가 바뀌었을 수 있음).');
        }
        return $plain;
    }
}
