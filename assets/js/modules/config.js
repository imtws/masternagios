/* =========================================================================
 * CONFIGURATION MANAGEMENT (Issue 1, 2, 3, 6, 7 + Global & Audit)
 * ========================================================================= */

let configTab = 'hostgroups';

function openConfigModal(html) {
    const modal = document.getElementById('configModal') || document.getElementById('confirmModal');
    modal.innerHTML = html;
    modal.style.setProperty('display', 'flex', 'important');
    modal.classList.add('show');
    return modal;
}


/* =========================================================================
 * TIMEPERIODS CONFIG VIEW & EDITOR
 * ========================================================================= */

let timeperiodsCache = [];

async function loadTimeperiodsConfigView() {
    const content = document.getElementById('configSubTabContent');
    content.innerHTML = '<div class="toss-card p-6 text-center text-muted">Timeperiod 설정 로딩 중...</div>';

    try {
        const res = await fetch('api.php?action=get_timeperiods');
        const json = await res.json();
        if (!json.success) {
            content.innerHTML = `<div class="toss-card p-6 text-center text-red-600">오류: ${json.error || '로딩 실패'}</div>`;
            return;
        }

        timeperiodsCache = json.timeperiods || [];
        renderTimeperiodsTable(timeperiodsCache);
    } catch (e) {
        content.innerHTML = `<div class="toss-card p-6 text-center text-red-600">오류 발생: ${e.message}</div>`;
    }
}

function renderTimeperiodsTable(list) {
    const content = document.getElementById('configSubTabContent');

    content.innerHTML = `
        <div class="toss-card">
            <div class="toss-card-header">
                <div class="toss-card-title">
                    <span>점검 및 알림 시간대(Timeperiods) 관리 (총 ${list.length}개)</span>
                </div>
                <button class="btn btn-primary btn-sm" onclick="openTimeperiodModal()">
                    + 새 Timeperiod 추가
                </button>
            </div>
            <div class="toss-table-wrap">
                <table class="toss-table">
                    <thead>
                        <tr>
                            <th style="width: 200px;">이름 (timeperiod_name)</th>
                            <th style="width: 240px;">설명 / 별칭 (alias)</th>
                            <th>요일별 정의 시간</th>
                            <th style="width: 130px;">관리</th>
                        </tr>
                    </thead>
                    <tbody>
                        ${list.length === 0 ? '<tr><td colspan="4" class="text-center p-8 text-muted">등록된 Timeperiod가 없습니다.</td></tr>' :
                            list.map(tp => {
                                const days = tp.days || {};
                                const dayEntries = Object.entries(days);
                                const allDays = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];
                                const weekdays = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday'];

                                const isAll24 = dayEntries.length === 7 && dayEntries.every(([_, v]) => v === '00:00-24:00');
                                const isAllSameTime = dayEntries.length === 7 && days['monday'] && allDays.every(d => days[d] === days['monday']);
                                const isWeekdaysSame = weekdays.every(d => days[d] && days[d] === days['monday']) && !days['saturday'] && !days['sunday'];
                                const isWeekdaysSatSame = weekdays.every(d => days[d] && days[d] === days['monday']) && days['saturday'] === days['monday'] && !days['sunday'];

                                let daySummary = '';
                                if (isAll24) {
                                    daySummary = '<span class="pill pill-ok" style="font-size:11.5px;">24시간 365일 (24x7)</span>';
                                } else if (isAllSameTime) {
                                    daySummary = `<span class="pill pill-pending" style="font-size:11.5px;">매일(월~일) ${escapeHtml(days['monday'])}</span>`;
                                } else if (isWeekdaysSame && days['monday']) {
                                    daySummary = `<span class="pill pill-pending" style="font-size:11.5px;">평일(월~금) ${escapeHtml(days['monday'])}</span>`;
                                } else if (isWeekdaysSatSame && days['monday']) {
                                    daySummary = `<span class="pill pill-pending" style="font-size:11.5px;">월~토 ${escapeHtml(days['monday'])}</span>`;
                                } else if (dayEntries.length > 0) {
                                    const dayShortMap = { sunday:'일', monday:'월', tuesday:'화', wednesday:'수', thursday:'목', friday:'금', saturday:'토' };
                                    daySummary = `<div style="display:flex;gap:4px;flex-wrap:wrap;align-items:center;">` +
                                        dayEntries.map(([d, t]) => {
                                            const label = dayShortMap[d.toLowerCase()] || d.slice(0, 3);
                                            return `<span class="pill pill-secondary" style="font-size:11px;padding:2px 7px;">${label}: ${escapeHtml(t)}</span>`;
                                        }).join('') +
                                        `</div>`;
                                } else {
                                    daySummary = '<span class="pill pill-secondary" style="font-size:11px;color:var(--toss-text-muted, #94a3b8);">설정된 요일 없음</span>';
                                }

                                const isBuiltin = ['24x7', 'workhours', 'none'].includes(tp.timeperiod_name);

                                return `
                                    <tr>
                                        <td class="font-bold text-blue-600">${escapeHtml(tp.timeperiod_name)}</td>
                                        <td>${escapeHtml(tp.alias || '-')}</td>
                                        <td>${daySummary || '<span class="text-muted text-xs">설정된 요일 없음</span>'}</td>
                                        <td>
                                            <div style="display: flex; gap: 4px;">
                                                <button class="btn btn-secondary btn-sm" onclick="editTimeperiod('${escapeHtml(tp.timeperiod_name)}')">설정 편집</button>
                                                ${isBuiltin ? '' : `<button class="btn btn-danger btn-sm" onclick="deleteTimeperiod('${escapeHtml(tp.timeperiod_name)}')">삭제</button>`}
                                            </div>
                                        </td>
                                    </tr>
                                `;
                            }).join('')
                        }
                    </tbody>
                </table>
            </div>
        </div>
    `;
}

function openTimeperiodModal(editTp = null) {
    const isEdit = !!editTp;
    const title = isEdit ? 'Timeperiod 수정' : '새 Timeperiod 추가';
    const name = editTp ? editTp.timeperiod_name : '';
    const alias = editTp ? (editTp.alias || '') : '';
    const days = editTp ? (editTp.days || {}) : {
        monday: '09:00-18:00',
        tuesday: '09:00-18:00',
        wednesday: '09:00-18:00',
        thursday: '09:00-18:00',
        friday: '09:00-18:00',
        saturday: '',
        sunday: ''
    };

    const dayLabels = {
        monday: '월요일 (Monday)',
        tuesday: '화요일 (Tuesday)',
        wednesday: '수요일 (Wednesday)',
        thursday: '목요일 (Thursday)',
        friday: '금요일 (Friday)',
        saturday: '토요일 (Saturday)',
        sunday: '일요일 (Sunday)'
    };

    const html = `
        <div class="modal-card" style="max-width: 600px;">
            <div class="modal-title">${title}</div>
            <div class="modal-desc">호스트 및 서비스의 점검 주기 또는 알람 발송 시간대로 사용되는 Timeperiod 정의입니다.</div>

            <form id="timeperiodForm" onsubmit="submitTimeperiodForm(event, ${isEdit})">
                <div class="modal-form-group">
                    <label class="modal-form-label">Timeperiod 이름 *</label>
                    <input type="text" id="tpNameInput" class="modal-input" required value="${escapeHtml(name)}" ${isEdit ? 'readonly style="background:var(--toss-bg, #f1f5f9);"' : ''} placeholder="예: workhours_custom">
                </div>
                <div class="modal-form-group">
                    <label class="modal-form-label">설명 / 별칭 (alias)</label>
                    <input type="text" id="tpAliasInput" class="modal-input" value="${escapeHtml(alias)}" placeholder="예: 평일 업무시간 점검대">
                </div>

                <div class="modal-form-group">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                        <label class="modal-form-label" style="margin:0;">요일별 시간대 설정 (HH:MM-HH:MM)</label>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="apply24x7Preset()">24시간 전체 적용</button>
                    </div>
                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:8px;">
                        ${Object.entries(dayLabels).map(([key, label]) => `
                            <div>
                                <label style="font-size:11.5px;color:var(--toss-text-sub);display:block;margin-bottom:2px;">${label}</label>
                                <input type="text" id="tpDay_${key}" class="modal-input font-mono" style="padding:4px 8px;font-size:12px;" value="${escapeHtml(days[key] || '')}" placeholder="예: 09:00-18:00 (비워두면 제외)">
                            </div>
                        `).join('')}
                    </div>
                </div>

                <div class="modal-actions">
                    <button type="button" class="btn btn-secondary" onclick="closeModal()">취소</button>
                    <button type="submit" id="tpSubmitBtn" class="btn btn-primary">저장 및 반영</button>
                </div>
            </form>
        </div>
    `;

    openConfigModal(html);
}

function apply24x7Preset() {
    const days = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
    days.forEach(d => {
        const inp = document.getElementById(`tpDay_${d}`);
        if (inp) inp.value = '00:00-24:00';
    });
}

function editTimeperiod(name) {
    const tp = timeperiodsCache.find(t => t.timeperiod_name === name);
    if (tp) openTimeperiodModal(tp);
}

async function submitTimeperiodForm(e, isEdit) {
    e.preventDefault();
    const btn = document.getElementById('tpSubmitBtn');
    btn.disabled = true;
    btn.textContent = '검증 및 반영 중...';

    const dayKeys = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
    const days = {};
    dayKeys.forEach(k => {
        const v = document.getElementById(`tpDay_${k}`)?.value.trim();
        if (v) days[k] = v;
    });

    const data = {
        timeperiod_name: document.getElementById('tpNameInput').value.trim(),
        alias: document.getElementById('tpAliasInput').value.trim(),
        days: days,
        is_edit: isEdit
    };

    try {
        const res = await fetch('api.php?action=save_timeperiod', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(data)
        });
        const json = await res.json();
        closeModal();
        if (json.success) {
            showToast(json.message, 'success');
            loadTimeperiodsConfigView();
        } else {
            showToast(json.message || '저장 실패', 'error');
        }
    } catch (err) {
        btn.disabled = false;
        btn.textContent = '저장 및 반영';
        showToast('저장 중 오류: ' + err.message, 'error');
    }
}

async function deleteTimeperiod(name) {
    if (!confirm(`Timeperiod '${name}'을(를) 정말 삭제하시겠습니까?\n주의: 다른 호스트나 서비스에서 참조 중인 경우 삭제 후 오류가 발생할 수 있습니다.`)) {
        return;
    }

    try {
        const res = await fetch('api.php?action=delete_timeperiod', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ timeperiod_name: name })
        });
        const json = await res.json();
        if (json.success) {
            showToast(json.message, 'success');
            loadTimeperiodsConfigView();
        } else {
            showToast(json.message || '삭제 실패', 'error');
        }
    } catch (e) {
        showToast('삭제 중 오류: ' + e.message, 'error');
    }
}

async function loadConfigView() {
    const container = document.getElementById('view-config');

    container.innerHTML = `
        <div class="filter-bar">
            <div class="segmented-control">
                <button class="segment-btn ${configTab === 'hostgroups' ? 'active' : ''}" onclick="switchConfigSubTab('hostgroups')">
                    호스트그룹 관리
                </button>
                <button class="segment-btn ${configTab === 'hosts' ? 'active' : ''}" onclick="switchConfigSubTab('hosts')">
                    새 호스트 등록
                </button>
                <button class="segment-btn ${configTab === 'commands' ? 'active' : ''}" onclick="switchConfigSubTab('commands')">
                    커맨드 관리
                </button>
                <button class="segment-btn ${configTab === 'timeperiods' ? 'active' : ''}" onclick="switchConfigSubTab('timeperiods')">
                    점검 시간대(Timeperiods)
                </button>
                <button class="segment-btn ${configTab === 'settings' ? 'active' : ''}" onclick="switchConfigSubTab('settings')">
                    전역 설정
                </button>
                <button class="segment-btn ${configTab === 'global' ? 'active' : ''}" onclick="switchConfigSubTab('global')">
                    전체 알람 & 프로세스 제어
                </button>
                <button class="segment-btn ${configTab === 'audit' ? 'active' : ''}" onclick="switchConfigSubTab('audit')">
                    감사 로그 & 작업 원복
                </button>
                <button class="segment-btn ${configTab === 'verify' ? 'active' : ''}" onclick="switchConfigSubTab('verify')">
                    사전 검증 & 리로드
                </button>
            </div>
        </div>

        <div id="configSubTabContent"></div>
    `;

    renderConfigSubTab();
}

