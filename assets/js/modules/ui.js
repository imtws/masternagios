/* =========================================================================
 * AUTO REFRESH
 * ========================================================================= */

function initAutoRefresh() {
    // Auto-refresh is now configured in Settings > Global Controls
    // Load saved preference if any
    const savedInterval = parseInt(localStorage.getItem('viewnagios_refresh_interval') || '30', 10);
    AppState.autoRefreshInterval = isNaN(savedInterval) ? 30 : savedInterval;
    resetRefreshTimer();
}

function resetRefreshTimer() {
    if (AppState.refreshTimer) clearInterval(AppState.refreshTimer);
    if (AppState.countdownTimer) clearInterval(AppState.countdownTimer);

    // Persist the preference
    localStorage.setItem('viewnagios_refresh_interval', String(AppState.autoRefreshInterval));

    if (AppState.autoRefreshInterval <= 0) {
        updateRefreshBadge('일시 정지');
        return;
    }

    AppState.countdown = AppState.autoRefreshInterval;
    updateRefreshBadge(`${AppState.countdown}초`);

    AppState.countdownTimer = setInterval(() => {
        AppState.countdown--;
        if (AppState.countdown <= 0) {
            AppState.countdown = AppState.autoRefreshInterval;
            refreshAllData(true);
        }
        updateRefreshBadge(`${AppState.countdown}초`);
    }, 1000);
}

function updateRefreshBadge(text) {
    const badge = document.getElementById('autoRefreshCountdown');
    if (badge) badge.textContent = text;
}

function refreshAllData(silent = false) {
    loadTacticalSummary();
    if (silent && (
        AppState.currentTab === 'config'
        || AppState.selectedTargets.size > 0
        || document.querySelector('.modal-overlay.show, .drawer-overlay.show, dialog[open]')
        || (AppState.currentTab === 'downtimes' && document.querySelector('#view-downtimes tbody input:checked'))
    )) {
        return;
    }
    loadCurrentTabData(silent);
    if (!silent) {
        showToast('데이터 갱신 완료', '최신 모니터링 상태를 성공적으로 불러왔습니다.', 'success');
    }
}

/* =========================================================================
 * TOAST NOTIFICATIONS (Clean SVG, No Tacky Icons)
 * ========================================================================= */

// showToast()는 assets/js/common/toast.js (관리 화면과 같이 쓴다)

/* =========================================================================
 * CHECKBOX SELECTION & FLOATING BAR (Issue 4)
 * ========================================================================= */

function registerHostServiceCount(hostName, count) {
    if (!AppState.hostServiceMap) AppState.hostServiceMap = {};
    if (count !== undefined && count !== null) {
        AppState.hostServiceMap[hostName] = count;
    }
}

function toggleTargetSelection(key, type, hostName, serviceDesc = '', isChecked, notifEnabled = null, activeChecksEnabled = null) {
    if (isChecked) {
        if (AppState.currentTab === 'hostgroups'
            && AppState.selectedTargets.size > 0
            && (AppState.selectedTargets.values().next().value.type === 'hostgroup') !== (type === 'hostgroup')) {
            clearAllSelections();
            document.querySelectorAll('input[data-target-key]').forEach(input => {
                if (input.dataset.targetKey === key) input.checked = true;
            });
        }
        const input = document.querySelector(`input[data-target-key="${CSS.escape(key)}"]`);
        notifEnabled ??= input?.dataset.notificationsEnabled ?? null;
        activeChecksEnabled ??= input?.dataset.activeChecksEnabled ?? null;
        AppState.selectedTargets.set(key, {
            // 원격 명령을 보낼 서버 (선택 키 "host:<instance_id>::..."에서 꺼낸다)
            instance_id: mnKeyInstance(key),
            instance_name: input?.dataset.instanceName || '',
            type: type,
            host_name: hostName,
            service_description: serviceDesc,
            notifications_enabled: notifEnabled,
            active_checks_enabled: activeChecksEnabled
        });
    } else {
        AppState.selectedTargets.delete(key);
    }
    updateSelectAllCheckbox(type);
    updateFloatingActionBar();
}

