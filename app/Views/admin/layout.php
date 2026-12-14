<?php
/** @var string $adminView  'instances' | 'audit' */
$navMode = 'admin';
$isAudit = $adminView === 'audit';
$assetVer = (string)@filemtime(MASTERNAGIOS_WEB . '/assets/js/admin.js');
$e = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?><!DOCTYPE html>
<html lang="ko">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $isAudit ? '감사 로그' : 'Nagios 서버 관리' ?> - MasterNagios</title>
    <link rel="icon" type="image/svg+xml" href="../assets/img/favicon.svg">
    <script>
        try { if (localStorage.getItem('viewnagios_theme') === 'dark') document.documentElement.dataset.theme = 'dark'; } catch {}
    </script>
<?php foreach (['variables.css', 'base.css', 'layout.css', 'dashboard.css', 'tables.css'] as $css): ?>
    <link rel="stylesheet" href="../assets/css/modules/<?= $e($css) ?>?v=<?= $e($assetVer) ?>">
<?php endforeach; ?>
    <link rel="stylesheet" href="../assets/css/viewnagios.css?v=<?= $e($assetVer) ?>">
    <link rel="stylesheet" href="../assets/css/admin.css?v=<?= $e($assetVer) ?>">
</head>
<body class="admin-body" data-admin-view="<?= $e($adminView) ?>">
<div class="app-container">
<?php require VIEWNAGIOS_APP . '/Views/partials/sidebar.php'; ?>
<div class="main-area">
<header class="top-bar admin-top-bar">
    <div class="top-bar-title">
        <h2><?= $isAudit ? '감사 로그' : 'Nagios 서버 관리' ?></h2>
    </div>
    <div class="top-bar-actions">
        <button type="button" id="themeToggle" class="btn btn-secondary btn-sm theme-toggle" aria-label="다크 모드" aria-pressed="false" title="다크 모드 전환">
            <svg class="svg-icon theme-moon" aria-hidden="true" viewBox="0 0 24 24"><path d="M20.9 13A9 9 0 0 1 11 3.1 9 9 0 1 0 20.9 13Z"/></svg>
            <svg class="svg-icon theme-sun" aria-hidden="true" viewBox="0 0 24 24"><circle cx="12" cy="12" r="4"/><path d="M12 2v2m0 16v2M2 12h2m16 0h2M5 5l1.5 1.5m11 11L19 19M5 19l1.5-1.5m11-11L19 5"/></svg>
        </button>
        <button type="button" class="btn btn-secondary btn-sm" id="reloadBtn" title="목록 다시 불러오기">
            <svg class="svg-icon" style="width:13px; height:13px;" aria-hidden="true" viewBox="0 0 24 24"><polyline points="23 4 23 10 17 10"></polyline><polyline points="1 20 1 14 7 14"></polyline><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path></svg>
            <span>새로고침</span>
        </button>
        <button type="button" class="btn btn-primary btn-sm" id="addInstanceBtn" <?= $isAudit ? 'hidden' : '' ?>>Nagios 서버 추가</button>
<?php require VIEWNAGIOS_APP . '/Views/partials/user.php'; ?>
    </div>
</header>