function switchConfigSubTab(tab) {
    clearAllSelections();
    configTab = tab;
    loadConfigView();
}

async function renderConfigSubTab() {
    const content = document.getElementById('configSubTabContent');
    if (!content) return;

    if (configTab === 'hostgroups') {
        content.innerHTML = '<div class="toss-card p-6 text-center text-muted">호스트그룹 설정 로딩 중...</div>';
        try {
            const res = await fetch('api.php?action=get_hostgroups_config');
            const json = await res.json();
            if (!json.success) return;
            AppState.cachedData.hostgroupsConfig = json.hostgroups;
            renderHostgroupConfigTable(json.hostgroups);
        } catch (e) {
            content.innerHTML = `<div class="toss-card p-6 text-center text-red-600">오류: ${e.message}</div>`;
        }
    } else if (configTab === 'hosts') {
        try {
            await refreshNagiosPaths();
        } catch (error) {
            if (configTab === 'hosts') showToast(error.message, 'error');
        }
        if (configTab === 'hosts' && content.isConnected) renderAddHostForm();
    } else if (configTab === 'commands') {
        loadCommandsConfigView();
    } else if (configTab === 'timeperiods') {
        loadTimeperiodsConfigView();
    } else if (configTab === 'settings') {
        renderGlobalSettingsPanel();
    } else if (configTab === 'global') {
        renderGlobalControlsPanel();
    } else if (configTab === 'audit') {
        renderAuditLogsPanel();
    } else if (configTab === 'verify') {
        renderVerifyReloadPanel();
    }
}

/* --- Hostgroup Config Table & Interactive Editor (Issue 7) --- */

let hostgroupsConfigSearch = '';

function renderHostgroupConfigTable(groups) {
    const content = document.getElementById('configSubTabContent');
    const filtered = (groups || []).filter(g => {
        if (!hostgroupsConfigSearch) return true;
        const q = hostgroupsConfigSearch.trim().toLowerCase();
        return (g.hostgroup_name && g.hostgroup_name.toLowerCase().includes(q)) ||
               (g.alias && g.alias.toLowerCase().includes(q)) ||
               (g.notes && g.notes.toLowerCase().includes(q));
    });

    content.innerHTML = `
        <div class="filter-bar config-list-toolbar">
            <div style="display: flex; gap: 8px; align-items: center;">
                <span class="text-sub font-semibold" style="font-size: 13px;">
                    총 ${groups.length}개 그룹 ${hostgroupsConfigSearch ? `(검색 결과: ${filtered.length}개)` : ''}
                </span>
                <button class="btn btn-primary btn-sm" onclick="openHostgroupModal()">
                    + 새 호스트그룹 추가
                </button>
            </div>
            <form class="config-toolbar-search" role="search" aria-label="호스트그룹 설정 검색"
                onsubmit="event.preventDefault(); filterHostgroupConfigTable(this.querySelector('input').value)">
                <div class="search-input-wrap">
                <span class="search-icon">
                    <svg class="svg-icon" style="width:13px; height:13px;" viewBox="0 0 24 24"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                </span>
                <input type="text" id="hgConfigSearchInput" class="search-input" placeholder="호스트그룹명, 별칭, 메모 검색..."
                    value="${escapeHtml(hostgroupsConfigSearch)}"
                    aria-label="호스트그룹명, 별칭, 메모 검색">
                </div>
                <button type="submit" class="btn btn-primary btn-sm">검색</button>
            </form>
        </div>

        <div class="toss-card">
            <div class="toss-card-header">
                <div class="toss-card-title">
                    <span>호스트그룹 설정 목록</span>
                </div>
            </div>
            <div class="toss-table-wrap">
                <table class="toss-table">
                    <thead>
                        <tr style="font-size: 13.5px;">
                            <th style="width:40px;"><input type="checkbox" class="custom-checkbox" data-select-all="hostgroup" aria-label="표시된 호스트그룹 모두 선택" onchange="selectAllVisibleInView('hostgroup')"></th>
                            <th style="width: 220px; font-size: 13.5px;">호스트그룹 이름</th>
                            <th style="width: 240px; font-size: 13.5px;">별칭 (Alias)</th>
                            <th style="width: 130px; font-size: 13.5px;">소속 호스트 수</th>
                            <th style="font-size: 13.5px;">메모</th>
                        </tr>
                    </thead>
                    <tbody>
                        ${filtered.length === 0 ? '<tr><td colspan="5" class="text-center p-8 text-muted" style="font-size: 14px;">일치하는 호스트그룹이 없습니다.</td></tr>' :
                            filtered.map(g => `
                                <tr class="selectable-row" style="font-size:14px;cursor:pointer;"
                                    onclick="if (!event.target.closest('button,input,label,a')) this.querySelector('input').click()">
                                    <td><input type="checkbox" class="custom-checkbox" data-select-type="hostgroup"
                                        data-target-key="hostgroup:${escapeHtml(g.hostgroup_name)}" data-host="${escapeHtml(g.hostgroup_name)}"
                                        aria-label="${escapeHtml(g.hostgroup_name)} 선택"
                                        onchange="toggleTargetSelection(this.dataset.targetKey, 'hostgroup', this.dataset.host, '', this.checked, false, false); highlightRow(this)"></td>
                                    <td><button type="button" class="config-name-link font-bold" data-name="${escapeHtml(g.hostgroup_name)}" onclick="editHostgroup(this.dataset.name)">${escapeHtml(g.hostgroup_name)}</button></td>
                                    <td style="font-size: 14px; font-weight: 500;">${escapeHtml(g.alias || '')}</td>
                                    <td><span class="pill pill-pending" style="font-size: 12.5px; padding: 2px 8px;">${(g.members_list || []).length}대</span></td>
                                    <td class="text-sub" style="font-size: 13.5px;">${escapeHtml(g.notes || '-')}</td>
                                </tr>
                            `).join('')
                        }
                    </tbody>
                </table>
            </div>
        </div>
    `;
}

function filterHostgroupConfigTable(q) {
    if (q === hostgroupsConfigSearch) return;
    const cursor = document.getElementById('hgConfigSearchInput').selectionStart;
    clearAllSelections();
    hostgroupsConfigSearch = q;
    renderHostgroupConfigTable(AppState.cachedData.hostgroupsConfig || []);
    const search = document.getElementById('hgConfigSearchInput');
    search.focus();
    search.setSelectionRange(cursor, cursor);
}

async function openHostgroupTimeperiodModal(hgName) {
    const groups = AppState.cachedData.hostgroupsConfig || [];
    const g = groups.find(item => item.hostgroup_name === hgName);
    const members = g ? (g.members_list || []) : [];

    // Ensure timeperiods are loaded
    if (!timeperiodsCache || timeperiodsCache.length === 0) {
        try {
            const res = await fetch('api.php?action=get_timeperiods');
            const json = await res.json();
            if (json.success) timeperiodsCache = json.timeperiods || [];
        } catch (e) {}
    }

    const tpOptions = timeperiodsCache.map(tp => `<option value="${escapeHtml(tp.timeperiod_name)}">${escapeHtml(tp.timeperiod_name)} (${escapeHtml(tp.alias || '')})</option>`).join('');

    const html = `
        <div class="modal-card" style="max-width: 540px;">
            <div class="modal-title">호스트그룹 Timeperiod 일괄 적용</div>
            <div class="modal-desc">
                호스트그룹 <strong>${escapeHtml(hgName)}</strong> 소속 <strong>${members.length}대</strong>의 호스트 및 서비스에 점검 주기 및 알람 발송 시간대를 일괄 반영합니다.
            </div>

            <form id="hgTimeperiodForm" onsubmit="submitHostgroupTimeperiodForm(event, '${escapeHtml(hgName)}')">
                <div class="modal-form-group">
                    <label class="modal-form-label">점검 시간대 (check_period) *</label>
                    <select id="hgCheckPeriodSelect" class="modal-input" required>
                        <option value="">점검 시간대 선택</option>
                        ${tpOptions}
                    </select>
                    <div style="font-size:11.5px;color:var(--toss-text-sub);margin-top:4px;">
                        호스트가 능동적으로 상태 점검을 수행하는 시간대입니다. (기본: 24x7)
                    </div>
                </div>

                <div class="modal-form-group">
                    <label class="modal-form-label">알람 발송 시간대 (notification_period) *</label>
                    <select id="hgNotifPeriodSelect" class="modal-input" required>
                        <option value="">알람 발송 시간대 선택</option>
                        ${tpOptions}
                    </select>
                    <div style="font-size:11.5px;color:var(--toss-text-sub);margin-top:4px;">
                        장애 발생 시 담당자에게 알람(SMS/메일 등)을 발송하는 허용 시간대입니다.
                    </div>
                </div>

                <div class="modal-form-group">
                    <label style="display:flex;align-items:center;gap:8px;font-size:13px;font-weight:600;cursor:pointer;">
                        <input type="checkbox" id="hgApplyServicesCb" class="custom-checkbox" checked>
                        <span>소속 호스트의 모든 하위 서비스에도 동일하게 일괄 적용</span>
                    </label>
                </div>

                <div class="modal-actions">
                    <button type="button" class="btn btn-secondary" onclick="closeModal()">취소</button>
                    <button type="submit" id="hgTpSubmitBtn" class="btn btn-primary">일괄 적용 및 리로드</button>
                </div>
            </form>
        </div>
    `;

    openConfigModal(html);
}

async function submitHostgroupTimeperiodForm(e, hgName) {
    e.preventDefault();
    const btn = document.getElementById('hgTpSubmitBtn');
    btn.disabled = true;
    btn.textContent = '적용 및 검증 중...';

    const checkPeriod = document.getElementById('hgCheckPeriodSelect').value;
    const notifPeriod = document.getElementById('hgNotifPeriodSelect').value;
    const applyServices = document.getElementById('hgApplyServicesCb').checked;

    try {
        const res = await fetch('api.php?action=apply_hostgroup_timeperiod', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                hostgroup_name: hgName,
                check_period: checkPeriod,
                notification_period: notifPeriod,
                apply_services: applyServices
            })
        });
        const json = await res.json();
        closeModal();

        if (json.success) {
            showToast(json.message, 'success');
        } else {
            showToast(json.message || 'Timeperiod 적용 실패', 'error');
        }
    } catch (err) {
        btn.disabled = false;
        btn.textContent = '일괄 적용 및 리로드';
        showToast('오류 발생: ' + err.message, 'error');
    }
}

// Global active host tags in modal
let currentModalHostMembers = [];

