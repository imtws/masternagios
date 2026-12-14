# 원격 Nagios 준비

[← README](../README.md)

수집 대상 Nagios 서버마다 한 번씩 준비합니다.

## Nagios 4.x 서버 (JSON CGI)

### 1. 전용 계정 만들기

```bash
htpasswd /etc/nagios/passwd masternagios
```

### 2. `cgi.cfg` 권한 설정

`/etc/nagios/cgi.cfg`에서 계정을 추가합니다. 기존 값이 있으면 쉼표로 이어 씁니다.

```ini
# 조회: 모든 호스트·서비스를 볼 수 있어야 한다
authorized_for_all_hosts=nagiosadmin,masternagios
authorized_for_all_services=nagiosadmin,masternagios

# 원격 명령(ACK·다운타임 등)을 쓸 때만 추가한다
authorized_for_all_host_commands=nagiosadmin,masternagios
authorized_for_all_service_commands=nagiosadmin,masternagios
```

- `authorized_for_all_hosts`, `authorized_for_all_services`가 없으면 JSON CGI는 이 계정이 contact로 지정된 대상만 돌려줍니다. 연결 테스트는 성공해도 목록이 비어 보입니다.
- 조회만 할 서버라면 명령 권한 두 줄 대신 `authorized_for_read_only=masternagios`를 넣어 명령을 막습니다.
- `cgi.cfg`를 바꾼 뒤 Nagios를 재시작할 필요는 없습니다. CGI는 요청마다 설정을 읽습니다.

### 3. 접속 확인

MasterNagios 서버에서 원격 서버의 CGI에 접속할 수 있어야 합니다.

```bash
curl -su masternagios 'https://<host>/nagios/cgi-bin/statusjson.cgi?query=programstatus'
```

사설 인증서를 쓴다면 MasterNagios 서버에 CA를 등록하거나(`/etc/pki/ca-trust/source/anchors/` → `update-ca-trust`), 그 서버만 "TLS 인증서 검증"을 끕니다.

## Nagios 3.x 서버 (내보내기 스크립트)

`statusjson.cgi`·`objectjson.cgi`는 Nagios 4.0부터 있습니다. 3.x 서버에는 PHP 파일 하나를 올려 `status.dat`·`objects.cache` 원문을 받아 옵니다. 받은 원문은 MasterNagios가 직접 파싱합니다.

1. 원격 서버에서 Nagios 웹 디렉터리를 확인합니다.
   ```bash
   grep -iE 'Alias|AuthUserFile' /etc/httpd/conf.d/nagios.conf
   # 소스 설치: /usr/local/nagios/share, RPM(EPEL): /usr/share/nagios/html
   ```
2. [`tools/remote-export/masternagios-export.php`](../tools/remote-export/masternagios-export.php)를 그 디렉터리에 올립니다(644). `/nagios/` 아래라 Nagios 화면과 같은 basic auth가 걸립니다.
3. 확인합니다. `success:true`, Nagios 버전, 두 파일의 `readable:true`가 나와야 합니다.
   ```bash
   curl -u <계정> 'http://<host>/nagios/masternagios-export.php?what=info'
   ```

스크립트 동작:
- 읽기 전용이고, 응답은 `?what=info|status|objects|notifications` 네 가지뿐입니다. 파일 경로는 nagios.cfg에서만 읽고 요청 값으로 받지 않습니다.
- nagios.cfg는 실행 중인 Nagios 프로세스에서 자동으로 찾습니다. 못 찾으면 `/usr/local/nagios/etc`, `/etc/nagios`, `/etc/nagios3` 순서로 봅니다.
- `cgi.cfg`의 `authorized_for_all_hosts`·`authorized_for_all_services`에 있는 계정만 받습니다. Nagios CGI와 같은 기준입니다.
- `?what=notifications`는 nagios.log와 보관 로그에서 알림 기록을 읽어 Nagios 4 `archivejson.cgi`와 같은 형식으로 냅니다(최대 31일). 알람 통계 화면이 씁니다.
- PHP 5.3 이상에서 동작합니다(CentOS 6 기본). Nagios 3.5.1 + PHP 5.3.3에서 확인했습니다.

## MasterNagios에 등록

1. 관리 화면(`/admin/`)에서 **Nagios 서버 추가**를 누릅니다.
   - 표시 이름, 구분(고객사·사업장 등 묶음), 칩 이름과 색
   - 수집 방식: JSON CGI (Nagios 4.x) 또는 내보내기 스크립트 (Nagios 3.x)
   - base URL: `https://<host>/nagios/cgi-bin` 형식 (두 방식 모두 같음)
   - 계정, 비밀번호, TLS 검증 여부, 수집 사용 여부
2. **연결 테스트**로 접속, Nagios 버전, 응답 시간을 미리 확인합니다.
3. **저장**하면 서버가 연결 테스트를 한 번 더 하고, 성공하면 저장합니다.
   - 실패하면 버튼이 **연결 실패해도 저장**으로 바뀝니다. 방화벽 허용 전에 미리 등록할 때 씁니다. 이렇게 저장한 서버는 "수집 불가"로 표시되고 집계에서 빠집니다.
4. 다음 수집(1분 이내)부터 화면에 나옵니다.

편집할 때 비밀번호 칸을 비우면 저장된 값을 유지합니다. 단, base URL이나 계정을 바꿀 때는 비밀번호를 다시 입력해야 합니다. 저장된 비밀번호가 다른 서버로 전송되지 않게 하기 위해서입니다.
