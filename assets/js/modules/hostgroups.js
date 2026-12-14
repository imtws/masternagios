/* =========================================================================
 * REQUIREMENT 8: HOSTGROUP OVERVIEW (한번에 3개씩 가로 멀티컬럼 뷰)
 * ========================================================================= */

let hostgroupsCache = [];
let hostgroupsCacheIsDetail = false;

async function loadHostgroupsView(silent = false) {
    const container = document.getElementById('view-hostgroups');
    const hgf = AppState.filters.hostgroups;
    const search = hgf.search;
    const problemOnly = hgf.problem_only;
    const alarmFilter = hgf.alarmFilter || '';
    const hasAdvFilters = !!(hgf.hostgroup || hgf.host || hgf.service);

    // Build filter bar only once (preserve if already rendered to avoid flash)
    if (!container.querySelector('.filter-bar')) {
        container.innerHTML = `
            <div class="filter-bar">
                <div class="filter-group">
                    <button type="button" id="hgBackToList" class="btn btn-secondary btn-sm" onclick="closeHostgroupDetail()" hidden>
                        <span aria-hidden="true">←</span> 전체 호스트그룹 목록으로 돌아가기
                    </button>
                    <div id="hgProblemFilter" hidden></div>
                    <div class="segmented-control" style="margin-left: 4px;" id="hgLayoutFilter">
                        <button class="segment-btn ${AppState.overviewLayout === 'grid-1' ? 'active' : ''}" onclick="setOverviewLayout('grid-1')" title="1열 와이드 보기">
                            <svg class="svg-icon" viewBox="0 0 24 24" style="width:13px;height:13px;vertical-align:middle;" stroke="currentColor" fill="none" stroke-width="2">
                                <rect x="3" y="4" width="18" height="16" rx="2"></rect>
                            </svg>
                        </button>
                        <button class="segment-btn ${AppState.overviewLayout === 'grid-2' ? 'active' : ''}" onclick="setOverviewLayout('grid-2')" title="2열 보기">
                            <svg class="svg-icon" viewBox="0 0 24 24" style="width:13px;height:13px;vertical-align:middle;" stroke="currentColor" fill="none" stroke-width="2">
                                <rect x="3" y="4" width="8" height="16" rx="1.5"></rect>
                                <rect x="13" y="4" width="8" height="16" rx="1.5"></rect>
                            </svg>
                        </button>
                        <button class="segment-btn ${AppState.overviewLayout === 'grid-3' ? 'active' : ''}" onclick="setOverviewLayout('grid-3')" title="3열 보기">
                            <svg class="svg-icon" viewBox="0 0 24 24" style="width:13px;height:13px;vertical-align:middle;" stroke="currentColor" fill="none" stroke-width="2">
                                <rect x="3" y="4" width="5" height="16" rx="1"></rect>
                                <rect x="9.5" y="4" width="5" height="16" rx="1"></rect>
                                <rect x="16" y="4" width="5" height="16" rx="1"></rect>
                            </svg>
                        </button>
                        <button class="segment-btn ${AppState.overviewLayout === 'grid-4' ? 'active' : ''}" onclick="setOverviewLayout('grid-4')" title="4열 보기 (최대)">
                            <svg class="svg-icon" viewBox="0 0 24 24" style="width:13px;height:13px;vertical-align:middle;" stroke="currentColor" fill="none" stroke-width="2">
                                <rect x="2" y="4" width="3.8" height="16" rx="0.8"></rect>
                                <rect x="7.4" y="4" width="3.8" height="16" rx="0.8"></rect>
                                <rect x="12.8" y="4" width="3.8" height="16" rx="0.8"></rect>
                                <rect x="18.2" y="4" width="3.8" height="16" rx="0.8"></rect>
                            </svg>
                        </button>
                    </div>
                </div>
                <div id="hgListSearchControls" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                    ${instanceSelect('hostgroups', 'Nagios 서버 (전체)')}
                    <select id="hgProblemOnlySelect" class="modal-input mn-filter-select" onchange="setHostgroupFilter(this.value === '1')" title="그룹 상태">
                        <option value="" ${!problemOnly ? 'selected' : ''}>그룹 상태 (전체)</option>
                        <option value="1" ${problemOnly ? 'selected' : ''}>장애 발생 그룹만</option>
                    </select>
                    <select id="hgAlarmFilterSelect" class="modal-input" style="height:32px; font-size:12px; padding:0 8px; width:auto; border-radius:8px;" onchange="setHostgroupAlarmFilter(this.value)" title="알림·점검 상태 필터">
                        <option value="" ${alarmFilter === '' ? 'selected' : ''}>알림·점검 상태 (전체)</option>
                        <option value="notif_off" ${alarmFilter === 'notif_off' ? 'selected' : ''}>알람 발송 비활성화 (OFF)</option>
                        <option value="downtime" ${alarmFilter === 'downtime' ? 'selected' : ''}>다운타임</option>
                        <option value="ack" ${alarmFilter === 'ack' ? 'selected' : ''}>장애 확인됨 (ACK)</option>
                        <option value="check_off" ${alarmFilter === 'check_off' ? 'selected' : ''}>점검 꺼짐</option>
                    </select>
                    <div class="search-input-wrap">
                        <span class="search-icon">
                            <svg class="svg-icon" style="width:13px; height:13px;" viewBox="0 0 24 24"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                        </span>
                        <input type="text" id="hgSearchInput" class="search-input" placeholder="호스트그룹, 호스트, IP 키워드 검색..."
                            value="${escapeHtml(search)}"
                            onkeydown="if(event.key==='Enter') applyHostgroupSearch()">
                    </div>
                    <button class="btn btn-primary btn-sm" onclick="applyHostgroupSearch()">검색</button>
                    <button class="btn ${hgf.showAdvanced || hasAdvFilters ? 'btn-primary' : 'btn-secondary'} btn-sm" id="hgAdvToggleBtn" onclick="toggleHostgroupsAdvancedFilter()">
                        상세 필터${hasAdvFilters ? ' (적용중)' : ''}
                    </button>
                    ${(search || hasAdvFilters || alarmFilter || problemOnly) ? '<button class="btn btn-secondary btn-sm" onclick="resetHostgroupsAllFilters()" title="모든 검색 및 필터 초기화">초기화</button>' : ''}
                </div>
            </div>

            <!-- 호스트그룹 상세 필터 패널 -->
            <div id="hostgroupsAdvancedFilterPanel" style="display:${hgf.showAdvanced ? 'block' : 'none'}; background:var(--toss-card-hover, #f8fafc); border:1px solid var(--toss-border, #e2e8f0); border-radius:10px; padding:12px 16px; margin-bottom:14px;">
                <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">
                    <span style="font-size:12.5px;font-weight:700;color:var(--toss-text-main);">호스트그룹 오버뷰 상세 필터링</span>
                    <span class="text-xs text-sub">호스트그룹명, 소속 호스트명/IP, 서비스명을 키워드로 각각 지정하여 검색합니다.</span>
                </div>
                <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
                    <div style="display:flex;align-items:center;gap:6px;">
                        <span class="text-xs text-sub font-semibold">호스트그룹 키워드:</span>
                        <input type="text" id="hgAdvHgInput" class="search-input" style="height:32px;font-size:12px;width:170px;" placeholder="그룹명/별칭 키워드..." value="${escapeHtml(hgf.hostgroup || '')}" onkeydown="if(event.key==='Enter') applyHostgroupsAdvancedFilter()">
                    </div>
                    <div style="display:flex;align-items:center;gap:6px;">
                        <span class="text-xs text-sub font-semibold">호스트 키워드:</span>
                        <input type="text" id="hgAdvHostInput" class="search-input" style="height:32px;font-size:12px;width:160px;" placeholder="호스트명/IP 키워드..." value="${escapeHtml(hgf.host || '')}" onkeydown="if(event.key==='Enter') applyHostgroupsAdvancedFilter()">
                    </div>
                    <div style="display:flex;align-items:center;gap:6px;">
                        <span class="text-xs text-sub font-semibold">서비스 키워드:</span>
                        <input type="text" id="hgAdvServiceInput" class="search-input" style="height:32px;font-size:12px;width:160px;" placeholder="서비스명 키워드..." value="${escapeHtml(hgf.service || '')}" onkeydown="if(event.key==='Enter') applyHostgroupsAdvancedFilter()">
                    </div>
                    <button class="btn btn-primary btn-sm" onclick="applyHostgroupsAdvancedFilter()">필터 적용</button>
                    <button class="btn btn-secondary btn-sm" onclick="resetHostgroupsAllFilters()">필터 초기화</button>
                </div>
            </div>

            <div id="hostgroupsContainer"></div>
        `;
    } else {
        // Update filter buttons state without re-rendering
        mnRefreshFilterSelects();
        const poSel = document.getElementById('hgProblemOnlySelect');
        if (poSel) poSel.value = problemOnly ? '1' : '';
        const afSel = document.getElementById('hgAlarmFilterSelect');
        if (afSel) afSel.value = alarmFilter;
        const layouts = ['grid-1', 'grid-2', 'grid-3', 'grid-4'];
        document.querySelectorAll('#hgLayoutFilter .segment-btn').forEach((btn, i) => {
            btn.classList.toggle('active', AppState.overviewLayout === layouts[i]);
        });
        const advPanel = document.getElementById('hostgroupsAdvancedFilterPanel');
        if (advPanel) advPanel.style.display = hgf.showAdvanced ? 'block' : 'none';
        const advBtn = document.getElementById('hgAdvToggleBtn');
        if (advBtn) {
            advBtn.className = `btn ${hgf.showAdvanced || hasAdvFilters ? 'btn-primary' : 'btn-secondary'} btn-sm`;
            advBtn.textContent = `상세 필터${hasAdvFilters ? ' (적용중)' : ''}`;
        }
    }

    const dataContainer = document.getElementById('hostgroupsContainer');
    if (!silent && !dataContainer.children.length) {
        dataContainer.innerHTML = '<div class="toss-card p-8 text-center text-muted">호스트그룹 오버뷰 로딩 중...</div>';
    }

    const selectedGroup = AppState.selectedHostgroup;
    try {
        const query = new URLSearchParams(selectedGroup ? { action: 'hostgroups', detail: selectedGroup } : {
            action: 'hostgroups',
            search: search,
            hostgroup: hgf.hostgroup || '',
            host: hgf.host || '',
            service: hgf.service || '',
            problem_only: problemOnly ? '1' : '',
            alarm_filter: alarmFilter,
            ...instanceQuery('hostgroups')
        });
        const res = await fetch(`api.php?${query.toString()}`);
        const json = await res.json();
        if (AppState.selectedHostgroup !== selectedGroup) return;
        dataContainer.style.opacity = '1';
        if (!json.success) return;

        hostgroupsCache = json.hostgroups;
        hostgroupsCacheIsDetail = Boolean(selectedGroup);
        renderHostgroupsList(json.hostgroups);
        loadServiceDowntimes();
    } catch (e) {
        dataContainer.style.opacity = '1';
        dataContainer.innerHTML = `<div class="toss-card p-6 text-center" style="color:var(--status-crit)">오버뷰 로딩 실패: ${e.message}</div>`;
    }
}

