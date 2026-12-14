<?php

/** 게이트웨이 /token 오류. $error는 게이트웨이가 준 오류 코드(invalid_grant 등). */
class SsoException extends RuntimeException {
    public function __construct(string $message, public readonly string $error = '') {
        parent::__construct($message);
    }
}
