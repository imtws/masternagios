
function formatDuration(sec) {
    sec = parseInt(sec, 10);
    if (isNaN(sec) || sec <= 0) return '-';
    const d = Math.floor(sec / 86400);
    const h = Math.floor((sec % 86400) / 3600);
    const m = Math.floor((sec % 3600) / 60);
    if (d > 0) return `${d}일 ${h}시간 ${m}분`;
    if (h > 0) return `${h}시간 ${m}분`;
    return `${m}분`;
}
/**
 * MasterNagios - 여러 원격 Nagios Core 통합 조회 화면 (viewnagios 기반)
 */

const AppState = {
    currentTab: 'tactical',
    autoRefreshInterval: 30,
    refreshTimer: null,
    countdownTimer: null,
    countdown: 30,
    selectedTargets: new Map(),
    currentAction: null,
    overviewLayout: (typeof localStorage !== 'undefined' && localStorage.getItem('viewnagios_hg_layout')) || 'grid-4',
    selectedHostgroup: null,
    filters: {
        hostgroups: { search: '', problem_only: false, alarmFilter: '', hostgroup: '', host: '', service: '', showAdvanced: false },
        hosts: { page: 1, limit: 50, state: 'ALL', search: '', hostgroup: '', host: '', ip: '', alarmFilter: '', showAdvanced: false },
        services: { page: 1, limit: 50, state: 'ALL', search: '', host: '', hostgroup: '', service: '', alarmFilter: '', showAdvanced: false },
        problems: { handled: 'unhandled', type: 'all', search: '', hostgroup: '', host: '', service: '', showAdvanced: false, limit: 50, hostPage: 1, svcPage: 1 },
        logs: { period: '24h', from: '', to: '', page: 1, limit: 100, type: 'all', search: '', instance: '', customer: '' },
        commands: { page: 1, limit: 50, search: '' },
        downtimes: { viewMode: 'all', commentType: 'all', commentHostgroup: '', commentHost: '', commentSearch: '', commentPage: 1, commentLimit: 20 },
        availability: { type: 'host', target: '', range: '7d', start_date: '', end_date: '', host: '', service: '', hostgroup: '', state: 'all' }
    },
    cachedData: {
        hostgroupsConfig: [],
        commandsConfig: [],
        allHostNames: [],
        templates: { host_templates: [], service_templates: [] },
        monitorDirs: [],
        programStatus: {}
    }
};
window.AppState = AppState;

/* =========================================================================
 * INITIALIZATION & TAB ROUTING
 * ========================================================================= */

function getLinkedHostgroup() {
    return new URLSearchParams(window.location.hash.slice(1)).get('hostgroup');
}

function getLinkedScheduleTarget() {
    const query = new URLSearchParams(window.location.hash.slice(1));
    const host = query.get('scheduleHost');
    return host ? {host, service: query.get('scheduleService') || ''} : null;
}

function showLinkedScheduleTarget(target) {
    const tab = target.service ? 'services' : 'hosts';
    const filters = AppState.filters[tab];
    Object.assign(filters, {
        page: 1, state: 'ALL', search: '', hostgroup: '', alarmFilter: '',
        host: target.host, showAdvanced: true, exactTarget: true
    });
    if (target.service) filters.service = target.service;
    else filters.ip = '';
    AppState.returningFromSchedule = Boolean(history.state?.fromSchedule);
    document.getElementById(`view-${tab}`).replaceChildren();
    switchTab(tab);
}

function clearScheduleTargetLink() {
    if (getLinkedScheduleTarget()) {
        history.replaceState(history.state, '', window.location.pathname + window.location.search);
    }
}

