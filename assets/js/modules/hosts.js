/* =========================================================================
 * HOSTS VIEW
 * ========================================================================= */

function renderHostsStateNotice(state) {
    if (state === 'PROBLEMS') {
        return '<div style="margin-bottom:8px;padding:8px 12px;background:var(--status-warn-bg, #fff3cd);border:1px solid #ffc107;border-radius:8px;font-size:12px;color:var(--status-warn, #856404);"><strong>장애 호스트 (미처리 장애)</strong>: DOWN 또는 UNREACHABLE 상태 중 담당자 확인(Acknowledge) 또는 다운타임 예약이 되지 않아 즉각 조치가 필요한 목록입니다.</div>';
    }
    if (state === 'DOWN') {
        return '<div style="margin-bottom:8px;padding:8px 12px;background:var(--status-crit-bg, #fee2e2);border:1px solid #fca5a5;border-radius:8px;font-size:12px;color:var(--status-crit, #991b1b);"><strong>DOWN 호스트</strong>: 현재 점검/Ping 실패로 DOWN 판정된 모든 호스트를 표시합니다. (Acknowledge 확인 완료 또는 다운타임 예약 항목도 포함)</div>';
    }
    if (state === 'CHECK_OFF') {
        return '<div style="margin-bottom:8px;padding:8px 12px;background:var(--toss-card-hover, #f8fafc);border:1px solid var(--toss-border, #cbd5e1);border-radius:8px;font-size:12px;color:#334155;"><strong>점검 비활성화 호스트</strong>: Nagios 능동 모니터링 점검(Active Check)이 비활성화(OFF)된 호스트 목록입니다.</div>';
    }
    return '';
}