async function openHostgroupModal(editGroup = null) {
    if (!timeperiodsCache || timeperiodsCache.length === 0) {
        try {
            const res = await fetch('api.php?action=get_timeperiods');
            const json = await res.json();
            if (json.success && json.timeperiods) {
                timeperiodsCache = json.timeperiods;
            }
        } catch (e) {}
    }

    const isEdit = !!editGroup;
    const title = isEdit ? '호스트그룹 편집' : '새 호스트그룹 추가';
    const name = editGroup ? editGroup.hostgroup_name : '';
    const alias = editGroup ? editGroup.alias : '';
    const notes = editGroup ? (editGroup.notes || '') : '';

    currentModalHostMembers = editGroup ? [...(editGroup.members_list || [])] : [];

    const tpOptions = (timeperiodsCache || []).map(tp => `<option value="${escapeHtml(tp.timeperiod_name)}">${escapeHtml(tp.timeperiod_name)} (${escapeHtml(tp.alias || '')})</option>`).join('');

    const html = `
        <div class="drawer-panel" role="dialog" aria-modal="true" aria-labelledby="hostgroupDrawerTitle">
            <div class="drawer-header">
                <h2 class="drawer-title" id="hostgroupDrawerTitle">${title}</h2>
                <button type="button" class="drawer-close-btn" onclick="closeModal()" aria-label="닫기">×</button>
            </div>
            <div class="drawer-body">
            <form id="hostgroupForm" onsubmit="submitHostgroupForm(event, ${isEdit})">
                <div class="modal-form-group">
                    <label class="modal-form-label" style="font-size: 13.5px;">호스트그룹 이름 *</label>
                    <input type="text" id="hgNameInput" class="modal-input" required value="${escapeHtml(name)}" ${isEdit ? 'readonly style="background:var(--toss-bg, #f1f5f9); font-weight:700;"' : ''} placeholder="예: web_servers">
                </div>
                <div class="modal-form-group">
                    <label class="modal-form-label" style="font-size: 13.5px;">별칭 (Alias) *</label>
                    <input type="text" id="hgAliasInput" class="modal-input" required value="${escapeHtml(alias)}" placeholder="예: 운영 웹서버 그룹">
                </div>
                <div class="modal-form-group">
                    <label class="modal-form-label" style="font-size: 13.5px;">메모 (Notes)</label>
                    <input type="text" id="hgNotesInput" class="modal-input" value="${escapeHtml(notes)}" placeholder="예: 담당 부서명 또는 고객사명">
                </div>

                <!-- 시간대(Timeperiod) 일괄 설정 영역 (Issue: 편집 안으로 통합) -->
                <div class="modal-form-group" style="background: var(--toss-card-hover, #f8fafc); border: 1px solid var(--toss-border, #e2e8f0); border-radius: 10px; padding: 14px; margin-top: 14px;">
                    <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 8px;">
                        <strong style="font-size: 13.5px; color: var(--toss-text-main);">점검 및 알림 시간대(Timeperiod) 일괄 설정</strong>
                        <span class="text-xs text-sub">선택 시 소속 호스트에 자동 반영</span>
                    </div>
                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 10px;">
                        <div>
                            <label class="modal-form-label" style="font-size: 12.5px; margin-bottom: 4px;">점검 시간대 (check_period)</label>
                            <select id="modalHgCheckPeriodSelect" class="modal-input" style="font-size: 12.5px; height: 34px;">
                                <option value="">변경 안 함 (기존 설정 유지)</option>
                                ${tpOptions}
                            </select>
                        </div>
                        <div>
                            <label class="modal-form-label" style="font-size: 12.5px; margin-bottom: 4px;">알람 시간대 (notification_period)</label>
                            <select id="modalHgNotifPeriodSelect" class="modal-input" style="font-size: 12.5px; height: 34px;">
                                <option value="">변경 안 함 (기존 설정 유지)</option>
                                ${tpOptions}
                            </select>
                        </div>
                    </div>
                    <label style="display: flex; align-items: center; gap: 8px; font-size: 12.5px; color: var(--toss-text-sub); cursor: pointer;">
                        <input type="checkbox" id="modalHgApplyServicesCb" class="custom-checkbox" checked>
                        <span>소속 호스트의 모든 하위 서비스에도 동일하게 일괄 적용</span>
                    </label>
                </div>

                <!-- Issue 7: Interactive Host Add / Delete UI -->
                <div class="modal-form-group">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                        <label class="modal-form-label" style="font-size: 13.5px; margin-bottom: 0;">소속 호스트 목록 (<span id="modalHostCount">${currentModalHostMembers.length}</span>대)</label>
                        <span class="text-xs text-sub">칩 클릭 시 삭제</span>
                    </div>

                    <div id="modalHostTags" class="host-tags-container"></div>

                    <!-- Host Add Picker with Live Filter & Scroll List -->
                    <div style="margin-top: 10px;">
                        <label class="modal-form-label" style="font-size: 12.5px; margin-bottom: 4px;">호스트 검색 & 스크롤 리스트에서 클릭하여 추가</label>
                        <div style="display: flex; gap: 8px; margin-bottom: 6px;">
                            <input type="text" id="addHostSearchInput" class="modal-input" placeholder="호스트 이름 검색 (실시간 필터링)..." style="flex: 1;" oninput="filterModalHostList()">
                            <button type="button" class="btn btn-secondary btn-sm" onclick="addHostTagFromInput()">직접 입력 추가</button>
                        </div>
                        <div id="modalHostScrollPicker" class="host-scroll-picker"></div>
                    </div>
                </div>

                ${isEdit ? `
                <fieldset class="modal-form-group" style="border:1px solid var(--toss-border);border-radius:8px;padding:12px;">
                    <legend class="modal-form-label">소속 호스트 점검 주기 일괄 적용</legend>
                    <p class="text-sub text-xs">저장된 구성원 ${(editGroup.members_list || []).length}대에 적용합니다. 비워둔 항목은 기존 값이나 상속을 유지합니다.</p>
                    <div style="display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px;margin-block:8px;">
                        <label class="modal-form-label">정상 점검 주기 (분)
                            <input type="number" id="groupCheckInterval" class="modal-input" min="0.01" step="any" placeholder="변경 안 함">
                        </label>
                        <label class="modal-form-label">실패 후 재검사 주기 (분)
                            <input type="number" id="groupRetryInterval" class="modal-input" min="0.01" step="any" placeholder="변경 안 함">
                        </label>
                    </div>
                    <label><input type="checkbox" id="groupApplyServiceIntervals" class="custom-checkbox"> 같은 호스트에 개별 등록된 서비스에도 적용</label>
                    <div style="margin-top:8px;"><button type="button" class="btn btn-secondary btn-sm" onclick="applyGroupIntervals(this)">점검 주기 일괄 적용</button></div>
                    <p role="status" id="groupIntervalResult" class="text-sub text-xs"></p>
                </fieldset>` : ''}
                <div class="modal-actions">
                    <button type="button" class="btn btn-secondary" onclick="closeModal()">취소</button>
                    <button type="submit" id="hgSubmitBtn" class="btn btn-primary">저장 및 반영</button>
                </div>
            </form>
            </div>
        </div>
    `;

    closeModal();
    openConfigModal(html).classList.add('drawer-overlay');

    renderModalHostTags();
    initModalHostPicker();

    // Enter in host search input adds host tag directly
    const input = document.getElementById('addHostSearchInput');
    if (input) {
        input.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                addHostTagFromInput();
            }
        });
    }
}


async function applyGroupIntervals(button) {
    const check = document.getElementById('groupCheckInterval');
    const retry = document.getElementById('groupRetryInterval');
    const result = document.getElementById('groupIntervalResult');
    const name = document.getElementById('hgNameInput').value;
    const applyServices = document.getElementById('groupApplyServiceIntervals').checked;
    if (!check.reportValidity() || !retry.reportValidity()) return;
    if (!check.value && !retry.value) {
        result.textContent = '변경할 주기를 입력해 주세요.';
        return;
    }

    const group = AppState.cachedData.hostgroupsConfig.find(item => item.hostgroup_name === name);
    const count = group?.members_list?.length || 0;
    if (!confirm(`저장된 구성원 ${count}대${applyServices ? '와 개별 서비스' : ''}에 입력한 점검 주기를 적용할까요?`)) return;
    button.disabled = true;
    result.textContent = 'Nagios 설정을 검증하고 있습니다…';
    try {
        const response = await fetch('api.php?action=apply_hostgroup_intervals', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                hostgroup_name: name, check_interval: check.value, retry_interval: retry.value, apply_services: applyServices
            })
        });
        const data = await response.json();
        result.textContent = data.message || '결과를 확인할 수 없습니다.';
    } catch (error) {
        result.textContent = '요청 실패: ' + error.message;
    } finally {
        button.disabled = false;
    }
}

async function initModalHostPicker() {
    if (!AppState.cachedData.allHostNames || AppState.cachedData.allHostNames.length === 0) {
        try {
            const res = await fetch('api.php?action=hosts&limit=1000');
            const json = await res.json();
            if (json.success && json.hosts) {
                AppState.cachedData.allHostNames = json.hosts.map(h => h.host_name).sort();
            }
        } catch (e) {}
    }
    filterModalHostList();
}

function filterModalHostList() {
    const picker = document.getElementById('modalHostScrollPicker');
    if (!picker) return;
    const input = document.getElementById('addHostSearchInput');
    const q = (input ? input.value : '').toLowerCase().trim();

    const allHosts = AppState.cachedData.allHostNames || [];
    const filtered = allHosts.filter(h => !q || h.toLowerCase().includes(q));

    if (filtered.length === 0) {
        picker.innerHTML = '<div class="text-muted text-xs p-3 text-center">일치하는 호스트가 없습니다.</div>';
        return;
    }

    picker.innerHTML = filtered.slice(0, 150).map(h => {
        const isAdded = currentModalHostMembers.includes(h);
        return `
            <div class="host-picker-item ${isAdded ? 'added' : ''}" onclick="${isAdded ? '' : `addHostTagDirectly('${escapeHtml(h)}')`}">
                <span>${escapeHtml(h)}</span>
                <span style="font-size: 11px;">${isAdded ? '추가됨' : '+ 추가'}</span>
            </div>
        `;
    }).join('') + (filtered.length > 150 ? `<div class="text-xs text-sub text-center p-2">외 ${filtered.length - 150}대... 검색어를 입력하여 좁혀보세요.</div>` : '');
}

function addHostTagDirectly(name) {
    if (!currentModalHostMembers.includes(name)) {
        currentModalHostMembers.push(name);
        renderModalHostTags();
        filterModalHostList();
    }
}

function renderModalHostTags() {
    const box = document.getElementById('modalHostTags');
    const counter = document.getElementById('modalHostCount');
    if (!box) return;

    if (counter) counter.textContent = currentModalHostMembers.length;

    if (currentModalHostMembers.length === 0) {
        box.innerHTML = '<span class="text-xs text-muted" style="align-self: center;">지정된 호스트가 없습니다. 아래에서 호스트를 선택해 추가하세요.</span>';
        return;
    }

    box.innerHTML = currentModalHostMembers.map((h, i) => `
        <span class="host-tag-chip">
            <span>${escapeHtml(h)}</span>
            <span class="host-tag-chip-remove" onclick="removeHostTag(${i})">×</span>
        </span>
    `).join('');
}

function addHostTagFromInput() {
    const input = document.getElementById('addHostSearchInput');
    if (!input) return;
    const val = input.value.trim();
    if (!val) return;

    if (!currentModalHostMembers.includes(val)) {
        currentModalHostMembers.push(val);
        renderModalHostTags();
    }
    input.value = '';
}

function removeHostTag(index) {
    currentModalHostMembers.splice(index, 1);
    renderModalHostTags();
    filterModalHostList();
}

async function editHostgroup(name) {
    if (!timeperiodsCache || timeperiodsCache.length === 0) {
        try {
            const res = await fetch('api.php?action=get_timeperiods');
            const json = await res.json();
            if (json.success) timeperiodsCache = json.timeperiods || [];
        } catch (e) {}
    }
    if (AppState.currentTab === 'hostgroups') await loadTemplatesAndHostsCache();
    const g = AppState.cachedData.hostgroupsConfig.find(item => item.hostgroup_name === name);
    if (g) openHostgroupModal(g);
    else showToast('편집할 그룹을 찾을 수 없습니다', '설정 관리 목록에서 그룹을 확인해 주세요.', 'warning');
}