document.addEventListener('DOMContentLoaded', () => {
    initTabs();
    window.addEventListener('popstate', () => {
        const target = getLinkedScheduleTarget();
        if (target) {
            showLinkedScheduleTarget(target);
            return;
        }
        // 개발판: 주소에 담긴 화면 상태로 되돌린다
        if (typeof mnRestoreNav === 'function' && mnRestoreNav()) return;
        if (AppState.returningFromSchedule) {
            AppState.returningFromSchedule = false;
            AppState.preserveScheduleCalendar = true;
            switchTab('tactical');
            return;
        }
        const linkedGroup = getLinkedHostgroup();
        if (linkedGroup) {
            AppState.selectedHostgroup = linkedGroup;
            switchTab('hostgroups');
        } else if (AppState.currentTab === 'hostgroups' && AppState.selectedHostgroup) {
            AppState.selectedHostgroup = null;
            loadHostgroupsView();
        }
    });
    initAutoRefresh();
    initModals();
    loadTacticalSummary();
    loadTemplatesAndHostsCache();
    const savedTab = (() => { try { return sessionStorage.getItem('vn_active_tab'); } catch(e) { return null; } })();
    const validTabs = ['tactical','hostgroups','hosts','services','problems','downtimes','servers','alarms','logs'];
    // 관리 화면 왼쪽 메뉴에서 넘어온 경우 (#tab=hosts)
    const hashTab = new URLSearchParams(window.location.hash.slice(1)).get('tab');
    AppState.selectedHostgroup = getLinkedHostgroup();
    const scheduleTarget = getLinkedScheduleTarget();
    if (scheduleTarget) showLinkedScheduleTarget(scheduleTarget);
    else if (hashTab && validTabs.includes(hashTab)) { if (!mnRestoreNav()) switchTab(hashTab); }
    else switchTab(AppState.selectedHostgroup ? 'hostgroups' : (savedTab && validTabs.includes(savedTab)) ? savedTab : 'tactical');
});

function initTabs() {
    document.querySelectorAll('[data-tab]').forEach(btn => {
        btn.addEventListener('click', (e) => {
            e.preventDefault();
            const tab = btn.getAttribute('data-tab');
            if (tab !== AppState.currentTab) {
                AppState.preserveScheduleCalendar = tab === 'tactical' && AppState.returningFromSchedule;
                clearScheduleTargetLink();
            }
            switchTab(tab);
        });
    });
}

function switchTab(tab) {
    // Issue 4: Clear selected checkboxes on switching tabs
    clearAllSelections();

    AppState.currentTab = tab;
    try { sessionStorage.setItem('vn_active_tab', tab); } catch(e) {}

    document.querySelectorAll('.nav-item').forEach(item => {
        if (item.getAttribute('data-tab') === tab) {
            item.classList.add('active');
        } else {
            item.classList.remove('active');
        }
    });

    document.querySelectorAll('.tab-view').forEach(view => {
        view.style.display = 'none';
    });

    const targetView = document.getElementById(`view-${tab}`);
    if (targetView) {
        targetView.style.display = 'block';
    }

    const titles = {
        tactical: '대시보드',
        hostgroups: '호스트그룹 오버뷰',
        hosts: '호스트 상태',
        services: '서비스 상태',
        problems: '전체 이슈 현황',
        downtimes: '다운타임 & 메모 현황',
        servers: 'Nagios 서버 현황',
        alarms: '알람 통계',
        logs: '이벤트 로그'
    };
    const titleEl = document.getElementById('currentViewTitle');
    if (titleEl) {
        titleEl.textContent = titles[tab] || 'MasterNagios';
    }

    loadCurrentTabData();
}

function loadCurrentTabData(silent = false) {
    switch (AppState.currentTab) {
        case 'tactical': loadTacticalView(silent); break;
        case 'hostgroups': loadHostgroupsView(silent); break;
        case 'hosts': loadHostsView(silent); break;
        case 'services': loadServicesView(silent); break;
        case 'problems': loadProblemsView(silent); break;
        case 'downtimes': loadDowntimesView(silent); break;
        case 'servers': loadServersView(silent); break;
        case 'alarms': loadAlarmStatsView(silent); break;
        case 'logs': loadLogsView(silent); break;
    }
}

