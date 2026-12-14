/* =========================================================================
 * 이벤트 로그 (viewnagios 이벤트 로그와 같은 배치)
 * 원격 Nagios 서버들의 nagios.log를 showlog.cgi에서 그때그때 읽어 합친다.
 * 기본은 모든 서버, Nagios 서버·구분으로 좁힌다.
 * ========================================================================= */

AppState.filters.logs = Object.assign({ period: '24h', from: '', to: '', instance: '', customer: '', type: 'all', search: '', page: 1, limit: 100 },
    AppState.filters.logs || {}, { page: 1 });
(() => {
    try {
        const n = Number(localStorage.getItem('mn_page_size_logs'));
        if ([25, 50, 100, 200].includes(n)) AppState.filters.logs.limit = n;
    } catch (e) { /* 저장소 막힘 */ }
})();

const LOG_TYPES = [['all', '전체 로그'], ['SERVICE_ALERT', '서비스 알림'], ['HOST_ALERT', '호스트 알림'], ['NOTIFICATION', '발송 내역'],
    ['DOWNTIME_ALERT', '다운타임'], ['FLAPPING', '플래핑(Flapping)']];
// 자주 나오는 다운타임 명령은 짧게 (원래 명령 이름은 마우스를 올리면 보인다)
const LOG_COMMAND_LABEL = { SCHEDULE_SVC_DOWNTIME: '다운타임 예약', SCHEDULE_HOST_DOWNTIME: '호스트 다운타임 예약',
    SCHEDULE_HOST_SVC_DOWNTIME: '호스트·서비스 다운타임 예약', SCHEDULE_HOSTGROUP_HOST_DOWNTIME: '그룹 다운타임 예약',
    SCHEDULE_HOSTGROUP_SVC_DOWNTIME: '그룹 다운타임 예약', DEL_SVC_DOWNTIME: '다운타임 해제', DEL_HOST_DOWNTIME: '다운타임 해제' };
let logsLoadSeq = 0;

async function loadLogsView(silent = false, refresh = false) {
    const container = document.getElementById('view-logs');
    const f = AppState.filters.logs;
    // 자동 새로고침은 최근 24시간만 (지난 기간은 바뀌지 않는다)
    if (silent && f.period !== '24h') return;
    if (!['24h', '7d', 'custom'].includes(f.period)) f.period = '24h';
    if (f.period === 'custom') {
        f.from ||= alarmDate(6);
        f.to ||= alarmDate(0);
    }
    if (!MN.instances.length) await loadTacticalSummary();
    const seq = ++logsLoadSeq;

    if (!silent || !document.getElementById('logsTableBody')) {
        container.innerHTML = `
            <div class="filter-bar event-log-range" style="flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;">
                <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                    <div class="segmented-control" role="group" aria-label="로그 조회 기간">
                        ${[['24h', '최근 24시간'], ['7d', '최근 7일'], ['custom', '기간 지정']].map(([v, label]) =>
                            `<button type="button" class="segment-btn ${f.period === v ? 'active' : ''}" aria-pressed="${f.period === v}" onclick="setLogsPeriod('${v}')">${label}</button>`).join('')}
                    </div>
                    ${f.period === 'custom' ? `<form class="mn-al-range" onsubmit="event.preventDefault(); applyLogsRange(this)">
                        <input type="date" name="from" class="modal-input" value="${escapeHtml(f.from)}" min="${alarmDate(90)}" max="${alarmDate(0)}" aria-label="시작일" required>
                        <span class="text-sub">~</span>
                        <input type="date" name="to" class="modal-input" value="${escapeHtml(f.to)}" min="${alarmDate(90)}" max="${alarmDate(0)}" aria-label="종료일" required>
                        <button type="submit" class="btn btn-primary btn-sm">조회</button>
                        <span class="text-sub text-xs">최대 31일 · 90일 전까지</span>
                    </form>` : ''}
                </div>
                <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                    ${instanceFilterControls('logs')}
                    ${mnPageSizeSelect('logs')}
                </div>
            </div>
            <div class="filter-bar" style="flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;">
                <div class="segmented-control" role="group" aria-label="로그 종류" id="logsTypeControl">
                    ${LOG_TYPES.map(([t, label]) => `<button type="button" class="segment-btn ${f.type === t ? 'active' : ''}" aria-pressed="${f.type === t}"
                        data-type="${t}" onclick="setLogsFilter('type', this.dataset.type)">${label}<span class="mn-log-count" data-count="${t}"></span></button>`).join('')}
                </div>
                <div style="display:flex;gap:8px;align-items:center;">
                    <div class="search-input-wrap">
                        <span class="search-icon"><svg class="svg-icon" style="width:13px; height:13px;" viewBox="0 0 24 24"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg></span>
                        <input type="text" id="logsSearchInput" class="search-input" placeholder="로그 검색..."
                            value="${escapeHtml(f.search)}" onkeydown="if(event.key==='Enter') setLogsFilter('search', this.value.trim())">
                    </div>
                    <button class="btn btn-primary btn-sm" onclick="setLogsFilter('search', document.getElementById('logsSearchInput').value.trim())">검색</button>
                    ${f.search ? '<button class="btn btn-secondary btn-sm" onclick="setLogsFilter(\'search\', \'\')">초기화</button>' : ''}
                </div>
            </div>
            <div class="toss-card">
                <div class="toss-card-header">
                    <div class="toss-card-title"><span>이벤트 로그</span></div>
                    <div style="display:flex;gap:8px;align-items:center;">
                        <span class="text-sub text-xs" id="logsMeta"></span>
                        <button class="btn btn-secondary btn-sm" onclick="loadLogsView(false, true)" title="원격 서버에서 로그를 지금 다시 읽습니다">새로고침</button>
                    </div>
                </div>
                <div id="logsReadWarnings" class="text-xs mn-log-warnings" role="status" hidden></div>
                <div class="toss-table-wrap">
                    <table class="toss-table mn-log-table">
                        <thead><tr>
                            <th style="width: 150px;">일시 (KST)</th><th style="width: 110px;">Nagios 서버</th><th style="width: 110px;">종류</th>
                            <th>호스트</th><th>서비스</th><th>상태</th><th>메시지 내용</th>
                        </tr></thead>
                        <tbody id="logsTableBody"><tr><td colspan="7" class="text-center p-8 text-muted">원격 서버에서 로그를 읽는 중...</td></tr></tbody>
                    </table>
                </div>
                <div class="toss-card-body" id="logsPagination"></div>
            </div>`;
    }

    try {
        const q = new URLSearchParams({ action: 'logs', period: f.period, from: f.from, to: f.to, ...instanceQuery('logs'),
            type: f.type, search: f.search, page: f.page, limit: f.limit });
        if (refresh) q.set('refresh', '1');
        const res = await fetch(`api.php?${q}`);
        const json = await res.json();
        if (seq !== logsLoadSeq) return;
        if (!json.success) throw new Error(json.message || '로그 조회에 실패했습니다.');
        f.page = json.page;
        renderLogsTable(json);
    } catch (e) {
        if (seq !== logsLoadSeq || silent) return;
        const tbody = document.getElementById('logsTableBody');
        if (tbody) tbody.innerHTML = `<tr><td colspan="7" class="text-center p-6" style="color:var(--status-crit)">로그 조회 오류: ${escapeHtml(e.message)}</td></tr>`;
        const pg = document.getElementById('logsPagination');
        if (pg) pg.innerHTML = '';
    }
}