async function loadHostsView() {
    const container = document.getElementById('view-hosts');
    const f = AppState.filters.hosts;
    const hasAdvFilters = !!(f.hostgroup || f.host || f.ip);

    const hgOptions = (AppState.cachedData.hostgroupsConfig || []).map(g =>
        `<option value="${escapeHtml(g.hostgroup_name)}" ${f.hostgroup === g.hostgroup_name ? 'selected' : ''}>${escapeHtml(g.hostgroup_name)} (${escapeHtml(g.alias || '')})</option>`
    ).join('');

    // Build scaffold only once to avoid flash
    if (!container.querySelector('.filter-bar')) {
        container.innerHTML = `
            <div class="filter-bar">
                <div class="segmented-control" id="hostStateFilter">
                    <button class="segment-btn ${f.state === 'ALL' ? 'active' : ''}" onclick="setHostsStateFilter('ALL')">전체</button>
                    <button class="segment-btn ${f.state === 'UP' ? 'active' : ''}" onclick="setHostsStateFilter('UP')">UP</button>
                    <button class="segment-btn ${f.state === 'DOWN' ? 'active' : ''}" onclick="setHostsStateFilter('DOWN')" title="DOWN: 체크 실패한 전체 호스트 (Ack·다운타임 포함)">DOWN</button>
                    <button class="segment-btn ${f.state === 'PROBLEMS' ? 'active' : ''}" onclick="setHostsStateFilter('PROBLEMS')" title="장애호스트: DOWN 중 Ack·다운타임이 없는 즉시 대응 필요 호스트">장애 호스트</button>
                    <button class="segment-btn ${f.state === 'CHECK_OFF' ? 'active' : ''}" onclick="setHostsStateFilter('CHECK_OFF')" title="점검 체크 비활성화된 호스트">점검 비활성화</button>
                </div>
                <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                    ${instanceFilterControls('hosts')}
                    ${mnPageSizeSelect('hosts')}
                    <select id="hostsAlarmFilterSelect" class="modal-input" style="height:32px; font-size:12px; padding:0 8px; width:auto; border-radius:8px;" onchange="setHostsAlarmFilter(this.value)" title="알림·점검 상태 필터">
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
                        <input type="text" id="hostsSearchInput" class="search-input" placeholder="호스트 이름, 별칭, IP 검색..."
                            value="${escapeHtml(f.search)}"
                            onkeydown="if(event.key==='Enter') applyHostsSearch()">
                    </div>
                    <button class="btn btn-primary btn-sm" onclick="applyHostsSearch()">검색</button>
                    <button class="btn ${f.showAdvanced || hasAdvFilters ? 'btn-primary' : 'btn-secondary'} btn-sm" id="hostsAdvToggleBtn" onclick="toggleHostsAdvancedFilter()">
                        상세 필터${hasAdvFilters ? ' (적용중)' : ''}
                    </button>
                    ${(f.search || hasAdvFilters || f.alarmFilter) ? '<button class="btn btn-secondary btn-sm" onclick="resetHostsAllFilters()" title="모든 검색 및 필터 초기화">초기화</button>' : ''}
                </div>
            </div>

            <!-- 호스트 상세 필터 패널 -->
            <div id="hostsAdvancedFilterPanel" style="display:${f.showAdvanced ? 'block' : 'none'}; background:var(--toss-card-hover, #f8fafc); border:1px solid var(--toss-border, #e2e8f0); border-radius:10px; padding:12px 16px; margin-bottom:14px;">
                <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">
                    <span style="font-size:12.5px;font-weight:700;color:var(--toss-text-main);">호스트 상세 필터링</span>
                    <span class="text-xs text-sub">호스트그룹, 호스트명, IP 주소를 개별 지정하여 검색합니다.</span>
                </div>
                <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
                    <div style="display:flex;align-items:center;gap:6px;">
                        <span class="text-xs text-sub font-semibold">호스트그룹:</span>
                        <input type="text" id="hostsAdvHgInput" list="hostsHgDatalist" class="search-input" style="height:32px;font-size:12px;width:180px;" placeholder="그룹명 키워드 / 선택..." value="${escapeHtml(f.hostgroup || '')}" onkeydown="if(event.key==='Enter') applyHostsAdvancedFilter()">
                        <datalist id="hostsHgDatalist">
                            ${(AppState.cachedData.hostgroupsConfig || []).map(g => `<option value="${escapeHtml(g.hostgroup_name)}">${escapeHtml(g.alias || '')}</option>`).join('')}
                        </datalist>
                    </div>
                    <div style="display:flex;align-items:center;gap:6px;">
                        <span class="text-xs text-sub font-semibold">호스트:</span>
                        <input type="text" id="hostsAdvHostInput" class="search-input" style="height:32px;font-size:12px;width:160px;" placeholder="호스트명/별칭 키워드..." value="${escapeHtml(mnKeyName(f.host || ''))}" onkeydown="if(event.key==='Enter') applyHostsAdvancedFilter()">
                    </div>
                    <div style="display:flex;align-items:center;gap:6px;">
                        <span class="text-xs text-sub font-semibold">IP 주소:</span>
                        <input type="text" id="hostsAdvIpInput" class="search-input" style="height:32px;font-size:12px;width:140px;" placeholder="IP 주소 키워드..." value="${escapeHtml(f.ip || '')}" onkeydown="if(event.key==='Enter') applyHostsAdvancedFilter()">
                    </div>
                    <button class="btn btn-primary btn-sm" onclick="applyHostsAdvancedFilter()">필터 적용</button>
                    <button class="btn btn-secondary btn-sm" onclick="resetHostsAllFilters()">필터 초기화</button>
                </div>
            </div>

            <div id="hostsStateNotice">${renderHostsStateNotice(f.state)}</div>
            <div class="toss-card">
                <div class="toss-card-header">
                    <div class="toss-card-title">
                        <span>호스트 목록</span>
                    </div>
                    <div id="hostsTotalCount" class="text-sub font-semibold" style="font-size: 13px;"></div>
                </div>
                <div class="toss-table-wrap">
                    <table class="toss-table">
                        <thead>
                            <tr>
                                <th style="width: 40px;"><input type="checkbox" class="custom-checkbox" data-select-all="host" aria-label="표시된 호스트 모두 선택" onchange="selectAllVisibleInView('host')"></th>
                                <th>Nagios 서버</th>
                                <th>호스트그룹</th>
                                <th>호스트 이름</th>
                                <th>IP 주소</th>
                                <th>상태</th>
                                <th>지속 시간</th>
                                <th>마지막 점검</th>
                                <th>알림·점검 상태</th>
                                <th>상태 정보</th>
                            </tr>
                        </thead>
                        <tbody id="hostsTableBody">
                            <tr><td colspan="10" class="text-center p-8 text-muted">호스트 데이터 로딩 중...</td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="toss-card-body" id="hostsPagination"></div>
            </div>
        `;
    } else {
        // Update filter buttons only
        document.querySelectorAll('#hostStateFilter .segment-btn').forEach((btn, i) => {
            const states = ['ALL','UP','DOWN','PROBLEMS'];
            btn.classList.toggle('active', states[i] === f.state);
        });
        const afSel = document.getElementById('hostsAlarmFilterSelect');
        if (afSel) afSel.value = f.alarmFilter || '';
        const noticeEl = document.getElementById('hostsStateNotice');
        if (noticeEl) noticeEl.innerHTML = renderHostsStateNotice(f.state);
        const advPanel = document.getElementById('hostsAdvancedFilterPanel');
        if (advPanel) advPanel.style.display = f.showAdvanced ? 'block' : 'none';
        const advBtn = document.getElementById('hostsAdvToggleBtn');
        if (advBtn) {
            advBtn.className = `btn ${f.showAdvanced || hasAdvFilters ? 'btn-primary' : 'btn-secondary'} btn-sm`;
            advBtn.textContent = `상세 필터${hasAdvFilters ? ' (적용중)' : ''}`;
        }
        document.getElementById('hostsTableBody').innerHTML =
            '<tr><td colspan="10" class="text-center p-6 text-muted">로딩 중...</td></tr>';
    }

    try {
        const query = new URLSearchParams({
            action: 'hosts',
            page: f.page,
            limit: f.limit,
            state: f.state,
            search: f.search,
            hostgroup: f.hostgroup || '',
            host: f.host || '',
            exact_host: f.exactTarget ? f.host : '',
            ip: f.ip || '',
            alarm_filter: f.alarmFilter || '',
            ...instanceQuery('hosts')
        });
        const res = await fetch(`api.php?${query.toString()}`);
        const json = await res.json();
        if (!json.success) return;

        renderHostsTable(json);
    } catch (e) {
        document.getElementById('hostsTableBody').innerHTML = `
            <tr><td colspan="10" class="text-center p-6 text-red-600">오류 발생: ${e.message}</td></tr>
        `;
    }
}

