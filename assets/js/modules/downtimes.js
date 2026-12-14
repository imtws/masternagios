/* =========================================================================
 * DOWNTIMES & COMMENTS VIEW (Issue 10)
 * ========================================================================= */


/* =========================================================================
 * REQUIREMENT: DOWNTIMES & COMMENTS MANAGEMENT (다운타임 & 메모 관리)
 * ========================================================================= */

let dtCommentsCache = [];
let dtDowntimesCache = { host: [], service: [] };

function initDowntimesFilters() {
    if (!AppState.filters.downtimes) {
        AppState.filters.downtimes = {
            viewMode: 'all',
            commentType: 'all',
            commentHostgroup: '',
            commentHost: '',
            commentSearch: '',
            commentPage: 1,
            commentLimit: 20
        };
    }
}

async function loadDowntimesView(silent = false) {
    const container = document.getElementById('view-downtimes');
    if (!container || (silent && container.querySelector('tbody input:checked'))) return;
    initDowntimesFilters();
    const f = AppState.filters.downtimes;

    if (!silent && !container.querySelector('.filter-bar')) {
        // 값은 hostgroup_key ("instance_id::그룹명"): 수집 서버마다 같은 그룹명이 있을 수 있다
        const hgOptions = (AppState.cachedData.hostgroupsConfig || []).map(hg => {
            const hgKey = hg.hostgroup_key || '';
            const label = `${hg.hostgroup_name || ''}${hg.alias ? ` (${hg.alias})` : ''} · ${hg.instance_name || ''}`;
            return `<option value="${escapeHtml(hgKey)}" ${f.commentHostgroup === hgKey ? 'selected' : ''}>${escapeHtml(label)}</option>`;
        }).join('');

        container.innerHTML = `
            <div class="filter-bar" style="margin-bottom: 16px;">
                <div class="filter-group">
                    <div class="segmented-control" id="dtViewModeControl">
                        <button class="segment-btn ${f.viewMode === 'all' ? 'active' : ''}" onclick="setDtViewMode('all')">전체 모아보기</button>
                        <button class="segment-btn ${f.viewMode === 'downtimes' ? 'active' : ''}" onclick="setDtViewMode('downtimes')">다운타임만</button>
                        <button class="segment-btn ${f.viewMode === 'comments' ? 'active' : ''}" onclick="setDtViewMode('comments')">등록된 메모만</button>
                    </div>
                </div>
                <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                    ${instanceFilterControls('downtimes')}
                </div>
            </div>

            <!-- Card 1: Downtimes -->
            <div class="toss-card" id="dtDowntimesCard" style="display: ${f.viewMode === 'comments' ? 'none' : 'block'}; margin-bottom: 24px;">
                <div class="toss-card-header">
                    <div class="toss-card-title">
                        <svg class="svg-icon" viewBox="0 0 24 24" style="width:16px;height:16px;color:var(--toss-blue);"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
                        <span>등록된 다운타임</span>
                    </div>
                    <span id="dtDowntimesTotalCount" class="text-sub font-semibold" style="font-size: 13px;"></span>
                </div>
                <div class="toss-table-wrap">
                    <table class="toss-table">
                        <thead>
                            <tr>
                                <th style="width:40px;"><input type="checkbox" class="custom-checkbox" aria-label="표시된 다운타임 모두 선택" onchange="selectDowntimeRows(this)"></th>
                                <th style="width: 130px;">Nagios 서버</th>
                                <th style="width: 80px;">구분</th>
                                <th style="width: 200px;">대상</th>
                                <th style="width: 140px;">호스트그룹</th>
                                <th style="width: 135px;">시작 시간</th>
                                <th style="width: 140px;">종료 시간</th>
                                <th style="width: 110px;">작성자</th>
                                <th>사유</th>
                            </tr>
                        </thead>
                        <tbody id="dtDowntimesTableBody">
                            <tr><td colspan="9" class="text-center p-8 text-muted">다운타임 데이터 로딩 중...</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Card 2: Comments & Memos with Host/Hostgroup/Search Filtering -->
            <div class="toss-card" id="dtCommentsCard" style="display: ${f.viewMode === 'downtimes' ? 'none' : 'block'};">
                <div class="toss-card-header" style="flex-wrap: wrap; gap: 12px; align-items: center; justify-content: space-between;">
                    <div class="toss-card-title">
                        <svg class="svg-icon" viewBox="0 0 24 24" style="width:16px;height:16px;color:var(--toss-blue);"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path></svg>
                        <span>등록된 코멘트 및 장애 인지 메모</span>
                        <span id="dtCommentsTotalCount" class="text-sub font-semibold" style="font-size: 13px; margin-left: 8px;"></span>
                    </div>
                </div>

                <!-- Integrated Filter Bar for Comments -->
                <div style="background: var(--toss-card-hover, #f8fafc); padding: 12px 16px; border-bottom: 1px solid var(--toss-border, #e2e8f0); display: flex; flex-wrap: wrap; gap: 10px; align-items: center;">
                    <!-- Nagios 서버 (위쪽 필터와 같은 값) -->
                    <div style="display: flex; align-items: center; gap: 6px;">
                        <span class="text-sub" style="font-size: 12px; font-weight: 600;">Nagios 서버:</span>
                        ${instanceFilterControls('downtimes')}
                    </div>
                    <!-- Hostgroup Filter -->
                    <div style="display: flex; align-items: center; gap: 6px;">
                        <span class="text-sub" style="font-size: 12px; font-weight: 600;">호스트그룹:</span>
                        <select id="dtCommentHgFilter" class="modal-input" style="width: 200px; padding: 5px 8px; font-size: 12px; height: 32px;" onchange="setDtCommentHgFilter(this.value)">
                            <option value="">전체 호스트그룹</option>
                            ${hgOptions}
                        </select>
                    </div>

                    <!-- Host Filter -->
                    <div style="display: flex; align-items: center; gap: 6px;">
                        <span class="text-sub" style="font-size: 12px; font-weight: 600;">호스트:</span>
                        <input type="text" id="dtCommentHostFilter" class="modal-input" style="width: 150px; padding: 5px 8px; font-size: 12px; height: 32px;" placeholder="호스트명 필터..." value="${escapeHtml(f.commentHost)}" oninput="debounceDtCommentHost(this.value)">
                    </div>

                    <!-- Type Filter -->
                    <div class="segmented-control" id="dtCommentTypeControl">
                        <button class="segment-btn ${f.commentType === 'all' ? 'active' : ''}" onclick="setDtCommentTypeFilter('all')">전체</button>
                        <button class="segment-btn ${f.commentType === 'host' ? 'active' : ''}" onclick="setDtCommentTypeFilter('host')">호스트</button>
                        <button class="segment-btn ${f.commentType === 'service' ? 'active' : ''}" onclick="setDtCommentTypeFilter('service')">서비스</button>
                    </div>

                    <!-- Keyword Search -->
                    <div class="search-input-wrap" style="flex: 1; min-width: 180px;">
                        <span class="search-icon">
                            <svg class="svg-icon" style="width:13px; height:13px;" viewBox="0 0 24 24"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                        </span>
                        <input type="text" id="dtCommentSearchInput" class="search-input" style="height: 32px; font-size: 12px;" placeholder="메모 내용, 작성자, 서비스명 검색..."
                            value="${escapeHtml(f.commentSearch)}"
                            oninput="debounceDtCommentSearch(this.value)"
                            onkeydown="if(event.key==='Enter') applyDtCommentSearch()">
                    </div>

                    <button class="btn btn-secondary btn-sm" onclick="resetDtCommentFilters()" title="필터 초기화" style="height: 32px;">초기화</button>
                </div>

                <div class="toss-table-wrap">
                    <table class="toss-table">
                        <thead>
                            <tr>
                                <th style="width:40px;"><input type="checkbox" class="custom-checkbox" aria-label="표시된 항목 모두 선택" onchange="selectDowntimeRows(this)"></th>
                                <th style="width: 130px;">Nagios 서버</th>
                                <th style="width: 70px;">구분</th>
                                <th style="width: 200px;">대상</th>
                                <th style="width: 140px;">호스트그룹</th>
                                <th style="width: 140px;">등록 일시</th>
                                <th style="width: 120px;">작성자</th>
                                <th>메모 내용</th>
                            </tr>
                        </thead>
                        <tbody id="dtCommentsTableBody">
                            <tr><td colspan="8" class="text-center p-8 text-muted">코멘트 로딩 중...</td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="toss-card-body" id="dtCommentsPagination"></div>
            </div>
        `;
    }

    try {
        const res = await fetch('api.php?action=downtimes');
        const json = await res.json();
        if (!json.success) return;

        dtDowntimesCache = json.downtimes || { host: [], service: [] };
        const hCm = (json.comments?.host || []).map(c => ({ ...c, type: 'host' }));
        const sCm = (json.comments?.service || []).map(c => ({ ...c, type: 'service' }));
        dtCommentsCache = [...hCm, ...sCm].sort((a, b) => parseInt(b.entry_time || 0) - parseInt(a.entry_time || 0));

        renderDowntimesTable();
        renderDowntimeCommentsTable();
    } catch (e) {
        if (!silent) {
            container.innerHTML = `<div class="toss-card p-6 text-center text-red-600">다운타임/메모 조회 오류: ${escapeHtml(e.message)}</div>`;
        }
    }
}