function setLogsPeriod(period) {
    const f = AppState.filters.logs;
    f.period = period;
    f.page = 1;
    loadLogsView();
}

function applyLogsRange(form) {
    const from = form.elements.from.value, to = form.elements.to.value;
    if (!from || !to) return;
    if (from > to) { showToast('기간 지정', '시작일이 종료일보다 뒤입니다.', 'warning'); return; }
    const days = Math.round((Date.parse(to) - Date.parse(from)) / 86400000) + 1;
    if (days > 31) { showToast('기간 지정', `기간은 최대 31일까지 볼 수 있습니다 (지금 ${days}일).`, 'warning'); return; }
    Object.assign(AppState.filters.logs, { from, to, page: 1 });
    loadLogsView();
}

function setLogsFilter(key, value) {
    const f = AppState.filters.logs;
    f[key] = value;
    f.page = 1;
    loadLogsView();
}

function logStatePill(l) {
    const s = String(l.state || '');
    if (!s) return '-';
    if (l.type === 'EXTERNAL_COMMAND') {
        const label = LOG_COMMAND_LABEL[s];
        return label ? `<span class="pill pill-downtime" title="${escapeHtml(s)}">${label}</span>`
            : `<span class="pill pill-pending font-mono mn-log-cmd">${escapeHtml(s)}</span>`;
    }
    const base = s.replace(/^.*\((.*)\)$/, '$1');   // "ACKNOWLEDGEMENT (CRITICAL)" → CRITICAL
    let pill = 'pill-pending';
    if (['CRITICAL', 'DOWN', 'UNREACHABLE'].includes(base)) pill = 'pill-crit';
    else if (base === 'WARNING') pill = 'pill-warn';
    else if (base === 'UNKNOWN') pill = 'pill-unknown';
    else if (['OK', 'UP', 'STOPPED'].includes(base)) pill = 'pill-ok';
    if (l.type === 'FLAPPING' && base === 'STARTED') pill = 'pill-warn';
    if (l.type === 'DOWNTIME_ALERT') pill = base === 'STARTED' ? 'pill-downtime' : 'pill-pending';
    return `<span class="pill ${pill}">${escapeHtml(s)}</span>${l.state_type === 'SOFT' ? ' <span class="text-sub text-xs" title="재확인 중 (알람 나가기 전)">SOFT</span>' : ''}`;
}

