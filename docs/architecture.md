# 동작 구조

[← README](../README.md)

## 구성 요소

```
브라우저 ──▶ index.php / api.php ──▶ 서버별 스냅샷 (data/instances/*)
              │                              ▲
              │ 원격 명령 (cmd.cgi)           │ 1분마다 저장
              ▼                              │
         원격 Nagios ◀──── HTTPS 병렬 요청 ── bin/collect.php (cron)
```

| 경로 | 역할 |
|---|---|
| `index.php`, `api.php` | 모니터링 화면과 JSON API |
| `admin/` | 원격 서버 관리 화면과 관리 API |
| `bin/collect.php` | 수집기 (cron으로 1분마다 실행) |
| `app/Models/Collector.php`, `NagiosJsonClient.php` | 원격 JSON CGI 병렬 호출과 저장 |
| `app/Models/RemoteNagiosParser.php`, `NagiosStateMerger.php`, `MultiInstanceParser.php` | 서버별 응답을 화면용 모델로 바꾸고 여러 서버를 합침 |
| `app/Models/RemoteCommand.php` | 원격 명령 계획과 전송 |
| `app/Models/RemoteLog.php`, `AlarmStats.php` | 이벤트 로그 통합, 알람 통계 |
| `app/Core/Auth.php`, `SsoClient.php` | 로그인 확인, SSO 게이트웨이 호출, 세션 |
| `app/Core/SecretBox.php` | 원격 비밀번호 암호화 |
| `tools/remote-export/` | Nagios 3.x용 내보내기 스크립트 |

## 수집

| 정보 | 호출 | 주기 |
|---|---|---|
| 상태 | `statusjson.cgi`: `programstatus`, `hostlist`, `servicelist`, `commentlist`, `downtimelist` | 1분 (cron) |
| 설정 | `objectjson.cgi`: `hostgrouplist`, `hostlist`, `servicelist`, `timeperiodlist` | 10분, 또는 Nagios가 재시작·reload되면 즉시 |

- 모든 서버의 요청을 `curl_multi`로 동시에 보냅니다. 서버 수가 늘어도 전체 시간은 가장 느린 서버 하나에 맞춰집니다.
- 수집기는 `flock`으로 잠급니다. 이전 실행이 끝나지 않았으면 이번 실행은 건너뜁니다.
- 리다이렉트는 따라가지 않습니다. 계정 정보가 다른 주소로 전송되지 않게 하기 위해서입니다.
- Nagios 재시작은 `program_start` 값이 바뀌는 것으로 알아채고, 설정 정보를 바로 다시 받습니다.

### 실패 처리

- 상태 정보 중 하나라도 실패하면 그 서버의 이번 수집은 실패로 처리합니다. 이전 스냅샷은 지우지 않고 시도 시각과 오류만 기록합니다.
- 설정 정보만 실패하면 마지막 성공본을 계속 씁니다.
- 마지막 성공 후 3분이 지나면 "수집 불가"로 표시하고, 그 서버는 장애 집계에서 뺍니다. 오래된 데이터로 잘못 판단하지 않게 하기 위해서입니다.
- 파일은 임시 파일에 쓴 뒤 `rename()`으로 바꿔 끼웁니다. 화면이 쓰다 만 파일을 읽지 않습니다.

## 원격 명령

재점검, 다운타임 예약·해제, ACK, 알림·점검 켜기와 끄기, 메모, 사용자 지정 알림을 원격 Nagios의 `cmd.cgi`로 보냅니다.

- 선택한 대상을 서버별로 나눠 Nagios 외부 명령으로 바꿉니다. 예를 들어 호스트 알림 끄기는 `DISABLE_HOST_NOTIFICATIONS`와 `DISABLE_HOST_SVC_NOTIFICATIONS` 두 개가 됩니다.
- 다운타임처럼 시각이 들어가는 명령은 먼저 `cmd.cgi` 폼을 받아 그 서버의 날짜 형식과 시간대를 알아낸 뒤 맞춰 보냅니다. 서버마다 설정이 달라도 같은 시각에 걸립니다.
- 원격 Nagios에는 등록한 계정 이름이 작성자로 남으므로, 사유 앞에 `[로그인한 사용자]`를 붙여 누가 했는지 남깁니다.
- 결과는 서버별 성공·실패로 돌려주고, 15초 뒤 해당 서버를 다시 수집해 화면에 반영합니다.
- `command_users`로 명령을 보낼 수 있는 사람을 제한할 수 있습니다.

## 이벤트 로그와 알람 통계