function updateSelectAllCheckbox(type) {
    const selectAll = document.querySelector(`[data-select-all="${type}"]`);
    const table = selectAll?.closest('table');
    if (table) {
        const inputs = table.querySelectorAll(`[data-select-type="${type}"]`);
        const selected = table.querySelectorAll(`[data-select-type="${type}"]:checked`).length;
        selectAll.checked = selected > 0 && selected === inputs.length;
        selectAll.indeterminate = selected > 0 && selected < inputs.length;
    }
}

function updateFloatingActionBar() {
    const bar = document.getElementById('floatingActionBar');
    const counter = document.getElementById('selectedTargetsCount');
    const operations = document.getElementById('floatingOperations');
    const config = document.getElementById('floatingConfigActions');
    if (!bar) return;
    const settings = document.getElementById('floatingSettings');

    const downtimeCount = AppState.currentTab === 'downtimes' ? getDowntimeSelection('downtime').size : 0;
    const commentCount = AppState.currentTab === 'downtimes' ? getDowntimeSelection('comment').size : 0;
    const recordActions = document.getElementById('floatingRecordActions');
    recordActions.hidden = downtimeCount + commentCount === 0;
    document.getElementById('floatingCancelRecords').hidden = downtimeCount === 0;
    document.getElementById('floatingDeleteComments').hidden = commentCount === 0;

    if (AppState.selectedTargets.size === 0 && recordActions.hidden) {
        bar.classList.remove('show');
        bar.inert = true;
        settings.open = false;
        return;
    }

    bar.inert = false;
    if (!recordActions.hidden) {
        operations.hidden = config.hidden = settings.hidden = true;
        settings.open = false;
        counter.textContent = [downtimeCount && `다운타임 ${downtimeCount}건`, commentCount && `메모 ${commentCount}건`].filter(Boolean).join(', ') + ' 선택됨';
        bar.classList.add('show');
        return;
    }
    document.getElementById('floatingCancelServiceDowntime').hidden =
        !['services', 'hostgroups'].includes(AppState.currentTab) || !hasSelectedTargetDowntime();
    const groupSelection = AppState.selectedTargets.values().next().value?.type === 'hostgroup';
    operations.hidden = groupSelection;
    config.hidden = true; // MasterNagios: 원격 설정 편집·삭제는 지원하지 않는다
    settings.hidden = config.hidden;
    if (settings.hidden || groupSelection !== settings.hasAttribute('data-direct') || groupSelection) {
        settings.open = groupSelection && !settings.hidden;
    }
    settings.toggleAttribute('data-direct', groupSelection);
    document.getElementById('floatingEditConfig').hidden = AppState.selectedTargets.size !== 1;
    if (groupSelection) {
        counter.textContent = `호스트그룹 ${AppState.selectedTargets.size}개 선택됨`;
        bar.classList.add('show');
        return;
    }

    let hostCount = 0;
    let serviceCount = 0;
    let notifOffCount = 0;
    let notifOnCount = 0;
    let checkOffCount = 0;
    let checkOnCount = 0;

    AppState.selectedTargets.forEach(target => {
        if (target.type === 'host') hostCount++;
        else if (target.type === 'service') serviceCount++;

        if ([0, '0', false].includes(target.notifications_enabled)) notifOffCount++;
        else notifOnCount++;

        if ([0, '0', false].includes(target.active_checks_enabled)) checkOffCount++;
        else checkOnCount++;
    });

    const hasUnsupportedTarget = hostCount + serviceCount !== AppState.selectedTargets.size;
    document.getElementById('floatingCustomNotification').hidden = hasUnsupportedTarget;
    document.getElementById('floatingAddComment').hidden = hasUnsupportedTarget;

    if (counter) {
        if (hostCount > 0 && serviceCount === 0) {
            counter.textContent = "호스트 " + hostCount + "개 선택됨";
        } else if (hostCount > 0 && serviceCount > 0) {
            counter.textContent = "호스트 " + hostCount + "개, 서비스 " + serviceCount + "개 선택됨";
        } else {
            counter.textContent = "서비스 " + serviceCount + "개 선택됨";
        }
    }

    // Dynamic notification button visibility:
    // If all selected have notifications OFF -> Show ONLY "알람 켜기"
    // If all selected have notifications ON -> Show ONLY "알람 끄기"
    // If mixed -> Show both
    const btnDisable = document.getElementById('floatingBtnDisableNotif');
    const btnEnable = document.getElementById('floatingBtnEnableNotif');
    if (btnDisable && btnEnable) {
        if (notifOffCount > 0 && notifOnCount === 0) {
            btnDisable.style.setProperty('display', 'none', 'important');
            btnEnable.style.setProperty('display', 'inline-flex', 'important');
        } else if (notifOnCount > 0 && notifOffCount === 0) {
            btnDisable.style.setProperty('display', 'inline-flex', 'important');
            btnEnable.style.setProperty('display', 'none', 'important');
        } else {
            btnDisable.style.setProperty('display', 'inline-flex', 'important');
            btnEnable.style.setProperty('display', 'inline-flex', 'important');
        }
    }

    // Dynamic active check button visibility:
    // If all selected have checks OFF -> Show ONLY "점검 켜기"
    // If all selected have checks ON -> Show ONLY "점검 끄기"
    // If mixed -> Show both
    const btnDisableCheck = document.getElementById('floatingBtnDisableCheck');
    const btnEnableCheck = document.getElementById('floatingBtnEnableCheck');
    if (btnDisableCheck && btnEnableCheck) {
        if (checkOffCount > 0 && checkOnCount === 0) {
            btnDisableCheck.style.setProperty('display', 'none', 'important');
            btnEnableCheck.style.setProperty('display', 'inline-flex', 'important');
        } else if (checkOnCount > 0 && checkOffCount === 0) {
            btnDisableCheck.style.setProperty('display', 'inline-flex', 'important');
            btnEnableCheck.style.setProperty('display', 'none', 'important');
        } else {
            btnDisableCheck.style.setProperty('display', 'inline-flex', 'important');
            btnEnableCheck.style.setProperty('display', 'inline-flex', 'important');
        }
    }

    bar.classList.add('show');
}

