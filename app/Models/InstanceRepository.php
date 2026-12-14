<?php

/**
 * 원격 Nagios 인스턴스 목록 저장소: data/instances.json (0600, 웹 프로세스 전용)
 *
 * 저장 항목: instance_id, name, customer, base_url, username, password_enc,
 *            verify_tls, enabled, created_at, updated_at
 * 비밀번호는 SecretBox로 암호화한 값(password_enc)만 저장하고, 화면에는 내보내지 않는다.
 */
class InstanceRepository {
    private string $file;
    private string $lockFile;

    public function __construct(?string $dataDir = null) {
        $dataDir ??= AppConfig::dataDir();
        $this->file = $dataDir . '/instances.json';
        $this->lockFile = $dataDir . '/instances.lock';
    }

    /** @return array<string, array> instance_id => record */
    public function all(): array {
        $data = AtomicFile::readJson($this->file);
        $list = is_array($data['instances'] ?? null) ? $data['instances'] : [];
        $out = [];
        foreach ($list as $row) {
            if (is_array($row) && self::isValidId($row['instance_id'] ?? '')) {
                $out[$row['instance_id']] = $row;
            }
        }
        return $out;
    }

    public function find(string $id): ?array {
        return $this->all()[$id] ?? null;
    }

    /** @return array<string, array> */
    public function enabled(): array {
        return array_filter($this->all(), static fn($r) => !empty($r['enabled']));
    }

    public static function isValidId(string $id): bool {
        return (bool)preg_match('/^[a-z0-9][a-z0-9_-]{2,40}$/', $id);
    }

    public static function publicView(array $row): array {
        $row['has_password'] = !empty($row['password_enc']);
        $row['source'] = NagiosJsonClient::source($row);
        unset($row['password_enc']);
        return $row;
    }

    /**
     * 입력값 검증·정규화. 비밀번호는 평문 그대로 'password'에 남긴다(빈 값 = 변경 없음).
     * @throws InvalidArgumentException
     */
    public function normalize(array $input, ?array $existing): array {
        $str = static fn($k) => trim((string)($input[$k] ?? ''));
        $errors = [];

        $name = $str('name');
        $customer = $str('customer');
        $username = $str('username');
        $password = (string)($input['password'] ?? '');
        $baseUrl = rtrim($str('base_url'), '/');
        $source = $str('source') === '' ? NagiosJsonClient::SOURCE_JSONCGI : $str('source');

        if ($name === '' || mb_strlen($name) > 100) $errors[] = '표시 이름은 1~100자로 입력하세요.';
        if ($customer === '' || mb_strlen($customer) > 100) $errors[] = '구분은 1~100자로 입력하세요.';
        if ($username === '' || mb_strlen($username) > 100 || str_contains($username, ':')) {
            $errors[] = '계정은 1~100자이며 콜론(:)을 포함할 수 없습니다.';
        }
        if ($existing === null && $password === '') $errors[] = '비밀번호를 입력하세요.';
        if (strlen($password) > 1024) $errors[] = '비밀번호가 너무 깁니다.';
        if (preg_match('/[\r\n\0]/', $password . $username)) $errors[] = '계정·비밀번호에 줄바꿈 문자를 넣을 수 없습니다.';

        if (!in_array($source, NagiosJsonClient::SOURCES, true)) $errors[] = '수집 방식이 올바르지 않습니다.';
        // 개발판: 서버 칩 색·짧은 이름 (비우면 자동)
        $color = strtolower($str('color'));
        $shortName = $str('short_name');
        if ($color !== '' && !preg_match('/^#[0-9a-f]{6}$/', $color)) $errors[] = '칩 색은 #RRGGBB 형식이어야 합니다.';
        if (mb_strlen($shortName) > 16) $errors[] = '칩 이름은 16자 이내로 입력하세요.';
        $urlError = self::validateBaseUrl($baseUrl);
        if ($urlError !== null) $errors[] = $urlError;

        if ($urlError === null) {
            foreach ($this->all() as $id => $row) {
                if ($existing !== null && $id === $existing['instance_id']) continue;
                if (strcasecmp(rtrim($row['base_url'], '/'), $baseUrl) === 0) {
                    $errors[] = "같은 base URL이 이미 등록되어 있습니다: {$row['name']} ({$id})";
                }
            }
        }

        if ($errors) {
            throw new InvalidArgumentException(implode("\n", $errors));
        }

        return [
            'name' => $name,
            'customer' => $customer,
            'base_url' => $baseUrl,
            'source' => $source,
            'color' => $color,
            'short_name' => $shortName,
            'username' => $username,
            'password' => $password,
            'verify_tls' => self::bool($input['verify_tls'] ?? true),
            'enabled' => self::bool($input['enabled'] ?? true),
        ];
    }