- **이벤트 로그**: 각 서버의 `showlog.cgi`(Nagios 3·4 공통)에서 날짜별 로그를 병렬로 받아 시간순으로 합칩니다. MasterNagios에 로그를 쌓지 않고, 같은 화면을 넘겨 볼 때 다시 받지 않도록 짧게만 캐시합니다(오늘 60초, 지난 날짜 30분).
- **알람 통계**: Nagios 4는 `archivejson.cgi?query=notificationlist`, Nagios 3은 내보내기 스크립트의 `?what=notifications`로 알림 기록을 받아, 대상별 발생 순위와 일별·시간대별 추이를 집계합니다. 여러 담당자에게 간 같은 알림은 한 건으로 셉니다.
- 응답하지 않는 서버는 건너뛰고, 어떤 서버를 못 읽었는지 화면에 표시합니다.

## 로그인 (SSO)

```
브라우저 → /login (게이트웨이, client_id·state) → NAVER WORKS 로그인
        → /sso/callback?code&state → 서버가 게이트웨이 /token 호출 → JWT 검증 → 세션 발급
```

- `state`는 세션에 저장해 콜백에서 비교합니다(CSRF·재사용 방지).
- JWT는 게이트웨이의 JWKS 공개키로 검증합니다. RS256만 허용하고 `iss`, `aud`, `exp`, `sub`를 확인합니다. 공개키는 5분 캐시하고, 모르는 `kid`가 오면 다시 받습니다.
- 권한은 `sub`(사용자 ID)로만 판단합니다. 이메일과 이름은 표시용입니다.
- 세션은 서버 파일 세션이며, 쿠키는 `HttpOnly`, `Secure`, `SameSite=Lax`입니다. 로그인 시각부터 8시간이 지나면 끝납니다.
- API 호출 중 세션이 끝나면 401과 `X-Login-Required` 헤더를 돌려주고, 화면은 보던 탭을 유지한 채 다시 로그인합니다.
- SSO 설정이 없으면 화면은 503, API는 401로 막습니다(fail closed).

## 데이터 파일

```
data/
├── instances.json              원격 서버 목록 (0600, 비밀번호는 암호문)
├── instances/<instance_id>/
│   ├── snapshot.json           마지막 성공 수집 결과
│   └── meta.json               마지막 성공·시도 시각, 오류, Nagios 버전, 응답 시간
├── cache/                      이벤트 로그·알람 통계 캐시
├── collector-status.json       수집기 마지막 실행 요약
├── sessions/                   로그인 세션
├── sso-jwks.json               SSO 공개키 캐시
└── audit.json                  감사 로그
```

## 보안 설계 요약

| 위협 | 대응 |
|---|---|
| 원격 계정 유출 | 비밀번호는 libsodium secretbox로 암호화해 저장. 키는 웹 루트 밖, 권한 600이 아니면 사용 거부. 화면·API 응답에 내보내지 않음 |
| 비밀번호를 다른 서버로 빼돌리기 | base URL·계정을 바꿀 때는 비밀번호 재입력 필수. 리다이렉트를 따라가지 않음 |
| CSRF | 상태를 바꾸는 요청은 POST + 전용 요청 헤더 + Origin 확인 |
| 설정·데이터 파일 노출 | 웹 서버에서 허용 목록 외 경로 차단 (`deploy/httpd/masternagios.conf`) |
| 로그로 비밀 유출 | 접근 로그에 쿼리스트링을 남기지 않음. 예외 메시지에 code·JWT·secret을 넣지 않음 (테스트로 확인) |
| 누가 무엇을 했는지 | 서버 등록·수정·삭제는 이전 값과 새 값을 감사 로그에 기록. 비밀번호는 "변경됨"만 기록 |

## 테스트

```bash
php tests/stage2_test.php       # 암호화, 서버 저장소, 수집기, 관리 API
php tests/command_test.php      # 원격 명령: 날짜 형식·시차 판별, 명령 조합, API 보호
php tests/sso_test.php          # SSO: 로그인 흐름, JWT 위조 거부, 8시간 세션, 권한, 로그아웃
php tests/export_test.php       # Nagios 3.x 내보내기 스크립트 + 수집기
php tests/remotelog_test.php    # 이벤트 로그 통합
php tests/alarmstats_test.php   # 알람 통계 집계
php tests/timeperiod_test.php   # Timeperiod 해석
```

- 실제 Nagios 대신 모의 JSON CGI 서버(`tests/mock-nagios/`), 모의 `showlog.cgi`, 모의 SSO 게이트웨이(`tests/mock-sso/`)를 `php -S`로 띄워 시험합니다.
- 임시 디렉터리만 쓰므로 `data/`와 `/etc/masternagios`는 건드리지 않습니다.