function quickSelectAndAction(type, hostName, serviceDesc, action) {
    // Single-target action: do NOT select/clear checkboxes or show floating action bar
    AppState.singleActionTarget = {
        type: type,
        host_name: hostName,
        service_description: serviceDesc || ''
    };
    openConfirmModal(action);
}

function clearAllSelections() {
    AppState.selectedTargets.clear();
    document.querySelectorAll('.tab-view .custom-checkbox:is(:checked, :indeterminate)').forEach(cb => {
        cb.checked = false;
        cb.indeterminate = false;
    });
    document.querySelectorAll('.tab-view .selectable-row').forEach(tr => {
        tr.style.background = '';
    });
    document.querySelectorAll('.host-item-card.selected').forEach(card => {
        card.classList.remove('selected');
    });
    document.querySelectorAll('.service-sub-item.selected').forEach(item => {
        item.classList.remove('selected');
    });
    updateFloatingActionBar();
}

function targetFromCheckbox(input) {
    return {
        key: input.dataset.targetKey,
        instance_id: mnKeyInstance(input.dataset.targetKey),
        instance_name: input.dataset.instanceName || '',
        type: input.dataset.targetType || input.dataset.selectType,
        host_name: input.dataset.host,
        service_description: input.dataset.service || '',
        notifications_enabled: input.dataset.notificationsEnabled,
        active_checks_enabled: input.dataset.activeChecksEnabled
    };
}

function applyTargetSelectionBatch(targets, checked) {
    if (!targets.length) return;
    const selected = AppState.selectedTargets;
    const first = selected.values().next().value;
    if (checked && first && AppState.currentTab === 'hostgroups'
        && (first.type === 'hostgroup') !== (targets[0].type === 'hostgroup')) {
        clearAllSelections();
    }

    const keys = new Set();
    const types = new Set();
    for (const { key, ...target } of targets) {
        keys.add(key);
        types.add(target.type);
        if (checked) selected.set(key, target);
        else selected.delete(key);
    }

    const view = document.getElementById(`view-${AppState.currentTab}`);
    view?.querySelectorAll('input[data-target-key]').forEach(input => {
        if (input.checked === checked || !keys.has(input.dataset.targetKey)) return;
        input.checked = checked;
        if (input.closest('.host-item-card') && input.dataset.selectType === 'host') highlightCard(input);
        else if (input.closest('.service-sub-item')) highlightInlineService(input);
        else highlightRow(input);
    });
    types.forEach(updateSelectAllCheckbox);
    updateFloatingActionBar();
}

function selectAllVisibleInView(type) {
    const view = document.getElementById(`view-${AppState.currentTab}`);
    const checkboxes = Array.from(view?.querySelectorAll(`[data-select-type="${type}"]`) || []);
    applyTargetSelectionBatch(checkboxes.map(targetFromCheckbox), !checkboxes.every(input => input.checked));
}