/** 외부 명령 중 다운타임 예약은 시작~끝 시각을 읽기 쉽게 */
function logMessage(l) {
    if (l.type === 'EXTERNAL_COMMAND' && /^SCHEDULE_.*DOWNTIME/.test(l.state)) {
        // 명령;호스트;[서비스;]시작;끝;고정;트리거;지속;작성자;메모 (SCHEDULE_HOST_SVC_DOWNTIME 등은 서비스 칸 없음)
        const p = l.message.split(';');
        const o = /^SCHEDULE_SVC_DOWNTIME$/.test(l.state) ? 1 : 0;
        const start = Number(p[2 + o]), end = Number(p[3 + o]);
        const author = p[7 + o] || '', comment = p.slice(8 + o).join(';');
        if (start && end) return `다운타임 예약 ${formatUnixTime(start)} ~ ${formatUnixTime(end)}${author ? ` · ${author}` : ''}${comment ? ` · ${comment}` : ''}`;
    }
    if (l.type === 'NOTIFICATION' && l.contact) return `→ ${l.contact} · ${l.message}`;
    return l.message;
}

function renderLogsTable(json) {
    const tbody = document.getElementById('logsTableBody');
    if (!tbody) return;
    const counts = json.counts || {};
    document.querySelectorAll('#logsTypeControl [data-count]').forEach(el => {
        const n = el.dataset.count === 'all' ? 0 : (counts[el.dataset.count] || 0);
        el.textContent = n ? ` ${n.toLocaleString()}` : '';
    });
    const warnings = document.getElementById('logsReadWarnings');
    if (warnings) {
        warnings.textContent = (json.warnings || []).length ? `읽지 못한 서버가 있습니다 — ${json.warnings.join(' / ')}` : '';
        warnings.hidden = !warnings.textContent;
    }
    const meta = document.getElementById('logsMeta');
    if (meta) meta.textContent = `서버 ${json.servers}대 · ${Number(json.total).toLocaleString()}건`
        + (json.fetched ? ` · 원격 ${(json.elapsed_ms / 1000).toFixed(1)}초` : ' · 캐시') + ` · ${mnAgo(json.fetched_at)} 읽음`;

    if (!json.items.length) {
        tbody.innerHTML = `<tr><td colspan="7" class="text-center p-8 text-muted">일치하는 로그가 없습니다.</td></tr>`;
        document.getElementById('logsPagination').innerHTML = '';
        return;
    }
    tbody.innerHTML = json.items.map(l => {
        const isFlapping = l.type === 'FLAPPING';
        const accent = isFlapping ? 'warning' : (l.type === 'EXTERNAL_COMMAND' ? '' : (statusAccent(String(l.state).replace(/^.*\((.*)\)$/, '$1')) || ''));
        const typeHtml = isFlapping
            ? '<span class="pill pill-warn" style="font-size: 11px; font-weight: 700;">FLAPPING</span>'
            : `<span class="pill pill-pending text-xs">${escapeHtml(l.type)}</span>`;
        const hostCell = l.host_key ? `<button type="button" class="config-name-link font-bold" data-key="${escapeHtml(l.host_key)}" onclick="openHostConfigDrawer(this.dataset.key)" title="이 호스트의 서비스 보기">${escapeHtml(l.host)}</button>` : '-';
        const svcCell = l.service ? `<button type="button" class="config-name-link" data-key="${escapeHtml(l.host_key)}" data-svc="${escapeHtml(l.service)}" onclick="openHostConfigDrawer(this.dataset.key, this.dataset.svc)" title="이 서비스 보기">${escapeHtml(l.service)}</button>` : '-';
        const msg = logMessage(l);
        return `<tr data-status-accent="${accent}">
            <td class="font-mono text-xs text-sub" style="white-space:nowrap;">${escapeHtml(l.datetime)}</td>
            <td>${serverChip(l, { small: true })}</td>
            <td>${typeHtml}</td>
            <td>${hostCell}</td>
            <td>${svcCell}</td>
            <td>${logStatePill(l)}</td>
            <td class="text-xs font-mono" style="overflow-wrap: anywhere; max-width: 520px; line-height: 1.5;" title="${escapeHtml(msg)}">${escapeHtml(msg)}</td>
        </tr>`;
    }).join('');

    renderPagination('logsPagination', json.page, json.total_pages, (p) => {
        AppState.filters.logs.page = p;
        loadLogsView();
    });
}
