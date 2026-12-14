/* =========================================================================
 * SERVICES VIEW
 * ========================================================================= */

async function loadServicesView() {
    const container = document.getElementById('view-services');
    const f = AppState.filters.services;
    const hasAdvFilters = !!(f.hostgroup || f.host || f.service);

    const hgOptions = (AppState.cachedData.hostgroupsConfig || []).map(g =>
        `<option value="${escapeHtml(g.hostgroup_name)}" ${f.hostgroup === g.hostgroup_name ? 'selected' : ''}>${escapeHtml(g.hostgroup_name)} (${escapeHtml(g.alias || '')})</option>`
    ).join('');

    container.innerHTML = `
        <div class="filter-bar">
            <div class="segmented-control">
                <button class="segment-btn ${f.state === 'ALL' ? 'active' : ''}" onclick="setServicesStateFilter('ALL')">전체</button>
                <button class="segment-btn ${f.state === 'OK' ? 'active' : ''}" onclick="setServicesStateFilter('OK')">OK</button>
                <button class="segment-btn ${f.state === 'WARNING' ? 'active' : ''}" onclick="setServicesStateFilter('WARNING')">WARNING</button>
                <button class="segment-btn ${f.state === 'CRITICAL' ? 'active' : ''}" onclick="setServicesStateFilter('CRITICAL')">CRITICAL</button>
                <button class="segment-btn ${f.state === 'UNHANDLED' ? 'active' : ''}" onclick="setServicesStateFilter('UNHANDLED')" title="비정상 상태이면서 담당자 Acknowledge 또는 다운타임 예약이 없는 서비스 (즉시 조치 필요)">미확인 장애</button>
                <button class="segment-btn ${f.state === 'CHECK_OFF' ? 'active' : ''}" onclick="setServicesStateFilter('CHECK_OFF')" title="점검 체크 비활성화된 서비스">점검 비활성화</button>
            </div>
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                ${instanceFilterControls('services')}
                    ${mnPageSizeSelect('services')}
                <select id="svcsAlarmFilterSelect" class="modal-input" style="height:32px; font-size:12px; padding:0 8px; width:auto; border-radius:8px;" onchange="setServicesAlarmFilter(this.value)" title="알림·점검 상태 필터">
                    <option value="" ${f.alarmFilter === '' ? 'selected' : ''}>알림·점검 상태 (전체)</option>
                    <option value="notif_off" ${f.alarmFilter === 'notif_off' ? 'selected' : ''}>알람 발송 비활성화 (OFF)</option>
                    <option value="downtime" ${f.alarmFilter === 'downtime' ? 'selected' : ''}>다운타임</option>
                    <option value="ack" ${f.alarmFilter === 'ack' ? 'selected' : ''}>장애 확인됨 (ACK)</option>
                    <option value="check_off" ${f.alarmFilter === 'check_off' ? 'selected' : ''}>점검 꺼짐</option>
                </select>
                <div class="search-input-wrap">
                    <span class="search-icon">
                        <svg class="svg-icon" style="width:13px; height:13px;" viewBox="0 0 24 24"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                    </span>
                    <input type="text" id="svcsSearchInput" class="search-input" placeholder="호스트, 서비스명, 메시지 검색..."
                        value="${escapeHtml(f.search)}"
                        onkeydown="if(event.key==='Enter') applyServicesSearch()">
                </div>
                <button class="btn btn-primary btn-sm" onclick="applyServicesSearch()">검색</button>
                <button class="btn ${f.showAdvanced || hasAdvFilters ? 'btn-primary' : 'btn-secondary'} btn-sm" id="svcsAdvToggleBtn" onclick="toggleServicesAdvancedFilter()">
                    상세 필터${hasAdvFilters ? ' (적용중)' : ''}
                </button>
                ${(f.search || hasAdvFilters || f.alarmFilter) ? '<button class="btn btn-secondary btn-sm" onclick="resetServicesAllFilters()" title="모든 검색 및 필터 초기화">초기화</button>' : ''}
            </div>
        </div>

        <!-- 서비스 상세 필터 패널 -->
        <div id="servicesAdvancedFilterPanel" style="display:${f.showAdvanced ? 'block' : 'none'}; background:var(--toss-card-hover, #f8fafc); border:1px solid var(--toss-border, #e2e8f0); border-radius:10px; padding:12px 16px; margin-bottom:14px;">
            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">
                <span style="font-size:12.5px;font-weight:700;color:var(--toss-text-main);">서비스 상세 필터링</span>
                <span class="text-xs text-sub">호스트그룹, 특정 호스트명, 서비스명을 각각 명확하게 지정하여 필터링합니다.</span>
            </div>
            <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
                <div style="display:flex;align-items:center;gap:6px;">
                    <span class="text-xs text-sub font-semibold">호스트그룹:</span>
                    <input type="text" id="svcsAdvHgInput" list="svcsHgDatalist" class="search-input" style="height:32px;font-size:12px;width:180px;" placeholder="그룹명 키워드 / 선택..." value="${escapeHtml(f.hostgroup || '')}" onkeydown="if(event.key==='Enter') applyServicesAdvancedFilter()">
                    <datalist id="svcsHgDatalist">
                        ${(AppState.cachedData.hostgroupsConfig || []).map(g => `<option value="${escapeHtml(g.hostgroup_name)}">${escapeHtml(g.alias || '')}</option>`).join('')}
                    </datalist>
                </div>
                <div style="display:flex;align-items:center;gap:6px;">
                    <span class="text-xs text-sub font-semibold">호스트:</span>
                    <input type="text" id="svcsAdvHostInput" class="search-input" style="height:32px;font-size:12px;width:160px;" placeholder="호스트명/별칭 키워드..." value="${escapeHtml(mnKeyName(f.host || ''))}" onkeydown="if(event.key==='Enter') applyServicesAdvancedFilter()">
                </div>
                <div style="display:flex;align-items:center;gap:6px;">
                    <span class="text-xs text-sub font-semibold">서비스명:</span>
                    <input type="text" id="svcsAdvServiceInput" class="search-input" style="height:32px;font-size:12px;width:180px;" placeholder="서비스명 키워드 (CPU, Disk)..." value="${escapeHtml(f.service || '')}" onkeydown="if(event.key==='Enter') applyServicesAdvancedFilter()">
                </div>
                <button class="btn btn-primary btn-sm" onclick="applyServicesAdvancedFilter()">필터 적용</button>
                <button class="btn btn-secondary btn-sm" onclick="resetServicesAllFilters()">필터 초기화</button>
            </div>
        </div>

        ${f.state === 'UNHANDLED' ? '<div style="margin-bottom:8px;padding:8px 12px;background:var(--status-warn-bg, #fff3cd);border:1px solid #ffc107;border-radius:8px;font-size:12px;color:var(--status-warn, #856404);"><strong>미확인 장애</strong>: CRITICAL/WARNING 상태 중 담당자 Acknowledge 미완료이고 다운타임 미예약 항목 — 즉각 조치가 필요한 목록입니다.</div>' : (f.state === 'CRITICAL' ? '<div style="margin-bottom:8px;padding:8px 12px;background:var(--status-crit-bg, #fee2e2);border:1px solid #fca5a5;border-radius:8px;font-size:12px;color:var(--status-crit, #991b1b);"><strong>CRITICAL</strong>: 현재 CRITICAL 상태인 모든 서비스를 표시합니다. Acknowledge 또는 다운타임 예약된 항목도 포함됩니다.</div>' : '')}

        <div class="toss-card">
            <div class="toss-card-header">
                <div class="toss-card-title">
                    <span>서비스 목록</span>
                </div>
                <div id="servicesTotalCount" class="text-sub font-semibold" style="font-size: 13px;"></div>
            </div>
            <div class="toss-table-wrap">
                <table class="toss-table">
                    <thead>
                        <tr>
                            <th style="width: 40px;"><input type="checkbox" class="custom-checkbox" data-select-all="service" aria-label="표시된 서비스 모두 선택" onchange="selectAllVisibleInView('service')"></th>
                            <th>Nagios 서버</th>
                            <th>호스트그룹</th>
                            <th>호스트</th>
                            <th>서비스명</th>
                            <th>상태</th>
                            <th>시도</th>
                            <th>지속 시간</th>
                            <th>마지막 점검</th>
                            <th>상태 정보</th>
                        </tr>
                    </thead>
                    <tbody id="servicesTableBody">
                        <tr><td colspan="10" class="text-center p-8 text-muted">서비스 데이터 로딩 중...</td></tr>
                    </tbody>
                </table>
            </div>
            <div class="toss-card-body" id="servicesPagination"></div>
        </div>
    `;

    try {
        const query = new URLSearchParams({
            action: 'services',
            page: f.page,
            limit: f.limit,
            state: f.state,
            search: f.search,
            host: f.host || '',
            exact_host: f.exactTarget ? f.host : '',
            exact_service: f.exactTarget ? f.service : '',
            service: f.service || '',
            hostgroup: f.hostgroup || '',
            alarm_filter: f.alarmFilter || '',
            ...instanceQuery('services')
        });
        const res = await fetch(`api.php?${query.toString()}`);
        const json = await res.json();
        if (!json.success) return;

        renderServicesTable(json);
        loadServiceDowntimes();
    } catch (e) {
        document.getElementById('servicesTableBody').innerHTML = `
            <tr><td colspan="10" class="text-center p-6 text-red-600">오류 발생: ${e.message}</td></tr>
        `;
    }
}

