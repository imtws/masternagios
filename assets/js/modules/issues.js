/* =========================================================================
 * PROBLEMS VIEW (전체 이슈 현황)
 * ========================================================================= */

let problemsLastSig = null;
let problemsLoadSeq = 0; // 늦게 도착한 이전 조회 응답이 새 화면을 덮어쓰지 않게

async function loadProblemsView(silent = false) {
    const container = document.getElementById('view-problems');
    const f = AppState.filters.problems;
    const hasAdvFilters = !!(f.hostgroup || f.host || f.service);

    const descriptions = {
        unhandled: '알람Off·점검Off·다운타임·ACK·플래핑·재확인 중(SOFT)·알림 시간 외·서버 전체 알람 Off로 알람이 나지 않는 항목을 제외한 <strong>실제 알람 발송 장애</strong>',
        soft: 'Nagios가 재확인 중이라(SOFT) <strong>아직 알람이 나가지 않은 장애</strong>. 재확인 횟수를 채우면(HARD) 미처리 장애로 넘어갑니다.',
        out_of_period: '알림 시간대(notification_period) 밖이라 <strong>지금은 알람이 나가지 않는 장애</strong>',
        all: '정상(OK/PENDING)을 제외한 <strong>모든 호스트 및 서비스 장애 현황</strong>',
        notif_off: '알람이 비활성화(알람Off)되어 있어 담당자에게 통보되지 않는 <strong>알람 비활성화 장애</strong>',
        downtime: '다운타임 중이라 알림 발송이 일시 중단된 <strong>장애</strong>',
        ack: '담당자가 장애 인지 및 확인(ACK)을 완료하여 조치 진행 중인 <strong>장애 확인(ACK) 목록</strong>',
        check_off: '모니터링 능동 점검이 중지된 <strong>점검 비활성화(체크Off) 항목</strong>'
    };

    container.innerHTML = `
        <div class="filter-bar" style="flex-wrap: wrap; gap: 10px; align-items: center; justify-content: space-between;">
            <div class="segmented-control" id="problemsHandledControl">
                <button class="segment-btn ${f.handled === 'unhandled' ? 'active' : ''}" onclick="setProblemsHandledFilter('unhandled')" title="실제 알람 발생 중인 미처리 장애">
                    미처리 장애
                </button>
                <button class="segment-btn ${f.handled === 'all' ? 'active' : ''}" onclick="setProblemsHandledFilter('all')" title="전체 장애 현황">
                    전체 장애
                </button>
                <button class="segment-btn ${f.handled === 'notif_off' ? 'active' : ''}" onclick="setProblemsHandledFilter('notif_off')" title="알람 비활성화(알람Off) 항목">
                    알람 비활성화
                </button>
                <button class="segment-btn ${f.handled === 'downtime' ? 'active' : ''}" onclick="setProblemsHandledFilter('downtime')" title="다운타임 적용 항목">
                    다운타임
                </button>
                <button class="segment-btn ${f.handled === 'ack' ? 'active' : ''}" onclick="setProblemsHandledFilter('ack')" title="장애 확인(ACK) 조치 중 항목">
                    장애 확인(ACK)
                </button>
                <button class="segment-btn ${f.handled === 'check_off' ? 'active' : ''}" onclick="setProblemsHandledFilter('check_off')" title="점검 체크 비활성화(체크Off) 항목">
                    점검 비활성화
                </button>
                <button class="segment-btn ${f.handled === 'soft' ? 'active' : ''}" onclick="setProblemsHandledFilter('soft')" title="재확인 중(SOFT)이라 아직 알람이 나가지 않은 장애">
                    재확인 중
                </button>
                <button class="segment-btn ${f.handled === 'out_of_period' ? 'active' : ''}" onclick="setProblemsHandledFilter('out_of_period')" title="알림 시간대 밖이라 지금은 알람이 나가지 않는 장애">
                    알림 시간 외
                </button>
            </div>
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                ${instanceFilterControls('problems')}
                ${mnPageSizeSelect('problems')}
                <div class="search-input-wrap">
                    <span class="search-icon">
                        <svg class="svg-icon" style="width:13px; height:13px;" viewBox="0 0 24 24"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                    </span>
                    <input type="text" id="problemsSearchInput" class="search-input" placeholder="호스트, 서비스, 그룹, 장애내용 검색..."
                        value="${escapeHtml(f.search || '')}"
                        onkeydown="if(event.key==='Enter') applyProblemsSearch()">
                </div>
                <button class="btn btn-primary btn-sm" onclick="applyProblemsSearch()">검색</button>
                <button class="btn ${f.showAdvanced || hasAdvFilters ? 'btn-primary' : 'btn-secondary'} btn-sm" id="problemsAdvToggleBtn" onclick="toggleProblemsAdvancedFilter()">
                    상세 필터${hasAdvFilters ? ' (적용중)' : ''}
                </button>
                ${(f.search || hasAdvFilters) ? '<button class="btn btn-secondary btn-sm" onclick="resetProblemsAllFilters()" title="검색 및 필터 초기화">초기화</button>' : ''}
            </div>
        </div>

        <!-- 상세 필터 패널 -->
        <div id="problemsAdvancedFilterPanel" style="display:${f.showAdvanced ? 'block' : 'none'}; background:var(--toss-card-hover, #f8fafc); border:1px solid var(--toss-border, #e2e8f0); border-radius:10px; padding:12px 16px; margin-bottom:14px;">
            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">
                <span style="font-size:12.5px;font-weight:700;color:var(--toss-text-main);">이슈 상세 필터링</span>
                <span class="text-xs text-sub">호스트그룹, 호스트명, 서비스명을 개별 지정하여 장애를 필터링합니다.</span>
            </div>
            <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
                <div style="display:flex;align-items:center;gap:6px;">
                    <span class="text-xs text-sub font-semibold">호스트그룹:</span>
                    <input type="text" id="problemsAdvHgInput" list="problemsHgDatalist" class="search-input" style="height:32px;font-size:12px;width:180px;" placeholder="그룹명 키워드 / 선택..." value="${escapeHtml(f.hostgroup || '')}" onkeydown="if(event.key==='Enter') applyProblemsAdvancedFilter()">
                    <datalist id="problemsHgDatalist">
                        ${(AppState.cachedData.hostgroupsConfig || []).map(g => `<option value="${escapeHtml(g.hostgroup_name)}">${escapeHtml(g.alias || '')}</option>`).join('')}
                    </datalist>
                </div>
                <div style="display:flex;align-items:center;gap:6px;">
                    <span class="text-xs text-sub font-semibold">호스트:</span>
                    <input type="text" id="problemsAdvHostInput" class="search-input" style="height:32px;font-size:12px;width:160px;" placeholder="호스트명/별칭 키워드..." value="${escapeHtml(f.host || '')}" onkeydown="if(event.key==='Enter') applyProblemsAdvancedFilter()">
                </div>
                <div style="display:flex;align-items:center;gap:6px;">
                    <span class="text-xs text-sub font-semibold">서비스:</span>
                    <input type="text" id="problemsAdvSvcInput" class="search-input" style="height:32px;font-size:12px;width:160px;" placeholder="서비스명 키워드..." value="${escapeHtml(f.service || '')}" onkeydown="if(event.key==='Enter') applyProblemsAdvancedFilter()">
                </div>
                <button class="btn btn-primary btn-sm" onclick="applyProblemsAdvancedFilter()">필터 적용</button>
                <button class="btn btn-secondary btn-sm" onclick="resetProblemsAllFilters()">필터 초기화</button>
            </div>
        </div>

        <div style="margin-bottom: 10px; font-size: 12px; color: var(--toss-text-sub);">
            ${descriptions[f.handled] || ''}
        </div>

        <div id="problemsContent">
            <div class="toss-card p-8 text-center text-muted">이슈 현황 조회 중...</div>
        </div>
    `;

    // 조건(탭·검색·필터·서버)이 바뀌면 1쪽부터. 자동 새로고침처럼 조건이 같으면 보던 쪽 유지.
    const iqSig = instanceQuery('problems');
    const sig = JSON.stringify([f.handled, f.search, f.hostgroup, f.host, f.service, iqSig.instance, iqSig.customer]);
    if (problemsLastSig !== null && sig !== problemsLastSig) f.hostPage = f.svcPage = 1;
    problemsLastSig = sig;

    const seq = ++problemsLoadSeq;
    try {
        const queryParams = new URLSearchParams({
            action: 'problems',
            handled: f.handled || 'unhandled'
        });
        if (f.search) queryParams.set('search', f.search);
        if (f.hostgroup) queryParams.set('hostgroup', f.hostgroup);
        if (f.host) queryParams.set('host', f.host);
        if (f.service) queryParams.set('service', f.service);
        const iq = instanceQuery('problems');
        if (iq.instance) queryParams.set('instance', iq.instance);
        if (iq.customer) queryParams.set('customer', iq.customer);

        const res = await fetch(`api.php?${queryParams.toString()}`);
        const json = await res.json();
        if (seq !== problemsLoadSeq || !json.success) return;

        renderProblemsContent(json);
    } catch (e) {
        if (seq !== problemsLoadSeq) return;
        document.getElementById('problemsContent').innerHTML = `<div class="toss-card p-6 text-center text-red-600">오류: ${e.message}</div>`;
    }
}