/* =========================================================================
 * CONFIRMATION MODAL & EXECUTION
 * ========================================================================= */

function initModals() {
    document.querySelectorAll('.modal-overlay').forEach(overlay => {
        overlay.addEventListener('click', (e) => {
            if (e.target === overlay) {
                closeModal();
            }
        });
    });
}

function openConfirmModal(actionType) {
    const isSingle = !!AppState.singleActionTarget;
    if (!isSingle && AppState.selectedTargets.size === 0) {
        showToast('선택 대상 없음', '작업을 수행할 대상을 먼저 체크박스로 선택해주세요.', 'warning');
        return;
    }

    AppState.currentAction = actionType;

    const actionInfo = {
        disable_notifications: {
            title: '알람 비활성화 확인',
            desc: '선택한 대상의 알람(알림) 발송을 비활성화하시겠습니까? 장애가 발생해도 노티가 발송되지 않습니다.',
            btnClass: 'btn-danger',
            btnText: '알람 끄기 실행'
        },
        enable_notifications: {
            title: '알람 활성화 확인',
            desc: '선택한 대상의 알람(알림) 발송을 다시 활성화하시겠습니까?',
            btnClass: 'btn-primary',
            btnText: '알람 켜기 실행'
        },
        disable_check: {
            title: '모니터링 점검 비활성화(체크 끄기) 확인',
            desc: '선택한 대상의 능동 모니터링 점검(Active Check)을 비활성화하시겠습니까? 호스트인 경우 호스트 및 소속 모든 서비스의 점검이 일괄 비활성화됩니다. [Disable checks of all services on this host]',
            btnClass: 'btn-danger',
            btnText: '점검 끄기 실행'
        },
        enable_check: {
            title: '모니터링 점검 활성화(체크 켜기) 확인',
            desc: '선택한 대상의 능동 모니터링 점검(Active Check)을 다시 활성화하시겠습니까?',
            btnClass: 'btn-primary',
            btnText: '점검 켜기 실행'
        },
        schedule_downtime: {
            title: '다운타임 예약',
            desc: '선택한 대상의 다운타임을 예약합니다. 지정된 시간 동안 알림이 일시 중단됩니다.',
            btnClass: 'btn-primary',
            btnText: '다운타임 예약'
        },
        add_comment: {
            title: '메모 남기기',
            desc: '선택한 대상마다 같은 메모를 남깁니다. 작성자는 현재 로그인 계정으로 기록됩니다.',
            btnClass: 'btn-primary',
            btnText: '메모 저장'
        },
        custom_notification: {
            title: '사용자 지정 알림',
            desc: '선택한 각 대상의 연락처에 같은 메시지를 보냅니다. Nagios의 알림 설정이 적용됩니다.',
            btnClass: 'btn-primary',
            btnText: '알림 보내기'
        },
        recheck: {
            title: '즉시 재점검 실행',
            desc: '선택한 대상에 대해 즉각적인 강제 점검(Forced Check)을 요청합니다.',
            btnClass: 'btn-primary',
            btnText: '즉시 재점검 실행'
        },
        acknowledge_problem: {
            title: '장애 확인(Acknowledge) 처리',
            desc: '선택한 장애 항목을 확인 처리하여 추가 알람을 억제합니다.',
            btnClass: 'btn-primary',
            btnText: '장애 확인 처리'
        }
    };

    const info = actionInfo[actionType] || {
        title: '작업 확인',
        desc: '선택한 대상에 대해 작업을 수행하시겠습니까?',
        btnClass: 'btn-primary',
        btnText: '실행'
    };

    document.getElementById('confirmModalTitle').textContent = info.title;
    document.getElementById('confirmModalDesc').textContent = info.desc;

    const actionBtn = document.getElementById('confirmModalActionBtn');
    actionBtn.className = `btn ${info.btnClass}`;
    actionBtn.textContent = info.btnText;

    const targetsList = document.getElementById('confirmModalTargetsList');
    targetsList.innerHTML = '';
    const targetsToProcess = isSingle ? [AppState.singleActionTarget] : Array.from(AppState.selectedTargets.values());
    targetsToProcess.slice(0, 50).forEach((target) => {
        const item = document.createElement('div');
        item.className = 'confirm-target-item';
        const server = target.instance_name ? `<span class="pill pill-secondary" style="font-size:10px;">${escapeHtml(target.instance_name)}</span> ` : '';
        if (target.type === 'host') {
            item.innerHTML = `${server}<strong>호스트:</strong> ${escapeHtml(target.host_name)}`;
        } else {
            item.innerHTML = `${server}<strong>서비스:</strong> ${escapeHtml(target.host_name)} / <span class="text-sub">${escapeHtml(target.service_description)}</span>`;
        }
        targetsList.appendChild(item);
    });
    if (targetsToProcess.length > 50) {
        const summary = document.createElement('div');
        summary.textContent = `외 ${targetsToProcess.length - 50}개 대상 · 총 ${targetsToProcess.length}개`;
        targetsList.appendChild(summary);
    }

    const customFields = document.getElementById('customNotificationFields');
    const isMemo = actionType === 'add_comment';
    customFields.hidden = !isMemo && actionType !== 'custom_notification';
    if (!customFields.hidden) {
        const input = document.getElementById('customNotificationMessage');
        customFields.querySelector('label').textContent = isMemo ? '메모 내용' : '알림 메시지';
        input.placeholder = isMemo ? '메모를 입력하세요' : '수신자에게 전달할 내용을 입력하세요';
        input.value = '';
    }

    const includeHostServices = actionType === 'schedule_downtime' && targetsToProcess.some(target => target.type === 'host');
    document.getElementById('modalDtIncludeServicesGroup').hidden = !includeHostServices;
    document.getElementById('modalDtIncludeServices').disabled = !includeHostServices;

    document.getElementById('modalDtDurationGroup').hidden = actionType !== 'schedule_downtime';
    const dtFields = document.getElementById('downtimeOptionsGroup');
    if (dtFields) {
        dtFields.style.display = (actionType === 'schedule_downtime' || actionType === 'acknowledge_problem') ? 'block' : 'none';
        if (actionType === 'schedule_downtime') {
            const dtSelect = document.getElementById('modalDtDuration');
            if (dtSelect) {
                dtSelect.value = '60';
                onDtDurationSelectChange('60');
            }
        }
    }

    const confirmModalEl = document.getElementById('confirmModal');
    if (confirmModalEl) {
        confirmModalEl.style.setProperty('display', 'flex', 'important');
        confirmModalEl.classList.add('show');
    }
}

