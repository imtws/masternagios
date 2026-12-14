# 설치와 운영

[← README](../README.md)

아래 예시는 설치 경로 `/var/www/masternagios`, 웹 프로세스 계정 `apache`(Rocky/RHEL 계열) 기준입니다.

## 요구 사항

- Linux (Rocky Linux 8에서 확인)
- Apache(`httpd`) + PHP-FPM, 또는 Nginx + PHP-FPM
- PHP 8.2 이상과 확장 `curl`, `sodium`, `mbstring`, `json`, `openssl`, `session`
  - Rocky/RHEL 8 AppStream의 `php:8.2` 모듈에는 `php-sodium`이 없습니다. Remi 저장소의 `php:remi-8.2` 스트림을 쓰세요.
- MasterNagios 서버에서 원격 Nagios로 HTTP(S) 아웃바운드 접속이 가능해야 합니다.
- 원격 서버: Nagios Core 4.x (JSON CGI 포함) 또는 3.x ([내보내기 스크립트](remote-nagios.md#nagios-3x-서버-내보내기-스크립트))

```bash
dnf -y module reset php
dnf -y module enable php:remi-8.2
dnf -y install php-fpm php-cli php-common php-mbstring php-sodium php-process
```

## 1. 소스 배치와 권한

```bash
git clone https://github.com/imtws/masternagios-public.git /var/www/masternagios
cd /var/www/masternagios

# 런타임 데이터 디렉터리: 웹 프로세스만 읽고 쓴다
install -d -o apache -g apache -m 750 data
```

`data/`에는 원격 서버 목록(비밀번호는 암호문), 수집 스냅샷, 로그인 세션, 감사 로그가 들어갑니다. 웹에서 접근할 수 없게 막아야 합니다([5절](#5-웹-서버-설정)).

## 2. 암호화 키 생성

원격 계정 비밀번호는 PHP sodium(secretbox)으로 암호화해 저장합니다. 키는 웹 루트 밖에 둡니다.

```bash
php bin/genkey.php /etc/masternagios/secret.key
chown apache:apache /etc/masternagios/secret.key      # 권한 600 (genkey가 설정)
chown root:apache /etc/masternagios && chmod 750 /etc/masternagios
```

- 이미 키 파일이 있으면 덮어쓰지 않습니다.
- 키 파일 권한이 600보다 넓으면 프로그램이 키 사용을 거부합니다.
- 키를 잃어버리거나 바꾸면 등록된 모든 서버의 비밀번호를 다시 입력해야 합니다. 키 파일은 따로 백업하세요.

## 3. 설정 파일 `config.local.php`

프로젝트 루트에 만듭니다. 이 파일은 git에서 제외됩니다. 기본값은 [`app/Core/AppConfig.php`](../app/Core/AppConfig.php)에 있습니다.

```php
<?php
return [
    // SSO (4절). URL·ID·secret이 없으면 아무도 로그인할 수 없다.
    'sso_url' => 'https://sso.example.com',
    'sso_client_id' => 'masternagios',
    'sso_client_secret' => '',         // SSO 운영 담당자에게 받은 값
    // 관리 화면(admin/)에 들어올 수 있는 사용자 ID(sub). 비어 있으면 아무도 못 들어간다.
    'admin_users' => [],
    // 원격 명령(다운타임·알람·점검·메모·ACK)을 보낼 수 있는 사용자 ID. 지정하지 않으면 로그인한 모든 사람이 보낼 수 있다.
    // 'command_users' => [],
    // 'sso_session_sec' => 28800,     // 로그인 유지 시간(초), 기본 8시간
    // 'secret_key_file' => '/etc/masternagios/secret.key',
    // 'collect_timeout' => 30,        // 수집 요청 타임아웃(초). 큰 서버(수 MB 응답)는 늘린다
    // 'objects_refresh_sec' => 600,   // 설정 정보 재수집 주기
    // 'stale_after_sec' => 180,       // 이 시간 동안 수집 성공이 없으면 "수집 불가"
];
```

```bash
chown root:apache config.local.php && chmod 640 config.local.php
```

환경변수 `SSO_URL`, `SSO_CLIENT_ID`, `SSO_CLIENT_SECRET`이 있으면 설정 파일보다 우선합니다.

## 4. SSO 로그인

로그인은 OAuth 방식의 SSO 게이트웨이가 맡습니다(사내에서는 NAVER WORKS 계정을 쓰는 게이트웨이와 연동). 뷰어, API, 관리 화면 모두 로그인해야 열립니다.

1. 게이트웨이에 서비스를 등록합니다. 운영 주소는 HTTPS여야 합니다.

   | 항목 | 값 |
   |---|---|
   | client_id | `masternagios` |
   | 콜백 URL | `https://<도메인>/sso/callback` |
   | 로그아웃 후 URL | `https://<도메인>/logged-out` |

2. 받은 `client_secret`을 `config.local.php`에 넣습니다.
3. 관리자를 등록합니다. 관리자가 될 사람이 로그인한 뒤 `/admin/`을 열면 403 화면에 자기 사용자 ID가 나옵니다. 그 값을 `admin_users`에 넣습니다. 이메일이나 이름은 쓸 수 없습니다.

로그인 흐름과 검증 방식은 [동작 구조](architecture.md#로그인-sso)에 있습니다.

- 로그인은 로그인한 시각부터 8시간 유지됩니다(`sso_session_sec`). 쓰고 있어도 늘어나지 않습니다.
- 모두 강제로 로그아웃시키려면 `data/sessions/`의 `sess_*` 파일을 지웁니다.
- 오른쪽 위에 로그인할 때 받은 부서와 이름이 나옵니다.

## 5. 웹 서버 설정

**Apache, 전용 도메인 (권장)**: [`deploy/httpd/masternagios.conf`](../deploy/httpd/masternagios.conf)를 `/etc/httpd/conf.d/`에 복사하고, 파일 위쪽 `Define`의 도메인·경로·인증서를 바꿉니다. `mod_ssl`이 필요하고, 인증서 파일이 없으면 httpd가 시작하지 않습니다.

이 설정은 다음을 합니다.
- HTTP 요청을 HTTPS로 보냅니다.
- `/sso/callback`, `/sso/logout`, `/logged-out`을 리다이렉트 없이 각 `index.php`로 연결합니다.
- `assets/`, `admin/`, `sso/`, `logged-out/`, `index.php`, `api.php`만 열고 `data/`, `app/`, `.git/`, `config.local.php` 등은 모두 막습니다.
- 접근 로그에 쿼리스트링을 남기지 않습니다(SSO 콜백의 일회용 코드가 들어 있음).

**Nginx + PHP-FPM**: 위와 같은 허용 목록을 `location` 규칙으로 만들고 나머지는 `deny all`로 막습니다. 특히 `data/`, `.git/`, `config.local.php`는 반드시 막아야 합니다.

```bash
apachectl configtest && systemctl enable --now php-fpm httpd
```

## 6. 수집기 cron 등록

수집기는 웹 프로세스와 같은 계정(`apache`)으로 실행해야 키를 읽고, 만든 파일을 화면에서 읽을 수 있습니다.

```bash
crontab -u apache -e
```

```cron
* * * * * /usr/bin/php /var/www/masternagios/bin/collect.php >/dev/null 2>&1
```

- 수동 실행: `sudo -u apache php bin/collect.php -v`
  - `--instance=ID`: 특정 서버만 수집합니다.
  - `--force-objects`: 설정 정보까지 즉시 다시 받습니다.
- 종료 코드: 0 전부 성공, 1 일부 실패, 2 실행 오류, 3 이미 실행 중.
- 수집 결과와 오류는 관리 화면의 "수집 상태" 컬럼에서 볼 수 있습니다.

## 7. 원격 서버 등록

원격 Nagios 쪽 준비와 등록 방법은 [원격 Nagios 준비](remote-nagios.md)를 보세요.

## 개발 환경

웹 서버 없이 `php -S`로 관리 화면과 모의 Nagios를 띄울 수 있습니다. SSO 설정이 없으면 로그인 없이 `dev` 사용자로 들어갑니다.

```bash
tests/dev-server.sh               # 화면(8080) + 모의 JSON CGI(8081)
tests/dev-server.sh collect -v    # 다른 터미널에서 수집기 1회 실행
```

데이터는 프로젝트 밖 `../masternagios-dev`에 저장합니다. 인증이 없으므로 개발 서버에서만, 필요하면 `BIND=127.0.0.1`로 띄우세요.
