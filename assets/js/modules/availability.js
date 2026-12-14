/* =========================================================================
 * AVAILABILITY REPORT (Requirement 5)
 * ========================================================================= */

let availPage = 1;
let availRequestId = 0;
let availHostgroupsRequest = null;
let renderedAvailHosts = null;
let availGroupHostRequestId = 0;

async function loadAvailabilityView(silent = false) {
    const container = document.getElementById('view-availability');
    const f = AppState.filters.availability;
    ensureAvailHostList();

    if (!container.querySelector('.filter-bar')) {

        container.innerHTML = `
            <div class="filter-bar" style="display:flex; flex-wrap:wrap; gap:10px; align-items:center;">
                <div class="filter-group" style="display:flex; flex-wrap:wrap; gap:8px; align-items:center;">
                    <div class="segmented-control" id="availRangeControl">
                        <button class="segment-btn ${f.range === '24h' ? 'active' : ''}" onclick="setAvailRange('24h')">최근 24시간</button>
                        <button class="segment-btn ${f.range === '7d' ? 'active' : ''}" onclick="setAvailRange('7d')">최근 7일</button>
                        <button class="segment-btn ${f.range === '30d' ? 'active' : ''}" onclick="setAvailRange('30d')">최근 30일</button>
                        <button class="segment-btn ${f.range === 'custom' ? 'active' : ''}" onclick="setAvailRange('custom')">직접 지정</button>
                    </div>
                    <div id="availCustomDateWrap" style="display:${f.range === 'custom' ? 'inline-flex' : 'none'}; align-items:center; gap:6px;">
                        <input type="date" id="availStartDate" class="modal-input" style="padding:4px 8px;font-size:12px;height:32px;width:130px;" value="${escapeHtml(f.start_date || '')}">
                        <span style="font-size:12px;color:var(--toss-text-sub);">~</span>
                        <input type="date" id="availEndDate" class="modal-input" style="padding:4px 8px;font-size:12px;height:32px;width:130px;" value="${escapeHtml(f.end_date || '')}">
                        <button class="btn btn-primary btn-sm" onclick="applyCustomAvailDate()">조회</button>
                    </div>

                    <!-- 상태 필터 -->
                    <div class="segmented-control" id="availStateControl">
                        <button class="segment-btn ${(!f.state || f.state === 'all') ? 'active' : ''}" onclick="setAvailState('all')">전체 상태</button>
                        <button class="segment-btn ${f.state === 'normal' ? 'active' : ''}" onclick="setAvailState('normal')">정상 (UP/OK)</button>
                        <button class="segment-btn ${f.state === 'problem' ? 'active' : ''}" onclick="setAvailState('problem')">장애 대상만</button>
                    </div>
                </div>

                <div style="display:flex; gap:8px; align-items:center; margin-left:auto;">
                    <div class="search-input-wrap" style="min-width:180px;">
                        <span class="search-icon">
                            <svg class="svg-icon" style="width:13px; height:13px;" viewBox="0 0 24 24"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                        </span>
                        <input type="text" id="availSearchInput" class="search-input" placeholder="호스트 또는 서비스 검색..."
                            value="${escapeHtml(f.target)}"
                            onkeydown="if(event.key==='Enter') applyAvailSearch()">
                    </div>
                    <button class="btn btn-primary btn-sm" onclick="applyAvailSearch()">검색</button>
                    <button class="btn btn-secondary btn-sm" onclick="resetAllAvailFilters()" title="필터 초기화">초기화</button>
                </div>
            </div>

            <div class="avail-target-bar" role="group" aria-label="보고서 대상">
                <div class="avail-target-item avail-target-type">
                    <span id="availTypeLabel">보고서 유형</span>
                    <div class="segmented-control" id="availTypeControl" role="group" aria-labelledby="availTypeLabel">
                        <button class="segment-btn ${f.type === 'host' ? 'active' : ''}" onclick="setAvailType('host')">호스트</button>
                        <button class="segment-btn ${f.type === 'service' ? 'active' : ''}" onclick="setAvailType('service')">서비스</button>
                    </div>
                </div>
                <div class="avail-target-item">
                    <label for="availHgSelect">대상 호스트그룹</label>
                    <select id="availHgSelect" class="modal-input" onchange="setAvailHostgroup(this.value)">
                        <option value="">전체 호스트그룹</option>
                    </select>
                </div>
                <div class="avail-target-item">
                    <label for="availHostSelect">대상 호스트</label>
                    <select id="availHostSelect" class="modal-input" onchange="onAvailHostChange(this.value)">
                        <option value="">전체 호스트</option>
                    </select>
                </div>
                <div class="avail-target-item" id="availServiceTarget" ${f.type === 'service' ? '' : 'hidden'}>
                    <label for="availServiceSelect">대상 서비스</label>
                    <select id="availServiceSelect" class="modal-input" onchange="onAvailServiceChange(this.value)" ${f.host ? '' : 'disabled'}>
                        <option value="">${f.host ? '전체 서비스' : '호스트를 먼저 선택'}</option>
                        ${(AppState.cachedData.currentHostServices || []).map(s => `<option value="${escapeHtml(s)}" ${f.service === s ? 'selected' : ''}>${escapeHtml(s)}</option>`).join('')}
                    </select>
                </div>
                <button type="button" class="btn btn-secondary btn-sm" id="availResetTarget" onclick="resetAvailTarget()" ${f.host || f.service ? '' : 'hidden'}>
                    대상 해제
                </button>
            </div>

            <div id="availSummaryContent"></div>

            <div class="toss-card">
                <div class="toss-card-header">
                    <div class="toss-card-title">
                        <span>가용성(Availability / SLA) 상세 보고서</span>
                    </div>
                    <div id="availTotalCount" class="text-sub font-semibold" style="font-size: 13px;"></div>
                </div>
                <div class="toss-table-wrap">
                    <table class="toss-table">
                        <thead>
                            <tr>
                                <th>대상</th>
                                <th>현재 상태</th>
                                <th style="width: 220px;">가용성 (SLA %)</th>
                                <th>정상 (Up/OK)</th>
                                <th>장애 (Down/Crit)</th>
                                <th>상태 정보</th>
                            </tr>
                        </thead>
                        <tbody id="availTableBody">
                            <tr><td colspan="6" class="text-center p-8 text-muted">가용성 데이터 분석 중...</td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="toss-card-body" id="availPagination"></div>
            </div>
        `;
    } else {
        document.querySelectorAll('#availRangeControl .segment-btn').forEach((btn, i) => {
            const ranges = ['24h', '7d', '30d', 'custom'];
            btn.classList.toggle('active', ranges[i] === f.range);
        });
        document.querySelectorAll('#availTypeControl .segment-btn').forEach((btn, i) => {
            const types = ['host', 'service'];
            btn.classList.toggle('active', types[i] === f.type);
        });
    }

    syncAvailTargetControls();
    ensureAvailHostgroups();
    syncAvailHostOptions();
    const requestId = ++availRequestId;

    try {
        const query = new URLSearchParams({
            action: 'availability',
            range: f.range,
            type: f.type,
            target: f.target,
            hostgroup: f.hostgroup || '',
            state: f.state || 'all',
            start_date: f.start_date || '',
            end_date: f.end_date || '',
            host: f.host || '',
            service: f.service || '',
            page: availPage,
            limit: 50
        });
        const res = await fetch(`api.php?${query.toString()}`);
        const json = await res.json();
        if (requestId !== availRequestId || !json.success) return;

        renderAvailabilityData(json);
    } catch (e) {
        if (requestId !== availRequestId) return;
        document.getElementById('availTableBody').innerHTML = `<tr><td colspan="6" class="text-center p-6 text-red-600">가용성 조회 오류: ${e.message}</td></tr>`;
    }
}


