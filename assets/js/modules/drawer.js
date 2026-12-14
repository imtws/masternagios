/* =========================================================================
 * SLIDE-IN HOST CONFIGURATION DRAWER
 * ========================================================================= */
let currentDrawerHostData = null;
let currentDrawerSelectedHostgroups = [];

async function openHostConfigDrawer(hostName, serviceDesc = null) {
    let drawer = document.getElementById('hostConfigDrawer');
    if (!drawer) {
        drawer = document.createElement('div');
        drawer.id = 'hostConfigDrawer';
        drawer.className = 'drawer-overlay';
        drawer.onclick = function(e) { if (e.target === this) closeHostConfigDrawer(); };
        document.body.appendChild(drawer);
    }

    // Show loading state in drawer
    drawer.innerHTML = `
        <div class="drawer-panel">
            <div class="drawer-header">
                <div class="drawer-title-area">
                    <div class="drawer-title">
                        <svg class="svg-icon" viewBox="0 0 24 24" style="width: 18px; height: 18px;"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"></path></svg>
                        <span>호스트 설정 편집</span>
                    </div>
                    <div class="drawer-subtitle font-mono">${escapeHtml(hostName)}</div>
                </div>
                <button type="button" class="drawer-close-btn" onclick="closeHostConfigDrawer()" title="닫기">
                    <svg class="svg-icon" viewBox="0 0 24 24" style="width: 20px; height: 20px;"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
                </button>
            </div>
            <div class="drawer-body" style="display:flex;align-items:center;justify-content:center;color:var(--toss-text-sub);height:200px;">
                설정 데이터 로딩 중...
            </div>
        </div>
    `;
    drawer.style.display = 'flex'; drawer.classList.add('show');

    // Ensure templates and hostgroups cache are loaded
    await loadTemplatesAndHostsCache();

    try {
        const res = await fetch('api.php?action=get_host_config', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ host_name: hostName })
        });
        const json = await res.json();
        if (!json.success || !json.host) {
            drawer.querySelector('.drawer-body').innerHTML = `
                <div class="text-center text-red-600 p-6">
                    <div class="font-bold">설정을 불러올 수 없습니다.</div>
                    <div class="mt-2 text-sm">${escapeHtml(json.message || '알 수 없는 오류')}</div>
                </div>
            `;
            return;
        }

        currentDrawerHostData = json.host;
        currentDrawerSelectedHostgroups = [...(json.host.hostgroups || [])];
        renderDrawerContent(json.host);
        if (serviceDesc !== null) {
            const index = (json.host.services || []).findIndex(service => service.service_description === serviceDesc);
            if (index >= 0) editDrawerServiceAt(index);
            else showToast('서비스 설정을 찾을 수 없습니다', '이 호스트 파일에 개별 서비스 설정이 없습니다.', 'warning');
        }
    } catch (e) {
        drawer.querySelector('.drawer-body').innerHTML = `
            <div class="text-center text-red-600 p-6">네트워크 오류: ${escapeHtml(e.message)}</div>
        `;
    }
}

function closeHostConfigDrawer() {
    const drawer = document.getElementById('hostConfigDrawer');
    if (drawer) { drawer.classList.remove('show'); drawer.style.display = 'none'; }
    currentDrawerHostData = null;
}