<main class="admin-main">
    <div id="globalNotice" class="admin-notice" hidden></div>

    <section class="toss-card" id="instancesSection" <?= $isAudit ? 'hidden' : '' ?>>
        <div class="toss-card-header">
            <h3 class="toss-card-title">등록된 Nagios 서버</h3>
            <span id="collectorStatus" class="text-muted admin-collector-status"></span>
        </div>
        <div class="toss-table-wrap">
            <table class="toss-table admin-instance-table">
                <thead>
                <tr>
                    <th style="width:40px;"><input type="checkbox" class="custom-checkbox" id="selectAllInstances" aria-label="모든 서버 선택"></th>
                    <th>표시 이름</th>
                    <th>구분</th>
                    <th>base URL / 계정</th>
                    <th>TLS 검증</th>
                    <th>사용</th>
                    <th>수집 상태</th>
                    <th>Nagios</th>
                    <th>호스트 / 서비스</th>
                    <th>원본 응답</th>
                </tr>
                </thead>
                <tbody id="instanceRows">
                <tr><td colspan="10" class="text-muted admin-empty">불러오는 중…</td></tr>
                </tbody>
            </table>
        </div>
    </section>

    <section class="toss-card" id="auditSection" <?= $isAudit ? '' : 'hidden' ?>>
        <div class="toss-card-header">
            <h3 class="toss-card-title">감사 로그 <small class="text-muted" style="font-weight:500;font-size:12px;">Nagios 서버 추가·수정·삭제, 원본 응답 저장 기록</small></h3>
            <div class="admin-audit-tools">
                <input type="search" id="auditSearch" class="modal-input" placeholder="사용자·작업·대상 검색" aria-label="감사 로그 검색">
            </div>
        </div>
        <div class="toss-table-wrap">
            <table class="toss-table">
                <thead>
                <tr><th>시각</th><th>사용자</th><th>작업</th><th>대상</th><th>내용</th></tr>
                </thead>
                <tbody id="auditRows">
                <tr><td colspan="5" class="text-muted admin-empty">불러오는 중…</td></tr>
                </tbody>
            </table>
        </div>
        <div class="admin-pager" id="auditPager"></div>
    </section>
</main>
</div>
</div>