function setOverviewLayout(layout) {
    AppState.overviewLayout = layout;
    try { localStorage.setItem('viewnagios_hg_layout', layout); } catch (e) {}
    const colClass = (layout === 'grid-1') ? 'columns-1' : (layout === 'grid-2') ? 'columns-2' : (layout === 'grid-3') ? 'columns-3' : 'columns-4';
    const detailGrid = document.getElementById('detailHostsGrid');
    if (detailGrid) {
        detailGrid.className = 'hostgroup-detail-hosts-wrap ' + colClass;
    }
    document.querySelectorAll('.hostgroups-grid').forEach(hgGrid => {
        hgGrid.className = 'hostgroups-grid ' + colClass;
    });
    const layouts = ['grid-1', 'grid-2', 'grid-3', 'grid-4'];
    document.querySelectorAll('#hgLayoutFilter .segment-btn').forEach((btn, i) => {
        btn.classList.toggle('active', layout === layouts[i]);
    });
}

function setHostgroupAlarmFilter(val) {
    AppState.filters.hostgroups.alarmFilter = val;
    loadHostgroupsView();
}

function toggleHostgroupsAdvancedFilter() {
    AppState.filters.hostgroups.showAdvanced = !AppState.filters.hostgroups.showAdvanced;
    const panel = document.getElementById('hostgroupsAdvancedFilterPanel');
    if (panel) {
        panel.style.display = AppState.filters.hostgroups.showAdvanced ? 'block' : 'none';
    }
    const btn = document.getElementById('hgAdvToggleBtn');
    if (btn) {
        const hasAdv = !!(AppState.filters.hostgroups.hostgroup || AppState.filters.hostgroups.host || AppState.filters.hostgroups.service);
        btn.className = `btn ${AppState.filters.hostgroups.showAdvanced || hasAdv ? 'btn-primary' : 'btn-secondary'} btn-sm`;
    }
}