async function submitHostgroupForm(e, isEdit) {
    e.preventDefault();
    const btn = document.getElementById('hgSubmitBtn');
    btn.disabled = true;
    btn.textContent = '검증 및 반영 중...';

    const hgName = document.getElementById('hgNameInput').value.trim();
    const checkPeriod = document.getElementById('modalHgCheckPeriodSelect')?.value || '';
    const notifPeriod = document.getElementById('modalHgNotifPeriodSelect')?.value || '';
    const applyServices = document.getElementById('modalHgApplyServicesCb')?.checked ?? true;

    const data = {
        hostgroup_name: hgName,
        alias: document.getElementById('hgAliasInput').value.trim(),
        members: currentModalHostMembers,
        notes: document.getElementById('hgNotesInput').value.trim(),
        is_edit: isEdit
    };

    try {
        const res = await fetch('api.php?action=save_hostgroup', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(data)
        });
        const json = await res.json();
        if (json.success) {
            let scheduleError = '';
            if (checkPeriod || notifPeriod) {
                try {
                    const response = await fetch('api.php?action=apply_hostgroup_timeperiod', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({
                            hostgroup_name: hgName,
                            check_period: checkPeriod,
                            notification_period: notifPeriod,
                            apply_services: applyServices
                        })
                    });
                    const applied = await response.json();
                    if (!response.ok || !applied.success) scheduleError = applied.message || '시간대를 적용하지 못했습니다.';
                } catch (error) {
                    scheduleError = error.message;
                }
            }
            closeModal();
            if (scheduleError) {
                showToast('그룹 저장 완료 · 시간대 적용 실패', scheduleError, 'warning');
            } else {
                showToast('설정 저장 완료', json.message + (checkPeriod || notifPeriod ? ' (시간대 일괄 적용 완료)' : ''), 'success');
            }
            clearAllSelections();
            loadCurrentTabData();
        } else {
            showToast('설정 검증 실패', json.message, 'error');
        }
    } catch (err) {
        showToast('통신 오류', err.message, 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = '저장 및 반영';
    }
}

/* --- Command Config Table & Full Recognition (Issue 3) --- */

async function loadCommandsConfigView() {
    const content = document.getElementById('configSubTabContent');
    content.innerHTML = '<div class="toss-card p-6 text-center text-muted">커맨드 설정 로딩 중...</div>';

    try {
        const res = await fetch('api.php?action=get_commands_config');
        const json = await res.json();
        if (!json.success) return;

        AppState.cachedData.commandsConfig = json.commands;
        renderCommandsConfigUI();
    } catch (e) {
        content.innerHTML = `<div class="toss-card p-6 text-center text-red-600">오류: ${e.message}</div>`;
    }
}

function renderCommandsConfigUI() {
    const content = document.getElementById('configSubTabContent');
    const f = AppState.filters.commands;
    const all = AppState.cachedData.commandsConfig || [];

    const search = f.search.toLowerCase();
    const filtered = all.filter(c => {
        if (!search) return true;
        return (c.command_name && c.command_name.toLowerCase().includes(search)) ||
               (c.command_line && c.command_line.toLowerCase().includes(search));
    });

    const total = filtered.length;
    const totalPages = Math.ceil(total / f.limit) || 1;
    const offset = (f.page - 1) * f.limit;
    const pageItems = filtered.slice(offset, offset + f.limit);

    content.innerHTML = `
        <div class="filter-bar config-list-toolbar">
            <div style="font-size: 13px; color: var(--toss-text-sub);">
                총 <strong>${total.toLocaleString()}</strong>개 커맨드 (전체 ${all.length.toLocaleString()}개 중)
            </div>
            <div class="config-toolbar-search">
                <div class="search-input-wrap">
                    <span class="search-icon">
                        <svg class="svg-icon" style="width:13px; height:13px;" viewBox="0 0 24 24"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                    </span>
                    <input type="text" id="cmdsSearchInput" class="search-input" placeholder="커맨드 이름 또는 명령어 검색..."
                        value="${escapeHtml(f.search)}"
                        onkeydown="if(event.key==='Enter') applyCommandsSearch()">
                </div>
                <button class="btn btn-primary btn-sm" onclick="applyCommandsSearch()">검색</button>
            </div>
        </div>

        <div class="toss-card">
            <div class="toss-card-header">
                <div class="toss-card-title">
                    <span>커맨드 설정 목록</span>
                </div>
                <button class="btn btn-primary btn-sm" onclick="openCommandModal()">
                    커맨드 추가
                </button>
            </div>
            <div class="toss-table-wrap">
                <table class="toss-table">
                    <thead>
                        <tr>
                            <th style="width: 260px;">커맨드 이름 (command_name)</th>
                            <th>실행 명령어 (command_line)</th>
                            <th style="width: 140px;">관리</th>
                        </tr>
                    </thead>
                    <tbody>
                        ${pageItems.map(c => `
                            <tr>
                                <td class="font-bold text-blue-600">${escapeHtml(c.command_name)}</td>
                                <td class="font-mono text-xs truncate" style="max-width: 480px;" title="${escapeHtml(c.command_line)}">${escapeHtml(c.command_line)}</td>
                                <td>
                                    <div style="display: flex; gap: 4px;">
                                        <button class="btn btn-secondary btn-sm" onclick="editCommand('${escapeHtml(c.command_name)}')">설정 편집</button>
                                        <button class="btn btn-danger btn-sm" onclick="deleteCommand('${escapeHtml(c.command_name)}')">삭제</button>
                                    </div>
                                </td>
                            </tr>
                        `).join('')}
                    </tbody>
                </table>
            </div>
            <div class="toss-card-body" id="commandsPagination"></div>
        </div>
    `;

    renderPagination('commandsPagination', f.page, totalPages, (p) => {
        AppState.filters.commands.page = p;
        renderCommandsConfigUI();
    });
}

let cmdSearchTimeout = null;
function debounceCommandsSearch(val) {
    AppState.filters.commands._draft = val;
}

function applyCommandsSearch() {
    const input = document.getElementById('cmdsSearchInput');
    AppState.filters.commands.search = (input ? input.value : AppState.filters.commands._draft || '').trim();
    AppState.filters.commands.page = 1;
    renderCommandsConfigUI();
}

function openCommandModal(editCmd = null) {
    const isEdit = !!editCmd;
    const title = isEdit ? '커맨드 수정' : '새 커맨드 추가';
    const name = editCmd ? editCmd.command_name : '';
    const line = editCmd ? editCmd.command_line : '';

    const html = `
        <div class="modal-card">
            <div class="modal-title">${title}</div>
            <div class="modal-desc">Nagios commands.cfg에 등록되는 점검 또는 노티 커맨드입니다.</div>

            <form id="commandForm" onsubmit="submitCommandForm(event, ${isEdit})">
                <div class="modal-form-group">
                    <label class="modal-form-label">커맨드 이름 *</label>
                    <input type="text" id="cmdNameInput" class="modal-input" required value="${escapeHtml(name)}" ${isEdit ? 'readonly style="background:var(--toss-bg, #f1f5f9);"' : ''} placeholder="예: check_custom_ping">
                </div>
                <div class="modal-form-group">
                    <label class="modal-form-label">커맨드 라인 *</label>
                    <textarea id="cmdLineInput" class="modal-input font-mono text-xs" rows="3" required placeholder="예: $USER1$/check_nrpe -H $HOSTADDRESS$ -c $ARG1$">${escapeHtml(line)}</textarea>
                </div>
                <div class="modal-actions">
                    <button type="button" class="btn btn-secondary" onclick="closeModal()">취소</button>
                    <button type="submit" id="cmdSubmitBtn" class="btn btn-primary">저장 및 반영</button>
                </div>
            </form>
        </div>
    `;

    openConfigModal(html);
}

function editCommand(name) {
    const c = AppState.cachedData.commandsConfig.find(item => item.command_name === name);
    if (c) openCommandModal(c);
}

async function submitCommandForm(e, isEdit) {
    e.preventDefault();
    const btn = document.getElementById('cmdSubmitBtn');
    btn.disabled = true;
    btn.textContent = '검증 및 반영 중...';

    const data = {
        command_name: document.getElementById('cmdNameInput').value.trim(),
        command_line: document.getElementById('cmdLineInput').value.trim(),
        is_edit: isEdit
    };

    try {
        const res = await fetch('api.php?action=save_command', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(data)
        });
        const json = await res.json();
        if (json.success) {
            closeModal();
            showToast('커맨드 저장 완료', json.message, 'success');
            setTimeout(loadCommandsConfigView, 500);
        } else {
            showToast('설정 검증 실패', json.message, 'error');
        }
    } catch (err) {
        showToast('통신 오류', err.message, 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = '저장 및 반영';
    }
}

async function deleteCommand(name) {
    if (!confirm(`커맨드 '${name}'을(를) 삭제하시겠습니까?`)) return;

    try {
        const res = await fetch('api.php?action=delete_command', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ command_name: name })
        });
        const json = await res.json();
        if (json.success) {
            showToast('삭제 완료', json.message, 'success');
            setTimeout(loadCommandsConfigView, 500);
        } else {
            showToast('삭제 실패', json.message, 'error');
        }
    } catch (e) {
        showToast('오류', e.message, 'error');
    }
}

/* --- Add Host Form: OS-aware, dynamic service builder --- */

// Default service presets per OS type
const HOST_SERVICE_PRESETS = {
    linux: (port) => [
        { desc: 'PING',               cmd: 'check_ping!3000.0,80%!5000.0,100%',      enabled: true  },
        { desc: 'SSH',                cmd: 'check_ssh',                               enabled: true  },
        { desc: 'CPU Usage',          cmd: `check_nrpe_${port}!check_cpu_usage`,      enabled: true  },
        { desc: 'Memory Usage',       cmd: `check_nrpe_${port}!check_mem_usage`,      enabled: true  },
        { desc: 'Disk / (Root)',      cmd: `check_nrpe_${port}!check_root`,           enabled: true  },
        { desc: 'Uptime',             cmd: `check_nrpe_${port}!check_uptime`,         enabled: true  },
        { desc: 'Users',              cmd: `check_nrpe_${port}!check_users`,          enabled: false },
        { desc: 'HTTP',               cmd: 'check_http',                              enabled: false },
    ],
    windows: (nscPort, useNrpe, nrpePort) => [
        { desc: 'RDP Port (3389)',    cmd: 'check-3389',                             enabled: true  },
        { desc: 'Uptime (check_nt)',  cmd: `check_nt!UPTIME`,                          enabled: true  },
        { desc: 'CPU Load (check_nt)', cmd: `check_nt!CPULOAD!-l 5,80,90`,              enabled: true  },
        { desc: 'Memory (check_nt)',  cmd: `check_nt!MEMUSE!-w 80 -c 90`,              enabled: true  },
        { desc: 'Disk C: (check_nt)', cmd: `check_nt!USEDDISKSPACE!-l c -w 80 -c 90`,  enabled: true  },
        { desc: 'Client Version',     cmd: `check_nt!CLIENTVERSION`,                   enabled: false },
        ...(useNrpe ? [
            { desc: 'CPU (NRPE conf)', cmd: `check_nrpe_${nrpePort}!check_cpu`,        enabled: false },
            { desc: 'Mem (NRPE conf)', cmd: `check_nrpe_${nrpePort}!check_mem`,        enabled: false },
            { desc: 'Disk C: (NRPE)',  cmd: `check_nrpe_${nrpePort}!check_driveC`,     enabled: false },
        ] : []),
    ],
};