function renderDrawerContent(h) {
    const drawer = document.getElementById('hostConfigDrawer');
    if (!drawer) return;

    const templates = AppState.cachedData.templates?.host_templates || ['check-host-22', 'check-host-3389', 'linux-server', 'windows-server'];
    const currentUse = (h.use || 'linux-server').replace(/;.*$/, '').trim();
    const hostgroups = AppState.cachedData.hostgroupsConfig || [];
    const services = h.services || [];

    drawer.innerHTML = `
        <div class="drawer-panel">
            <div class="drawer-header">
                <div class="drawer-title-area">
                    <div class="drawer-title">
                        <svg class="svg-icon" viewBox="0 0 24 24" style="width: 18px; height: 18px;"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"></path></svg>
                        <span>호스트 설정 편집</span>
                    </div>
                    <div class="drawer-subtitle font-mono">
                        ${escapeHtml(h.host_name)} &middot; <span style="color:var(--toss-blue-text, #0284c7);font-weight:600;">Monitor/${escapeHtml(h.folder || 'viewnagios')}</span>
                    </div>
                </div>
                <button type="button" class="drawer-close-btn" onclick="closeHostConfigDrawer()" title="닫기">
                    <svg class="svg-icon" viewBox="0 0 24 24" style="width: 20px; height: 20px;"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
                </button>
            </div>

            <div class="drawer-body">
                <form id="drawerHostForm" onsubmit="event.preventDefault(); submitHostDrawerEdit();">
                    <!-- 기본 정보 -->
                    <div class="drawer-section">
                        <div class="drawer-section-title">기본 정보</div>
                        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">
                            <div class="modal-form-group">
                                <label class="modal-form-label">호스트 이름 (host_name)</label>
                                <input type="text" id="drawerHostName" class="modal-input font-mono" value="${escapeHtml(h.host_name)}" readonly style="background:var(--toss-bg, #f1f5f9);font-weight:700;">
                            </div>
                            <div class="modal-form-group">
                                <label class="modal-form-label">별칭 (Alias)</label>
                                <input type="text" id="drawerHostAlias" class="modal-input" value="${escapeHtml(h.alias || '')}" required>
                            </div>
                        </div>

                        <div class="modal-form-group" style="margin-top:10px;">
                            <label class="modal-form-label">IP 주소 / 도메인 (Address) *</label>
                            <input type="text" id="drawerHostAddr" class="modal-input font-mono" value="${escapeHtml(h.address || '')}" required>
                        </div>

                        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-top:10px;">
                            <div class="modal-form-group">
                                <label class="modal-form-label">호스트 템플릿 (use)</label>
                                <select id="drawerHostTemplate" class="modal-input font-mono">
                                    ${templates.map(t => `<option value="${escapeHtml(t)}" ${t === currentUse ? 'selected' : ''}>${escapeHtml(t)}</option>`).join('')}
                                </select>
                            </div>
                            <div class="modal-form-group">
                                <label class="modal-form-label">체크 커맨드 (check_command)</label>
                                <input type="text" id="drawerHostCheckCmd" class="modal-input font-mono" value="${escapeHtml(h.check_command || '')}" placeholder="예: check-host-alive">
                            </div>
                        </div>

                        <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:10px;margin-top:10px;">
                            <div class="modal-form-group">
                                <label class="modal-form-label">점검 주기 (분)</label>
                                <input type="number" id="drawerHostCheckIntv" class="modal-input" min="1" value="${escapeHtml(h.check_interval || 1)}">
                            </div>
                            <div class="modal-form-group">
                                <label class="modal-form-label">재시도 주기 (분)</label>
                                <input type="number" id="drawerHostRetryIntv" class="modal-input" min="1" value="${escapeHtml(h.retry_interval || 1)}">
                            </div>
                            <div class="modal-form-group">
                                <label class="modal-form-label">최대 시도 횟수</label>
                                <input type="number" id="drawerHostMaxAttempts" class="modal-input" min="1" value="${escapeHtml(h.max_check_attempts || 3)}">
                            </div>
                        </div>

                        <div class="modal-form-group" style="margin-top:10px;">
                            <label style="display:flex;align-items:center;gap:8px;font-size:13px;cursor:pointer;">
                                <input type="checkbox" id="drawerHostNotifEnabled" class="custom-checkbox" ${h.notifications_enabled !== '0' && h.notifications_enabled !== 0 ? 'checked' : ''}>
                                <span>장애 알람 발송 활성화 (notifications_enabled)</span>
                            </label>
                        </div>
                    </div>

                    <!-- 소속 호스트그룹 -->
                    <div class="drawer-section" style="margin-top:16px;">
                        <div class="drawer-section-title">
                            <span>소속 호스트그룹</span>
                            <span class="text-xs text-sub">${currentDrawerSelectedHostgroups.length}개 그룹 소속</span>
                        </div>
                        <div id="drawerHostgroupTags" class="drawer-tag-container">
                            <!-- rendered dynamically -->
                        </div>
                        <div style="display:flex;gap:8px;">
                            <input type="text" id="drawerHgPickerInput" list="drawerHgPickerDatalist" class="modal-input font-mono" placeholder="호스트그룹 검색 후 선택하여 추가">
                            <datalist id="drawerHgPickerDatalist">
                                ${hostgroups.map(g => `<option value="${escapeHtml(g.hostgroup_name)}">${escapeHtml(g.alias || '')}</option>`).join('')}
                            </datalist>
                            <button type="button" class="btn btn-secondary btn-sm" onclick="addDrawerHostgroupTagFromInput()" style="white-space:nowrap;padding:0 12px;">추가</button>
                        </div>
                    </div>

                    <!-- 등록된 서비스 목록 -->
                    <div class="drawer-section" style="margin-top:16px;">
                        <div class="drawer-section-title">
                            <span>등록된 서비스 목록 (${services.length}개)</span>
                            <button type="button" class="btn btn-secondary btn-sm" onclick="toggleDrawerAddServiceForm()" style="font-size:11.5px;padding:2px 8px;">+ 서비스 추가</button>
                        </div>

                        <!-- 인라인 서비스 추가 폼 -->
                        <div id="drawerAddServiceBox" style="display:none;background:var(--toss-card, #ffffff);border:1px solid var(--toss-border, #cbd5e1);border-radius:8px;padding:12px;margin-bottom:12px;">
                            <div id="drawerAddServiceTitle" style="font-weight:700;font-size:13px;margin-bottom:8px;color:var(--toss-blue);">새 서비스 추가</div>
                            <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;">
                                <input type="text" id="drawerNewSvcDesc" class="modal-input" placeholder="서비스 이름 (예: HTTP Port 80)">
                                <input type="text" id="drawerNewSvcCmd" class="modal-input font-mono" placeholder="체크 명령어 (예: check_http)">
                            </div>
                            <div class="modal-form-group" style="margin-top:8px;">
                                <label class="modal-form-label" for="drawerSvcCheckIntv">서비스 점검 주기 (분)</label>
                                <input type="number" id="drawerSvcCheckIntv" class="modal-input" min="0" step="any" placeholder="비워두면 템플릿 값 사용">
                            </div>
                            <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:8px;">
                                <button type="button" class="btn btn-secondary btn-sm" onclick="resetDrawerServiceForm('${escapeHtml(h.host_name)}')">취소</button>
                                <button type="button" id="drawerSaveSvcBtn" class="btn btn-primary btn-sm" onclick="submitDrawerSaveService('${escapeHtml(h.host_name)}', false)">서비스 등록</button>
                            </div>
                        </div>

                        ${services.length === 0 ? '<div class="text-sub text-center p-4 text-xs">등록된 개별 서비스가 없습니다.</div>' : `
                            <div id="drawerServiceActions" class="drawer-service-actions" hidden>
                                <span id="drawerServiceCount" role="status"></span>
                                <button type="button" class="btn btn-secondary btn-sm" id="drawerEditSelectedService" onclick="editDrawerServiceAt(getDrawerServiceSelection()[0])">설정 편집</button>
                                <button type="button" class="btn btn-danger btn-sm" onclick="deleteDrawerServices()">삭제</button>
                            </div>
                            <table class="drawer-svc-table">
                                <thead>
                                    <tr>
                                        <th><input type="checkbox" class="custom-checkbox" id="drawerSelectAllServices" aria-label="개별 서비스 모두 선택" onchange="selectAllDrawerServices(this.checked)"></th>
                                        <th>서비스 이름</th>
                                        <th>명령어</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    ${services.map((s, index) => `
                                        <tr class="selectable-row">
                                            <td><input type="checkbox" class="custom-checkbox" data-drawer-service="${index}"
                                                aria-label="${escapeHtml(s.service_description)} 선택" onchange="highlightRow(this); updateDrawerServiceActions()"></td>
                                            <td><button type="button" class="config-name-link font-bold" onclick="editDrawerServiceAt(${index})">${escapeHtml(s.service_description)}</button></td>
                                            <td class="font-mono text-xs" style="color:var(--toss-text-sub);">${escapeHtml(s.check_command)}</td>
                                        </tr>
                                    `).join('')}
                                </tbody>
                            </table>
                        `}
                    </div>
                </form>
            </div>

            <div class="drawer-footer">
                <button type="button" class="btn btn-secondary" onclick="closeHostConfigDrawer()">취소</button>
                <button type="button" id="drawerSaveBtn" class="btn btn-primary" onclick="submitHostDrawerEdit()">변경사항 저장 및 반영</button>
            </div>
        </div>
    `;

    renderDrawerHostgroupsTags();
}