function setServicesStateFilter(state) {
    clearAllSelections();
    AppState.filters.services.state = state;
    AppState.filters.services.page = 1;
    loadServicesView();
}

function setServicesAlarmFilter(val) {
    clearAllSelections();
    AppState.filters.services.alarmFilter = val;
    AppState.filters.services.page = 1;
    loadServicesView();
}

function toggleServicesAdvancedFilter() {
    AppState.filters.services.showAdvanced = !AppState.filters.services.showAdvanced;
    const panel = document.getElementById('servicesAdvancedFilterPanel');
    if (panel) {
        panel.style.display = AppState.filters.services.showAdvanced ? 'block' : 'none';
    }
    const btn = document.getElementById('svcsAdvToggleBtn');
    if (btn) {
        const hasAdv = !!(AppState.filters.services.hostgroup || AppState.filters.services.host || AppState.filters.services.service);
        btn.className = `btn ${AppState.filters.services.showAdvanced || hasAdv ? 'btn-primary' : 'btn-secondary'} btn-sm`;
    }
}

function applyServicesAdvancedFilter() {
    clearAllSelections();
    AppState.filters.services.exactTarget = false;
    clearScheduleTargetLink();
    const hgIn = document.getElementById('svcsAdvHgInput');
    const hostIn = document.getElementById('svcsAdvHostInput');
    const svcIn = document.getElementById('svcsAdvServiceInput');

    AppState.filters.services.hostgroup = (hgIn ? hgIn.value : '').trim();
    AppState.filters.services.host = (hostIn ? hostIn.value : '').trim();
    AppState.filters.services.service = (svcIn ? svcIn.value : '').trim();
    AppState.filters.services.page = 1;
    loadServicesView();
}