let _addHostServiceRows = [];

async function loadQuickEditHostOptions(datalist) {
    let page = 1;
    try {
        while (datalist.isConnected) {
            const response = await fetch('api.php?action=hosts&limit=200&page=' + page);
            const data = await response.json();
            if (!data.success || !Array.isArray(data.hosts)) throw new Error('Host list unavailable');
            const options = data.hosts.map(host => {
                const label = host.alias === host.host_name ? '' : (host.alias || '');
                return new Option(label, host.host_name);
            });
            datalist.append(...options);
            if (page >= (data.total_pages || 1)) return;
            page++;
        }
    } catch (error) {
        if (datalist.isConnected) showToast('호스트 검색 목록을 모두 불러오지 못했습니다.', 'error');
    }
}

function submitQuickEditHost(event) {
    event.preventDefault();
    const host = event.currentTarget.elements.host.value.trim();
    if (host) openHostConfigDrawer(host);
}

function renderAddHostForm() {
    const content = document.getElementById('configSubTabContent');
    const templates = AppState.cachedData.templates?.host_templates || ['check-host-22', 'check-host-3389', 'linux-server', 'windows-server'];
    const defaultTemplate = templates.includes('check-host-22') ? 'check-host-22'
        : (templates.includes('check-host') ? 'check-host'
        : (templates.includes('check-host-alive') ? 'check-host-alive'
        : (templates.includes('linux-server') ? 'linux-server' : (templates[0] || 'check-host-22'))));
    const hostgroups = AppState.cachedData.hostgroupsConfig || [];
    const monitorDirs = AppState.cachedData.monitorDirs || [];

    // init preset rows for linux
    _addHostServiceRows = HOST_SERVICE_PRESETS.linux(60001).map((r, i) => ({ ...r, id: i }));

    content.innerHTML = `
        <div class="toss-card">
            <div class="toss-card-header" style="flex-wrap:wrap;gap:12px;display:flex;align-items:center;justify-content:space-between;">
                <div class="toss-card-title"><span>새 호스트 등록</span></div>
                <form style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;" onsubmit="submitQuickEditHost(event)">
                    <label for="quickEditHostInput" class="text-xs text-sub" style="font-weight:600;">기존 호스트 설정 편집</label>
                    <input type="text" id="quickEditHostInput" name="host" list="allHostsDatalist" autocomplete="off" required
                        class="modal-input font-mono" style="width:200px;height:32px;font-size:12px;padding:4px 8px;" placeholder="호스트명 또는 별칭 검색">
                    <datalist id="allHostsDatalist"></datalist>
                    <button type="submit" class="btn btn-secondary btn-sm" style="height:32px;padding:0 10px;font-size:12px;display:inline-flex;align-items:center;gap:4px;">
                        <svg class="svg-icon" viewBox="0 0 24 24" style="width: 12px; height: 12px;"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"></path></svg>
                        <span>설정 열기</span>
                    </button>
                </form>
            </div>
            <div class="toss-card-body" style="max-width: 760px;">
                <form id="addHostForm" onsubmit="submitAddHostForm(event)">

                    <!-- ── 기본 정보 ── -->
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;">
                        <div class="modal-form-group">
                            <label class="modal-form-label">호스트 이름 (host_name) *</label>
                            <input type="text" id="newHostName" class="modal-input" required placeholder="예: web-server-01">
                        </div>
                        <div class="modal-form-group">
                            <label class="modal-form-label">별칭 (Alias)</label>
                            <input type="text" id="newHostAlias" class="modal-input" placeholder="예: 운영 웹서버 #1">
                        </div>
                    </div>

                    <div class="modal-form-group">
                        <label class="modal-form-label">IP 주소 / 도메인 (Address) *</label>
                        <input type="text" id="newHostAddr" class="modal-input font-mono" required
                            placeholder="예: 192.0.2.10, localhost">
                    </div>

                    <!-- ── 저장 대상 폴더 (프로젝트 / 고객사) ── -->
                    <div class="modal-form-group" style="background:var(--toss-card-hover, #f8fafc); border:1px solid var(--toss-border, #e2e8f0); border-radius:10px; padding:14px; margin-bottom:16px;">
                        <label class="modal-form-label" style="display:flex;align-items:center;justify-content:space-between;margin-bottom:6px;">
                            <span style="font-size:13.5px;font-weight:700;color:var(--toss-text-main);">저장 대상 폴더 (프로젝트 / 고객사) *</span>
                            <span class="text-xs text-sub">${escapeHtml(AppState.cachedData.nagiosPaths?.monitor_dir || '')}/ 하위 디렉터리</span>
                        </label>
                        <div style="display:flex;gap:10px;align-items:center;">
                            <input type="text" id="newHostFolder" list="monitorDirsDatalist" class="modal-input font-mono" required
                                placeholder="기존 폴더 선택 또는 신규 폴더명 직접 입력 (예: customer-a, project-b)"
                                oninput="onHostFolderInputChange(this.value)">
                            <datalist id="monitorDirsDatalist">
                                ${monitorDirs.map(d => `<option value="${escapeHtml(d.name)}">${d.file_count > 0 ? d.file_count + '대 호스트 운영 중' : (d.is_active ? '설정 디렉터리' : '비활성')}</option>`).join('')}
                            </datalist>
                        </div>
                        <div id="hostFolderStatusNotice" style="font-size:12px;color:var(--toss-text-sub);margin-top:6px;line-height:1.5;">
                            기존 프로젝트/고객사 폴더를 선택하거나, 새로운 폴더명을 입력하면 자동으로 디렉터리가 생성되고 nagios.cfg에 cfg_dir로 안전하게 연동됩니다.
                        </div>
                    </div>

                    <!-- ── OS 선택 ── -->
                    <div class="modal-form-group">
                        <label class="modal-form-label">운영체제 (OS)</label>
                        <div style="display:flex;gap:12px;">
                            <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:14px;font-weight:600;">
                                <input type="radio" name="hostOs" value="linux" checked
                                    onchange="onAddHostOsChange('linux')"
                                    style="accent-color:var(--toss-blue);width:16px;height:16px;">
                                Linux / Unix
                            </label>
                            <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:14px;font-weight:600;">
                                <input type="radio" name="hostOs" value="windows"
                                    onchange="onAddHostOsChange('windows')"
                                    style="accent-color:var(--toss-blue);width:16px;height:16px;">
                                Windows
                            </label>
                        </div>
                    </div>

                    <!-- ── Alive 체크 커맨드 ── -->
                    <div class="modal-form-group">
                        <label class="modal-form-label">
                            호스트 Alive 체크 커맨드
                            <span style="font-size:11px;color:var(--toss-text-sub);font-weight:400;">
                                — $HOSTADDRESS$ 변수는 위 IP로 자동 치환
                            </span>
                        </label>
                        <input type="text" id="newHostCheckCmd" class="modal-input font-mono"
                            placeholder="Linux: check-22  또는  Windows: check-3389"
                            value="check-22">
                        <div style="font-size:11.5px;color:var(--toss-text-sub);margin-top:4px;">
                            Linux: <code>check_ssh</code> (22포트) 권장.
                            Windows RDP: <code>check_tcp!3389</code>.
                            비워두면 템플릿 기본값 사용.
                        </div>
                    </div>

                    <!-- ── Linux 전용: NRPE 포트 ── -->
                    <div id="nrpeSection">
                        <div class="modal-form-group">
                            <label class="modal-form-label">NRPE 포트</label>
                            <div style="display:flex;align-items:center;gap:12px;">
                                <input type="number" id="nrpePort" class="modal-input font-mono"
                                    value="60001" min="1" max="65535" style="max-width:160px;"
                                    oninput="rebuildServiceRows()">
                                <span style="font-size:12px;color:var(--toss-text-sub);">
                                    환경에 따라 60001, 60002, 5666 등 다를 수 있습니다.
                                    변경 시 서비스 커맨드가 자동으로 갱신됩니다.
                                </span>
                            </div>
                        </div>
                    </div>

                    <!-- ── Windows 전용: NSClient / NRPE ── -->
                    <div id="windowsSection" style="display:none;">
                        <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;">
                            <div class="modal-form-group">
                                <label class="modal-form-label">NSClient 포트</label>
                                <input type="number" id="nscPort" class="modal-input font-mono"
                                    value="12489" min="1" max="65535"
                                    oninput="rebuildServiceRows()">
                            </div>
                            <div class="modal-form-group">
                                <label class="modal-form-label">
                                    <label style="display:flex;align-items:center;gap:8px;cursor:pointer;">
                                        <input type="checkbox" id="winUseNrpe" class="custom-checkbox"
                                            onchange="rebuildServiceRows()">
                                        NRPE도 사용 (추가 포트)
                                    </label>
                                </label>
                                <input type="number" id="winNrpePort" class="modal-input font-mono"
                                    value="5666" min="1" max="65535" disabled
                                    oninput="rebuildServiceRows()" style="margin-top:6px;">
                            </div>
                        </div>
                    </div>

                    <!-- ── 호스트 템플릿 ── -->
                    <div class="modal-form-group">
                        <label class="modal-form-label">호스트 템플릿 (Template, 총 ${templates.length}개)</label>
                        <select id="newHostTemplate" class="modal-input" onchange="updateNewHostIntervalHints()">
                            ${templates.map(t => `<option value="${escapeHtml(t)}" ${t === defaultTemplate ? 'selected' : ''}>${escapeHtml(t)}</option>`).join('')}
                        </select>
                    </div>

                    <div class="modal-form-group">
                        <label class="modal-form-label" for="newHostCheckInterval">정상 점검 주기 (분)</label>
                        <input type="number" id="newHostCheckInterval" class="modal-input" min="0.01" step="any" aria-describedby="newHostCheckIntervalHint">
                        <small class="text-sub" id="newHostCheckIntervalHint"></small>
                    </div>
                    <div class="modal-form-group">
                        <label class="modal-form-label" for="newHostRetryInterval">실패 후 재검사 주기 (분)</label>
                        <input type="number" id="newHostRetryInterval" class="modal-input" min="0.01" step="any" aria-describedby="newHostRetryIntervalHint">
                        <small class="text-sub" id="newHostRetryIntervalHint"></small>
                    </div>

                    <!-- ── 호스트그룹 ── -->
                    <div class="modal-form-group">
                        <label class="modal-form-label">소속 호스트그룹</label>
                        <div style="max-height:140px;overflow-y:auto;border:1px solid var(--toss-border);border-radius:var(--radius-md);padding:10px;background:var(--toss-card, #fff);">
                            ${hostgroups.map(g => `
                                <label style="display:flex;align-items:center;gap:8px;font-size:12.5px;padding:3px 0;cursor:pointer;">
                                    <input type="checkbox" name="selected_hostgroups" value="${escapeHtml(g.hostgroup_name)}" class="custom-checkbox">
                                    <span class="font-bold">${escapeHtml(g.hostgroup_name)}</span>
                                    <span class="text-sub">(${escapeHtml(g.alias || '')})</span>
                                </label>
                            `).join('')}
                        </div>
                    </div>

                    <!-- ── 모니터링 서비스 빌더 ── -->
                    <div class="modal-form-group">
                        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">
                            <label class="modal-form-label" style="margin:0;">모니터링 서비스 정의</label>
                            <button type="button" class="btn btn-secondary btn-sm" onclick="addServiceRow()">+ 행 추가</button>
                        </div>
                        <div style="font-size:11.5px;color:var(--toss-text-sub);margin-bottom:8px;line-height:1.6;">
                            커맨드 문법: <code>check_nrpe_[포트]!플러그인명</code> &nbsp;|&nbsp;
                            인자: <code>!ARG1!ARG2</code> &nbsp;|&nbsp;
                            예: <code>check_nrpe_60001!check_driveD!D</code>
                        </div>
                        <div id="serviceRowsTable" style="border:1px solid var(--toss-border);border-radius:var(--radius-md);overflow:hidden;">
                            <div style="display:grid;grid-template-columns:28px 1fr 2fr 36px;gap:0;background:var(--toss-bg-sub);padding:7px 10px;font-size:12px;font-weight:600;color:var(--toss-text-sub);border-bottom:1px solid var(--toss-border);">
                                <div></div>
                                <div>서비스 이름 (description)</div>
                                <div>check_command</div>
                                <div></div>
                            </div>
                            <div id="serviceRowsBody"></div>
                        </div>
                    </div>

                    <div class="modal-actions" style="margin-top:24px;">
                        <button type="submit" id="addHostSubmitBtn" class="btn btn-primary" style="padding:10px 24px;">
                            호스트 생성 및 반영
                        </button>
                    </div>
                </form>
            </div>
        </div>
    `;

    updateNewHostIntervalHints();

    // initial render of service rows
    loadQuickEditHostOptions(content.querySelector('#allHostsDatalist'));
    renderServiceRowsTable();

    // winNrpePort enable/disable wired via rebuildServiceRows -> but checkbox fires onchange
    document.getElementById('winUseNrpe')?.addEventListener('change', function() {
        document.getElementById('winNrpePort').disabled = !this.checked;
    });
}

