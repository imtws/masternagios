#!/usr/bin/env bash
# 개발 서버에서 관리 화면과 모의 Nagios를 띄워 직접 시험하는 스크립트 (운영용 아님)
#
#   tests/dev-server.sh               관리 화면(8080) + 모의 JSON CGI(8081) 실행, Ctrl+C로 종료
#   tests/dev-server.sh collect -v    같은 환경으로 수집기 1회 실행 (다른 터미널에서)
#   tests/dev-server.sh collect-loop  cron 대신 1분마다 수집기 실행 (Ctrl+C로 종료)
#   tests/dev-server.sh mock a slow   모의 서버 'a'의 동작 변경 (ok|fail500|slow|401|badjson|objfail)
#   tests/dev-server.sh restart a     모의 서버 'a'의 program_start 변경 (재시작 흉내)
#
# 데이터는 프로젝트 밖 DEV_DIR(기본 ../masternagios-dev)에 저장한다.
# 웹 서버 인증 없이 'dev' 사용자로 관리 화면에 들어간다. 사내망 전용으로만 쓸 것.
# 기본은 0.0.0.0(모든 인터페이스). 로컬에서만 열려면 BIND=127.0.0.1
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/.." && pwd)
DEV=${DEV_DIR:-$(dirname "$ROOT")/masternagios-dev}
ADMIN_PORT=${ADMIN_PORT:-8080}
MOCK_PORT=${MOCK_PORT:-8081}
BIND=${BIND:-0.0.0.0}

mkdir -p "$DEV/data" "$DEV/mock"
chmod 700 "$DEV"
if [ ! -f "$DEV/secret.key" ]; then
    php "$ROOT/bin/genkey.php" "$DEV/secret.key" >/dev/null
fi

export MASTERNAGIOS_DATA_DIR="$DEV/data"
export MASTERNAGIOS_KEY_FILE="$DEV/secret.key"
export MASTERNAGIOS_ALLOW_HTTP=1
export MASTERNAGIOS_DEV_ADMIN_USER=dev
export MOCK_DIR="$DEV/mock"

control_set() { # control_set <prefix> <key> <json-value>
    php -r '
        [$f, $p, $k, $v] = array_slice($argv, 1);
        $c = json_decode((string)@file_get_contents($f), true) ?: [];
        $c[$p][$k] = json_decode($v, true);
        file_put_contents($f, json_encode($c, JSON_PRETTY_PRINT) . "\n");
        echo json_encode($c[$p]), "\n";
    ' "$DEV/mock/control.json" "$1" "$2" "$3"
}

case "${1:-serve}" in
    collect)
        shift
        exec php "$ROOT/bin/collect.php" "$@"
        ;;
    collect-loop)
        # 운영에서는 cron(매분)이 하는 일. 분 경계에 맞춰 돈다.
        while true; do
            php "$ROOT/bin/collect.php" >>"$DEV/collect.log" 2>&1 || true
            sleep $((60 - $(date +%s) % 60))
        done
        ;;
    mock)
        control_set "${2:?prefix}" mode "\"${3:?mode}\""
        ;;
    restart)
        control_set "${2:?prefix}" program_start "$(date +%s)"
        ;;
    serve)
        PHP_CLI_SERVER_WORKERS=8 php -S "$BIND:$MOCK_PORT" -t "$DEV/mock" "$ROOT/tests/mock-nagios/router.php" >"$DEV/mock.log" 2>&1 &
        PIDS="$!"
        # 수집·명령 전송처럼 몇 초 걸리는 요청이 있어도 화면이 멈추지 않게 워커를 여럿 둔다
        PHP_CLI_SERVER_WORKERS=4 php -S "$BIND:$ADMIN_PORT" -t "$ROOT" >"$DEV/admin.log" 2>&1 &
        PIDS="$PIDS $!"
        # php -S 워커(자식 프로세스)까지 함께 끝낸다.
        stop() { for p in $PIDS; do pkill -TERM -P "$p" 2>/dev/null || true; kill "$p" 2>/dev/null || true; done; }
        trap stop EXIT
        trap 'exit 0' INT TERM
        cat <<EOF
관리 화면   http://<이 서버 IP>:$ADMIN_PORT/admin/   (listen $BIND, 인증 없음)
모의 Nagios http://127.0.0.1:$MOCK_PORT/<a~z 아무 이름>/nagios/cgi-bin   (계정 mock / 비밀번호 mockpass)
데이터      $DEV/data
로그        $DEV/admin.log, $DEV/mock.log
종료        Ctrl+C
EOF
        wait
        ;;
    *)
        sed -n '2,11p' "$0"
        exit 1
        ;;
esac