function renderDrawerHostgroupsTags() {
    const container = document.getElementById('drawerHostgroupTags');
    if (!container) return;

    if (currentDrawerSelectedHostgroups.length === 0) {
        container.innerHTML = '<span class="text-sub text-xs">소속된 호스트그룹이 없습니다.</span>';
        return;
    }

    container.innerHTML = currentDrawerSelectedHostgroups.map(name => `
        <span class="drawer-tag">
            <span>${escapeHtml(name)}</span>
            <span class="drawer-tag-remove" onclick="removeDrawerHostgroupTag('${escapeHtml(name)}')">&times;</span>
        </span>
    `).join('');
}

function addDrawerHostgroupTagFromInput() {
    const input = document.getElementById('drawerHgPickerInput');
    if (!input) return;
    const val = input.value.trim();
    if (!val) return;
    if (!currentDrawerSelectedHostgroups.includes(val)) {
        currentDrawerSelectedHostgroups.push(val);
        renderDrawerHostgroupsTags();
    }
    input.value = '';
}

function removeDrawerHostgroupTag(name) {
    currentDrawerSelectedHostgroups = currentDrawerSelectedHostgroups.filter(n => n !== name);
    renderDrawerHostgroupsTags();
}

function toggleDrawerAddServiceForm() {
    const el = document.getElementById('drawerAddServiceBox');
    if (!el) return;
    el.style.display = (el.style.display === 'none') ? 'block' : 'none';
}