    public static function validateBaseUrl(string $url): ?string {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $allowHttp = (bool)AppConfig::get('allow_insecure_http');
        if ($parts === false || empty($parts['host']) || !in_array($scheme, $allowHttp ? ['https', 'http'] : ['https'], true)) {
            return 'base URL은 https://호스트/nagios/cgi-bin 형식이어야 합니다.';
        }
        if (isset($parts['user']) || isset($parts['pass'])) return 'base URL에 계정 정보를 넣지 마세요. 계정 칸을 사용하세요.';
        if (isset($parts['query']) || isset($parts['fragment'])) return 'base URL에 ?나 #을 넣을 수 없습니다.';
        if (preg_match('/[\s"\'<>\\\\]/', $url)) return 'base URL에 공백이나 특수문자를 넣을 수 없습니다.';
        if (strlen($url) > 500) return 'base URL이 너무 깁니다.';
        return null;
    }

    private static function bool($v): bool {
        if (is_bool($v)) return $v;
        return in_array(strtolower(trim((string)$v)), ['1', 'true', 'on', 'yes'], true);
    }

    /** 새 인스턴스 저장. $passwordEnc는 암호화된 비밀번호. 저장된 레코드 반환. */
    public function create(array $fields, string $passwordEnc): array {
        return $this->mutate(function (array $all) use ($fields, $passwordEnc) {
            do {
                $id = 'inst_' . bin2hex(random_bytes(4));
            } while (isset($all[$id]));
            $now = time();
            $all[$id] = [
                'instance_id' => $id,
                'name' => $fields['name'],
                'customer' => $fields['customer'],
                'base_url' => $fields['base_url'],
                'source' => $fields['source'] ?? NagiosJsonClient::SOURCE_JSONCGI,
                'color' => $fields['color'] ?? '',
                'short_name' => $fields['short_name'] ?? '',
                'username' => $fields['username'],
                'password_enc' => $passwordEnc,
                'verify_tls' => $fields['verify_tls'],
                'enabled' => $fields['enabled'],
                'created_at' => $now,
                'updated_at' => $now,
            ];
            return [$all, $all[$id]];
        });
    }

    /** 수정. $passwordEnc가 null이면 기존 비밀번호 유지. 저장된 레코드 반환. */
    public function update(string $id, array $fields, ?string $passwordEnc): array {
        return $this->mutate(function (array $all) use ($id, $fields, $passwordEnc) {
            if (!isset($all[$id])) {
                throw new InvalidArgumentException("등록되지 않은 인스턴스입니다: {$id}");
            }
            $row = $all[$id];
            foreach (['name', 'customer', 'base_url', 'source', 'color', 'short_name', 'username', 'verify_tls', 'enabled'] as $k) {
                if (array_key_exists($k, $fields)) $row[$k] = $fields[$k];
            }
            if ($passwordEnc !== null) $row['password_enc'] = $passwordEnc;
            $row['updated_at'] = time();
            $all[$id] = $row;
            return [$all, $row];
        });
    }

    public function delete(string $id): ?array {
        return $this->mutate(function (array $all) use ($id) {
            $row = $all[$id] ?? null;
            unset($all[$id]);
            return [$all, $row];
        });
    }

    /** 잠금을 잡고 읽기-수정-쓰기. $fn(array $all): [array $newAll, mixed $result] */
    private function mutate(callable $fn) {
        AtomicFile::ensureDir(dirname($this->file));
        $lock = fopen($this->lockFile, 'c');
        if ($lock === false) {
            throw new RuntimeException("잠금 파일을 열 수 없습니다: {$this->lockFile}");
        }
        @chmod($this->lockFile, 0600);
        try {
            flock($lock, LOCK_EX);
            [$all, $result] = $fn($this->all());
            AtomicFile::writeJson($this->file, [
                'version' => 1,
                'updated_at' => time(),
                'instances' => array_values($all),
            ], 0600, true);
            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