function selectDtDurationPreset(val, btnEl) {
    const sel = document.getElementById('modalDtDuration');
    if (sel) {
        sel.value = String(val);
        onDtDurationSelectChange(String(val));
    }
}

function onDtDurationSelectChange(val) {
    const customWrap = document.getElementById('modalDtCustomDurationWrap');
    const dtInput = document.getElementById('modalDtCustomDateTime');
    const minInput = document.getElementById('modalDtCustomMinutes');
    const notice = document.getElementById('modalDtCalcNotice');

    if (customWrap) {
        customWrap.style.display = (val === 'custom') ? 'block' : 'none';
        if (val === 'custom') {
            if (notice) notice.style.display = 'none';
            // Set default suggested datetime (e.g. today 18:00 or current + 2h)
            if (dtInput && !dtInput.value) {
                const now = new Date();
                const suggested = new Date(now.getTime() + 2 * 3600 * 1000);
                dtInput.placeholder = `예: ${formatDateToColonString(suggested)}`;
            }
            if (dtInput) setTimeout(() => dtInput.focus(), 60);
        }
    }

    document.querySelectorAll('.dt-preset-btn').forEach(btn => {
        const onclickAttr = btn.getAttribute('onclick') || '';
        const isMatch = (val === 'custom' && onclickAttr.includes("'custom'")) || onclickAttr.includes(`(${val},`);
        if (isMatch) {
            btn.classList.add('active');
            btn.style.background = 'var(--toss-blue-light,#eff6ff)';
            btn.style.color = 'var(--toss-blue,#3182f6)';
            btn.style.borderColor = 'var(--toss-blue,#3182f6)';
            btn.style.fontWeight = '700';
        } else {
            btn.classList.remove('active');
            btn.style.background = '';
            btn.style.color = '';
            btn.style.borderColor = '';
            btn.style.fontWeight = '';
        }
    });
}