function applyProblemsSearch() {
    const input = document.getElementById('problemsSearchInput');
    if (!input) return;
    clearAllSelections();
    AppState.filters.problems.search = input.value.trim();
    loadProblemsView();
}

function toggleProblemsAdvancedFilter() {
    AppState.filters.problems.showAdvanced = !AppState.filters.problems.showAdvanced;
    const panel = document.getElementById('problemsAdvancedFilterPanel');
    const btn = document.getElementById('problemsAdvToggleBtn');
    if (panel) {
        panel.style.display = AppState.filters.problems.showAdvanced ? 'block' : 'none';
    }
    if (btn) {
        const hasAdv = !!(AppState.filters.problems.hostgroup || AppState.filters.problems.host || AppState.filters.problems.service);
        btn.className = `btn ${AppState.filters.problems.showAdvanced || hasAdv ? 'btn-primary' : 'btn-secondary'} btn-sm`;
    }
}

function applyProblemsAdvancedFilter() {
    clearAllSelections();
    const hg = document.getElementById('problemsAdvHgInput');
    const h = document.getElementById('problemsAdvHostInput');
    const s = document.getElementById('problemsAdvSvcInput');

    AppState.filters.problems.hostgroup = hg ? hg.value.trim() : '';
    AppState.filters.problems.host = h ? h.value.trim() : '';
    AppState.filters.problems.service = s ? s.value.trim() : '';

    loadProblemsView();
}