function setDtViewMode(mode) {
    initDowntimesFilters();
    clearAllSelections();
    AppState.filters.downtimes.viewMode = mode;
    document.querySelectorAll('#dtViewModeControl .segment-btn').forEach((btn, i) => {
        const modes = ['all', 'downtimes', 'comments'];
        btn.classList.toggle('active', modes[i] === mode);
    });
    const dtCard = document.getElementById('dtDowntimesCard');
    const cmCard = document.getElementById('dtCommentsCard');
    if (dtCard) dtCard.style.display = mode === 'comments' ? 'none' : 'block';
    if (cmCard) cmCard.style.display = mode === 'downtimes' ? 'none' : 'block';
}

function setDtCommentHgFilter(hgName) {
    initDowntimesFilters();
    AppState.filters.downtimes.commentHostgroup = hgName;
    AppState.filters.downtimes.commentPage = 1;
    renderDowntimeCommentsTable();
}

let dtCommentHostTimeout = null;
function debounceDtCommentHost(val) {
    initDowntimesFilters();
    AppState.filters.downtimes.commentHost = val;
    clearTimeout(dtCommentHostTimeout);
    dtCommentHostTimeout = setTimeout(() => {
        AppState.filters.downtimes.commentPage = 1;
        renderDowntimeCommentsTable();
    }, 250);
}