function ensureAvailHostgroups() {
    const select = document.getElementById('availHgSelect');
    if (!select) return;

    const fill = groups => {
        const selected = AppState.filters.availability.hostgroup;
        select.innerHTML = '<option value="">전체 호스트그룹</option>' + groups.map(group =>
            `<option value="${escapeHtml(group.hostgroup_name)}">${escapeHtml(group.alias || group.hostgroup_name)}</option>`
        ).join('');
        select.value = selected;
        select.disabled = false;
    };
    const cached = AppState.cachedData.hostgroupsConfig || [];
    if (cached.length) {
        if (select.options.length === 1) fill(cached);
        else select.value = AppState.filters.availability.hostgroup;
        return;
    }
    if (availHostgroupsRequest) return;
    select.disabled = true;
    select.options[0].text = '호스트그룹 불러오는 중…';
    availHostgroupsRequest = fetch('api.php?action=get_hostgroups_config')
        .then(response => response.json())
        .then(result => {
            if (!result.success || !Array.isArray(result.hostgroups)) throw new Error('호스트그룹 목록 응답 오류');
            AppState.cachedData.hostgroupsConfig = result.hostgroups;
            fill(result.hostgroups);
        })
        .catch(() => { select.options[0].text = '호스트그룹을 불러오지 못했습니다'; })
        .finally(() => { availHostgroupsRequest = null; });
}