function resetProblemsAllFilters() {
    clearAllSelections();
    AppState.filters.problems.search = '';
    AppState.filters.problems.hostgroup = '';
    AppState.filters.problems.host = '';
    AppState.filters.problems.service = '';
    loadProblemsView();
}

function setProblemsHandledFilter(h) {
    clearAllSelections();
    AppState.filters.problems.handled = h;
    loadProblemsView();
}

function renderProblemsContent(json) {
    const target = document.getElementById('problemsContent');
    window.__problemsData = json;
    const hosts = json.hosts || [];
    const services = json.services || [];
    const f = AppState.filters.problems;
    const limit = Number(f.limit) || 50;
    const hp = mnPageSlice(hosts, f.hostPage, limit);
    const sp = mnPageSlice(services, f.svcPage, limit);
    f.hostPage = hp.page;
    f.svcPage = sp.page;

    const emptyLabels = {
        unhandled: '현재 실제 알람 발송 중인 미처리 장애가 없습니다.',
        all: '현재 등록된 장애 항목이 없습니다.',
        notif_off: '현재 알람 비활성화 상태인 장애 항목이 없습니다.',
        downtime: '현재 다운타임 중인 장애이 없습니다.',
        ack: '현재 장애 확인(ACK) 처리된 항목이 없습니다.',
        check_off: '현재 점검 비활성화(체크Off) 상태인 장애 항목이 없습니다.',
        soft: '현재 재확인 중(SOFT)인 장애가 없습니다.',
        out_of_period: '현재 알림 시간 외라 알람이 보류된 장애가 없습니다.'
    };

    if (hosts.length === 0 && services.length === 0) {
        target.innerHTML = `
            <div class="toss-card p-12 text-center">
                <div style="font-size: 16px; font-weight: 700; color: var(--status-ok);">${emptyLabels[f.handled] || '현재 장애가 없습니다.'}</div>
                <p class="mt-2 text-sub">모든 시스템이 설정된 상태를 유지하고 있습니다.</p>
            </div>
        `;
        return;
    }

    let html = '';

    if (hosts.length > 0) {
        html += `
            <div class="toss-card" id="problemsHostsCard">
                <div class="toss-card-header">
                    <div class="toss-card-title" style="color:var(--status-crit);">
                        <svg class="svg-icon" viewBox="0 0 24 24" style="width:16px;height:16px;"><rect x="2" y="2" width="20" height="8" rx="2" ry="2"></rect><rect x="2" y="14" width="20" height="8" rx="2" ry="2"></rect><line x1="6" y1="6" x2="6.01" y2="6"></line><line x1="6" y1="18" x2="6.01" y2="18"></line></svg>
                        <span>호스트 장애 (${hosts.length.toLocaleString()}대)</span>
                    </div>
                    ${mnProblemsRange(hp, hosts.length)}
                </div>
                <div class="toss-table-wrap">
                    <table class="toss-table">
                        <thead>
                            <tr>
                                <th style="width: 40px;">선택</th>
                                <th>Nagios 서버</th>
                                <th>호스트그룹</th>
                                <th>호스트 이름</th>
                                <th>IP 주소</th>
                                <th>상태 / 배지</th>
                                <th>지속 시간</th>
                                <th>상태 정보</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${hp.items.map((h, idx) => {
                                const groupRow = mnIssueGroupRow(hp.items, idx, 8, '대', hosts);
                                const hBadges = mnAlarmBadges(h);
                                if (h.notifications_enabled === 0 || h.notifications_enabled === '0')
                                    hBadges.push('<span class="pill pill-crit" style="font-size:10px;padding:1px 5px;" title="호스트 알람 발송 비활성화">알람Off</span>');
                                if (parseInt(h.scheduled_downtime_depth, 10) > 0)
                                    hBadges.push('<span class="pill pill-downtime" style="font-size:10px;padding:1px 5px;" title="다운타임 중">다운타임</span>');
                                if (h.problem_has_been_acknowledged == 1 || h.problem_has_been_acknowledged === '1')
                                    hBadges.push('<span class="pill" style="font-size:10px;padding:1px 5px;background:var(--status-unknown-bg, #e0e7ff);color:var(--status-unknown, #4338ca);border:1px solid #c7d2fe;font-weight:600;" title="담당자가 장애를 확인(ACK)하고 조치 중">확인됨(ACK)</span>');
                                if (h.active_checks_enabled === 0 || h.active_checks_enabled === '0')
                                    hBadges.push('<span class="pill pill-secondary" style="font-size:10px;padding:1px 5px;" title="능동 점검 비활성화">점검Off</span>');
                                return groupRow + `
                                    <tr class="selectable-row ${mnRowClass(h)}" data-status-accent="${mnAccent(h, monitoredStatusAccent(h))}"
                                        style="${AppState.selectedTargets.has(mnTargetKey(h, 'host')) ? 'background:var(--toss-blue-light,#eff6ff);' : ''}cursor:pointer;" onclick="mnRowToggle(event)">
                                        <td>${mnCheckbox(h, 'host', 'problem')}</td>
                                        <td>${instanceCell(h)}</td>
                                        <td style="max-width: 150px;">
                                            ${renderHostgroupLinks(h)}
                                        </td>
                                        <td class="font-bold"><button type="button" class="config-name-link font-bold" data-key="${escapeHtml(h.target_key)}" title="이 호스트의 서비스 보기" onclick="openHostConfigDrawer(this.dataset.key)">${escapeHtml(h.host_name)}</button></td>
                                        <td class="font-mono text-sm">${escapeHtml(h.address || '-')}</td>
                                        <td>
                                            ${staleBadge(h)}<span class="pill pill-down">${h.state}</span>
                                            ${hBadges.length > 0 ? `<div style="display:flex;gap:2px;margin-top:3px;flex-wrap:wrap;">${hBadges.join('')}</div>` : ''}
                                        </td>
                                        <td>${h.duration_str}</td>
                                        <td style="max-width: 280px;"><div class="check-output-line truncate" title="${escapeHtml(h.plugin_output)}">${escapeHtml(h.plugin_output || '-')}</div>${renderTargetMemoPreview(h)}</td>
                                    </tr>
                                `;
                            }).join('')}
                        </tbody>
                    </table>
                </div>
                <div class="toss-card-body" id="problemsHostsPagination"></div>
            </div>
        `;
    }

    if (services.length > 0) {
        html += `
            <div class="toss-card" id="problemsServicesCard">
                <div class="toss-card-header">
                    <div class="toss-card-title" style="color:var(--status-crit);">
                        <svg class="svg-icon" viewBox="0 0 24 24" style="width:16px;height:16px;"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"></polyline></svg>
                        <span>서비스 장애 (${services.length.toLocaleString()}건)</span>
                    </div>
                    ${mnProblemsRange(sp, services.length)}
                </div>
                <div class="toss-table-wrap">
                    <table class="toss-table">
                        <thead>
                            <tr>
                                <th style="width: 40px;">선택</th>
                                <th>Nagios 서버</th>
                                <th>호스트그룹</th>
                                <th>호스트</th>
                                <th>서비스명</th>
                                <th>상태 / 배지</th>
                                <th>시도</th>
                                <th>지속 시간</th>
                                <th>상태 정보</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${sp.items.map((s, idx) => {
                                const groupRow = mnIssueGroupRow(sp.items, idx, 9, '건', services);
                                const pill = s.state === 'CRITICAL' ? 'pill-crit' : s.state === 'UNKNOWN' ? 'pill-unknown' : 'pill-warn';
                                const sBadges = mnAlarmBadges(s);
                                if (s.notifications_enabled === 0 || s.notifications_enabled === '0')
                                    sBadges.push('<span class="pill pill-crit" style="font-size:10px;padding:1px 5px;" title="알람 발송 비활성화">알람Off</span>');
                                if (parseInt(s.scheduled_downtime_depth, 10) > 0)
                                    sBadges.push('<span class="pill pill-downtime" style="font-size:10px;padding:1px 5px;" title="다운타임 중">다운타임</span>');
                                if (s.problem_has_been_acknowledged == 1 || s.problem_has_been_acknowledged === '1')
                                    sBadges.push('<span class="pill" style="font-size:10px;padding:1px 5px;background:var(--status-unknown-bg, #e0e7ff);color:var(--status-unknown, #4338ca);border:1px solid #c7d2fe;font-weight:600;" title="담당자가 장애를 확인(ACK)하고 조치 중">확인됨(ACK)</span>');
                                if (s.active_checks_enabled === 0 || s.active_checks_enabled === '0')
                                    sBadges.push('<span class="pill pill-secondary" style="font-size:10px;padding:1px 5px;" title="능동 점검 비활성화">점검Off</span>');
                                return groupRow + `
                                    <tr class="selectable-row ${mnRowClass(s)}" data-status-accent="${mnAccent(s, monitoredStatusAccent(s))}"
                                        style="${AppState.selectedTargets.has(mnTargetKey(s, 'service')) ? 'background:var(--toss-blue-light,#eff6ff);' : ''}cursor:pointer;" onclick="mnRowToggle(event)">
                                        <td>${mnCheckbox(s, 'service', 'problem')}</td>
                                        <td>${instanceCell(s)}</td>
                                        <td style="max-width: 150px;">
                                            ${renderHostgroupLinks(s)}
                                        </td>
                                        <td class="font-bold"><button type="button" class="config-name-link font-bold" data-key="${escapeHtml(s.host_target_key)}" title="이 호스트의 서비스 보기" onclick="openHostConfigDrawer(this.dataset.key)">${escapeHtml(s.host_name)}</button></td>
                                        <td style="min-width: 170px;">
                                            <div class="font-semibold text-blue-600">${escapeHtml(s.service_description)}</div>
                                            
                                            ${s.is_flapping == 1 ? '<span class="pill pill-warn">플래핑 억제</span>' : ''}
                                        </td>
                                        <td>
                                            ${staleBadge(s)}<span class="pill ${pill}">${s.state}</span>
                                            ${sBadges.length > 0 ? `<div style="display:flex;gap:2px;margin-top:3px;flex-wrap:wrap;">${sBadges.join('')}</div>` : ''}
                                        </td>
                                        <td>${s.current_attempt}/${s.max_attempts}</td>
                                        <td>${s.duration_str}</td>
                                        <td style="max-width: 280px;"><div class="check-output-line truncate" title="${escapeHtml(s.plugin_output)}">${escapeHtml(s.plugin_output || '-')}</div>${renderTargetMemoPreview(s)}</td>
                                    </tr>
                                `;
                            }).join('')}
                        </tbody>
                    </table>
                </div>
                <div class="toss-card-body" id="problemsServicesPagination"></div>
            </div>
        `;
    }

    target.innerHTML = html;
    renderPagination('problemsHostsPagination', hp.page, hp.pages, (p) => setProblemsPage('host', p));
    renderPagination('problemsServicesPagination', sp.page, sp.pages, (p) => setProblemsPage('service', p));
}