function setDtCommentTypeFilter(type) {
    initDowntimesFilters();
    AppState.filters.downtimes.commentType = type;
    AppState.filters.downtimes.commentPage = 1;
    document.querySelectorAll('#dtCommentTypeControl .segment-btn').forEach((btn, i) => {
        const types = ['all', 'host', 'service'];
        btn.classList.toggle('active', types[i] === type);
    });
    renderDowntimeCommentsTable();
}

let dtCommentSearchTimeout = null;
function debounceDtCommentSearch(val) {
    initDowntimesFilters();
    AppState.filters.downtimes.commentSearch = val;
    clearTimeout(dtCommentSearchTimeout);
    dtCommentSearchTimeout = setTimeout(() => {
        AppState.filters.downtimes.commentPage = 1;
        renderDowntimeCommentsTable();
    }, 250);
}

function applyDtCommentSearch() {
    const input = document.getElementById('dtCommentSearchInput');
    initDowntimesFilters();
    AppState.filters.downtimes.commentSearch = (input ? input.value : '').trim();
    AppState.filters.downtimes.commentPage = 1;
    renderDowntimeCommentsTable();
}

function resetDtCommentFilters() {
    initDowntimesFilters();
    AppState.filters.downtimes.commentHostgroup = '';
    AppState.filters.downtimes.commentHost = '';
    AppState.filters.downtimes.commentSearch = '';
    AppState.filters.downtimes.commentType = 'all';
    AppState.filters.downtimes.commentPage = 1;

    const hgEl = document.getElementById('dtCommentHgFilter');
    if (hgEl) hgEl.value = '';
    const hEl = document.getElementById('dtCommentHostFilter');
    if (hEl) hEl.value = '';
    const sEl = document.getElementById('dtCommentSearchInput');
    if (sEl) sEl.value = '';
    document.querySelectorAll('#dtCommentTypeControl .segment-btn').forEach((btn, i) => {
        btn.classList.toggle('active', i === 0);
    });
    renderDowntimeCommentsTable();
}