async function ensureAvailHostList() {
    if (!AppState.cachedData.allHostNames || AppState.cachedData.allHostNames.length === 0) {
        try {
            const res = await fetch('api.php?action=hosts&limit=1000');
            const json = await res.json();
            if (json.success && json.hosts) {
                AppState.cachedData.allHostNames = json.hosts.map(h => h.host_name).sort();
                if (!AppState.filters.availability.hostgroup) syncAvailHostOptions();
            }
        } catch (e) {}
    }
}

function fillAvailHosts(select, label, names) {
    select.innerHTML = `<option value="">${escapeHtml(label)}</option>` + names.map(name =>
        `<option value="${escapeHtml(name)}">${escapeHtml(name)}</option>`
    ).join('');
    select.value = AppState.filters.availability.host;
}

async function syncAvailHostOptions() {
    const select = document.getElementById('availHostSelect');
    if (!select) return;
    const group = AppState.filters.availability.hostgroup;
    if (!group) {
        const hosts = AppState.cachedData.allHostNames || [];
        if (select.dataset.group === '' && renderedAvailHosts === hosts) return;
        availGroupHostRequestId++;
        select.dataset.group = '';
        renderedAvailHosts = hosts;
        fillAvailHosts(select, '전체 호스트', hosts);
        select.disabled = false;
        return;
    }
    if (select.dataset.group === group) return;

    const requestId = ++availGroupHostRequestId;
    select.dataset.group = group;
    select.disabled = true;
    fillAvailHosts(select, '소속 호스트 불러오는 중…', []);
    try {
        const query = new URLSearchParams({ action: 'hostgroups', detail: group });
        const response = await fetch(`api.php?${query}`);
        const data = await response.json();
        if (requestId !== availGroupHostRequestId || AppState.filters.availability.hostgroup !== group) return;
        const members = data.hostgroups?.find(item => item.hostgroup_name === group)?.hosts;
        if (!data.success || !Array.isArray(members)) throw new Error('Group lookup failed');
        const hosts = [...new Set(members.map(host => host.host_name).filter(Boolean))].sort();
        fillAvailHosts(select, hosts.length ? '그룹 내 전체 호스트' : '소속 호스트 없음', hosts);
        select.disabled = hosts.length === 0;
    } catch {
        if (requestId !== availGroupHostRequestId || AppState.filters.availability.hostgroup !== group) return;
        fillAvailHosts(select, '소속 호스트를 불러오지 못했습니다', []);
    }
}

