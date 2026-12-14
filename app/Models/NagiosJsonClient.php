<?php

/**
 * 원격 Nagios Core JSON CGI(statusjson.cgi / objectjson.cgi) 호출.
 * HTTPS + basic auth, curl_multi로 병렬 실행.
 *
 * 응답 본문은 해석하지 않고 그대로 돌려준다. 필드 매핑은 실제 응답을 저장해 확인한 뒤
 * RemoteNagiosParser(다음 단계)에서 한다. 여기서 보는 것은 공통 봉투(result.type_code)뿐이다.
 */
class NagiosJsonClient {
    /** 매분 수집하는 상태 정보 */
    public const STATUS_QUERIES = [
        'status.programstatus' => ['statusjson.cgi', ['query' => 'programstatus']],
        'status.hostlist'      => ['statusjson.cgi', ['query' => 'hostlist', 'details' => 'true']],
        'status.servicelist'   => ['statusjson.cgi', ['query' => 'servicelist', 'details' => 'true']],
        'status.commentlist'   => ['statusjson.cgi', ['query' => 'commentlist', 'details' => 'true']],
        'status.downtimelist'  => ['statusjson.cgi', ['query' => 'downtimelist', 'details' => 'true']],
    ];

    /** 10분 주기 또는 Nagios 재시작·reload 시 수집하는 설정 정보 */
    public const OBJECT_QUERIES = [
        'object.hostgrouplist'  => ['objectjson.cgi', ['query' => 'hostgrouplist', 'details' => 'true']],
        'object.hostlist'       => ['objectjson.cgi', ['query' => 'hostlist', 'details' => 'true']],
        'object.servicelist'    => ['objectjson.cgi', ['query' => 'servicelist', 'details' => 'true']],
        'object.timeperiodlist' => ['objectjson.cgi', ['query' => 'timeperiodlist', 'details' => 'true']],
    ];

    /**
     * 수집 방식
     *  jsoncgi  Nagios 4.x 내장 JSON CGI (기본)
     *  export   JSON CGI가 없는 Nagios 3.x. 원격 서버에 둔 tools/remote-export/masternagios-export.php가
     *           status.dat·objects.cache 원문을 보낸다. 스크립트는 cgi-bin 한 단계 위(/nagios/)에 있다.
     */
    public const SOURCE_JSONCGI = 'jsoncgi';
    public const SOURCE_EXPORT = 'export';
    public const SOURCES = [self::SOURCE_JSONCGI, self::SOURCE_EXPORT];
    public const EXPORT_SCRIPT = 'masternagios-export.php';

    public const EXPORT_STATUS_QUERIES = [
        'export.status' => [self::EXPORT_SCRIPT, ['what' => 'status']],
    ];
    public const EXPORT_OBJECT_QUERIES = [
        'export.objects' => [self::EXPORT_SCRIPT, ['what' => 'objects']],
    ];
    public const EXPORT_INFO_QUERY = [self::EXPORT_SCRIPT, ['what' => 'info']];

    public static function source(array $instance): string {
        $s = (string)($instance['source'] ?? '');
        return in_array($s, self::SOURCES, true) ? $s : self::SOURCE_JSONCGI;
    }

    /** @return array<string, array{0:string,1:array}> 매분 받는 요청 */
    public static function statusQueriesFor(array $instance): array {
        return self::source($instance) === self::SOURCE_EXPORT ? self::EXPORT_STATUS_QUERIES : self::STATUS_QUERIES;
    }

    /** @return array<string, array{0:string,1:array}> 설정 정보 요청 */
    public static function objectQueriesFor(array $instance): array {
        return self::source($instance) === self::SOURCE_EXPORT ? self::EXPORT_OBJECT_QUERIES : self::OBJECT_QUERIES;
    }

    /** 연결 테스트 요청 [cgi, params] */
    public static function testQueryFor(array $instance): array {
        return self::source($instance) === self::SOURCE_EXPORT ? self::EXPORT_INFO_QUERY : self::STATUS_QUERIES['status.programstatus'];
    }

    /** .../nagios/cgi-bin → .../nagios (내보내기 스크립트 위치) */
    public static function exportBase(string $baseUrl): string {
        $u = rtrim($baseUrl, '/');
        $p = strrpos($u, '/');
        return $p === false ? $u : substr($u, 0, $p);
    }

    private int $timeout;
    private int $connectTimeout;
    private int $maxBytes;

    public function __construct(?int $timeout = null) {
        $this->timeout = $timeout ?? (int)AppConfig::get('request_timeout');
        $this->connectTimeout = min($this->timeout, (int)AppConfig::get('connect_timeout'));
        $this->maxBytes = (int)AppConfig::get('max_response_bytes');
    }

    public static function buildUrl(string $baseUrl, string $cgi, array $params): string {
        return rtrim($baseUrl, '/') . '/' . $cgi . '?' . http_build_query($params);
    }