function renderDowntimesTable() {
    resetDowntimeSelection('downtime');
    const tbody = document.getElementById('dtDowntimesTableBody');
    const totalEl = document.getElementById('dtDowntimesTotalCount');
    if (!tbody) return;

    const hDt = (dtDowntimesCache.host || []).filter(d => matchInstanceFilter('downtimes', d));
    const sDt = (dtDowntimesCache.service || []).filter(d => matchInstanceFilter('downtimes', d));
    const total = hDt.length + sDt.length;

    if (totalEl) totalEl.textContent = `(총 ${total}건)`;

    if (total === 0) {
        tbody.innerHTML = '<tr><td colspan="9" class="text-center p-8 text-muted">등록된 다운타임이 없습니다.<br><span class="text-xs">호스트 또는 서비스 목록에서 체크 후 하단 바의 "다운타임 예약"으로 등록할 수 있습니다.</span></td></tr>';
        return;
    }

    tbody.innerHTML = hDt.map(d => `
        <tr class="selectable-row ${mnRowClass(d)}" data-status-accent="${mnAccent(d, 'downtime')}" onclick="toggleDowntimeRow(event, this)">
            <td>${downtimeCheckbox('host', d.instance_id, d.downtime_id)}</td>
            <td>${instanceCell(d)}</td>
            <td><div class="status-cell-badges"><span class="pill pill-pending">호스트</span><span class="pill pill-downtime">다운타임</span></div></td>
            <td class="font-bold">${escapeHtml(d.host_name)}</td>
            <td style="max-width:150px;">${renderHostgroupLinks(d)}</td>
            <td class="font-mono text-xs">${formatUnixTime(d.start_time)}</td>
            <td class="font-mono text-xs">${formatUnixTime(d.end_time)}</td>
            <td>${escapeHtml(d.author)}</td>
            <td>${escapeHtml(d.comment)}</td>
        </tr>
    `).join('') +
    sDt.map(d => `
        <tr class="selectable-row ${mnRowClass(d)}" data-status-accent="${mnAccent(d, 'downtime')}" onclick="toggleDowntimeRow(event, this)">
            <td>${downtimeCheckbox('service', d.instance_id, d.downtime_id)}</td>
            <td>${instanceCell(d)}</td>
            <td><div class="status-cell-badges"><span class="pill pill-pending">서비스</span><span class="pill pill-downtime">다운타임</span></div></td>
            <td class="font-bold">${escapeHtml(d.host_name)} <span class="text-sub font-normal">/ ${escapeHtml(d.service_description)}</span></td>
            <td style="max-width:150px;">${renderHostgroupLinks(d)}</td>
            <td class="font-mono text-xs">${formatUnixTime(d.start_time)}</td>
            <td class="font-mono text-xs">${formatUnixTime(d.end_time)}</td>
            <td>${escapeHtml(d.author)}</td>
            <td>${escapeHtml(d.comment)}</td>
        </tr>
    `).join('');
}