<dialog id="instanceDialog" class="admin-drawer" aria-labelledby="instanceDialogTitle">
    <form id="instanceForm" autocomplete="off" novalidate>
        <header class="admin-drawer-header">
            <div>
                <h3 id="instanceDialogTitle" class="drawer-title">Nagios 서버 추가</h3>
                <div class="admin-drawer-sub" id="instanceDialogSub">원격 Nagios 접속 정보</div>
            </div>
            <button type="button" class="admin-drawer-close" id="drawerCloseBtn" aria-label="닫기">&times;</button>
        </header>
        <input type="hidden" name="instance_id">

        <div class="admin-drawer-body">
            <section class="admin-drawer-section">
                <h4>기본 정보</h4>
                <label class="modal-form-group">
                    <span class="modal-form-label">표시 이름 *</span>
                    <input class="modal-input" name="name" maxlength="100" required>
                </label>
                <label class="modal-form-group">
                    <span class="modal-form-label">구분 *</span>
                    <input class="modal-input" name="customer" maxlength="100" required list="customerList" placeholder="예: 사내, 고객사, AWS">
                    <datalist id="customerList"></datalist>
                    <small class="text-muted">여러 Nagios 서버를 묶어 거르는 데 씁니다 (사내 / 고객사 / AWS 등).</small>
                </label>
            </section>

            <section class="admin-drawer-section">
                <h4>서버 칩</h4>
                <label class="modal-form-group">
                    <span class="modal-form-label">칩 이름</span>
                    <input class="modal-input" name="short_name" maxlength="16" placeholder="비우면 표시 이름">
                    <small class="text-muted">목록·카드 첫 칸에 붙는 짧은 이름 (예: 본사, AWS)</small>
                </label>
                <div class="modal-form-group">
                    <span class="modal-form-label">칩 색</span>
                    <input type="hidden" name="color">
                    <div class="admin-chip-row" id="chipSwatches" role="group" aria-label="칩 색"></div>
                    <div class="admin-chip-preview">미리 보기 <span id="chipPreview"></span></div>
                </div>
            </section>

            <section class="admin-drawer-section">
                <h4>접속</h4>
                <label class="modal-form-group">
                    <span class="modal-form-label">수집 방식</span>
                    <select class="modal-input" name="source">
                        <option value="jsoncgi">JSON CGI (Nagios 4.x)</option>
                        <option value="export">내보내기 스크립트 (Nagios 3.x)</option>
                    </select>
                    <small class="text-muted" id="sourceHint"></small>
                </label>
                <label class="modal-form-group">
                    <span class="modal-form-label">base URL *</span>
                    <input class="modal-input font-mono" name="base_url" placeholder="https://nagios.example.com/nagios/cgi-bin" required>
                    <small class="text-muted">cmd.cgi가 있는 cgi-bin 경로 (예: http://서버/nagios/cgi-bin)</small>
                </label>
                <label class="modal-form-group">
                    <span class="modal-form-label">계정 *</span>
                    <input class="modal-input" name="username" maxlength="100" required autocomplete="off">
                </label>
                <label class="modal-form-group">
                    <span class="modal-form-label">비밀번호 <span id="passwordRequired">*</span></span>
                    <input class="modal-input" type="password" name="password" autocomplete="new-password">
                    <small class="text-muted" id="passwordHint" hidden>저장된 비밀번호는 표시하지 않습니다. 바꿀 때만 입력하세요.</small>
                </label>
                <label class="admin-check">
                    <input type="checkbox" class="custom-checkbox" name="verify_tls" checked>
                    <span>TLS 인증서 검증</span>
                </label>
                <label class="admin-check">
                    <input type="checkbox" class="custom-checkbox" name="enabled" checked>
                    <span>수집 사용</span>
                </label>
            </section>

            <div id="testResult" class="admin-test-result" role="status" hidden></div>
            <div id="formError" class="admin-form-error" role="alert" hidden></div>
        </div>

        <footer class="admin-drawer-footer">
            <button type="button" class="btn btn-secondary" id="testBtn">연결 테스트</button>
            <span class="admin-spacer"></span>
            <button type="button" class="btn btn-secondary" id="cancelBtn">취소</button>
            <button type="button" class="btn btn-primary" id="saveBtn">저장</button>
        </footer>
    </form>
</dialog>

<dialog id="fixtureDialog" class="admin-dialog admin-dialog-wide" aria-labelledby="fixtureDialogTitle">
    <h3 id="fixtureDialogTitle" class="modal-title">원본 응답 저장 결과</h3>
    <div id="fixtureBody"></div>
    <div class="modal-actions admin-dialog-actions">
        <span class="admin-spacer"></span>
        <button type="button" class="btn btn-primary" data-close>닫기</button>
    </div>
</dialog>

<dialog id="confirmDialog" class="admin-dialog" aria-labelledby="confirmTitle">
    <h3 id="confirmTitle" class="modal-title"></h3>
    <p id="confirmText" class="modal-desc"></p>
    <div class="modal-actions admin-dialog-actions">
        <span class="admin-spacer"></span>
        <button type="button" class="btn btn-secondary" data-close>취소</button>
        <button type="button" class="btn btn-danger" id="confirmOk">삭제</button>
    </div>
</dialog>

<!-- 선택한 서버 일괄 작업 (뷰어의 하단 액션 바와 같은 모양) -->
<div id="adminActionBar" class="floating-action-bar" inert>
    <div class="floating-action-surface">
        <div class="floating-action-primary">
            <span id="adminSelectedCount" class="floating-counter" role="status">0대 선택됨</span>
            <div class="floating-action-group" aria-label="서버 작업">
                <button type="button" class="floating-btn" data-bulk="edit" id="bulkEditBtn">편집</button>
                <button type="button" class="floating-btn" data-bulk="collect">지금 수집</button>
                <button type="button" class="floating-btn" data-bulk="enable">수집 사용</button>
                <button type="button" class="floating-btn floating-btn-danger" data-bulk="disable">수집 중지</button>
                <button type="button" class="floating-btn" data-bulk="fixtures">원본 응답 저장</button>
                <button type="button" class="floating-btn floating-btn-danger" data-bulk="delete">삭제</button>
            </div>
        </div>
    </div>
    <button type="button" class="floating-btn" id="floatingClearSelection" data-bulk="clear"><span aria-hidden="true">×</span><span>선택 해제</span></button>
</div>

<div class="toast-container" id="toastContainer" aria-live="polite"></div>

<script src="../assets/js/common/auth.js?v=<?= $e($assetVer) ?>"></script>
<script src="../assets/js/common/toast.js?v=<?= $e($assetVer) ?>"></script>
<script src="../assets/js/common/theme.js?v=<?= $e($assetVer) ?>"></script>
<script src="../assets/js/common/chip.js?v=<?= $e($assetVer) ?>"></script>
<script src="../assets/js/admin.js?v=<?= $e($assetVer) ?>"></script>
</body>
</html>