    /**
     * 요청 목록을 병렬로 실행한다.
     *
     * @param array<string, array{base_url:string, username:string, password:string, verify_tls:bool, cgi:string, params:array}> $requests
     * @return array<string, array{ok:bool, http_code:int, error:?string, elapsed_ms:int, bytes:int, url:string, body:string, json:?array}>
     */
    public function fetchAll(array $requests): array {
        $mh = curl_multi_init();
        $handles = [];
        $buffers = [];
        $overflow = [];

        foreach ($requests as $key => $req) {
            $url = self::buildUrl($req['base_url'], $req['cgi'], $req['params']);
            $buffers[$key] = '';
            $overflow[$key] = false;
            $ch = curl_init();
            $maxBytes = $this->maxBytes;
            curl_setopt_array($ch, [
                CURLOPT_URL => $url,
                CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
                CURLOPT_USERPWD => $req['username'] . ':' . $req['password'],
                CURLOPT_TIMEOUT => $this->timeout,
                CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
                CURLOPT_FOLLOWLOCATION => false, // 리다이렉트로 계정 정보가 다른 곳에 가지 않게
                CURLOPT_PROTOCOLS => AppConfig::get('allow_insecure_http') ? (CURLPROTO_HTTPS | CURLPROTO_HTTP) : CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYPEER => (bool)$req['verify_tls'],
                CURLOPT_SSL_VERIFYHOST => $req['verify_tls'] ? 2 : 0,
                CURLOPT_ENCODING => '', // gzip 등 서버가 지원하는 압축 허용
                CURLOPT_USERAGENT => 'masternagios-collector/1.0',
                CURLOPT_HTTPHEADER => [($req['mode'] ?? 'cgi') === 'raw' ? 'Accept: text/plain' : 'Accept: application/json'],
                CURLOPT_NOSIGNAL => true,
                CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use ($key, &$buffers, &$overflow, $maxBytes): int {
                    if (strlen($buffers[$key]) + strlen($chunk) > $maxBytes) {
                        $overflow[$key] = true;
                        return 0; // 전송 중단
                    }
                    $buffers[$key] .= $chunk;
                    return strlen($chunk);
                },
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$key] = ['ch' => $ch, 'url' => $url, 'mode' => $req['mode'] ?? 'cgi'];
        }

        // curl_multi에서는 curl_errno()가 0을 돌려주므로 전송 결과 코드를 info_read로 받는다.
        $errnos = [];
        $keyOf = [];
        foreach ($handles as $key => $h) {
            $keyOf[spl_object_id($h['ch'])] = $key;
        }
        do {
            $status = curl_multi_exec($mh, $running);
            while (($info = curl_multi_info_read($mh)) !== false) {
                if ($info['msg'] === CURLMSG_DONE) {
                    $errnos[$keyOf[spl_object_id($info['handle'])]] = (int)$info['result'];
                }
            }
            if ($running && curl_multi_select($mh, 1.0) === -1) {
                usleep(50000);
            }
        } while ($running && $status === CURLM_OK);

        $results = [];
        foreach ($handles as $key => $h) {
            $ch = $h['ch'];
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $elapsed = (int)round(curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000);
            $errno = $errnos[$key] ?? curl_errno($ch);
            $curlErr = curl_error($ch);
            if ($curlErr === '' && $errno !== 0) {
                $curlErr = curl_strerror($errno);
            }
            $body = $buffers[$key];
            $results[$key] = self::interpret($h['url'], $code, $elapsed, $errno, $curlErr, $overflow[$key], $body, $this->timeout, $h['mode']);
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        return $results;
    }

    /**
     * @param string $mode cgi = Nagios JSON CGI 봉투, export = 내보내기 스크립트 JSON, raw = 원문 텍스트
     */
    private static function interpret(string $url, int $code, int $elapsed, int $errno, string $curlErr, bool $overflow, string $body, int $timeout, string $mode = 'cgi'): array {
        $res = [
            'ok' => false,
            'http_code' => $code,
            'error' => null,
            'elapsed_ms' => $elapsed,
            'bytes' => strlen($body),
            'url' => $url,
            'body' => $body,
            'json' => null,
        ];

        if ($overflow) {
            $res['error'] = '응답이 최대 크기(max_response_bytes)를 넘었습니다.';
            return $res;
        }
        if ($errno !== 0) {
            $res['error'] = match ($errno) {
                CURLE_OPERATION_TIMEDOUT => "시간 초과 ({$timeout}초)",
                CURLE_COULDNT_RESOLVE_HOST => '호스트 이름을 찾을 수 없습니다',
                CURLE_COULDNT_CONNECT => '연결할 수 없습니다',
                CURLE_PEER_FAILED_VERIFICATION, CURLE_SSL_CACERT => 'TLS 인증서 검증 실패 (사설 인증서라면 TLS 검증을 끄거나 CA를 등록하세요)',
                CURLE_UNSUPPORTED_PROTOCOL => '허용하지 않는 프로토콜입니다 (https만 허용)',
                default => "curl 오류 {$errno}",
            } . ($curlErr !== '' ? ": {$curlErr}" : '');
            return $res;
        }
        // 내보내기 스크립트는 오류를 {"success":false,"message":...}로 돌려준다.
        $exportMsg = '';
        if ($mode !== 'cgi' && $code !== 200) {
            $j = json_decode($body, true);
            if (is_array($j) && isset($j['message']) && is_string($j['message'])) $exportMsg = ': ' . $j['message'];
        }
        if ($code === 404 && $mode !== 'cgi') {
            $res['error'] = 'HTTP 404 내보내기 스크립트(' . self::EXPORT_SCRIPT . ')가 없습니다. Nagios 웹 디렉터리에 올렸는지 확인하세요.';
            return $res;
        }
        if ($code === 401) {
            $res['error'] = 'HTTP 401 인증 실패 (계정·비밀번호 확인)';
            return $res;
        }
        if ($code === 403) {
            $res['error'] = 'HTTP 403 접근 거부' . $exportMsg;
            return $res;
        }
        if ($code >= 300 && $code < 400) {
            $res['error'] = "HTTP {$code} 리다이렉트 (base URL 확인. 리다이렉트는 따라가지 않습니다)";
            return $res;
        }
        if ($code !== 200) {
            $res['error'] = "HTTP {$code}" . $exportMsg;
            return $res;
        }

        if ($mode === 'raw') {
            if (trim($body) === '') {
                $res['error'] = '빈 응답입니다.';
                return $res;
            }
            if (!preg_match('/^\s*(#|info\s*\{|define\s|programstatus\s*\{)/', substr($body, 0, 4096))) {
                $res['error'] = 'status.dat / objects.cache 형식이 아닙니다 (내보내기 스크립트 주소 확인).';
                return $res;
            }
            $res['ok'] = true;
            return $res;
        }

        $json = json_decode($body, true);
        if (!is_array($json)) {
            $res['error'] = 'JSON 응답이 아닙니다 (base URL이 cgi-bin 경로인지 확인): ' . json_last_error_msg();
            return $res;
        }
        $res['json'] = $json;

        if ($mode === 'export') {
            if (($json['success'] ?? false) !== true) {
                $res['error'] = '내보내기 스크립트 오류: ' . ($json['message'] ?? '알 수 없음');
                return $res;
            }
            $res['ok'] = true;
            return $res;
        }

        // Nagios JSON CGI 공통 봉투: result.type_code 0 = 성공으로 알려져 있음. 실응답으로 재확인 필요.
        $result = $json['result'] ?? null;
        if (is_array($result) && isset($result['type_code']) && (int)$result['type_code'] !== 0) {
            $res['error'] = 'Nagios 오류: ' . trim(($result['type_text'] ?? '') . ' ' . ($result['message'] ?? ''));
            return $res;
        }
        if (!array_key_exists('data', $json)) {
            $res['error'] = '응답에 data 항목이 없습니다.';
            return $res;
        }

        $res['ok'] = true;
        return $res;
    }

    /**
     * programstatus 응답에서 Nagios 버전을 찾는다.
     * 잠정 구현: 실제 응답 샘플을 받은 뒤 경로를 하나로 확정한다.
     */
    public static function extractVersion(?array $programstatusJson): ?string {
        $ps = $programstatusJson['data']['programstatus'] ?? [];
        foreach (['version', 'program_version'] as $k) {
            if (isset($ps[$k]) && is_scalar($ps[$k]) && $ps[$k] !== '') return (string)$ps[$k];
        }
        return null;
    }

    /**
     * programstatus 응답에서 프로그램 시작 시각(재시작·reload 감지용)을 찾는다.
     * 단위(초/밀리초)는 변환하지 않고 원래 값 그대로 비교에만 쓴다.
     * 잠정 구현: 실제 응답 샘플을 받은 뒤 경로를 하나로 확정한다.
     */
    public static function extractProgramStart(?array $programstatusJson): ?string {
        $v = $programstatusJson['data']['programstatus']['program_start']
            ?? $programstatusJson['result']['program_start']
            ?? null;
        return (is_scalar($v) && $v !== '') ? (string)$v : null;
    }

    /** 요청 1건을 만들 때 쓰는 공통 필드 */
    public static function requestFor(array $instance, string $password, string $cgi, array $params): array {
        $export = $cgi === self::EXPORT_SCRIPT;
        return [
            'base_url' => $export ? self::exportBase($instance['base_url']) : $instance['base_url'],
            'mode' => $export ? (($params['what'] ?? '') === 'info' ? 'export' : 'raw') : 'cgi',
            'username' => $instance['username'],
            'password' => $password,
            'verify_tls' => (bool)$instance['verify_tls'],
            'cgi' => $cgi,
            'params' => $params,
        ];
    }
}