function updateNewHostIntervalHints() {
    const template = document.getElementById('newHostTemplate');
    if (!template) return;
    const intervals = AppState.cachedData.templates?.host_intervals?.[template.value] || {};
    for (const [id, key] of [['newHostCheckInterval', 'check_interval'], ['newHostRetryInterval', 'retry_interval']]) {
        const input = document.getElementById(id);
        const value = intervals[key];
        input.placeholder = value === undefined ? '템플릿에서 상속' : value + '분';
        document.getElementById(id + 'Hint').textContent = value === undefined
            ? '비워두면 템플릿에서 상속합니다. 설정 파일에서 상속값을 확인할 수 없습니다.'
            : `비워두면 템플릿 기본값 ${value}분을 상속합니다.`;
    }
}

function onAddHostOsChange(os) {
    const nrpeSection    = document.getElementById('nrpeSection');
    const windowsSection = document.getElementById('windowsSection');
    const checkCmd       = document.getElementById('newHostCheckCmd');
    const tplSelect      = document.getElementById('newHostTemplate');

    if (os === 'linux') {
        if (nrpeSection) nrpeSection.style.display    = '';
        if (windowsSection) windowsSection.style.display = 'none';
        if (checkCmd) checkCmd.value               = 'check-22';
        if (tplSelect) {
            const linTpl = Array.from(tplSelect.options).find(o => o.value === 'check-host-22' || o.value === 'check-host' || o.value === 'check-host-alive');
            if (linTpl) tplSelect.value = linTpl.value;
        }
    } else {
        if (nrpeSection) nrpeSection.style.display    = 'none';
        if (windowsSection) windowsSection.style.display = '';
        if (checkCmd) checkCmd.value               = 'check-3389';
        if (tplSelect) {
            const winTpl = Array.from(tplSelect.options).find(o => o.value === 'check-host-3389' || o.value === 'windows-server');
            if (winTpl) tplSelect.value = winTpl.value;
        }
    }
    rebuildServiceRows();
    updateNewHostIntervalHints();
}

function rebuildServiceRows() {
    const os = document.querySelector('input[name="hostOs"]:checked')?.value || 'linux';

    if (os === 'linux') {
        const port = parseInt(document.getElementById('nrpePort')?.value || 60001, 10);
        _addHostServiceRows = HOST_SERVICE_PRESETS.linux(port).map((r, i) => ({ ...r, id: i }));
    } else {
        const nscPort  = parseInt(document.getElementById('nscPort')?.value  || 12489, 10);
        const useNrpe  = document.getElementById('winUseNrpe')?.checked || false;
        const nrpePort = parseInt(document.getElementById('winNrpePort')?.value || 5666, 10);
        _addHostServiceRows = HOST_SERVICE_PRESETS.windows(nscPort, useNrpe, nrpePort)
            .map((r, i) => ({ ...r, id: i }));
    }
    renderServiceRowsTable();
}

function renderServiceRowsTable() {
    const body = document.getElementById('serviceRowsBody');
    if (!body) return;

    if (_addHostServiceRows.length === 0) {
        body.innerHTML = `<div style="padding:14px 12px;text-align:center;color:var(--toss-text-sub);font-size:13px;">
            서비스가 없습니다. 위 "행 추가"를 눌러 추가하세요.
        </div>`;
        return;
    }

    body.innerHTML = _addHostServiceRows.map((row, idx) => `
        <div style="display:grid;grid-template-columns:28px 1fr 2fr 36px;align-items:center;gap:0;
            border-bottom:1px solid var(--toss-border);background:${row.enabled ? 'var(--toss-card)' : 'var(--toss-card-hover)'};"
            data-row-idx="${idx}">
            <div style="padding:6px 0 6px 10px;">
                <input type="checkbox" class="custom-checkbox svc-row-enable" data-idx="${idx}"
                    ${row.enabled ? 'checked' : ''}
                    onchange="_addHostServiceRows[${idx}].enabled=this.checked;renderServiceRowsTable();">
            </div>
            <div style="padding:4px 6px;">
                <input type="text" class="modal-input font-mono" style="font-size:12px;padding:5px 8px;"
                    value="${escapeHtml(row.desc)}"
                    ${row.enabled ? '' : 'disabled'}
                    oninput="_addHostServiceRows[${idx}].desc=this.value;">
            </div>
            <div style="padding:4px 6px;">
                <input type="text" class="modal-input font-mono" style="font-size:12px;padding:5px 8px;"
                    value="${escapeHtml(row.cmd)}"
                    ${row.enabled ? '' : 'disabled'}
                    oninput="_addHostServiceRows[${idx}].cmd=this.value;">
            </div>
            <div style="padding:4px 4px 4px 0;text-align:center;">
                <button type="button" onclick="removeServiceRow(${idx})"
                    style="border:none;background:none;cursor:pointer;color:var(--status-crit, #e53e3e);font-size:16px;line-height:1;"
                    title="행 삭제">×</button>
            </div>
        </div>
    `).join('');
}

function addServiceRow() {
    const newId = (_addHostServiceRows.at(-1)?.id ?? -1) + 1;
    _addHostServiceRows.push({ id: newId, desc: '', cmd: '', enabled: true });
    renderServiceRowsTable();
    // focus last description input
    const inputs = document.querySelectorAll('#serviceRowsBody input[type="text"]');
    if (inputs.length) inputs[inputs.length - 2]?.focus();
}

function removeServiceRow(idx) {
    _addHostServiceRows.splice(idx, 1);
    renderServiceRowsTable();
}

function onHostFolderInputChange(val) {
    val = (val || '').trim();
    const noticeEl = document.getElementById('hostFolderStatusNotice');
    if (!noticeEl) return;
    if (!val) {
        noticeEl.innerHTML = '<span class="text-sub">호스트 설정을 저장할 하위 폴더를 선택하거나 입력하세요.</span>';
        return;
    }
    const dirs = AppState.cachedData.monitorDirs || [];
    const match = dirs.find(d => d.name.toLowerCase() === val.toLowerCase());
    if (match) {
        noticeEl.innerHTML = `<span style="color:var(--status-ok, #16a34a); font-weight:600;">✓ 기존 모니터링 폴더 (${escapeHtml(match.path || match.name)}/)</span>에 호스트 설정 파일이 생성됩니다. (${match.file_count}대 호스트 운영 중)`;
    } else {
        noticeEl.innerHTML = `<span style="color:var(--toss-blue); font-weight:600;">+ 신규 프로젝트/고객사 폴더 (${escapeHtml(AppState.cachedData.nagiosPaths?.monitor_dir || '')}/${escapeHtml(val)}/)</span>가 자동 생성되고, nagios.cfg에 cfg_dir로 자동 등록 및 연동됩니다.`;
    }
}

async function submitAddHostForm(e) {
    e.preventDefault();
    const btn = document.getElementById('addHostSubmitBtn');
    btn.disabled = true;
    btn.textContent = '호스트 생성 및 검증 중...';

    const hostName    = document.getElementById('newHostName').value.trim();
    const alias       = document.getElementById('newHostAlias').value.trim() || hostName;
    const address     = document.getElementById('newHostAddr').value.trim();
    const folder      = document.getElementById('newHostFolder').value.trim();
    const template    = document.getElementById('newHostTemplate').value;
    const checkCmd    = document.getElementById('newHostCheckCmd').value.trim();

    if (!folder) {
        showToast('입력 오류', '저장 대상 폴더(프로젝트/고객사)를 선택하거나 입력해주세요.', 'error');
        btn.disabled = false;
        btn.textContent = '호스트 생성 및 반영';
        return;
    }

    const selectedHgs = [];
    document.querySelectorAll('input[name="selected_hostgroups"]:checked').forEach(cb => {
        selectedHgs.push(cb.value);
    });

    const services = _addHostServiceRows
        .filter(r => r.enabled && r.desc.trim() && r.cmd.trim())
        .map(r => ({ service_description: r.desc.trim(), check_command: r.cmd.trim() }));

    try {
        const res = await fetch('api.php?action=save_host', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                host_name:     hostName,
                alias:         alias,
                address:       address,
                folder:        folder,
                use:           template,
                check_command: checkCmd || null,
                check_interval: document.getElementById('newHostCheckInterval').value,
                retry_interval: document.getElementById('newHostRetryInterval').value,
                hostgroups:    selectedHgs,
                services:      services
            })
        });
        const json = await res.json();
        if (json.success) {
            showToast('호스트 생성 완료', json.message, 'success');
            await loadTemplatesAndHostsCache();
            switchTab('hostgroups');
        } else {
            showToast('호스트 생성 실패', json.message, 'error');
        }
    } catch (err) {
        showToast('통신 오류', err.message, 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = '호스트 생성 및 반영';
    }
}

/* =========================================================================
 * GLOBAL CONTROLS & AUDIT LOGS (Requirement 4 & 7)
 * ========================================================================= */

function setAutoRefreshFromConfig(seconds, button) {
    AppState.autoRefreshInterval = seconds;
    resetRefreshTimer();
    button.parentElement.querySelector('.active')?.classList.remove('active');
    button.classList.add('active');
}

async function refreshNagiosPaths() {
    const response = await fetch('api.php?action=get_monitor_dirs', { cache: 'no-store' });
    const data = await response.json();
    if (!data.success) throw new Error('Nagios 설정 경로를 불러오지 못했습니다.');
    AppState.cachedData.monitorDirs = data.dirs;
    if (data.paths) AppState.cachedData.nagiosPaths = data.paths;
}

async function submitNagiosPaths(event) {
    event.preventDefault();
    const form = event.currentTarget;
    const button = form.querySelector('button');
    const result = form.querySelector('[role="status"]');
    button.disabled = true;
    result.textContent = '저장 중…';
    try {
        const response = await fetch('api.php?action=save_nagios_paths', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(Object.fromEntries(new FormData(form)))
        });
        const data = await response.json();
        if (!data.success) throw new Error(data.message || '경로를 저장할 수 없습니다.');
        AppState.cachedData.nagiosPaths = data.paths;
        for (const [name, value] of Object.entries(data.paths)) form.elements.namedItem(name).value = value;
        result.textContent = data.message;
    } catch (error) {
        result.textContent = error.message;
    } finally {
        button.disabled = false;
    }
}