/** 필터 자동완성용 호스트그룹 이름 목록 (전체 호스트그룹 응답은 크므로 이름만 받는다) */
async function loadTemplatesAndHostsCache() {
    try {
        const res = await fetch('api.php?action=hostgroups&names_only=1');
        const json = await res.json();
        if (json.success && json.hostgroups) {
            AppState.cachedData.hostgroupsConfig = json.hostgroups;
        }
    } catch (e) {
        console.error('Failed to load hostgroup names', e);
    }
}


/* =========================================================================
 * HELPER FUNCTIONS
 * ========================================================================= */

function escapeHtml(str) {
    if (!str) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function memoTargetLabel(item) {
    return item.host_name + (item.service_description ? ' / ' + item.service_description : '');
}

function memoTargetData(item) {
    const {instance_id, host_name, service_description, memos} = item;
    return escapeHtml(JSON.stringify({instance_id, host_name, service_description, memos}));
}

function renderMemoDeleteButton(memo) {
    if (!Number.isSafeInteger(Number(memo.comment_id)) || Number(memo.comment_id) <= 0) return '';
    return `<button type="button" class="target-memo-delete" data-memo-id="${Number(memo.comment_id)}" aria-label="메모 삭제"
        onclick="event.stopPropagation(); confirmTargetMemoDelete(this)" title="메모 삭제"><svg aria-hidden="true" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18M8 6V3h8v3M5 6l1 15h12l1-15M10 10v7m4-7v7"/></svg></button>`;
}

function renderTargetMemoPreview(item, expanded = false) {
    if (!item.memos?.length) return '';
    const [latest, ...previous] = [...item.memos].sort((a, b) => b.entry_time - a.entry_time);
    const meta = memo => `${escapeHtml(memo.author || 'Nagios')} · ${formatUnixTime(memo.entry_time)}`;
    return `<div class="target-memo-preview" data-memo-item="${memoTargetData(item)}">
        <div class="target-memo-meta"><strong>메모</strong><span>${meta(latest)}</span></div>
        <div class="target-memo-text">${escapeHtml(latest.comment_data)}</div>
        <div class="target-memo-actions">${renderMemoDeleteButton(latest)}</div>
        ${previous.length ? `
            <details class="target-memo-history" ${expanded ? 'open' : ''} onclick="event.stopPropagation()">
                <summary>이전 메모 ${previous.length}개 더보기</summary>
                ${previous.map(memo => `
                    <div class="target-memo-previous">
                        <div class="target-memo-meta"><span>${meta(memo)}</span></div>
                        <div class="target-memo-text">${escapeHtml(memo.comment_data)}</div>
                        <div class="target-memo-actions">${renderMemoDeleteButton(memo)}</div>
                    </div>
                `).join('')}
            </details>` : ''}
    </div>`;
}

function confirmTargetMemoDelete(button) {
    const item = JSON.parse(button.closest('[data-memo-item]').dataset.memoItem);
    const id = Number(button.dataset.memoId);
    const memo = item.memos.find(note => Number(note.comment_id) === id);
    if (!memo) return;
    const type = item.service_description ? 'service' : 'host';
    openRemovalDialog('메모를 삭제할까요?', memoTargetLabel(item), [memo.comment_data], '메모 삭제', async () => {
        await postRemoval('delete_comment', {instance_id: item.instance_id || memo.instance_id, type, comment_id: id});
        return {message: '원격 Nagios에 삭제 요청을 전달했습니다. 잠시 뒤 화면에 반영됩니다.'};
    }, () => {
        document.querySelectorAll('[data-memo-item]').forEach(element => {
            if (!element.isConnected) return;
            const value = JSON.parse(element.dataset.memoItem);
            if (value.instance_id !== item.instance_id || value.host_name !== item.host_name || value.service_description !== item.service_description) return;
            value.memos = value.memos.filter(note => Number(note.comment_id) !== id);
            const expanded = element.querySelector('.target-memo-history')?.open;
            element.outerHTML = renderTargetMemoPreview(value, expanded);
        });
    });
}

function parseNagiosComment(commentStr) {
    if (!commentStr) return { isFlapping: false, text: '', brief: '', shortTitle: '' };
    const str = String(commentStr).trim();
    if (str.includes('flapping between different states') || str.includes('flapping stops')) {
        const thresholdMatch = str.match(/\(([^)]+threshold[^)]*)\)/i);
        const detail = thresholdMatch ? thresholdMatch[1] : '';
        return {
            isFlapping: true,
            text: str,
            brief: '상태 플래핑 알림 일시 억제' + (detail ? ` (${detail})` : ''),
            shortTitle: '플래핑 알림 억제'
        };
    }
    return {
        isFlapping: false,
        text: str,
        brief: str,
        shortTitle: str.length > 30 ? str.substring(0, 30) + '...' : str
    };
}