function applyHostgroupsAdvancedFilter() {
    const hgIn = document.getElementById('hgAdvHgInput');
    const hostIn = document.getElementById('hgAdvHostInput');
    const svcIn = document.getElementById('hgAdvServiceInput');

    AppState.filters.hostgroups.hostgroup = (hgIn ? hgIn.value : '').trim();
    AppState.filters.hostgroups.host = (hostIn ? hostIn.value : '').trim();
    AppState.filters.hostgroups.service = (svcIn ? svcIn.value : '').trim();
    loadHostgroupsView();
}

function resetHostgroupsAllFilters() {
    AppState.filters.hostgroups.search = '';
    AppState.filters.hostgroups.hostgroup = '';
    AppState.filters.hostgroups.host = '';
    AppState.filters.hostgroups.service = '';
    AppState.filters.hostgroups.alarmFilter = '';
    AppState.filters.hostgroups.problem_only = false;
    const sIn = document.getElementById('hgSearchInput');
    if (sIn) sIn.value = '';
    const afSel = document.getElementById('hgAlarmFilterSelect');
    if (afSel) afSel.value = '';
    const hgIn = document.getElementById('hgAdvHgInput');
    if (hgIn) hgIn.value = '';
    const hostIn = document.getElementById('hgAdvHostInput');
    if (hostIn) hostIn.value = '';
    const svcIn = document.getElementById('hgAdvServiceInput');
    if (svcIn) svcIn.value = '';
    loadHostgroupsView();
}

let hgSearchTimeout = null;
function debounceHostgroupSearch(val) {
    // Keep value in sync, search triggered by button/Enter
    AppState.filters.hostgroups._draft = val;
}

function applyHostgroupSearch() {
    const input = document.getElementById('hgSearchInput');
    AppState.filters.hostgroups.search = (input ? input.value : AppState.filters.hostgroups._draft || '').trim();
    loadHostgroupsView();
}

function setHostgroupFilter(problemOnly) {
    AppState.filters.hostgroups.problem_only = problemOnly;
    loadHostgroupsView();
}

const hostgroupDetailPageSize = 40;
let hostgroupDetailPage = 1;

/** 호스트그룹 링크. 수집 서버마다 같은 그룹명이 있을 수 있어 hostgroup_keys("instance_id::그룹명")로 연다. */
function renderHostgroupLinks(item) {
    const names = Array.isArray(item.hostgroups) ? item.hostgroups : [];
    const keys = Array.isArray(item.hostgroup_keys) ? item.hostgroup_keys : [];
    if (!names.length) return '-';
    return names.map((name, i) => {
        const key = keys[i] || (item.instance_id ? item.instance_id + '::' + name : name);
        return `<a class="config-name-link font-mono text-xs" href="#hostgroup=${encodeURIComponent(key)}"
            data-group="${escapeHtml(key)}" onclick="followHostgroupLink(event, this)">${escapeHtml(name)}</a>`;
    }).join(', ');
}

function followHostgroupLink(event, link) {
    event.stopPropagation();
    if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    openHostgroupDetail(link.dataset.group);
}

