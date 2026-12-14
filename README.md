# MasterNagios

**여러 대의 Nagios Core 서버를 한 화면에서 모니터링하고 운영하는 웹 콘솔**

고객사나 사업장마다 Nagios가 따로 있으면 장애를 확인할 때마다 Nagios 화면을 하나씩 열어야 합니다. MasterNagios는 원격 Nagios 서버들의 상태를 1분마다 모아 하나의 대시보드로 보여 줍니다. 장애 확인(ACK), 다운타임 예약 같은 작업도 이 화면에서 바로 원격 Nagios로 보냅니다.

![대시보드](docs/images/dashboard.png)

## 무엇을 할 수 있나

| | |
|---|---|
| **통합 모니터링** | 여러 Nagios 서버의 호스트·서비스 상태를 한 대시보드와 목록에서 봅니다. 서버마다 색 칩으로 구분합니다. |
| **장애 우선 보기** | 알림이 꺼졌거나, 다운타임 중이거나, 이미 확인(ACK)한 장애는 빼고 **실제로 알람이 나가는 장애**만 따로 셉니다. |
| **원격 운영 작업** | 여러 서버의 대상을 한꺼번에 골라 재점검, 다운타임, ACK, 알림·점검 켜기와 끄기, 메모를 원격 Nagios에 보냅니다. |
| **이력과 통계** | 원격 서버의 이벤트 로그를 합쳐 보고, 최근 7일·30일 알람 발생 순위와 일별·시간대별 추이를 집계합니다. |
| **서버 관리** | 관리 화면에서 원격 Nagios를 등록하고 연결 테스트를 합니다. 수집 실패나 응답 지연은 서버별로 표시합니다. |
| **Nagios 3.x 지원** | JSON API가 없는 오래된 Nagios 3.x 서버도 PHP 파일 하나를 올리면 같이 모을 수 있습니다. |

## 화면

### 대시보드에서 장애까지 바로 이동

서버별 현황표의 숫자를 누르면 그 서버의 해당 장애 목록이 열립니다. 호스트 이름을 누르면 그 호스트의 서비스 전체를 봅니다.

![모니터링 흐름](docs/images/monitoring.gif)

### 여러 대상을 골라 한 번에 작업

목록에서 대상을 고르면 아래에 작업 바가 뜹니다. 여러 서버에 걸친 대상도 한 번에 보내고, 서버별로 나눠 전송합니다.

![운영 작업 흐름](docs/images/actions.gif)

<table>
<tr>
<td width="50%"><b>호스트그룹 오버뷰</b><br>서버 → 호스트그룹 → 호스트 순서로 카드로 봅니다.<br><img src="docs/images/hostgroups.png"></td>
<td width="50%"><b>서비스 목록</b><br>서버, 그룹, 상태, 알림·점검 여부로 거르고 검색합니다.<br><img src="docs/images/services.png"></td>
</tr>
<tr>
<td><b>알람 통계</b><br>원격 서버의 알림 기록으로 발생 순위와 추이를 냅니다.<br><img src="docs/images/alarms.png"></td>
<td><b>이벤트 로그</b><br>여러 서버의 Nagios 로그를 시간순으로 합칩니다.<br><img src="docs/images/logs.png"></td>
</tr>
<tr>
<td><b>원격 서버 관리</b><br>서버별 수집 상태, 마지막 성공 시각, 응답 시간을 봅니다.<br><img src="docs/images/admin.png"></td>
<td><b>서버 등록과 연결 테스트</b><br>저장하기 전에 접속과 Nagios 버전을 확인합니다.<br><img src="docs/images/admin-add.png"></td>
</tr>
<tr>
<td><b>다크 모드</b><br><img src="docs/images/dashboard-dark.png"></td>
<td><b>전체 이슈 현황</b><br>미처리 장애, ACK, 다운타임 등 처리 상태별로 나눠 봅니다.<br><img src="docs/images/problems.png"></td>
</tr>
</table>

> 화면의 서버와 호스트는 모두 데모용 가짜 데이터입니다.

## 동작 방식

```mermaid
flowchart LR
    U[사용자 브라우저] -->|SSO 로그인| W[MasterNagios 웹]
    W -->|읽기| S[(서버별 스냅샷)]
    C[수집기<br>cron 1분] -->|저장| S
    C -->|HTTPS 병렬 요청| N1[Nagios 4.x<br>JSON CGI]
    C --> N2[Nagios 3.x<br>내보내기 스크립트]
    W -->|ACK·다운타임 등<br>cmd.cgi| N1
    W --> N2
```

- **수집과 화면을 분리했습니다.** 수집기가 1분마다 모든 서버에 동시에 요청해 결과를 파일로 저장하고, 상태 화면은 이 파일만 읽습니다. 원격 서버 하나가 느려도 화면은 느려지지 않습니다. 이벤트 로그와 알람 통계는 화면을 열 때 원격에서 읽고, 같은 내용을 반복해 받지 않도록 캐시합니다.
- **원격 서버에는 Nagios 기본 기능만 씁니다.** Nagios 4.x는 내장 JSON CGI를 읽기 전용 계정으로 호출하므로 원격 서버에 설치할 것이 없습니다.
- **장애에 강하게 만들었습니다.** 수집에 실패하면 마지막 성공 데이터를 유지하고 "수집 불가"로 표시합니다. 파일은 임시 파일에 쓴 뒤 바꿔 끼워, 쓰다 만 데이터를 읽지 않습니다.

자세한 내용은 [동작 구조](docs/architecture.md)를 보세요.

## 기술 스택과 설계

- **PHP 8.2 + Vanilla JS**: 프레임워크, Composer, Node.js 빌드 없이 PHP와 웹 서버만으로 동작합니다.
- **보안**
  - 사내 SSO 게이트웨이(NAVER WORKS)로 로그인합니다. JWT는 RS256 서명, 발급자, 대상, 만료를 검증합니다.
  - 원격 서버 비밀번호는 libsodium으로 암호화해 저장하고, 화면이나 API 응답에 내보내지 않습니다.
  - 상태를 바꾸는 요청은 POST, 전용 요청 헤더, Origin을 확인해 CSRF를 막습니다. 서버 등록·수정·삭제는 감사 로그에 남깁니다.
- **테스트**: 모의 Nagios 서버와 모의 SSO 게이트웨이를 띄워 수집기, 원격 명령, 로그인 흐름을 검증합니다. 7개 테스트 묶음에 약 290개 검사가 있습니다.

## 문서

| 문서 | 내용 |
|---|---|
| [설치와 운영](docs/installation.md) | 요구 사항, 설치, 설정 파일, SSO, 웹 서버, 수집기 cron |
| [원격 Nagios 준비](docs/remote-nagios.md) | 읽기 전용 계정, `cgi.cfg` 권한, Nagios 3.x 내보내기 스크립트, 서버 등록 |
| [동작 구조](docs/architecture.md) | 수집 주기와 실패 처리, 원격 명령, 데이터 파일, 보안 설계, 테스트 |

## 배경

처음에는 Nagios 서버 한 대에 붙여 쓰는 웹 화면([ViewNagios](https://github.com/imtws/viewnagios-public))으로 시작했습니다. 관리하는 Nagios가 여러 대로 늘어나면서, 같은 화면에서 모든 서버를 함께 보고 운영할 수 있도록 다중 서버 구조로 다시 만든 것이 MasterNagios입니다.