async function submitDrawerNewService(hostName) {
    const desc = document.getElementById('drawerNewSvcDesc').value.trim();
    const cmd = document.getElementById('drawerNewSvcCmd').value.trim();
    if (!desc || !cmd) {
        showToast('서비스 이름과 명령어를 모두 입력해주세요.', 'error');
        return;
    }

    showToast(`'${desc}' 서비스 등록 및 검증 중...`, 'info');
    try {
        const res = await fetch('api.php?action=save_service', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                host_name: hostName,
                service_description: desc,
                check_command: cmd,
                use: 'generic-service'
            })
        });
        const json = await res.json();
        if (json.success) {
            showToast(json.message, 'success');
            openHostConfigDrawer(hostName);
            if (AppState.currentTab === 'hosts') loadHostsView();
            else if (AppState.currentTab === 'hostgroups') loadHostgroupsView();
        } else {
            showToast(json.message || '서비스 등록 실패', 'error');
        }
    } catch (e) {
        showToast('네트워크 오류: ' + e.message, 'error');
    }
}

function getDrawerServiceSelection() {
    return Array.from(document.querySelectorAll('[data-drawer-service]:checked'), input => Number(input.dataset.drawerService));
}

function updateDrawerServiceActions() {
    const count = getDrawerServiceSelection().length;
    const total = document.querySelectorAll('[data-drawer-service]').length;
    const selectAll = document.getElementById('drawerSelectAllServices');
    selectAll.checked = count === total;
    selectAll.indeterminate = count > 0 && count < total;
    document.getElementById('drawerServiceActions').hidden = count === 0;
    document.getElementById('drawerServiceCount').textContent = `서비스 ${count}개 선택됨`;
    document.getElementById('drawerEditSelectedService').hidden = count !== 1;
}

function selectAllDrawerServices(checked) {
    document.querySelectorAll('[data-drawer-service]').forEach(input => {
        input.checked = checked;
        highlightRow(input);
    });
    updateDrawerServiceActions();
}

function editDrawerServiceAt(index) {
    const service = currentDrawerHostData?.services?.[index];
    if (service) editServiceInDrawer(currentDrawerHostData.host_name, service.service_description, service.check_command);
}

function deleteDrawerServices() {
    const host = currentDrawerHostData;
    const targets = getDrawerServiceSelection().map(index => ({
        type: 'service',
        host_name: host.host_name,
        service_description: host.services[index].service_description
    }));
    openConfigDeleteDialog(targets, () => {
        loadCurrentTabData();
        if (currentDrawerHostData?.host_name === host.host_name) openHostConfigDrawer(host.host_name);
    });
}

async function submitHostDrawerEdit() {
    if (!currentDrawerHostData) return;
    const btn = document.getElementById('drawerSaveBtn');
    if (btn) {
        btn.disabled = true;
        btn.textContent = '검증 및 반영 중...';
    }

    const hostName = document.getElementById('drawerHostName').value.trim();
    const alias = document.getElementById('drawerHostAlias').value.trim();
    const address = document.getElementById('drawerHostAddr').value.trim();
    const template = document.getElementById('drawerHostTemplate').value.trim();
    const checkCmd = document.getElementById('drawerHostCheckCmd').value.trim();
    const checkIntv = parseInt(document.getElementById('drawerHostCheckIntv').value, 10) || 1;
    const retryIntv = parseInt(document.getElementById('drawerHostRetryIntv').value, 10) || 1;
    const maxAttempts = parseInt(document.getElementById('drawerHostMaxAttempts').value, 10) || 3;
    const notifEnabled = document.getElementById('drawerHostNotifEnabled').checked ? 1 : 0;

    const payload = {
        is_edit: true,
        host_name: hostName,
        alias: alias,
        address: address,
        use: template,
        check_command: checkCmd,
        check_interval: checkIntv,
        retry_interval: retryIntv,
        max_check_attempts: maxAttempts,
        notifications_enabled: notifEnabled,
        hostgroups: currentDrawerSelectedHostgroups
    };

    try {
        const res = await fetch('api.php?action=save_host', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });
        const json = await res.json();
        if (json.success) {
            showToast(json.message, 'success');
            closeHostConfigDrawer();
            if (AppState.currentTab === 'hosts') loadHostsView();
            else if (AppState.currentTab === 'hostgroups') loadHostgroupsView();
            else if (AppState.currentTab === 'config') loadConfigView();
        } else {
            showToast(json.message || '호스트 수정 실패', 'error');
            if (btn) {
                btn.disabled = false;
                btn.textContent = '변경사항 저장 및 반영';
            }
        }
    } catch (e) {
        showToast('네트워크 오류: ' + e.message, 'error');
        if (btn) {
            btn.disabled = false;
            btn.textContent = '변경사항 저장 및 반영';
        }
    }
}