async function renderGlobalSettingsPanel() {
    const content = document.getElementById('configSubTabContent');
    content.innerHTML = '<div class="toss-card p-6 text-center text-muted">전역 설정 불러오는 중...</div>';

    try {
        await refreshNagiosPaths();
        if (configTab !== 'settings' || !content.isConnected) return;
        const autoRefSec = AppState.autoRefreshInterval;

        content.innerHTML = `
            <form class="toss-card mb-4" onsubmit="submitNagiosPaths(event)">
                <div class="toss-card-header">
                    <div class="toss-card-title">Nagios 설정 경로</div>
                </div>
                <div class="toss-card-body">
                    <div class="modal-form-group">
                        <label class="modal-form-label" for="globalMonitorDir">호스트 설정 기본 폴더</label>
                        <input class="modal-input font-mono" id="globalMonitorDir" name="monitor_dir" required
                            value="${escapeHtml(AppState.cachedData.nagiosPaths?.monitor_dir || '')}">
                    </div>
                    <div class="modal-form-group">
                        <label class="modal-form-label" for="globalHostgroupFile">새 호스트그룹 정의 파일</label>
                        <input class="modal-input font-mono" id="globalHostgroupFile" name="hostgroup_file" required
                            value="${escapeHtml(AppState.cachedData.nagiosPaths?.hostgroup_file || '')}">
                    </div>
                    <p class="text-sub text-xs">Nagios 설정 폴더 아래의 절대 경로를 입력하세요. 호스트그룹 파일은 nagios.cfg에 등록되어 있어야 합니다. 기존 설정을 편집하면 원래 파일에 저장합니다.</p>
                    <button type="submit" class="btn btn-primary btn-sm">경로 저장</button>
                    <span class="text-sub text-xs" role="status"></span>
                </div>
            </form>

            <!-- 자동 갱신 설정 -->
            <div class="toss-card mb-4">
                <div class="toss-card-header">
                    <div class="toss-card-title"><span>자동 갱신 주기</span></div>
                    <span id="autoRefreshCountdown" class="pill pill-pending" style="font-size: 11px;">${autoRefSec > 0 ? autoRefSec + "초" : "일시 정지"}</span>
                </div>
                <div class="toss-card-body">
                    <div style="display: flex; align-items: center; gap: 12px; flex-wrap: wrap;">
                        <div class="segmented-control">
                            <button class="segment-btn ${autoRefSec === 15 ? "active" : ""}" onclick="setAutoRefreshFromConfig(15, this)">15초</button>
                            <button class="segment-btn ${autoRefSec === 30 ? "active" : ""}" onclick="setAutoRefreshFromConfig(30, this)">30초</button>
                            <button class="segment-btn ${autoRefSec === 60 ? "active" : ""}" onclick="setAutoRefreshFromConfig(60, this)">60초</button>
                            <button class="segment-btn ${autoRefSec === 120 ? "active" : ""}" onclick="setAutoRefreshFromConfig(120, this)">2분</button>
                            <button class="segment-btn ${autoRefSec === 300 ? "active" : ""}" onclick="setAutoRefreshFromConfig(300, this)">5분</button>
                            <button class="segment-btn ${autoRefSec === 0 ? "active" : ""}" onclick="setAutoRefreshFromConfig(0, this)">일시 정지</button>
                        </div>
                        <span class="text-sub" style="font-size: 12px;">현재 주기로 데이터를 자동으로 갱신합니다. 선택사항을 클릭하면 즉시 적용됩니다.</span>
                    </div>
                </div>
            </div>
        `;
    } catch (error) {
        if (configTab !== 'settings' || !content.isConnected) return;
        content.innerHTML = '<div class="toss-card p-6 text-center text-muted" role="alert">전역 설정을 불러오지 못했습니다.</div>';
    }
}

async function loadNotificationDeliveryStatus(button) {
    const output = button.closest('section').querySelector('[data-delivery-status]');
    button.disabled = true;
    try {
        const response = await fetch('api.php?action=notification_delivery_status', {cache: 'no-store'});
        const result = await response.json();
        if (!response.ok || !result.success) throw new Error();
        const now = Date.now() / 1000;
        const age = seconds => {
            const minutes = Math.max(0, Math.floor(seconds / 60));
            return minutes < 1 ? '1분 미만' : minutes < 60 ? minutes + '분' : Math.floor(minutes / 60) + '시간 ' + minutes % 60 + '분';
        };
        const reasons = {sendmail_failed: 'Sendmail 인계 실패', telegram_config: '봇 또는 채팅방 설정 오류',
            telegram_unavailable: '텔레그램 API 연결 또는 응답 오류', telegram_401: '봇 토큰 인증 실패',
            telegram_403: '채팅방 전송 권한 오류', telegram_429: '텔레그램 발송 제한'};
        output.innerHTML = [['email', '메일'], ['telegram', '텔레그램']].map(([key, label]) => {
            const row = result.channels[key];
            if (!row) return '<div><strong>' + label + '</strong> <span class="pill pill-pending">상태 기록 없음</span></div>';
            const stale = now - row.updated_at > 120;
            const stuck = row.pending > 0 && row.oldest_at && now - row.oldest_at > 60;
            const state = stale ? ['업데이트 지연', 'pending'] : row.failure ? ['발송 실패', 'crit']
                : stuck ? ['대기열 지연', 'warn'] : row.last_success_at ? ['정상', 'ok'] : ['발송 이력 없음', 'pending'];
            const reason = row.failure ? reasons[row.failure] || '텔레그램 API 오류 ' + row.failure.replace('telegram_', '') : '';
            const stamp = time => time ? formatUnixTime(time) : '—';
            return '<div><strong>' + label + '</strong> <span class="pill pill-' + state[1] + '">' + state[0] + '</span>'
                + '<div class="text-sub">대기 ' + (row.pending ?? '—') + '건'
                + (row.oldest_at ? ' · 최장 대기 ' + age(now - row.oldest_at) : '')
                + (row.recipient_filter ? ' · 수신자 필터 적용 중' : '') + '</div>'
                + '<div class="text-sub">마지막 ' + (key === 'email' ? 'Sendmail 인계' : 'API 접수') + ' ' + stamp(row.last_success_at) + '</div>'
                + (reason ? '<div class="text-sub">' + escapeHtml(reason) + ' · ' + stamp(row.last_failure_at) + '</div>' : '')
                + '</div>';
        }).join('');
    } catch {
        output.textContent = '발송 상태를 불러오지 못했습니다.';
    } finally {
        button.disabled = false;
    }
}

async function renderGlobalControlsPanel() {
    const content = document.getElementById('configSubTabContent');
    content.innerHTML = '<div class="toss-card p-6 text-center text-muted">데몬 상태 불러오는 중...</div>';

    try {
        const res = await fetch('api.php?action=status');
        const json = await res.json();
        if (configTab !== 'global' || !content.isConnected) return;
        const prog = json.programstatus || {};
        AppState.cachedData.programStatus = prog;

        const notifOn = (prog.enable_notifications == '1');
        const svcChecksOn = (prog.active_service_checks_enabled == '1');
        const hostChecksOn = (prog.active_host_checks_enabled == '1');
        const flapOn = (prog.enable_flap_detection == '1');
        const eventHandlersOn = (prog.enable_event_handlers == '1');
        const hostgroups = AppState.cachedData.hostgroupsConfig || [];

        content.innerHTML = `
            <section class="toss-card mb-4">
                <div class="toss-card-header">
                    <h2 class="toss-card-title">알림 발송 상태</h2>
                    <button type="button" class="btn btn-secondary btn-sm" data-refresh-delivery onclick="loadNotificationDeliveryStatus(this)">발송 상태 새로고침</button>
                </div>
                <div class="toss-card-body delivery-status-grid" data-delivery-status aria-live="polite">발송 상태 불러오는 중…</div>
            </section>
            <!-- 전역 알람 발송 제어 -->
            <div class="toss-card mb-4">
                <div class="toss-card-header">
                    <div class="toss-card-title">
                        <span>전역 알람 발송 제어 (System Notifications)</span>
                    </div>
                    <span class="pill ${notifOn ? 'pill-ok' : 'pill-crit'}">
                        ${notifOn ? '알람 발송 중 (ACTIVE)' : '전체 알람 중지됨 (DISABLED)'}
                    </span>
                </div>
                <div class="toss-card-body">
                    <p class="text-sub mb-4" style="line-height: 1.6;">
                        Nagios 코어 전체의 알람(이메일, SMS, 메신저 등) 발송 프로세스를 일괄 제어합니다.<br>
                        전체 시스템 점검 또는 IDC 작업 시 불필요한 알람 폭주를 방지할 수 있습니다.
                    </p>
                    <div style="display: flex; gap: 12px; flex-wrap: wrap;">
                        <button class="btn btn-danger" onclick="triggerGlobalAction('disable_notifications', '전체 알람을 비활성화하시겠습니까?')" ${!notifOn ? 'disabled' : ''}>
                            전체 알람 끄기 (DISABLE_NOTIFICATIONS)
                        </button>
                        <button class="btn btn-primary" onclick="triggerGlobalAction('enable_notifications', '전체 알람을 다시 활성화하시겠습니까?')" ${notifOn ? 'disabled' : ''}>
                            전체 알람 켜기 (ENABLE_NOTIFICATIONS)
                        </button>
                    </div>
                </div>
            </div>

            <!-- 액티브 체크 프로세스 제어 -->
            <div class="toss-card mb-4">
                <div class="toss-card-header">
                    <div class="toss-card-title">
                        <span>액티브 모니터링 체크 프로세스 제어</span>
                    </div>
                </div>
                <div class="toss-card-body">
                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
                        <div style="border: 1px solid var(--toss-border); border-radius: 12px; padding: 16px; background: var(--toss-card, #fff);">
                            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                                <strong style="font-size: 14px;">서비스 액티브 체크</strong>
                                <span class="pill ${svcChecksOn ? 'pill-ok' : 'pill-warn'}">${svcChecksOn ? '실행 중' : '중지됨'}</span>
                            </div>
                            <p class="text-sub" style="font-size: 12px; margin-bottom: 14px;">전체 5,600+ 서비스의 주기적 점검 프로세스를 시작하거나 중단합니다.</p>
                            <div style="display: flex; gap: 8px;">
                                <button class="btn btn-secondary btn-sm" onclick="triggerGlobalAction('stop_checks', '전체 서비스/호스트 체크를 일시 중지하시겠습니까?')" ${!svcChecksOn ? 'disabled' : ''}>체크 중지</button>
                                <button class="btn btn-primary btn-sm" onclick="triggerGlobalAction('start_checks', '전체 서비스/호스트 체크를 시작하시겠습니까?')" ${svcChecksOn ? 'disabled' : ''}>체크 시작</button>
                            </div>
                        </div>

                        <div style="border: 1px solid var(--toss-border); border-radius: 12px; padding: 16px; background: var(--toss-card, #fff);">
                            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                                <strong style="font-size: 14px;">플랩 감지 (Flap Detection)</strong>
                                <span class="pill ${flapOn ? 'pill-ok' : 'pill-pending'}">${flapOn ? '사용 중' : '미사용'}</span>
                            </div>
                            <p class="text-sub" style="font-size: 12px; margin-bottom: 14px;">상태가 빈번히 바뀌는 플래핑 호스트에 대한 과도한 알람 발생을 억제합니다.</p>
                            <div style="display: flex; gap: 8px;">
                                <button class="btn btn-secondary btn-sm" onclick="triggerGlobalAction('disable_flap_detection', '플랩 감지를 비활성화하시겠습니까?')" ${!flapOn ? 'disabled' : ''}>기능 끄기</button>
                                <button class="btn btn-primary btn-sm" onclick="triggerGlobalAction('enable_flap_detection', '플랩 감지를 활성화하시겠습니까?')" ${flapOn ? 'disabled' : ''}>기능 켜기</button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>


        `;
        loadNotificationDeliveryStatus(content.querySelector('[data-refresh-delivery]'));
    } catch (e) {
        if (configTab !== 'global' || !content.isConnected) return;
        content.innerHTML = `<div class="toss-card p-6 text-center text-red-600">오류: ${e.message}</div>`;
    }
}