function setHostsStateFilter(state) {
    clearAllSelections();
    AppState.filters.hosts.state = state;
    AppState.filters.hosts.page = 1;
    loadHostsView();
}

function setHostsAlarmFilter(val) {
    clearAllSelections();
    AppState.filters.hosts.alarmFilter = val;
    AppState.filters.hosts.page = 1;
    loadHostsView();
}

function toggleHostsAdvancedFilter() {
    AppState.filters.hosts.showAdvanced = !AppState.filters.hosts.showAdvanced;
    const panel = document.getElementById('hostsAdvancedFilterPanel');
    if (panel) {
        panel.style.display = AppState.filters.hosts.showAdvanced ? 'block' : 'none';
    }
    const btn = document.getElementById('hostsAdvToggleBtn');
    if (btn) {
        const hasAdv = !!(AppState.filters.hosts.hostgroup || AppState.filters.hosts.host || AppState.filters.hosts.ip);
        btn.className = `btn ${AppState.filters.hosts.showAdvanced || hasAdv ? 'btn-primary' : 'btn-secondary'} btn-sm`;
    }
}

function applyHostsAdvancedFilter() {
    clearAllSelections();
    AppState.filters.hosts.exactTarget = false;
    clearScheduleTargetLink();
    const hgIn = document.getElementById('hostsAdvHgInput');
    const hostIn = document.getElementById('hostsAdvHostInput');
    const ipIn = document.getElementById('hostsAdvIpInput');

    AppState.filters.hosts.hostgroup = (hgIn ? hgIn.value : '').trim();
    AppState.filters.hosts.host = (hostIn ? hostIn.value : '').trim();
    AppState.filters.hosts.ip = (ipIn ? ipIn.value : '').trim();
    AppState.filters.hosts.page = 1;
    loadHostsView();
}

function resetHostsAllFilters() {
    clearAllSelections();
    AppState.filters.hosts.exactTarget = false;
    clearScheduleTargetLink();
    AppState.filters.hosts.search = '';
    AppState.filters.hosts.hostgroup = '';
    AppState.filters.hosts.host = '';
    AppState.filters.hosts.ip = '';
    AppState.filters.hosts.alarmFilter = '';
    AppState.filters.hosts.page = 1;
    const sIn = document.getElementById('hostsSearchInput');
    if (sIn) sIn.value = '';
    const afSel = document.getElementById('hostsAlarmFilterSelect');
    if (afSel) afSel.value = '';
    const hgIn = document.getElementById('hostsAdvHgInput');
    if (hgIn) hgIn.value = '';
    const hostIn = document.getElementById('hostsAdvHostInput');
    if (hostIn) hostIn.value = '';
    const ipIn = document.getElementById('hostsAdvIpInput');
    if (ipIn) ipIn.value = '';
    loadHostsView();
}

let hostSearchTimeout = null;
function debounceHostsSearch(val) {
    // Store draft only; search on button/Enter
    AppState.filters.hosts._draft = val;
}

function applyHostsSearch() {
    const input = document.getElementById('hostsSearchInput');
    clearAllSelections();
    AppState.filters.hosts.search = (input ? input.value : AppState.filters.hosts._draft || '').trim();
    AppState.filters.hosts.page = 1;
    loadHostsView();
}