function renderDowntimeCommentsTable() {
    resetDowntimeSelection('comment');
    const tbody = document.getElementById('dtCommentsTableBody');
    const totalEl = document.getElementById('dtCommentsTotalCount');
    if (!tbody) return;

    initDowntimesFilters();
    const f = AppState.filters.downtimes;


    const hostFilter = (f.commentHost || '').toLowerCase().trim();
    const searchFilter = (f.commentSearch || '').toLowerCase().trim();

    const filtered = dtCommentsCache.filter(item => {
        // 1. Type
        if (f.commentType !== 'all' && item.type !== f.commentType) return false;

        // 2. 수집 서버 · 고객사, 호스트그룹 (hostgroup_key)
        if (!matchInstanceFilter('downtimes', item)) return false;
        if (f.commentHostgroup && !(item.hostgroup_keys || []).includes(f.commentHostgroup)) return false;

        // 3. Host
        if (hostFilter && !(item.host_name || '').toLowerCase().includes(hostFilter)) return false;

        // 4. Keyword search (content, author, service, host)
        if (searchFilter) {
            const m = (item.comment_data || '').toLowerCase();
            const a = (item.author || '').toLowerCase();
            const s = (item.service_description || '').toLowerCase();
            const h = (item.host_name || '').toLowerCase();
            if (!m.includes(searchFilter) && !a.includes(searchFilter) && !s.includes(searchFilter) && !h.includes(searchFilter)) {
                return false;
            }
        }
        return true;
    });

    if (totalEl) totalEl.textContent = `(총 ${filtered.length.toLocaleString()}건)`;

    if (filtered.length === 0) {
        tbody.innerHTML = `<tr><td colspan="8" class="text-center p-8 text-muted">일치하는 코멘트 및 메모가 없습니다.</td></tr>`;
        const pag = document.getElementById('dtCommentsPagination');
        if (pag) pag.innerHTML = '';
        return;
    }

    const limit = f.commentLimit || 20;
    const totalPages = Math.ceil(filtered.length / limit) || 1;
    const page = f.commentPage = Math.min(f.commentPage || 1, totalPages);
    const pagedItems = filtered.slice((page - 1) * limit, page * limit);

    tbody.innerHTML = pagedItems.map(c => {
        const isHost = c.type === 'host';
        const targetHtml = `<span class="font-bold">${escapeHtml(c.host_name)}</span>
            ${isHost ? '' : `<div class="text-sub text-xs">${escapeHtml(c.service_description)}</div>`}`;

        const parsed = parseNagiosComment(c.comment_data);
        const isSysAuthor = (c.author || '').includes('Nagios Process') || parsed.isFlapping;
        const authorHtml = isSysAuthor
            ? `<span class="pill pill-secondary" style="font-size:10.5px;padding:1px 6px;">시스템 자동</span>`
            : `<span class="text-xs font-semibold">${escapeHtml(c.author || '-')}</span>`;

        let contentHtml = '';
        if (parsed.isFlapping) {
            contentHtml = `<div><div style="display:flex;align-items:center;gap:6px;margin-bottom:3px;"><span class="pill pill-warn" style="font-size:11px;font-weight:600;">상태 플래핑 알림 억제</span><span class="text-xs text-sub">${escapeHtml(parsed.brief.replace('상태 플래핑 알림 일시 억제', '').trim())}</span></div><div class="text-sub font-mono" style="font-size:11.5px;color:var(--toss-text-sub, #64748b);line-height:1.45;word-break:break-word;" title="${escapeHtml(parsed.text)}">${escapeHtml(parsed.text.trim())}</div></div>`;
        } else {
            contentHtml = `<div style="font-size:13px;line-height:1.5;color:var(--toss-text-main);word-break:break-word;white-space:pre-line;">${escapeHtml(c.comment_data ? c.comment_data.trim() : '')}</div>`;
        }

        return `
            <tr class="selectable-row ${mnRowClass(c)}" data-status-accent="${mnAccent(c, '')}" onclick="toggleDowntimeRow(event, this)">
                <td>${downtimeCheckbox(c.type, c.instance_id, c.comment_id)}</td>
                <td style="vertical-align:top;">${instanceCell(c)}</td>
                <td style="vertical-align:top;">
                    <span class="pill ${isHost ? 'pill-pending' : 'pill-secondary'}" style="font-size:11px;">
                        ${isHost ? '호스트' : '서비스'}
                    </span>
                </td>
                <td style="vertical-align:top;">${targetHtml}</td>
                <td style="vertical-align:top;max-width:150px;">${renderHostgroupLinks(c)}</td>
                <td class="font-mono text-xs text-sub" style="vertical-align:top;white-space:nowrap;">${formatUnixTime(c.entry_time)}</td>
                <td style="vertical-align:top;">${authorHtml}</td>
                <td style="vertical-align:top;">${contentHtml}</td>
            </tr>
        `;
    }).join('');

    renderPagination('dtCommentsPagination', page, totalPages, 'goToDowntimeCommentsPage');
}

function goToDowntimeCommentsPage(p) {
    initDowntimesFilters();
    AppState.filters.downtimes.commentPage = p;
    renderDowntimeCommentsTable();
}
window.goToDowntimeCommentsPage = goToDowntimeCommentsPage;

function toggleDowntimeRow(event, row) {
    if (event.target.closest('input, button, a, label')) return;
    if (window.getSelection()?.toString()) return;
    row.querySelector('input[type="checkbox"]').click();
}

/** 다운타임·메모 ID는 서버마다 따로 매겨지므로 instance_id와 함께 쓴다 (value = "instance_id|id"). */
function downtimeCheckbox(type, instanceId, id) {
    return `<input type="checkbox" class="custom-checkbox" aria-label="항목 #${Number(id)} 선택"
        data-type="${escapeHtml(type)}" value="${escapeHtml(instanceId)}|${Number(id)}" onchange="highlightRow(this); updateDowntimeSelection(this.closest('table'))">`;
}

function downtimeTable(kind) {
    return document.getElementById(kind === 'downtime' ? 'dtDowntimesTableBody' : 'dtCommentsTableBody')?.closest('table');
}

function resetDowntimeSelection(kind) {
    const table = downtimeTable(kind);
    if (!table) return;
    const header = table.querySelector('thead input');
    if (header) header.checked = header.indeterminate = false;
    table.querySelectorAll('tbody input:checked').forEach(input => { input.checked = false; });
    updateFloatingActionBar();
}

function updateDowntimeSelection(table) {
    const rows = table.querySelectorAll('tbody input');
    const count = table.querySelectorAll('tbody input:checked').length;
    const header = table.querySelector('thead input');
    header.checked = count > 0 && count === rows.length;
    header.indeterminate = count > 0 && count < rows.length;
    updateFloatingActionBar();
}

