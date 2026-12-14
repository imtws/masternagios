<?php

/**
 * masternagios 1단계(조회 전용): 화면 데이터는 원격 수집 스냅샷(MultiInstanceParser)만 읽는다.
 * 로컬 Nagios 파일을 다루는 NagiosCommand, NagiosConfig, NagiosLog, NagiosAvailability는 만들지 않는다.
 */
class BaseController {
    protected MultiInstanceParser $parser;
    protected Request $request;

    public function __construct(Request $request) {
        $this->request = $request;
        $this->parser = new MultiInstanceParser();
    }

    protected function json(array $data, int $statusCode = 200): void {
        Response::json($data, $statusCode);
    }

    protected function success(array $data = [], string $message = ''): void {
        Response::success($data, $message);
    }

    protected function error(string $message, int $statusCode = 400, array $extra = []): void {
        Response::error($message, $statusCode, $extra);
    }

    /** 수집 서버·고객사 필터 (instance = instance_id 정확히 일치, customer = 고객사명 정확히 일치) */
    protected function instanceFilter(): array {
        return [
            trim((string)$this->request->get('instance', '')),
            trim((string)$this->request->get('customer', '')),
        ];
    }

    protected static function matchInstance(array $item, string $instance, string $customer): bool {
        if ($instance !== '' && ($item['instance_id'] ?? '') !== $instance) return false;
        if ($customer !== '' && ($item['customer'] ?? '') !== $customer) return false;
        return true;
    }

    /** 검색어 비교에 쓰는 수집 서버·고객사 문자열 */
    protected static function instanceCorpus(array $item): string {
        return ' ' . ($item['instance_name'] ?? '') . ' ' . ($item['customer'] ?? '');
    }
}