function parseCustomDateTime(str) {
    if (!str) return null;
    str = str.trim();
    // Normalize YYYY:MM:DD to YYYY-MM-DD
    str = str.replace(/^(\d{4})[:\-\/](\d{1,2})[:\-\/](\d{1,2})/, '$1-$2-$3');
    const m = str.match(/^(\d{4})-(\d{1,2})-(\d{1,2})(?:[T\s](\d{1,2}):(\d{1,2})(?::(\d{1,2}))?)?/);
    if (m) {
        return new Date(
            parseInt(m[1], 10),
            parseInt(m[2], 10) - 1,
            parseInt(m[3], 10),
            parseInt(m[4] || (m[4] === '0' ? '0' : '23'), 10),
            parseInt(m[5] || (m[5] === '0' ? '0' : '59'), 10),
            parseInt(m[6] || (m[6] === '0' ? '0' : '59'), 10)
        );
    }
    return null;
}

function formatDateToColonString(d) {
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    const hh = String(d.getHours()).padStart(2, '0');
    const mm = String(d.getMinutes()).padStart(2, '0');
    return `${y}:${m}:${day} ${hh}:${mm}`;
}

function onDtCustomDateTimeInput(val) {
    const notice = document.getElementById('modalDtCalcNotice');
    const minInput = document.getElementById('modalDtCustomMinutes');
    if (!notice) return;

    if (!val || !val.trim()) {
        notice.style.display = 'none';
        return;
    }

    const d = parseCustomDateTime(val);
    if (!d || isNaN(d.getTime())) {
        notice.style.display = 'block';
        notice.style.color = '#ef4444';
        notice.textContent = '올바른 날짜 형식(yyyy:mm:dd 또는 yyyy:mm:dd hh:mm)을 입력해주세요.';
        return;
    }

    const diffMs = d.getTime() - Date.now();
    if (diffMs <= 0) {
        notice.style.display = 'block';
        notice.style.color = '#ef4444';
        notice.textContent = '종료 일시는 현재 시각보다 미래여야 합니다.';
        return;
    }

    const totalMinutes = Math.round(diffMs / 60000);
    const hours = Math.floor(totalMinutes / 60);
    const mins = totalMinutes % 60;
    const timeStr = hours > 0 ? `${hours}시간 ${mins > 0 ? mins + '분' : ''}` : `${mins}분`;

    notice.style.display = 'block';
    notice.style.color = 'var(--toss-blue, #3182f6)';
    notice.innerHTML = `&bull; <strong>${escapeHtml(formatDateToColonString(d))}</strong>까지 총 <strong>${timeStr} (${totalMinutes.toLocaleString()}분)</strong> 동안 다운타임이 적용됩니다.`;

    if (minInput) minInput.value = '';
}

function onDtPickerChange(pickerVal) {
    if (!pickerVal) return;
    const formatted = pickerVal.replace('T', ' ').replace(/-/g, ':');
    const dtInput = document.getElementById('modalDtCustomDateTime');
    if (dtInput) {
        dtInput.value = formatted;
        onDtCustomDateTimeInput(formatted);
    }
}

function onDtCustomMinutesInput(val) {
    const notice = document.getElementById('modalDtCalcNotice');
    const dtInput = document.getElementById('modalDtCustomDateTime');
    if (!notice) return;

    const mins = parseInt(val, 10);
    if (!mins || mins <= 0) {
        notice.style.display = 'none';
        return;
    }

    const targetDate = new Date(Date.now() + mins * 60000);
    const hours = Math.floor(mins / 60);
    const remMins = mins % 60;
    const timeStr = hours > 0 ? `${hours}시간 ${remMins > 0 ? remMins + '분' : ''}` : `${mins}분`;

    notice.style.display = 'block';
    notice.style.color = 'var(--toss-blue, #3182f6)';
    notice.innerHTML = `&bull; 현재부터 <strong>${timeStr}</strong> 뒤인 <strong>${escapeHtml(formatDateToColonString(targetDate))}</strong>까지 다운타임이 적용됩니다.`;

    if (dtInput) dtInput.value = '';
}

function closeModal() {
    document.querySelectorAll('.modal-overlay').forEach(modal => {
        modal.style.setProperty('display', 'none', 'important');
        modal.classList.remove('show');
    });
    const configModal = document.getElementById('configModal');
    if (configModal) {
        configModal.classList.remove('drawer-overlay');
        configModal.innerHTML = '';
    }
    AppState.currentAction = null;
    AppState.singleActionTarget = null;
}