function syncAvailTargetControls() {
    const f = AppState.filters.availability;
    const host = document.getElementById('availHostSelect');
    const service = document.getElementById('availServiceSelect');
    const reset = document.getElementById('availResetTarget');
    const serviceField = document.getElementById('availServiceTarget');
    if (serviceField) serviceField.hidden = f.type !== 'service';
    if (host && (f.host === '' || Array.from(host.options).some(option => option.value === f.host))) host.value = f.host;
    if (reset) reset.hidden = !f.host && !f.service;
    if (service && !f.host) {
        if (!service.disabled || service.options[0]?.text !== '호스트를 먼저 선택') {
            service.innerHTML = '<option value="">호스트를 먼저 선택</option>';
        }
        service.disabled = true;
    }
}

async function onAvailHostChange(hostName, serviceName = '') {
    const f = AppState.filters.availability;
    f.host = hostName;
    f.service = serviceName;
    availPage = 1;
    syncAvailTargetControls();

    if (f.type !== 'service') {
        loadAvailabilityView();
        return;
    }

    const svcSel = document.getElementById('availServiceSelect');
    if (!hostName) {
        AppState.cachedData.currentHostServices = [];
        if (svcSel) {
            svcSel.innerHTML = '<option value="">전체 서비스</option>';
            svcSel.disabled = true;
        }
        loadAvailabilityView();
        return;
    }

    if (svcSel) {
        svcSel.disabled = true;
        svcSel.innerHTML = '<option value="">서비스 로딩 중...</option>';
    }

    try {
        const res = await fetch(`api.php?action=services&host=${encodeURIComponent(hostName)}&limit=200`);
        const json = await res.json();
        if (f.type !== 'service' || f.host !== hostName) return;
        if (json.success && json.services) {
            AppState.cachedData.currentHostServices = Array.from(new Set(json.services.filter(s => s.host_name === hostName).map(s => s.service_description))).sort();
            if (svcSel) {
                svcSel.disabled = false;
                svcSel.innerHTML = '<option value="">전체 서비스</option>' +
                    AppState.cachedData.currentHostServices.map(s => `<option value="${escapeHtml(s)}">${escapeHtml(s)}</option>`).join('');
                svcSel.value = f.service;
            }
        }
    } catch (e) {
        if (f.type !== 'service' || f.host !== hostName) return;
        if (svcSel) svcSel.innerHTML = '<option value="">서비스 로딩 실패</option>';
    }

    loadAvailabilityView();
}

function onAvailServiceChange(serviceName) {
    const f = AppState.filters.availability;
    f.service = serviceName;
    if (serviceName) {
        f.type = 'service';
    }
    availPage = 1;
    loadAvailabilityView();
}

function resetAvailTarget() {
    const f = AppState.filters.availability;
    f.host = '';
    f.service = '';
    AppState.cachedData.currentHostServices = [];
    availPage = 1;
    loadAvailabilityView();
}

function filterAvailByRow(host, service) {
    const f = AppState.filters.availability;
    f.type = service ? 'service' : 'host';
    onAvailHostChange(host, service || '');
}

function setAvailHostgroup(hg) {
    AppState.filters.availability.hostgroup = hg;
    resetAvailTarget();
}

function setAvailState(st) {
    AppState.filters.availability.state = st;
    document.querySelectorAll('#availStateControl .segment-btn').forEach(btn => {
        const onclickAttr = btn.getAttribute('onclick') || '';
        btn.classList.toggle('active', onclickAttr.includes(`'${st}'`));
    });
    availPage = 1;
    loadAvailabilityView();
}

function resetAllAvailFilters() {
    const f = AppState.filters.availability;
    f.hostgroup = '';
    f.state = 'all';
    f.type = 'host';
    f.target = '';
    f.host = '';
    f.service = '';
    f.range = '7d';
    f.start_date = '';
    f.end_date = '';
    availPage = 1;
    const searchInput = document.getElementById('availSearchInput');
    if (searchInput) searchInput.value = '';
    const hgSelect = document.getElementById('availHgSelect');
    if (hgSelect) hgSelect.value = '';
    loadAvailabilityView();
}