function renderHostsTable(json) {
    const tbody = document.getElementById('hostsTableBody');
    const totalEl = document.getElementById('hostsTotalCount');
    if (totalEl) totalEl.textContent = `총 ${json.total.toLocaleString()}개 호스트`;

    if (json.hosts && Array.isArray(json.hosts)) {
        json.hosts.forEach(h => {
            const sc = (h.services_count)
                ? ((h.services_count.ok || 0) + (h.services_count.warning || 0) + (h.services_count.critical || 0) + (h.services_count.unknown || 0))
                : (h.services ? h.services.length : 0);
            registerHostServiceCount(h.target_key, sc);
        });
    }

    if (!json.hosts || json.hosts.length === 0) {
        tbody.innerHTML = `<tr><td colspan="10" class="text-center p-8 text-muted">일치하는 호스트가 없습니다.</td></tr>`;
        return;
    }

    tbody.innerHTML = json.hosts.map(h => {
        const isUp = h.state === 'UP';
        const isDown = h.state === 'DOWN';
        const pillClass = isUp ? 'pill-up' : isDown ? 'pill-down' : 'pill-unreachable';

        return `
            <tr class="selectable-row ${mnRowClass(h)}" data-status-accent="${mnAccent(h, monitoredStatusAccent(h, true))}"
                style="${AppState.selectedTargets.has(mnTargetKey(h, 'host')) ? 'background:var(--toss-blue-light,#eff6ff);' : ''}cursor:pointer;" onclick="mnRowToggle(event)">
                <td>${mnCheckbox(h, 'host')}</td>
                <td>${instanceCell(h)}</td>
                <td style="max-width: 170px;">
                    ${renderHostgroupLinks(h)}
                </td>
                <td>
                    <button type="button" class="config-name-link font-bold" data-key="${escapeHtml(h.target_key)}" title="이 호스트의 서비스 보기" onclick="openHostConfigDrawer(this.dataset.key)">${escapeHtml(h.host_name)}</button>
                    
                    <div class="text-sub font-mono" style="font-size: 11px;">${escapeHtml(h.alias || '')}</div>
                </td>
                <td class="font-mono text-sm">${escapeHtml(h.address || '-')}</td>
                <td>
                    <div class="status-cell-badges">
                        ${staleBadge(h)}<span class="pill ${pillClass}">${h.state}</span>
                        ${h.services_count?.critical > 0 ? `<span class="pill pill-crit">서비스 CRIT ${h.services_count.critical}</span>` : ''}
                        ${h.services_count?.warning > 0 ? `<span class="pill pill-warn">서비스 WARN ${h.services_count.warning}</span>` : ''}
                        ${h.services_count?.unknown > 0 ? `<span class="pill pill-unknown">서비스 UNKNOWN ${h.services_count.unknown}</span>` : ''}
                    </div>
                </td>
                <td>${h.duration_str}</td>
                <td class="text-sub font-mono" style="font-size: 12px;">${h.last_check_str}</td>
                <td>
                    <div style="display:flex;align-items:center;gap:3px;flex-wrap:wrap;">
                        ${h.notifications_enabled == 1 ? '<span class="pill pill-ok" style="font-size:10px;">알람On</span>' : '<span class="pill pill-crit" style="font-size:10px;" title="알람 발송 비활성화">알람Off</span>'}
                        ${(h.scheduled_downtime_depth && h.scheduled_downtime_depth > 0) ? '<span class="pill pill-downtime" style="font-size:10px;" title="다운타임 중">다운타임</span>' : ''}
                        ${(h.problem_has_been_acknowledged == 1 || h.problem_has_been_acknowledged === '1') ? '<span class="pill" style="font-size:10px;background:var(--status-unknown-bg, #e0e7ff);color:var(--status-unknown, #4338ca);border:1px solid #c7d2fe;font-weight:600;" title="담당자가 장애를 확인(ACK)하고 조치 중입니다">확인됨(ACK)</span>' : ''}
                        ${(h.active_checks_enabled === 0 || h.active_checks_enabled === '0') ? '<span class="pill pill-secondary" style="font-size:10px;" title="능동 점검 비활성화">점검Off</span>' : ''}
                    </div>
                </td>
                <td style="max-width: 320px;"><div class="check-output-line truncate" title="${escapeHtml(h.plugin_output)}">${escapeHtml(h.plugin_output || '-')}</div>${renderTargetMemoPreview(h)}</td>
            </tr>
        `;
    }).join('');

    renderPagination('hostsPagination', json.page, json.total_pages, (p) => {
        clearAllSelections();
        AppState.filters.hosts.page = p;
        loadHostsView();
    });
}

function rowToggleHost(event, key, type, hostName, serviceDesc = '', notifEnabled = null) {
    const cb = event.currentTarget.querySelector('input[type="checkbox"]');
    if (!cb) return;
    const newVal = !cb.checked;
    cb.checked = newVal;
    toggleTargetSelection(key, type, hostName, serviceDesc, newVal, notifEnabled);
    highlightRow(cb);
}

function highlightRow(cb) {
    const tr = cb.closest('tr');
    if (tr) tr.style.background = cb.checked ? 'var(--toss-blue-light,#eff6ff)' : '';
}