function resetServicesAllFilters() {
    clearAllSelections();
    AppState.filters.services.exactTarget = false;
    clearScheduleTargetLink();
    AppState.filters.services.search = '';
    AppState.filters.services.hostgroup = '';
    AppState.filters.services.host = '';
    AppState.filters.services.service = '';
    AppState.filters.services.alarmFilter = '';
    AppState.filters.services.page = 1;
    const sIn = document.getElementById('svcsSearchInput');
    if (sIn) sIn.value = '';
    const afSel = document.getElementById('svcsAlarmFilterSelect');
    if (afSel) afSel.value = '';
    const hgIn = document.getElementById('svcsAdvHgInput');
    if (hgIn) hgIn.value = '';
    const hostIn = document.getElementById('svcsAdvHostInput');
    if (hostIn) hostIn.value = '';
    const svcIn = document.getElementById('svcsAdvServiceInput');
    if (svcIn) svcIn.value = '';
    loadServicesView();
}

let svcSearchTimeout = null;
function debounceServicesSearch(val) {
    AppState.filters.services._draft = val;
}

function applyServicesSearch() {
    const input = document.getElementById('svcsSearchInput');
    clearAllSelections();
    AppState.filters.services.search = (input ? input.value : AppState.filters.services._draft || '').trim();
    AppState.filters.services.page = 1;
    loadServicesView();
}