function clearAvailFilter() {
    const f = AppState.filters.availability;
    f.host = '';
    f.service = '';
    availPage = 1;
    loadAvailabilityView();
}

function setAvailRange(r) {
    AppState.filters.availability.range = r;
    document.querySelectorAll('#availRangeControl .segment-btn').forEach(btn => {
        const onclickAttr = btn.getAttribute('onclick') || '';
        btn.classList.toggle('active', onclickAttr.includes(`'${r}'`));
    });
    const customWrap = document.getElementById('availCustomDateWrap');
    if (customWrap) {
        customWrap.style.display = r === 'custom' ? 'inline-flex' : 'none';
    }
    if (r !== 'custom') {
        availPage = 1;
        loadAvailabilityView();
    }
}

function applyCustomAvailDate() {
    const s = document.getElementById('availStartDate')?.value;
    const e = document.getElementById('availEndDate')?.value;
    if (!s || !e) {
        alert('시작일과 종료일을 모두 선택해주세요.');
        return;
    }
    AppState.filters.availability.range = 'custom';
    AppState.filters.availability.start_date = s;
    AppState.filters.availability.end_date = e;
    availPage = 1;
    loadAvailabilityView();
}

function setAvailType(t) {
    const f = AppState.filters.availability;
    if (f.type === t) return;
    f.type = t;
    if (t === 'service' && f.host) {
        onAvailHostChange(f.host);
        return;
    }
    f.service = '';
    availPage = 1;
    loadAvailabilityView();
}

function applyAvailSearch() {
    const input = document.getElementById('availSearchInput');
    AppState.filters.availability.target = (input ? input.value : '').trim();
    availPage = 1;
    loadAvailabilityView();
}

