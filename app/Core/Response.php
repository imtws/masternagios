<?php

class Response {
    public static function json(array $data, int $statusCode = 200): void {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
        $body = (string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        // 큰 응답(호스트그룹 오버뷰는 서버 12대 기준 약 10MB)은 gzip으로 보낸다. JSON은 약 1/10로 준다.
        // 웹 서버나 PHP 설정이 이미 압축하고 있으면 두 번 압축하지 않는다.
        if (strlen($body) > 32768 && self::clientAcceptsGzip() && function_exists('gzencode')
            && !ini_get('zlib.output_compression') && !headers_sent()) {
            header('Content-Encoding: gzip');
            header('Vary: Accept-Encoding');
            $body = (string)gzencode($body, 5);
        }
        header('Content-Length: ' . strlen($body));
        echo $body;
        exit;
    }

    private static function clientAcceptsGzip(): bool {
        $ae = strtolower((string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''));
        return (bool)preg_match('/(^|[\s,])gzip(\s*;\s*q=(?!0(\.0*)?\s*(,|$))[0-9.]+)?\s*(,|$)/', $ae);
    }

    public static function success(array $data = [], string $message = ''): void {
        $res = array_merge(['success' => true], $data);
        if ($message !== '') {
            $res['message'] = $message;
        }
        self::json($res, 200);
    }

    public static function error(string $message, int $statusCode = 400, array $extra = []): void {
        $res = array_merge(['success' => false, 'message' => $message], $extra);
        self::json($res, $statusCode);
    }
}