async function triggerGlobalAction(action, confirmMsg) {
    if (!confirm(confirmMsg)) return;

    try {
        const res = await fetch('api.php?action=global_action', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ global_action: action })
        });
        const json = await res.json();
        if (json.success) {
            showToast('전역 명령 실행 완료', json.message, 'success');
            setTimeout(() => {
                if (configTab === 'global' && AppState.currentTab === 'config') renderGlobalControlsPanel();
            }, 500);
            loadTacticalSummary();
        } else {
            showToast('명령 실행 실패', json.message, 'error');
        }
    } catch (e) {
        showToast('통신 오류', e.message, 'error');
    }
}

async function submitHostgroupGlobalDowntime(e) {
    e.preventDefault();
    const hg = document.getElementById('globalDowntimeHg').value;
    const duration = parseInt(document.getElementById('globalDowntimeDuration').value, 10);
    const comment = document.getElementById('globalDowntimeComment').value.trim();

    if (!hg) {
        alert('호스트그룹을 선택해주세요.');
        return;
    }

    if (!confirm(`호스트그룹 '${hg}'의 모든 호스트 및 소속 서비스에 대해 다운타임을 일괄 예약하시겠습니까?`)) {
        return;
    }

    try {
        const res = await fetch('api.php?action=global_action', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                global_action: 'schedule_hostgroup_downtime',
                params: {
                    hostgroup: hg,
                    duration_seconds: duration,
                    comment: comment
                }
            })
        });
        const json = await res.json();
        if (json.success) {
            showToast('다운타임 일괄 예약 완료', json.message, 'success');
            switchTab('downtimes');
        } else {
            showToast('예약 실패', json.message, 'error');
        }
    } catch (err) {
        showToast('오류', err.message, 'error');
    }
}

/* --- Audit Logs & Rollback (Requirement 7) --- */

let auditPage = 1;
let auditSearch = '';

async function renderAuditLogsPanel() {
    const content = document.getElementById('configSubTabContent');
    content.innerHTML = `
        <div class="filter-bar config-list-toolbar">
            <button class="btn btn-secondary btn-sm" onclick="renderAuditLogsPanel()">새로고침</button>
            <div class="config-toolbar-search">
                <div class="search-input-wrap">
                    <span class="search-icon">
                        <svg class="svg-icon" style="width:13px; height:13px;" viewBox="0 0 24 24"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                    </span>
                    <input type="text" id="auditSearchInput" class="search-input" placeholder="작업자, 작업 유형, 대상 검색..."
                        value="${escapeHtml(auditSearch)}"
                        onkeydown="if(event.key==='Enter') applyAuditSearch()">
                </div>
                <button class="btn btn-primary btn-sm" onclick="applyAuditSearch()">검색</button>
            </div>
        </div>

        <div class="toss-card">
            <div class="toss-card-header">
                <div class="toss-card-title">
                    <span>작업 감사 로그 및 원복(Rollback)</span>
                </div>
                <span id="auditTotalCount" class="text-sub font-semibold" style="font-size: 13px;"></span>
            </div>
            <div class="toss-table-wrap">
                <table class="toss-table">
                    <thead>
                        <tr>
                            <th style="width: 160px;">일시</th>
                            <th style="width: 100px;">작업자</th>
                            <th>작업 내용</th>
                            <th>대상 요약</th>
                            <th>사유 / 옵션</th>
                            <th>상태</th>
                            <th style="width: 110px;">관리</th>
                        </tr>
                    </thead>
                    <tbody id="auditTableBody">
                        <tr><td colspan="7" class="text-center p-8 text-muted">감사 로그 로딩 중...</td></tr>
                    </tbody>
                </table>
            </div>
            <div class="toss-card-body" id="auditPagination"></div>
        </div>
    `;

    loadAuditLogsData();
}

async function loadAuditLogsData() {
    const tbody = document.getElementById('auditTableBody');
    const totalEl = document.getElementById('auditTotalCount');

    try {
        const query = new URLSearchParams({
            action: 'get_audit_logs',
            page: auditPage,
            limit: 20,
            search: auditSearch
        });
        const res = await fetch(`api.php?${query.toString()}`);
        const json = await res.json();
        if (!json.success) return;

        if (totalEl) totalEl.textContent = `총 ${json.total.toLocaleString()}건의 작업 기록`;

        if (!json.items || json.items.length === 0) {
            tbody.innerHTML = `<tr><td colspan="7" class="text-center p-8 text-muted">기록된 감사 로그가 없습니다.</td></tr>`;
            return;
        }

        tbody.innerHTML = json.items.map(log => {
            const isReverted = (log.status === 'reverted');
            const targetNames = (log.targets || []).map(target => {
                const subject = [target.host_name, target.service_description].filter(Boolean).join(' / ');
                if (target.downtime_id != null) return `${subject || '대상 확인 불가'} · 다운타임 #${target.downtime_id}`;
                if (target.comment_id != null) return `${subject || '대상 확인 불가'} · 메모 #${target.comment_id}`;
                return target.name || subject;
            }).filter(Boolean);
            const targetDisplay = targetNames.length > 3
                ? `<details><summary>${escapeHtml(targetNames.slice(0, 3).join(', '))} 외 ${targetNames.length - 3}건</summary>
                    <ul style="max-height:240px;overflow:auto;padding-inline-start:16px;">${targetNames.map(name => `<li>${escapeHtml(name)}</li>`).join('')}</ul></details>`
                : escapeHtml(targetNames.join(', ') || '전역 작업');
            const paramDetails = log.params?.comment ||
                (log.params?.check_period ? `점검:${log.params.check_period}, 알림:${log.params.notification_period}` : '') ||
                (log.params?.duration_min ? `${log.params.duration_min}분 다운타임` : '') ||
                (log.params?.command_line ? `${log.params.command_line.slice(0, 35)}...` : '') || '-';

            return `
                <tr>
                    <td class="font-mono text-xs text-sub">${log.datetime}</td>
                    <td class="font-bold">${escapeHtml(log.user || '-')}</td>
                    <td>
                        <span class="font-semibold text-blue-600">${escapeHtml(log.action_label || log.action_type)}</span>
                    </td>
                    <td class="font-mono text-xs" style="max-width: 300px; overflow-wrap:anywhere;">
                        ${targetDisplay}
                    </td>
                    <td class="text-xs truncate font-mono" style="max-width: 220px;" title="${escapeHtml(paramDetails)}">
                        ${escapeHtml(paramDetails)}
                    </td>
                    <td>
                        ${isReverted
                            ? `<span class="pill pill-pending" style="font-size: 11px;">원복됨 (${(function(r){
                                if (!r) return '';
                                if (typeof r === 'number') {
                                    const d = new Date(r * 1000);
                                    return String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');
                                }
                                return String(r).slice(11, 16);
                            })(log.reverted_at)})</span>`
                            : `<span class="pill pill-ok" style="font-size: 11px;">적용 완료</span>`}
                    </td>
                    <td>
                        ${log.can_rollback && !isReverted
                            ? `<button class="btn btn-secondary btn-sm" onclick="rollbackAuditItem('${log.id}', '${escapeHtml(log.action_label || log.action_type)}')">원복 실행</button>`
                            : `<span class="text-sub font-mono text-xs">-</span>`}
                    </td>
                </tr>
            `;
        }).join('');

        renderPagination('auditPagination', json.page, json.total_pages, (p) => {
            auditPage = p;
            loadAuditLogsData();
        });
    } catch (e) {
        tbody.innerHTML = `<tr><td colspan="7" class="text-center p-6 text-red-600">감사 로그 로딩 실패: ${e.message}</td></tr>`;
    }
}

function applyAuditSearch() {
    const input = document.getElementById('auditSearchInput');
    auditSearch = (input ? input.value : '').trim();
    auditPage = 1;
    loadAuditLogsData();
}

async function rollbackAuditItem(auditId, actionLabel) {
    if (!confirm(`'${actionLabel}' 작업을 이전 상태로 원복하시겠습니까?`)) {
        return;
    }

    try {
        const res = await fetch('api.php?action=rollback_audit_action', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ audit_id: auditId })
        });
        const json = await res.json();
        if (json.success) {
            showToast('원복 완료', json.message, 'success');
            loadAuditLogsData();
            loadTacticalSummary();
            if (AppState.currentView === 'downtimes') {
                loadDowntimesView();
            } else if (AppState.currentView === 'hosts') {
                loadHostsData();
            } else if (AppState.currentView === 'services') {
                loadServicesData();
            }
        } else {
            showToast('원복 실패', json.message, 'error');
        }
    } catch (e) {
        showToast('통신 오류', e.message, 'error');
    }
}

function renderVerifyReloadPanel() {
    const content = document.getElementById('configSubTabContent');
    content.innerHTML = `
        <div class="toss-card">
            <div class="toss-card-header">
                <div class="toss-card-title">
                    <span>Nagios 설정 사전 검증 및 서비스 리로드</span>
                </div>
            </div>
            <div class="toss-card-body">
                <p class="text-sub mb-4">
                    웹에서 추가/수정한 모든 설정은 사전 검증(Pre-flight Check)을 거쳐 오류 발생 시 자동 롤백됩니다.<br>
                    수동으로 전체 설정 정합성을 검사하거나 서비스를 갱신하려면 아래 버튼을 실행하세요.
                </p>
                <div style="display: flex; gap: 16px; margin-top: 20px; margin-bottom: 24px; flex-wrap: wrap;">
                    <button class="btn btn-secondary" style="padding: 10px 24px; font-size: 14px;" onclick="runManualVerify()">
                        사전 검증 (Pre-flight Check) 실행
                    </button>
                    <button class="btn btn-primary" style="padding: 10px 24px; font-size: 14px;" onclick="runManualReload()">
                        Nagios 데몬 리로드 (Reload Service)
                    </button>
                </div>
                <div id="verifyOutputBox" style="display: none; background: #0f172a; color: #f8fafc; border-radius: 12px; padding: 16px; font-family: monospace; font-size: 12px; max-height: 400px; overflow-y: auto;"></div>
            </div>
        </div>
    `;
}

async function runManualVerify() {
    const box = document.getElementById('verifyOutputBox');
    box.style.display = 'block';
    box.textContent = 'Nagios 사전 검증 실행 중 (/usr/sbin/nagios -v /etc/nagios/nagios.cfg)...';

    try {
        const res = await fetch('api.php?action=verify_config', { method: 'POST' });
        const json = await res.json();
        box.textContent = json.output || '결과 없음';
        if (json.valid) {
            showToast('검증 성공', 'Nagios 설정에 이상이 없습니다 (Total Errors: 0).', 'success');
        } else {
            showToast('검증 오류', '설정 파일에 오류가 감지되었습니다.', 'error');
        }
    } catch (e) {
        box.textContent = '오류: ' + e.message;
    }
}

async function runManualReload() {
    if (!confirm('Nagios 서비스를 리로드하시겠습니까?')) return;
    try {
        const res = await fetch('api.php?action=reload_nagios', { method: 'POST' });
        const json = await res.json();
        if (json.success) {
            showToast('리로드 성공', json.message, 'success');
        } else {
            showToast('리로드 실패', json.message, 'error');
        }
    } catch (e) {
        showToast('통신 오류', e.message, 'error');
    }
}