let editingServiceOriginalDesc = null;

function editServiceInDrawer(hostName, serviceDesc, checkCmd) {
    const box = document.getElementById("drawerAddServiceBox");
    if (!box) return;
    box.style.display = "block";

    const titleEl = document.getElementById("drawerAddServiceTitle");
    if (titleEl) titleEl.textContent = "서비스 편집";

    const descInput = document.getElementById("drawerNewSvcDesc");
    const cmdInput = document.getElementById("drawerNewSvcCmd");
    const saveBtn = document.getElementById("drawerSaveSvcBtn");

    if (descInput) descInput.value = serviceDesc;
    if (cmdInput) cmdInput.value = checkCmd;

    const service = currentDrawerHostData?.services?.find(item => item.service_description === serviceDesc);
    document.getElementById("drawerSvcCheckIntv").value = service?.check_interval ?? "";
    editingServiceOriginalDesc = serviceDesc;

    if (saveBtn) {
        saveBtn.textContent = "저장 및 반영";
        saveBtn.onclick = function() { submitDrawerSaveService(hostName, true); };
    }

    descInput.focus();
}

function resetDrawerServiceForm(hostName) {
    editingServiceOriginalDesc = null;
    const box = document.getElementById("drawerAddServiceBox");
    if (!box) return;
    box.style.display = "none";

    const titleEl = document.getElementById("drawerAddServiceTitle");
    if (titleEl) titleEl.textContent = "새 서비스 추가";

    const descInput = document.getElementById("drawerNewSvcDesc");
    const cmdInput = document.getElementById("drawerNewSvcCmd");
    const saveBtn = document.getElementById("drawerSaveSvcBtn");

    if (descInput) descInput.value = "";
    if (cmdInput) cmdInput.value = "";
    document.getElementById("drawerSvcCheckIntv").value = "";

    if (saveBtn) {
        saveBtn.textContent = "서비스 등록";
        saveBtn.onclick = function() { submitDrawerSaveService(hostName, false); };
    }
}

async function submitDrawerSaveService(hostName, isEdit = false) {
    const desc = document.getElementById("drawerNewSvcDesc").value.trim();
    const cmd = document.getElementById("drawerNewSvcCmd").value.trim();
    if (!desc || !cmd) {
        showToast("서비스 이름과 명령어를 모두 입력해주세요.", "error");
        return;
    }

    const interval = document.getElementById("drawerSvcCheckIntv");
    if (!interval.reportValidity()) return;

    const actionText = isEdit ? "서비스 편집" : "서비스 등록";
    showToast(`'${desc}' ${actionText} 및 검증 중...`, "info");
    try {
        const payload = {
            host_name: hostName,
            service_description: desc,
            check_command: cmd,
            check_interval: interval.value,
            is_edit: isEdit ? 1 : 0
        };
        if (isEdit && editingServiceOriginalDesc) {
            payload.original_service_description = editingServiceOriginalDesc;
        }

        const res = await fetch("api.php?action=save_service", {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify(payload)
        });
        const json = await res.json();
        if (json.success) {
            showToast(json.message || `${actionText} 완료`, "success");
            resetDrawerServiceForm(hostName);
            openHostConfigDrawer(hostName);
            if (AppState.currentTab === "hosts") loadHostsView();
            else if (AppState.currentTab === "hostgroups") loadHostgroupsView();
        } else {
            showToast(json.message || `${actionText} 실패`, "error");
        }
    } catch (e) {
        showToast("네트워크 오류: " + e.message, "error");
    }
}