const unixTimeFormatter = new Intl.DateTimeFormat('en-CA', {
    timeZone: 'Asia/Seoul',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
    hourCycle: 'h23'
});

function formatUnixTime(ts) {
    if (!ts) return '-';
    const date = new Date(Number(ts) * 1000);
    if (!Number.isFinite(date.getTime())) return '-';
    const parts = Object.fromEntries(unixTimeFormatter.formatToParts(date).map(({type, value}) => [type, value]));
    return `${parts.year}-${parts.month}-${parts.day} ${parts.hour}:${parts.minute}:${parts.second}`;
}

function renderPagination(containerId, currentPage, totalPages, onPageClick) {
    const el = document.getElementById(containerId);
    if (!el || totalPages <= 1) {
        if (el) el.innerHTML = '';
        return;
    }

    let pages = [];
    const maxBtns = 7;
    let start = Math.max(1, currentPage - 3);
    let end = Math.min(totalPages, start + maxBtns - 1);
    if (end - start < maxBtns - 1) {
        start = Math.max(1, end - maxBtns + 1);
    }

    let btns = '';
    btns += `<button class="page-btn" ${currentPage === 1 ? 'disabled' : ''} onclick="(${onPageClick})(${currentPage - 1})">&lsaquo;</button>`;

    for (let p = start; p <= end; p++) {
        btns += `<button class="page-btn ${p === currentPage ? 'active' : ''}" onclick="(${onPageClick})(${p})">${p}</button>`;
    }

    btns += `<button class="page-btn" ${currentPage === totalPages ? 'disabled' : ''} onclick="(${onPageClick})(${currentPage + 1})">&rsaquo;</button>`;

    el.innerHTML = `
        <div class="pagination-wrap">
            <div>페이지 <strong>${currentPage}</strong> / ${totalPages}</div>
            <div class="pagination-pages">${btns}</div>
        </div>
    `;
}


function statusAccent(state) {
    switch (state) {
        case 'DOWN':
        case 'UNREACHABLE':
        case 'CRITICAL': return 'critical';
        case 'WARNING': return 'warning';
        case 'UNKNOWN': return 'unknown';
        default: return '';
    }
}

function groupStatusAccent(counts) {
    if (counts.hosts_down > 0 || counts.hosts_unreachable > 0 || counts.services_critical > 0) return 'critical';
    if (counts.services_warning > 0) return 'warning';
    if (counts.services_unknown > 0) return 'unknown';
    return counts.has_problem ? 'critical' : '';
}

function monitoredStatusAccent(item, includeServices = false) {
    const services = includeServices ? item.services_count : null;
    const own = statusAccent(item.state);
    if (own === 'critical' || services?.critical > 0) return 'critical';
    if (own === 'warning' || services?.warning > 0) return 'warning';
    if (own === 'unknown' || services?.unknown > 0) return 'unknown';
    return Number(item.scheduled_downtime_depth) > 0 ? 'downtime' : '';
}