function renderServicesTable(json) {
    const tbody = document.getElementById('servicesTableBody');
    const totalEl = document.getElementById('servicesTotalCount');
    if (totalEl) totalEl.textContent = `총 ${json.total.toLocaleString()}개 서비스`;

    if (!json.services || json.services.length === 0) {
        tbody.innerHTML = `<tr><td colspan="10" class="text-center p-8 text-muted">일치하는 서비스가 없습니다.</td></tr>`;
        return;
    }

    tbody.innerHTML = json.services.map(s => {
        let pillClass = 'pill-ok';
        if (s.state === 'WARNING') pillClass = 'pill-warn';
        else if (s.state === 'CRITICAL') pillClass = 'pill-crit';
        else if (s.state === 'UNKNOWN') pillClass = 'pill-unknown';

        return `
            <tr class="selectable-row ${mnRowClass(s)}" data-status-accent="${mnAccent(s, monitoredStatusAccent(s))}"
                style="${AppState.selectedTargets.has(mnTargetKey(s, 'service')) ? 'background:var(--toss-blue-light,#eff6ff);' : ''}cursor:pointer;" onclick="mnRowToggle(event)">
                <td>${mnCheckbox(s, 'service')}</td>
                <td>${instanceCell(s)}</td>
                <td style="max-width: 170px;">
                    ${renderHostgroupLinks(s)}
                </td>
                <td class="font-bold"><button type="button" class="config-name-link font-bold" data-key="${escapeHtml(s.host_target_key)}" title="이 호스트의 서비스만 보기" onclick="openHostConfigDrawer(this.dataset.key)">${escapeHtml(s.host_name)}</button> ${renderTargetMemoPreview({instance_id: s.instance_id, host_name: s.host_name, memos: s.host_memos})}</td>
                <td style="min-width: 170px;">
                    <span class="font-semibold">${escapeHtml(s.service_description)}</span>
                    
                    ${s.is_flapping == 1 ? '<span class="pill pill-warn">플래핑 억제</span>' : ''}
                </td>
                <td>
                    ${staleBadge(s)}<span class="pill ${pillClass}">${s.state}</span>
                    ${(() => {
                        const badges = [];
                        if (s.notifications_enabled === 0 || s.notifications_enabled === '0') {
                            badges.push('<span class="pill pill-crit" style="font-size:9.5px;padding:1px 4px;" title="알람 발송 비활성화">알람Off</span>');
                        }
                        if (s.scheduled_downtime_depth && parseInt(s.scheduled_downtime_depth, 10) > 0) {
                            badges.push('<span class="pill pill-downtime" style="font-size:9.5px;padding:1px 4px;" title="다운타임 중">다운타임</span>');
                        }
                        if (s.problem_has_been_acknowledged == 1 || s.problem_has_been_acknowledged === '1') {
                            badges.push('<span class="pill" style="font-size:9.5px;padding:1px 4px;background:var(--status-unknown-bg, #e0e7ff);color:var(--status-unknown, #4338ca);border:1px solid #c7d2fe;font-weight:600;" title="담당자가 장애를 확인(ACK)하고 조치 중입니다">확인됨(ACK)</span>');
                        }
                        if (s.active_checks_enabled === 0 || s.active_checks_enabled === '0') {
                            badges.push('<span class="pill pill-secondary" style="font-size:9.5px;padding:1px 4px;" title="능동 점검 비활성화">점검Off</span>');
                        }
                        return badges.length > 0 ? `<div style="display:flex;gap:2px;margin-top:3px;flex-wrap:wrap;">${badges.join('')}</div>` : '';
                    })()}
                </td>
                <td>${s.current_attempt}/${s.max_attempts}</td>
                <td>${s.duration_str}</td>
                <td class="text-sub font-mono" style="font-size: 12px;">${s.last_check_str}</td>
                <td style="word-break: break-all; min-width: 280px;"><div class="check-output-line" title="${escapeHtml(s.plugin_output)}">${escapeHtml(s.plugin_output || '-')}</div>${renderTargetMemoPreview(s)}</td>
            </tr>
        `;
    }).join('');

    renderPagination('servicesPagination', json.page, json.total_pages, (p) => {
        clearAllSelections();
        AppState.filters.services.page = p;
        loadServicesView();
    });
}

function rowToggleService(event) {
    const input = event.currentTarget.querySelector('input[data-service]');
    if (!input) return;
    input.checked = !input.checked;
    selectServiceRow(input);
}

function selectServiceRow(input) {
    const { targetKey, host, service, notificationsEnabled, activeChecksEnabled } = input.dataset;
    toggleTargetSelection(targetKey, 'service', host, service, input.checked, notificationsEnabled, activeChecksEnabled);
    highlightRow(input);
}