async function runConfirmedJob() {
    const isSingle = !!AppState.singleActionTarget;
    if (!AppState.currentAction || (!isSingle && AppState.selectedTargets.size === 0)) return;

    const actionType = AppState.currentAction;
    const targets = isSingle ? [AppState.singleActionTarget] : Array.from(AppState.selectedTargets.values());
    const actionBtn = document.getElementById('confirmModalActionBtn');

    const customMessage = document.getElementById('customNotificationMessage');
    const needsMessage = ['custom_notification', 'add_comment'].includes(actionType);
    if (needsMessage && !customMessage.value.trim()) {
        showToast(actionType === 'add_comment' ? '메모를 입력해 주세요.' : '알림 메시지를 입력해 주세요.', '', 'warning');
        customMessage.focus();
        return;
    }
    const actionText = actionBtn.textContent;
    actionBtn.disabled = true;
    actionBtn.textContent = '처리 중...';

    const durationInput = document.getElementById('modalDtDuration');
    const customDtInput = document.getElementById('modalDtCustomDateTime');
    const customMinutesInput = document.getElementById('modalDtCustomMinutes');
    let durationMinutes = 60;

    if (actionType === 'schedule_downtime' && durationInput) {
        if (durationInput.value === 'custom') {
            const dtText = customDtInput ? customDtInput.value.trim() : '';
            const minText = customMinutesInput ? customMinutesInput.value.trim() : '';

            if (dtText) {
                const targetDate = parseCustomDateTime(dtText);
                if (!targetDate || isNaN(targetDate.getTime())) {
                    showToast('입력 오류', '올바른 날짜 형식(예: 2026:11:20 18:00)을 입력해주세요.', 'error');
                    actionBtn.disabled = false;
                    actionBtn.textContent = actionText;
                    return;
                }
                const diffMs = targetDate.getTime() - Date.now();
                if (diffMs <= 0) {
                    showToast('입력 오류', '종료 일시는 현재 시각보다 미래여야 합니다.', 'error');
                    actionBtn.disabled = false;
                    actionBtn.textContent = actionText;
                    return;
                }
                durationMinutes = Math.max(1, Math.round(diffMs / 60000));
            } else if (minText) {
                const customVal = parseInt(minText, 10);
                if (!customVal || customVal <= 0) {
                    showToast('입력 오류', '지속 시간(분)을 1 이상의 숫자로 입력해주세요.', 'error');
                    actionBtn.disabled = false;
                    actionBtn.textContent = actionText;
                    return;
                }
                durationMinutes = customVal;
            } else {
                showToast('입력 오류', '종료 일시(yyyy:mm:dd) 또는 분 단위 시간을 입력해주세요.', 'error');
                actionBtn.disabled = false;
                actionBtn.textContent = actionText;
                return;
            }
        } else {
            durationMinutes = parseInt(durationInput.value, 10) || 60;
        }
    }

    const authorInput = document.getElementById('modalDtAuthor');
    const commentInput = document.getElementById('modalDtComment');
    const incSvcInput = document.getElementById('modalDtIncludeServices');

    const params = {
        duration_minutes: durationMinutes,
        author: authorInput ? authorInput.value.trim() : 'nagiosadmin',
        comment: needsMessage ? customMessage.value.trim() : commentInput ? commentInput.value.trim() : '정기 작업',
        include_services: actionType === 'schedule_downtime' && targets.some(target => target.type === 'host')
            && Boolean(incSvcInput?.checked)
    };

    try {
        const res = await fetch('api.php?action=execute_command', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                action_type: actionType,
                targets: targets,
                params: params
            })
        });

        const json = await res.json();
        if (json.success || json.partial || !needsMessage) closeModal();

        if (json.success || json.partial) {
            // 원격 Nagios가 처리하고 수집기가 다시 받아 와야 화면에 보인다.
            showToast(json.partial ? '일부만 처리됨' : '원격 Nagios에 요청 전달', json.message, json.partial ? 'warning' : 'success');
            if (isSingle) {
                AppState.singleActionTarget = null;
            } else {
                clearAllSelections();
            }
            const wait = json.refresh_after_sec ? (json.refresh_after_sec + 5) * 1000 : 60000;
            setTimeout(() => refreshAllData(true), wait);
        } else {
            showToast('작업 실패', json.message || '작업 처리 중 오류가 발생했습니다.', 'error');
        }
    } catch (err) {
        closeModal();
        showToast('통신 오류', err.message, 'error');
    } finally {
        actionBtn.disabled = false;
    }
}