function openHostgroupDetail(hgName) {
    hostgroupDetailPage = 1;
    AppState.selectedHostgroup = hgName;
    if (AppState.currentTab !== 'hostgroups') {
        switchTab('hostgroups'); // 그리면서 방문 기록을 남긴다
    } else if (hostgroupsCache.some(group => group.hostgroup_key === hgName)) {
        mnPushNav();
        renderHostgroupsList(hostgroupsCache);
    } else {
        loadHostgroupsView();
    }
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

function closeHostgroupDetail() {
    AppState.selectedHostgroup = null;
    if (hostgroupsCacheIsDetail) loadHostgroupsView(); // 그리면서 방문 기록을 남긴다
    else { mnPushNav(); renderHostgroupsList(hostgroupsCache); }
}
function renderHostgroupsList(groups) {
    const target = document.getElementById('hostgroupsContainer');
    if (!target) return;
    const detail = Boolean(AppState.selectedHostgroup);
    document.getElementById('hgBackToList').hidden = !detail;
    document.getElementById('hgListSearchControls').hidden = detail;
    document.getElementById('hostgroupsAdvancedFilterPanel').hidden = detail;

    if (groups.length === 0) {
        target.innerHTML = `
            <div class="toss-card p-12 text-center text-muted">
                <div style="font-size: 16px; font-weight: 700; color: var(--toss-text-main);">검색 결과가 없습니다</div>
                <p class="mt-2 text-sm">조건에 맞는 호스트그룹 또는 호스트가 없습니다.</p>
            </div>
        `;
        return;
    }

        const layoutColClass = (AppState.overviewLayout === 'grid-1') ? 'columns-1' : (AppState.overviewLayout === 'grid-2') ? 'columns-2' : (AppState.overviewLayout === 'grid-3') ? 'columns-3' : 'columns-4';

    // Detail view mode: show ONLY selected hostgroup
    if (AppState.selectedHostgroup) {
        const hg = groups.find(g => g.hostgroup_key === AppState.selectedHostgroup);
        if (hg) {
            const counts = hg.counts || {};
            const hosts = hg.hosts || [];
            const totalPages = Math.max(1, Math.ceil(hosts.length / hostgroupDetailPageSize));
            hostgroupDetailPage = Math.min(hostgroupDetailPage, totalPages);
            const offset = (hostgroupDetailPage - 1) * hostgroupDetailPageSize;
            target.innerHTML = `
                <div class="hostgroup-detail-header status-card ${counts.stale ? 'mn-stale-card' : ''}" data-status-accent="${counts.stale ? 'stale' : groupStatusAccent(counts)}">
                    <label class="hostgroup-title-wrap hostgroup-select-label">
                        ${renderOverviewGroupCheckbox(hg.hostgroup_name)}
                        <span class="hostgroup-text-wrap">
                            <span class="hostgroup-name">${escapeHtml(hg.hostgroup_name)}</span>
                            <span class="hostgroup-alias">${escapeHtml(hg.alias || '')} ${hg.notes ? `<span class="pill pill-pending">${escapeHtml(hg.notes)}</span>` : ''}</span>
                            ${instanceTag(hg)}
                        </span>
                    </label>
                    <div class="hostgroup-overview-actions">
                        ${renderGroupMembersButton(hg.hostgroup_key)}
                    </div>
                        <div class="hostgroup-badges">
                            <span class="pill-dot ${(counts.hosts_down > 0 || counts.hosts_unreachable > 0) ? 'pill-down' : 'pill-up'}" title="호스트: ${counts.hosts_up}/${counts.hosts_total} UP">
                                <span class="status-dot"></span>${counts.hosts_up}/${counts.hosts_total} UP
                            </span>
                            ${counts.services_critical > 0 ? `<span class="pill-dot pill-crit"><span class="status-dot"></span>${counts.services_critical} CRIT</span>` : ''}
                            ${counts.services_warning > 0 ? `<span class="pill-dot pill-warn"><span class="status-dot"></span>${counts.services_warning} WARN</span>` : ''}
                            ${counts.services_unknown > 0 ? `<span class="pill-dot pill-unknown"><span class="status-dot"></span>서비스 UNKNOWN ${counts.services_unknown}</span>` : ''}
                            ${counts.notif_off > 0 ? `<span class="pill pill-crit" style="font-size:10px;padding:1px 6px;" title="알람 비활성화: ${counts.notif_off}건">알람Off ${counts.notif_off}</span>` : ''}
                            ${counts.downtime > 0 ? `<span class="pill pill-pending" style="font-size:10px;padding:1px 6px;" title="다운타임 중: ${counts.downtime}건">다운타임 ${counts.downtime}</span>` : ''}
                            ${counts.ack > 0 ? `<span class="pill" style="font-size:10px;padding:1px 6px;background:var(--status-unknown-bg, #e0e7ff);color:var(--status-unknown, #4338ca);border:1px solid #c7d2fe;font-weight:600;" title="ACK 중: ${counts.ack}건">ACK ${counts.ack}</span>` : ''}
                        </div>
                </div>

                <div class="hostgroup-card" style="margin-bottom:20px;">
                    <div style="padding: 12px 16px; border-bottom: 1px solid var(--toss-border); display: flex; justify-content: space-between; align-items: center; background: var(--toss-card, #ffffff);">
                        <span style="font-size: 13px; font-weight: 700; color: var(--toss-text-main);">
                            소속 호스트 및 등록 서비스 전체 목록 (${hg.hosts ? hg.hosts.length : 0}대 호스트)
                        </span>
                    </div>
                    <div class="hostgroup-detail-hosts-wrap ${layoutColClass}" id="detailHostsGrid">
                        ${renderHostCardsForGroup(hosts.slice(offset, offset + hostgroupDetailPageSize), true)}
                    </div>
                    <div class="toss-card-body" id="hostgroupDetailPagination"></div>
                </div>
            `;
            renderPagination('hostgroupDetailPagination', hostgroupDetailPage, totalPages, page => {
                hostgroupDetailPage = page;
                renderHostgroupsList(hostgroupsCache);
            });
            return;
        }
    }

    // Preserve expanded service panels across refresh
    const openServicePanels = new Set();
    document.querySelectorAll('.host-services-expand').forEach(el => {
        if (el.style.display !== 'none') {
            openServicePanels.add(el.id);
        }
    });

    // layoutColClass reused
    const gridClass = `hostgroups-grid ${layoutColClass}`;

    // 개발판: Nagios 서버별로 묶는다. 장애 그룹이 있는 서버가 위, 기본으로 펼침.
    const buckets = new Map();
    groups.forEach((hg, idx) => {
        if (!buckets.has(hg.instance_id)) buckets.set(hg.instance_id, []);
        buckets.get(hg.instance_id).push([hg, idx]);
    });
    const bucketProblems = list => list.filter(([hg]) => !hg.counts?.stale && hg.counts?.has_problem).length;
    const ordered = [...buckets.entries()].sort((a, b) => {
        const sa = a[1][0][0].counts?.stale ? 1 : 0, sb = b[1][0][0].counts?.stale ? 1 : 0;
        return sa - sb || bucketProblems(b[1]) - bucketProblems(a[1]);
    });
    const hgf = AppState.filters.hostgroups;
    const narrowed = ordered.length === 1 || !!(hgf.search || hgf.hostgroup || hgf.host || hgf.service || hgf.problem_only || hgf.alarmFilter);
    AppState.hgServerOpen = AppState.hgServerOpen || {};

    let html = '';
    ordered.forEach(([instanceId, list]) => {
        const first = list[0][0];
        const probs = bucketProblems(list);
        const stale = !!first.counts?.stale;
        const remembered = AppState.hgServerOpen[instanceId];
        const open = remembered !== undefined ? remembered : (narrowed || probs > 0);
        const hostsTotal = list.reduce((n, [hg]) => n + Number(hg.counts?.hosts_total || 0), 0);
        const note = mnCustomerNote(first);
        html += `<details class="mn-hg-server ${stale ? 'is-stale' : ''}" data-instance="${escapeHtml(instanceId)}" ${open ? 'open' : ''}
            ontoggle="AppState.hgServerOpen[this.dataset.instance] = this.open">
            <summary class="mn-hg-server-head">
                <span class="mn-hg-caret" aria-hidden="true">▸</span>
                <span class="mn-hg-server-name">${serverChip(first, {withName: true})}</span>
                ${note ? `<span class="text-sub text-xs">${escapeHtml(note)}</span>` : ''}
                ${staleBadge(first)}
                <span class="mn-hg-server-stats">
                    <span>그룹 ${list.length.toLocaleString()}</span>
                    <span>호스트 ${hostsTotal.toLocaleString()}</span>
                    ${stale ? '' : probs ? `<span class="pill-dot pill-crit"><span class="status-dot"></span>장애 그룹 ${probs}</span>` : '<span class="pill-dot pill-ok"><span class="status-dot"></span>전체 정상</span>'}
                </span>
            </summary>
            <div class="${gridClass}">`;
    list.forEach(([hg, idx]) => {
        const counts = hg.counts || {};

        html += `
            <div class="hostgroup-card status-card ${counts.stale ? 'mn-stale-card' : ''}" data-status-accent="${counts.stale ? 'stale' : groupStatusAccent(counts)}" id="hg-card-${idx}">
                <div class="hostgroup-header hostgroup-overview-header">
                    <div class="hostgroup-header-top">
                        <label class="hostgroup-title-wrap hostgroup-select-label">
                            ${renderOverviewGroupCheckbox(hg.hostgroup_name)}
                            <span class="hostgroup-text-wrap">
                                <span class="hostgroup-name" title="${escapeHtml(hg.hostgroup_name)}">${escapeHtml(hg.hostgroup_name)}</span>
                                <span class="hostgroup-alias" title="${escapeHtml(hg.alias || '')}">${escapeHtml(hg.alias || '')} ${hg.notes ? `<span class="pill pill-pending" style="font-size:9.5px;padding:1px 5px;">${escapeHtml(hg.notes)}</span>` : ''}</span>
                            </span>
                        </label>
                    </div>
                    <div class="hostgroup-overview-actions">
                        ${renderGroupMembersButton(hg.hostgroup_key)}
                        <button type="button" class="btn btn-secondary btn-sm" data-group="${escapeHtml(hg.hostgroup_key)}"
                            onclick="openHostgroupDetail(this.dataset.group)">상태 보기</button>
                    </div>
                    <div class="hostgroup-badges">
                        <span class="pill-dot ${(counts.hosts_down > 0 || counts.hosts_unreachable > 0) ? 'pill-down' : 'pill-up'}" title="호스트: ${counts.hosts_up}/${counts.hosts_total} UP (Down: ${counts.hosts_down})">
                            <span class="status-dot"></span>호스트 ${counts.hosts_up ?? 0}/${counts.hosts_total ?? 0} UP
                        </span>
                        ${counts.services_critical > 0 ? `<span class="pill-dot pill-crit" title="서비스 Critical: ${counts.services_critical}건"><span class="status-dot"></span>서비스 CRIT ${counts.services_critical}</span>` : ''}
                        ${counts.services_warning > 0 ? `<span class="pill-dot pill-warn" title="서비스 Warning: ${counts.services_warning}건"><span class="status-dot"></span>서비스 WARN ${counts.services_warning}</span>` : ''}
                        ${counts.services_unknown > 0 ? `<span class="pill-dot pill-unknown"><span class="status-dot"></span>서비스 UNKNOWN ${counts.services_unknown}</span>` : ''}
                        ${counts.notif_off > 0 ? `<span class="pill pill-crit" style="font-size:10px;padding:1px 5px;" title="알람Off: ${counts.notif_off}건">알람 OFF ${counts.notif_off}</span>` : ''}
                        ${counts.downtime > 0 ? `<span class="pill pill-pending" style="font-size:10px;padding:1px 5px;" title="다운타임: ${counts.downtime}건">다운타임 ${counts.downtime}</span>` : ''}
                        ${counts.ack > 0 ? `<span class="pill" style="font-size:10px;padding:1px 5px;background:var(--status-unknown-bg, #e0e7ff);color:var(--status-unknown, #4338ca);border:1px solid #c7d2fe;font-weight:600;" title="ACK: ${counts.ack}건">ACK ${counts.ack}</span>` : ''}
                    </div>
                </div>

                <div class="hostgroup-hosts-list" style="display: flex; flex-direction: column; gap: 8px;">
                    ${renderHostCardsForGroup(hg.hosts, false, hg.hostgroup_key)}
                </div>
            </div>
        `;
    });
        html += '</div></details>';
    });

    target.innerHTML = html;

    // Restore expanded states seamlessly
    openServicePanels.forEach(id => {
        const el = document.getElementById(id);
        if (el) el.style.display = 'flex';
    });
}

let detailServicesExpanded = true;
function toggleAllDetailServices() {
    detailServicesExpanded = !detailServicesExpanded;
    document.querySelectorAll('#detailHostsGrid .host-services-expand').forEach(el => {
        el.style.display = detailServicesExpanded ? 'flex' : 'none';
    });
}
function formatHostgroupDuration({ duration_sec, duration_str }) {
    const seconds = Number(duration_sec);
    if (duration_sec == null || duration_sec === '' || !Number.isFinite(seconds) || seconds < 0) {
        return duration_str || '-';
    }
    const wholeSeconds = Math.floor(seconds);
    const days = Math.floor(wholeSeconds / 86400);
    const hours = Math.floor(wholeSeconds % 86400 / 3600);
    const minutes = Math.floor(wholeSeconds % 3600 / 60);
    return `${days}d ${hours}h ${minutes}m ${wholeSeconds % 60}s`;
}

function renderHostgroupCheckMeta(item) {
    const lastCheck = item.last_check_str === 'Never' ? '점검 기록 없음' : (item.last_check_str || '-');
    const attempt = item.current_attempt != null && item.max_attempts != null
        ? `${item.current_attempt}/${item.max_attempts}` : '-';

    return `<div class="service-sub-check-meta">
        <span>지속 시간 <strong>${escapeHtml(formatHostgroupDuration(item))}</strong></span>
        <span>점검 시도 <strong>${escapeHtml(attempt)}</strong></span>
        <span>마지막 점검 <strong>${escapeHtml(lastCheck)}</strong></span>
    </div>`;
}

function renderHostCardsForGroup(hosts, isDetail = false, hgName = '') {
    if (!hosts || hosts.length === 0) {
        return '<div class="text-muted p-3 text-xs">등록된 호스트가 없습니다.</div>';
    }

    let displayHosts = hosts;
    const totalHosts = hosts.length;

    // Overview mode: limit to max 4 hosts to keep vertical height uniform and allow many rows on screen
    if (!isDetail && totalHosts > 4) {
        const problemHosts = [];
        const normalHosts = [];
        for (const h of hosts) {
            const hasProblem = (h.state !== 'UP' && h.state !== 'PENDING') ||
                ((h.services_count?.critical || 0) > 0) ||
                ((h.services_count?.warning || 0) > 0);
            if (hasProblem) {
                problemHosts.push(h);
            } else {
                normalHosts.push(h);
            }
        }
        displayHosts = problemHosts.concat(normalHosts).slice(0, 4);
    }

    let cardsHtml = displayHosts.map(h => {
        const isUp = h.state === 'UP';
        const isDown = h.state === 'DOWN';
        const pillClass = isUp ? 'pill-up' : isDown ? 'pill-down' : 'pill-unreachable';
        const sCounts = h.services_count || {};
        const svcCount = h.services ? h.services.length : 0;
        registerHostServiceCount(h.target_key, svcCount);

        let svcNotifOffCount = 0;
        let svcDowntimeCount = 0;
        let svcAckCount = 0;
        if (h.services && Array.isArray(h.services)) {
            h.services.forEach(s => {
                if (s.notifications_enabled === 0 || s.notifications_enabled === '0') svcNotifOffCount++;
                if (parseInt(s.scheduled_downtime_depth, 10) > 0) svcDowntimeCount++;
                if (s.problem_has_been_acknowledged == 1 || s.problem_has_been_acknowledged === '1') svcAckCount++;
            });
        }

        return `
            <div class="host-item-card ${isStale(h) ? 'mn-stale-card' : ''} ${AppState.selectedTargets.has(mnTargetKey(h, 'host')) ? 'selected' : ''}" id="card-${escapeHtml(h.target_key)}"
                style="cursor: pointer;" onclick="mnRowToggle(event)">
                <div class="host-card-top">
                    <div class="host-info-wrap">
                        ${mnCheckbox(h, 'host')}
                        <div style="min-width: 0; flex: 1; overflow: hidden;">
                            <button type="button" class="host-name-txt config-name-link" title="${escapeHtml(h.host_name)} · 서비스 목록 보기" data-key="${escapeHtml(h.target_key)}" onclick="openHostConfigDrawer(this.dataset.key)">${escapeHtml(h.host_name)}</button>
                    
                            <div class="host-addr-txt font-mono">${escapeHtml(h.address || '-')}</div>
                        </div>
                    </div>
                    <div class="host-card-badges">
                        ${(h.notifications_enabled === 0 || h.notifications_enabled === '0') ? '<span class="pill pill-crit" style="font-size:10px;padding:1px 5px;" title="호스트 알람 비활성화">알람Off</span>' : (svcNotifOffCount > 0 ? `<span class="pill pill-crit" style="font-size:10px;padding:1px 5px;" title="소속 서비스 알람 비활성화: ${svcNotifOffCount}건">서비스알람Off ${svcNotifOffCount}</span>` : '')}
                        ${(parseInt(h.scheduled_downtime_depth, 10) > 0) ? '<span class="pill pill-pending" style="font-size:10px;padding:1px 5px;" title="다운타임 중">다운타임</span>' : (svcDowntimeCount > 0 ? `<span class="pill pill-pending" style="font-size:10px;padding:1px 5px;" title="소속 서비스 다운타임: ${svcDowntimeCount}건">다운타임 ${svcDowntimeCount}</span>` : '')}
                        ${(h.problem_has_been_acknowledged == 1 || h.problem_has_been_acknowledged === '1') ? '<span class="pill" style="font-size:10px;background:var(--status-unknown-bg, #e0e7ff);color:var(--status-unknown, #4338ca);border:1px solid #c7d2fe;font-weight:600;padding:1px 6px;" title="담당자가 장애를 확인(ACK)하고 조치 중입니다">확인됨(ACK)</span>' : (svcAckCount > 0 ? `<span class="pill" style="font-size:10px;background:var(--status-unknown-bg, #e0e7ff);color:var(--status-unknown, #4338ca);border:1px solid #c7d2fe;font-weight:600;padding:1px 6px;" title="소속 서비스 확인(ACK): ${svcAckCount}건">ACK ${svcAckCount}</span>` : '')}
                        ${(h.active_checks_enabled === 0 || h.active_checks_enabled === '0') ? '<span class="pill pill-secondary" style="font-size:10px;padding:1px 5px;" title="능동 점검 비활성화">점검Off</span>' : ''}
                        ${staleBadge(h)}<span class="pill-dot ${pillClass}" title="호스트 상태: ${h.state}"><span class="status-dot"></span>${h.state}</span>
                    </div>
                </div>
                ${renderHostgroupCheckMeta(h)}
                <div class="host-output-txt truncate font-mono" title="${escapeHtml(h.plugin_output || '-')}">${escapeHtml(h.plugin_output || '-')}</div>
                ${renderTargetMemoPreview(h)}

                <div class="host-service-summary">
                    <span class="pill-dot pill-ok" title="정상 서비스: ${sCounts.ok || 0}건"><span class="status-dot"></span>${sCounts.ok || 0} OK</span>
                    ${sCounts.warning > 0 ? `<span class="pill-dot pill-warn" title="경고 서비스: ${sCounts.warning}건"><span class="status-dot"></span>${sCounts.warning} WARN</span>` : ''}
                    ${sCounts.critical > 0 ? `<span class="pill-dot pill-crit" title="장애 서비스: ${sCounts.critical}건"><span class="status-dot"></span>${sCounts.critical} CRIT</span>` : ''}
                    ${sCounts.unknown > 0 ? `<span class="pill-dot pill-unknown" title="알 수 없음: ${sCounts.unknown}건"><span class="status-dot"></span>${sCounts.unknown} UNK</span>` : ''}
                </div>

                <div class="host-card-bottom" onclick="event.stopPropagation()" style="display:flex;align-items:center;justify-content:flex-end;flex-wrap:wrap;gap:4px;">
                    <div style="display:flex;gap:4px;align-items:center;flex-shrink:0;flex-wrap:wrap;">
                        <button class="btn btn-secondary btn-sm" style="padding: 2px 7px; font-size: 11px; font-weight: 500;" data-key="${escapeHtml(h.target_key)}" onclick="toggleHostAndAllServices(this.dataset.key)">
                            호스트+서비스 선택
                        </button>
                        <button class="btn btn-secondary btn-sm" style="padding: 2px 8px; font-size: 11px; font-weight: 600;" data-key="${escapeHtml(h.target_key)}" onclick="toggleHostServicesInline(this.dataset.key)">
                            서비스 ${svcCount}개 ▼
                        </button>
                    </div>
                </div>

                <div class="host-services-expand" id="host-svc-expand-${escapeHtml(h.target_key)}" style="${isDetail ? 'display: flex;' : 'display: none;'}" onclick="event.stopPropagation()">
                    ${renderHostServicesInline(h, isDetail)}
                </div>
            </div>
        `;
    }).join('');

    if (!isDetail && totalHosts > 4) {
        cardsHtml += `
            <div class="more-hosts-banner text-sub text-xs">
                외 ${totalHosts - 4}대
            </div>
        `;
    }

    return cardsHtml;
}

function rowToggleHostCard(event, key, hostName, notifEnabled) {
    const card = event.currentTarget;
    const cb = card.querySelector('input[type="checkbox"]');
    if (!cb) return;
    const newVal = !cb.checked;
    cb.checked = newVal;
    toggleTargetSelection(key, 'host', hostName, '', newVal, notifEnabled);
    highlightCard(cb);
}

function highlightCard(cb) {
    cb.closest('.host-item-card')?.classList.toggle('selected', cb.checked);
}

function toggleHostServicesInline(hostName) {
    const el = document.getElementById(`host-svc-expand-${hostName}`);
    if (el) {
        const computed = window.getComputedStyle(el).display;
        const isHidden = (computed === 'none' || el.style.display === 'none');
        el.style.setProperty('display', isHidden ? 'flex' : 'none', 'important');
    }
}

function rowToggleInlineService(event, sKey, hostName, serviceDesc, notifEnabled) {
    event.stopPropagation();
    const item = event.currentTarget;
    const cb = item.querySelector('input[type="checkbox"]');
    if (!cb) return;
    const newVal = !cb.checked;
    cb.checked = newVal;
    toggleTargetSelection(sKey, 'service', hostName, serviceDesc, newVal, notifEnabled);
    highlightInlineService(cb);
}

function highlightInlineService(cb) {
    const item = cb.closest('.service-sub-item');
    if (item) {
        if (cb.checked) {
            item.classList.add('selected');
        } else {
            item.classList.remove('selected');
        }
    }
}

/** hostKey: "instance_id::host_name" */
function toggleHostAndAllServices(hostKey) {
    const inputs = Array.from(document.querySelectorAll('#view-hostgroups input[data-target-key]'))
        .filter(input => input.dataset.hostKey === hostKey && ['host', 'service'].includes(input.dataset.selectType));
    const targets = inputs.map(targetFromCheckbox);
    const checked = !targets.every(target => AppState.selectedTargets.has(target.key));
    applyTargetSelectionBatch(targets, checked);
}

function renderHostServicesInline(host, isDetail = false) {
    if (!host.services || host.services.length === 0) {
        return '<div class="text-muted text-xs p-2">점검 중인 서비스가 없습니다.</div>';
    }

    return host.services.map(s => {
        let sPill = 'pill-ok';
        let badgeStyle = 'background:var(--toss-card-hover, #f8fafc);color:var(--toss-text-sub, #475569);border:1px solid var(--toss-border, #e2e8f0);';

        if (s.state === 'WARNING') {
            sPill = 'pill-warn';
            badgeStyle = 'background:var(--status-warn-bg, #fffbeb);color:var(--status-warn, #b45309);border:1px solid #fef3c7;';
        } else if (s.state === 'CRITICAL') {
            sPill = 'pill-crit';
            badgeStyle = 'background:var(--status-crit-bg, #fef2f2);color:var(--status-crit, #b91c1c);border:1px solid var(--status-crit-border, #fecaca);';
        } else if (s.state === 'UNKNOWN') {
            sPill = 'pill-unknown';
            badgeStyle = 'background:var(--status-unknown-bg, #f5f3ff);color:var(--status-unknown, #6d28d9);border:1px solid #ede9fe;';
        }

        const isProblem = (s.state !== 'OK');
        const outputText = s.plugin_output?.trim() || '-';

        return `
            <div class="service-sub-item ${isProblem ? 'has-problem' : ''} ${AppState.selectedTargets.has(mnTargetKey(s, 'service')) ? 'selected' : ''}"
                 style="cursor: pointer;" onclick="mnRowToggle(event)"
                 title="${escapeHtml(s.service_description)}: ${escapeHtml(outputText)}">
                <div class="service-sub-main">
                    <div style="display: flex; align-items: center; gap: 6px; min-width: 0; flex: 1;">
                        ${mnCheckbox(s, 'service')}
                        <span class="truncate font-semibold service-sub-name" title="${escapeHtml(s.service_description)}">${escapeHtml(s.service_description)}</span>
                        
                        ${s.is_flapping == 1 ? '<span class="pill pill-warn">플래핑 억제</span>' : ''}
                    </div>
                    <div style="display:flex;align-items:center;gap:4px;flex-shrink:0;">
                        ${(s.notifications_enabled === 0 || s.notifications_enabled === '0') ? '<span class="pill pill-crit" style="font-size:9.5px;padding:1px 5px;" title="서비스 알람 비활성화">알람Off</span>' : ''}
                        ${(parseInt(s.scheduled_downtime_depth, 10) > 0) ? '<span class="pill pill-pending" style="font-size:9.5px;padding:1px 5px;" title="서비스 다운타임 중">다운타임</span>' : ''}
                        ${(s.problem_has_been_acknowledged == 1 || s.problem_has_been_acknowledged === '1') ? '<span class="pill" style="font-size:9.5px;padding:1px 5px;background:var(--status-unknown-bg, #e0e7ff);color:var(--status-unknown, #4338ca);border:1px solid #c7d2fe;font-weight:600;" title="담당자가 장애를 확인(ACK)하고 조치 중입니다">확인됨(ACK)</span>' : ''}
                        ${(s.active_checks_enabled === 0 || s.active_checks_enabled === '0') ? '<span class="pill pill-secondary" style="font-size:9.5px;padding:1px 5px;" title="능동 점검 비활성화">점검Off</span>' : ''}
                        <span class="pill-dot ${sPill}"><span class="status-dot"></span>${s.state}</span>
                        
                    </div>
                </div>
                ${isDetail ? renderHostgroupCheckMeta(s) : ''}
                <div class="service-output-badge font-mono ${isDetail ? 'service-output-detail' : 'truncate'}" style="${badgeStyle}" title="${escapeHtml(outputText)}">${escapeHtml(outputText)}</div>
                ${renderTargetMemoPreview(s)}
            </div>
        `;
    }).join('');
}

function renderOverviewGroupCheckbox(name) {
    const key = `hostgroup:${name}`;
    return `<input type="checkbox" class="custom-checkbox" aria-label="${escapeHtml(name)} 그룹 선택"
        data-host="${escapeHtml(name)}" data-target-key="${escapeHtml(key)}"
        ${AppState.selectedTargets.has(key) ? 'checked' : ''}
        onchange="toggleTargetSelection(this.dataset.targetKey, 'hostgroup', this.dataset.host, '', this.checked, false, false)">`;
}

/** key: hostgroup_key ("instance_id::그룹명") */
function renderGroupMembersButton(key) {
    return `<button type="button" class="btn btn-secondary btn-sm" data-group="${escapeHtml(key)}"
        onclick="toggleHostgroupSelectAll(this.dataset.group)">소속 전체 선택</button>`;
}

function toggleHostgroupSelectAll(hgKey) {
    const hg = hostgroupsCache.find(g => g.hostgroup_key === hgKey);
    if (!hg?.hosts?.length) return;
    const targets = [];
    for (const host of hg.hosts) {
        targets.push({
            key: mnTargetKey(host, 'host'),
            instance_id: host.instance_id,
            instance_name: host.instance_name,
            type: 'host',
            host_name: host.host_name,
            service_description: '',
            notifications_enabled: host.notifications_enabled,
            active_checks_enabled: host.active_checks_enabled
        });
        for (const service of host.services || []) {
            targets.push({
                key: mnTargetKey(service, 'service'),
                instance_id: host.instance_id,
                instance_name: host.instance_name,
                type: 'service',
                host_name: host.host_name,
                service_description: service.service_description,
                notifications_enabled: service.notifications_enabled,
                active_checks_enabled: service.active_checks_enabled
            });
        }
    }

    applyTargetSelectionBatch(targets, !targets.every(target => AppState.selectedTargets.has(target.key)));
}

window.toggleHostAndAllServices = toggleHostAndAllServices;