function selectDowntimeRows(header) {
    const table = header.closest('table');
    table.querySelectorAll('tbody input').forEach(input => {
        input.checked = header.checked;
        highlightRow(input);
    });
    updateDowntimeSelection(table);
}

function getDowntimeSelection(kind) {
    return new Set(Array.from(downtimeTable(kind)?.querySelectorAll('tbody input:checked') || [],
        input => `${input.dataset.type}:${input.value}`));
}

function removeSelectedDowntimeRows(kind) {
    const rows = kind === 'downtime'
        ? [...dtDowntimesCache.host.map(row => ({ ...row, type: 'host' })), ...dtDowntimesCache.service.map(row => ({ ...row, type: 'service' }))]
        : dtCommentsCache;
    const ids = getDowntimeSelection(kind);
    openDowntimeRemoval(kind, rows.filter(row => ids.has(`${row.type}:${row.instance_id}|${row[`${kind}_id`]}`)));
}

function hasSelectedTargetDowntime() {
    const targets = AppState.selectedTargets;
    if (!targets.size) return false;
    return (dtDowntimesCache.host || []).some(row => targets.has(`host:${row.host_target_key}`))
        || (dtDowntimesCache.service || []).some(row => targets.has(`service:${row.host_target_key}::${row.service_description}`));
}

function selectedTargetDowntimes(targets = AppState.selectedTargets) {
    return ['host', 'service'].flatMap(type => (dtDowntimesCache[type] || [])
        .filter(row => targets.has(type === 'host' ? `host:${row.host_target_key}` : `service:${row.host_target_key}::${row.service_description}`))
        .map(row => ({ ...row, type })));
}

async function loadServiceDowntimes() {
    try {
        const response = await fetch('api.php?action=downtimes');
        const result = await response.json();
        if (result.success) dtDowntimesCache = result.downtimes || { host: [], service: [] };
    } catch (e) {
        // The services list can still be used if schedule data is unavailable.
    }
    if (['services', 'hostgroups'].includes(AppState.currentTab)) updateFloatingActionBar();
}

async function cancelSelectedSchedules() {
    const tab = AppState.currentTab;
    const targets = new Map(AppState.selectedTargets);
    await loadServiceDowntimes();
    if (AppState.currentTab !== tab) return;
    const rows = selectedTargetDowntimes(targets);
    if (rows.length) openDowntimeRemoval('downtime', rows);
    else showToast('해제할 다운타임이 없습니다', '선택한 대상의 다운타임 목록을 새로고침했습니다.', 'info');
}

function openDowntimeRemoval(kind, rows) {
    if (!rows.length) return;
    const downtime = kind === 'downtime';
    const label = downtime ? '다운타임 해제' : '메모 삭제';
    const idField = `${kind}_id`;
    const name = row => `[${row.instance_name || ''}] ${row.host_name}${row.service_description ? ' / ' + row.service_description : ''} · #${row[idField]}${downtime ? ' · ' + formatUnixTime(row.end_time) + ' 종료' : ''}`;
    let pending = rows;
    const refresh = () => {
        if (AppState.currentTab === 'downtimes') loadDowntimesView();
        else if (['services', 'hostgroups'].includes(AppState.currentTab)) loadCurrentTabData();
    };
    openRemovalDialog(`${rows.length}건 ${label}할까요?`,
        downtime ? '해제 후 다른 다운타임이 없으면 장애 알림이 다시 발송될 수 있습니다.' : '선택한 메모를 삭제합니다.',
        rows.map(name), label, async () => {
            const failed = [];
            let completed = 0;
            for (const row of pending) {
                try {
                    await postRemoval(`delete_${kind}`, { instance_id: row.instance_id, type: row.type, [idField]: Number(row[idField]) });
                    completed++;
                } catch (e) {
                    failed.push({ row, message: `${name(row)}: ${e.message}` });
                }
            }
            pending = failed.map(item => item.row);
            if (failed.length) {
                if (completed) refresh();
                return { error: `요청 접수 ${completed}건, 실패 ${failed.length}건. 다시 누르면 실패한 항목만 재시도합니다.\n${failed.map(item => item.message).join('\n')}` };
            }
            return { message: `${completed}건의 요청을 원격 Nagios에 전달했습니다. 잠시 뒤 화면에 반영됩니다.` };
        }, refresh);
}