function editSelectedConfig() {
    if (AppState.selectedTargets.size !== 1) return;
    const [target] = AppState.selectedTargets.values();
    if (target.type === 'hostgroup') {
        editHostgroup(target.host_name);
    } else {
        openHostConfigDrawer(target.host_name, target.service_description || null);
    }
}

function deleteSelectedConfig() {
    const targets = Array.from(AppState.selectedTargets.values(), target => target.type === 'hostgroup'
        ? { type: target.type, hostgroup_name: target.host_name }
        : { type: target.type, host_name: target.host_name, service_description: target.service_description });
    openConfigDeleteDialog(targets, () => {
        clearAllSelections();
        loadCurrentTabData();
    });
}

function openConfigDeleteDialog(targets, onSuccess) {
    if (targets.length === 0) return;
    const labels = { host: '호스트', hostgroup: '호스트그룹', service: '서비스' };
    const counts = new Map();
    for (const target of targets) counts.set(target.type, (counts.get(target.type) || 0) + 1);
    const summary = Array.from(counts, ([type, count]) => `${labels[type]} ${count}개`).join(', ');
    const hosts = targets.filter(target => target.type === 'host');
    const hostServices = hosts.map(target => AppState.hostServiceMap?.[target.host_name]);
    const impact = [];
    if (hosts.length) {
        const count = hostServices.every(Number.isFinite) ? ` ${hostServices.reduce((a, b) => a + b, 0)}개` : '';
        impact.push(`호스트의 서비스${count}도 영향받습니다.`);
    }
    if (counts.has('hostgroup')) impact.push('호스트그룹을 삭제해도 소속 호스트 정의는 유지됩니다.');

    const names = targets.map(target => target.type === 'service'
        ? `${target.host_name} / ${target.service_description}` : target.hostgroup_name || target.host_name);
    openRemovalDialog(`${summary} 삭제할까요?`, impact.join(' ') || '삭제하면 이 서비스의 점검 설정이 제거됩니다.',
        names, '삭제', async () => {
            const result = await postRemoval('delete_config_targets', { targets });
            return { message: result.message };
        }, onSuccess);
}

async function postRemoval(action, data) {
    const response = await fetch(`api.php?action=${action}`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(data)
    });
    const result = await response.json();
    if (!response.ok || !result.success) throw new Error(result.message || '요청을 처리하지 못했습니다.');
    return result;
}

function openRemovalDialog(title, description, names, actionLabel, run, onSuccess) {
    const dialog = document.getElementById('configDeleteDialog');
    const form = dialog.querySelector('form');
    const submit = dialog.querySelector('[data-confirm-delete]');
    const cancel = dialog.querySelector('[data-cancel-delete]');
    const error = dialog.querySelector('[role="alert"]');
    dialog.querySelector('h3').textContent = title;
    dialog.querySelector('.modal-desc').textContent = description;
    const list = dialog.querySelector('ul');
    const items = names.slice(0, 50).map(name => {
        const item = document.createElement('li');
        item.textContent = name;
        return item;
    });
    if (names.length > 50) {
        const summary = document.createElement('li');
        summary.textContent = `외 ${names.length - 50}개 대상 · 총 ${names.length}개`;
        items.push(summary);
    }
    list.replaceChildren(...items);
    error.textContent = '';
    submit.textContent = actionLabel;
    dialog.oncancel = event => { if (submit.disabled) event.preventDefault(); };
    form.onsubmit = async event => {
        event.preventDefault();
        if (submit.disabled) return;
        submit.disabled = true;
        cancel.disabled = true;
        submit.textContent = '처리 중…';
        error.textContent = '';
        try {
            const result = await run();
            if (result.error) {
                error.textContent = result.error;
                return;
            }
            dialog.close();
            showToast(`${actionLabel} 요청 완료`, result.message, 'success');
            onSuccess?.();
        } catch (e) {
            error.textContent = e.message;
        } finally {
            submit.disabled = false;
            cancel.disabled = false;
            submit.textContent = actionLabel;
        }
    };
    dialog.showModal();
}
