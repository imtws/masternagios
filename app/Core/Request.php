<?php

class Request {
    private array $get;
    private array $post;
    private array $json;
    private array $server;
    private string $action;
    private string $user;
    private string $userId;
    private string $userName;

    public function __construct() {
        $this->get = $_GET;
        $this->post = $_POST;
        $this->server = $_SERVER;

        // Parse JSON body if present
        $this->json = [];
        $raw = file_get_contents('php://input');
        if (!empty($raw)) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $this->json = $decoded;
            }
        }

        // Determine action from GET, POST, or JSON body
        $this->action = $this->json['action'] ?? $this->get['action'] ?? $this->post['action'] ?? 'status';

        // Determine current user
        $login = Auth::user();
        $this->user = $login ? Auth::label($login) : 'anonymous';
        $this->userId = $login['sub'] ?? '';
        $this->userName = $login['name'] ?? 'anonymous';
    }

    public function getMethod(): string {
        return strtoupper($this->server['REQUEST_METHOD'] ?? 'GET');
    }

    public function getAction(): string {
        return $this->action;
    }

    /** 감사 로그에 남길 이름: 이름 (이메일) */
    public function getUser(): string {
        return $this->user;
    }

    /** 권한 확인에 쓰는 NAVER WORKS 사용자 ID (sub) */
    public function getUserId(): string {
        return $this->userId;
    }

    /** 이름만 (원격 Nagios로 보내는 글에 붙인다) */
    public function getUserName(): string {
        return $this->userName;
    }

    public function get(string $key, $default = null) {
        return $this->get[$key] ?? $default;
    }

    public function post(string $key, $default = null) {
        return $this->json[$key] ?? $this->post[$key] ?? $default;
    }

    public function input(): array {
        return array_merge($this->post, $this->json);
    }

    public function all(): array {
        return array_merge($this->get, $this->post, $this->json);
    }
}