function renderAvailabilityData(json) {
    const summaryContainer = document.getElementById('availSummaryContent');
    const tbody = document.getElementById('availTableBody');
    const totalEl = document.getElementById('availTotalCount');

    if (totalEl) {
        const f2 = AppState.filters.availability;
        const filterBadge = f2.host ? `<button class="btn btn-secondary btn-sm" onclick="clearAvailFilter()" style="margin-left:10px;font-size:11px;">&times; ${escapeHtml(f2.host)}${f2.service ? ' / '+escapeHtml(f2.service) : ''} 초기화</button>` : '';
        totalEl.innerHTML = `총 ${json.total_items.toLocaleString()}개 항목 (${json.start_datetime} ~ ${json.end_datetime})${filterBadge}`;
    }

    if (summaryContainer) {
        const subject = [json.selected_hostgroup, json.selected_host, json.selected_service].filter(Boolean).join(' / ')
            || (json.type === 'service' ? '전체 서비스' : '전체 호스트');
        const pct = json.overall_avail_pct;
        const barColor = pct >= 99.9 ? '#10b981' : pct >= 99.0 ? '#3182f6' : pct >= 95.0 ? '#f59e0b' : '#ef4444';
        summaryContainer.innerHTML = `
            <div class="stats-grid" style="grid-template-columns: 1fr 2fr; margin-bottom: 16px;">
                <div class="stat-card" style="display: flex; flex-direction: column; justify-content: center;">
                    <div class="stat-header">
                        <span>전체 평균 가용성 (SLA)</span>
                        <span class="pill pill-ok">${json.range.toUpperCase()}</span>
                    </div>
                    <div class="stat-value" style="font-size: 32px; color: ${barColor}; margin-top: 8px;">
                        ${pct}%
                    </div>
                    <div style="margin-top: 10px; background: var(--toss-border, #e2e8f0); border-radius: 999px; height: 8px; overflow: hidden;">
                        <div style="background: ${barColor}; width: ${pct}%; height: 100%;"></div>
                    </div>
                </div>

                <div class="stat-card" style="display: flex; flex-direction: column; justify-content: center;">
                    <div class="stat-header">
                        <span>분석 요약</span>
                        <span class="text-sub font-mono" style="font-size: 11.5px;">Nagios Core SLA Report</span>
                    </div>
                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-top: 12px; font-size: 13px;">
                        <div>
                            <span class="text-sub">분석 대상:</span>
                            <strong style="margin-left: 6px;">${escapeHtml(subject)} (${json.total_items.toLocaleString()}개)</strong>
                        </div>
                        <div>
                            <span class="text-sub">분석 범위:</span>
                            <strong style="margin-left: 6px;">${json.range === '24h' ? '최근 24시간' : json.range === '7d' ? '최근 7일' : '최근 30일'}</strong>
                        </div>
                        <div>
                            <span class="text-sub">시작 일시:</span>
                            <span class="font-mono text-sub" style="margin-left: 6px;">${json.start_datetime}</span>
                        </div>
                        <div>
                            <span class="text-sub">종료 일시:</span>
                            <span class="font-mono text-sub" style="margin-left: 6px;">${json.end_datetime}</span>
                        </div>
                    </div>
                </div>
            </div>
        `;
    }

    if (!json.items || json.items.length === 0) {
        tbody.innerHTML = `<tr><td colspan="6" class="text-center p-8 text-muted">일치하는 가용성 항목이 없습니다.</td></tr>`;
        return;
    }

    tbody.innerHTML = json.items.map(item => {
        const isHost = item.type === 'host';
        const name = isHost ? item.name : `${item.host_name} / ${item.service_description}`;
        const state = item.current_state;
        const accent = statusAccent(state);
        const pillClass = { critical: 'pill-crit', warning: 'pill-warn', unknown: 'pill-unknown' }[accent]
            || (state === 'UP' || state === 'OK' ? 'pill-ok' : 'pill-pending');
        const avail = item.avail_pct;
        const barColor = avail >= 99.9 ? '#10b981' : avail >= 99.0 ? '#3182f6' : avail >= 95.0 ? '#f59e0b' : '#ef4444';
        const rowH = escapeHtml(isHost ? item.name : item.host_name);
        const rowS = isHost ? '' : escapeHtml(item.service_description || '');

        return `
            <tr data-status-accent="${accent}" style="cursor:pointer;" onclick="filterAvailByRow('${rowH}', '${rowS}')" title="클릭: 이 항목만 조회">
                <td>
                    <div class="font-bold">${escapeHtml(isHost ? item.name : item.host_name)}</div>
                    ${!isHost ? `<div class="text-blue-600 font-semibold" style="font-size: 12px;">${escapeHtml(item.service_description)}</div>` : `<div class="text-sub font-mono" style="font-size: 11px;">${escapeHtml(item.alias || item.address || '')}</div>`}
                </td>
                <td><span class="pill ${pillClass}">${state}</span></td>
                <td>
                    <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 4px;">
                        <span class="font-mono font-bold" style="color: ${barColor};">${avail}%</span>
                    </div>
                    <div style="background: var(--toss-border, #e2e8f0); border-radius: 999px; height: 6px; overflow: hidden; width: 100%;">
                        <div style="background: ${barColor}; width: ${avail}%; height: 100%;"></div>
                    </div>
                </td>
                <td class="font-mono text-xs">${isHost ? item.up_pct : item.ok_pct}%</td>
                <td class="font-mono text-xs" style="color: ${item.down_pct > 0 || item.crit_pct > 0 ? 'var(--status-crit)' : 'inherit'};">
                    ${isHost ? item.down_pct : item.crit_pct}%
                </td>
                <td class="text-xs truncate font-mono" style="max-width: 320px;" title="${escapeHtml(item.plugin_output || '-')}">
                    ${escapeHtml(item.plugin_output || '-')}
                </td>
            </tr>
        `;
    }).join('');

    renderPagination('availPagination', json.page, json.total_pages, (p) => {
        availPage = p;
        loadAvailabilityView();
    });
}