/** 표 머리 오른쪽: 지금 보는 범위 */
function mnProblemsRange(pg, total) {
    if (pg.pages <= 1) return '';
    return `<span class="text-sub text-xs">${(pg.offset + 1).toLocaleString()}–${Math.min(pg.offset + pg.items.length, total).toLocaleString()} / ${total.toLocaleString()}</span>`;
}

/** 쪽 넘기기: 다시 조회하지 않고 받아 둔 목록에서 그 쪽만 다시 그린다 */
function setProblemsPage(kind, p) {
    const f = AppState.filters.problems;
    clearAllSelections();
    if (kind === 'host') f.hostPage = p; else f.svcPage = p;
    mnPushNav();
    renderProblemsContent(window.__problemsData || {});
    document.getElementById(kind === 'host' ? 'problemsHostsCard' : 'problemsServicesCard')
        ?.scrollIntoView({ block: 'start', behavior: 'instant' });
}

/* 개발판: 서버별 묶음 머리 행 (목록은 서버 순으로 정렬돼 온다) */
function mnIssueGroupRow(list, idx, cols, unit, full = list) {
    const cur = list[idx];
    if (idx > 0 && list[idx - 1].instance_id === cur.instance_id) return '';
    // 건수는 쪽과 상관없이 그 서버의 전체 건수
    const n = full.filter(x => x.instance_id === cur.instance_id).length;
    const note = mnCustomerNote(cur);
    return `<tr class="mn-group-row"><td colspan="${cols}">
        ${serverChip(cur, {withName: true})}
        ${note ? `<span class="text-sub">${escapeHtml(note)}</span>` : ''}
        <span class="mn-group-count">${n.toLocaleString()}${unit}</span>${staleBadge(cur)}
    </td></tr>`;
}

/* 개발판: 알람이 나지 않는 이유 배지 (재확인 중·알림 시간 외·서버 알람 Off) */
function mnAlarmBadges(item) {
    const st = item.alarm_state || '';
    const extra = {
        soft: `<span class="pill pill-warn" style="font-size:10px;padding:1px 5px;" title="재확인 중(SOFT): 재확인 횟수를 채우면 알람이 나갑니다">재확인 ${escapeHtml(String(item.current_attempt ?? '?'))}/${escapeHtml(String(item.max_attempts ?? '?'))}</span>`,
        out_of_period: `<span class="pill pill-pending" style="font-size:10px;padding:1px 5px;" title="알림 시간대(${escapeHtml(item.notification_period || '-')}) 밖이라 지금은 알람이 나가지 않습니다">알림 시간 외</span>`,
        global_off: '<span class="pill pill-crit" style="font-size:10px;padding:1px 5px;" title="이 Nagios 서버 전체의 알람 발송이 꺼져 있습니다">서버 알람Off</span>',
    }[st];
    return extra ? [extra] : [];
}
