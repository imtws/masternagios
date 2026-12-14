/* =========================================================================
 * MasterNagios: 여러 원격 Nagios를 한 화면에서 보는 조회 전용 뷰어
 *
 * - 다른 모듈 뒤에 마지막으로 읽는다.
 * - 선택한 대상의 명령은 api.php → 각 원격 서버의 cmd.cgi로 간다 (CommandController).
 * - 수집 서버(instance)·고객사(customer) 필터와 '수집 불가' 표시를 공통으로 제공한다.
 * ========================================================================= */

const MN = {
    instances: [],
    staleAfter: 180,
};
window.MN = MN;

// 탭별 수집 서버 · 고객사 필터 상태
['hostgroups', 'hosts', 'services', 'problems', 'downtimes'].forEach(tab => {
    AppState.filters[tab] = Object.assign({ instance: '', customer: '' }, AppState.filters[tab] || {});
});

function mnSetInstances(json) {
    MN.instances = Array.isArray(json.instances) ? json.instances : [];
    MN.staleAfter = Number(json.stale_after_sec) || 180;
    MNChip.setKnown(MN.instances);
    mnRefreshFilterSelects();
}

function mnCustomers() {
    return [...new Set(MN.instances.map(i => i.customer).filter(Boolean))].sort((a, b) => a.localeCompare(b, 'ko'));
}

function mnInstanceOptions(selected, allLabel = 'Nagios 서버 (전체)') {
    return `<option value="">${escapeHtml(allLabel)}</option>` + MN.instances.map(i =>
        `<option value="${escapeHtml(i.instance_id)}" ${selected === i.instance_id ? 'selected' : ''}>${escapeHtml(i.name)}${i.stale ? ' · 수집 불가' : ''}</option>`
    ).join('');
}

function mnCustomerOptions(selected) {
    return '<option value="">구분 (전체)</option>' + mnCustomers().map(c =>
        `<option value="${escapeHtml(c)}" ${selected === c ? 'selected' : ''}>${escapeHtml(c)}</option>`
    ).join('');
}

/** 필터 막대에 넣을 수집 서버 · 고객사 select */
function instanceFilterControls(tab) {
    const f = AppState.filters[tab] || {};
    return `
        <select class="modal-input mn-filter-select" data-mn-filter="instance" data-mn-tab="${tab}" title="Nagios 서버"
            onchange="setInstanceFilter('${tab}', 'instance', this.value)">${mnInstanceOptions(f.instance)}</select>
        <select class="modal-input mn-filter-select" data-mn-filter="customer" data-mn-tab="${tab}" title="구분"
            onchange="setInstanceFilter('${tab}', 'customer', this.value)">${mnCustomerOptions(f.customer)}</select>`;
}

/** 대상 서버 하나만 고르는 select (서버가 많아도 한 줄을 넘지 않게) */
function instanceSelect(tab, allLabel = 'Nagios 서버 (전체)') {
    const f = AppState.filters[tab] || {};
    return `<select class="modal-input mn-filter-select mn-instance-select ${f.instance ? 'is-active' : ''}" data-mn-filter="instance" data-mn-tab="${tab}"
        data-all-label="${escapeHtml(allLabel)}" title="Nagios 서버" onchange="setInstanceFilter('${tab}', 'instance', this.value)">
        ${mnInstanceOptions(f.instance, allLabel)}</select>`;
}

/** "전체 | 서버A | 서버B" 버튼 (수집 서버 고르기) */
function instanceSegments(tab, allLabel = '전체') {
    const f = AppState.filters[tab] || {};
    const options = [{ id: '', name: allLabel, stale: false },
        ...MN.instances.map(i => ({ id: i.instance_id, name: i.name, stale: i.stale }))];
    return `<div class="segmented-control mn-instance-segments" data-mn-segments="${tab}" data-all-label="${escapeHtml(allLabel)}" role="group" aria-label="Nagios 서버">`
        + options.map(o => `<button type="button" class="segment-btn ${(f.instance || '') === o.id ? 'active' : ''}"
            data-instance="${escapeHtml(o.id)}" aria-pressed="${(f.instance || '') === o.id}"
            title="${o.stale ? '수집 불가 - 마지막으로 받은 상태' : ''}"
            onclick="setInstanceFilter('${tab}', 'instance', this.dataset.instance)">${escapeHtml(o.name)}${o.stale ? ' <span class="pill pill-stale">수집 불가</span>' : ''}</button>`).join('')
        + '</div>';
}

/** 인스턴스 목록을 늦게 받았을 때 이미 그려진 select·버튼을 채운다. */
function mnRefreshFilterSelects() {
    document.querySelectorAll('[data-mn-segments]').forEach(el => {
        el.outerHTML = instanceSegments(el.dataset.mnSegments, el.dataset.allLabel);
    });
    document.querySelectorAll('select[data-mn-filter]').forEach(sel => {
        const f = AppState.filters[sel.dataset.mnTab] || {};
        sel.innerHTML = sel.dataset.mnFilter === 'instance' ? mnInstanceOptions(f.instance, sel.dataset.allLabel) : mnCustomerOptions(f.customer);
        sel.classList.toggle('is-active', Boolean(sel.dataset.mnFilter === 'instance' ? f.instance : f.customer));
    });
}

function setInstanceFilter(tab, field, value) {
    const f = AppState.filters[tab];
    f[field] = value;
    mnRefreshFilterSelects();
    if ('page' in f) f.page = 1;
    if ('commentPage' in f) f.commentPage = 1;
    clearAllSelections();
    loadCurrentTabData();
}

/** API 요청에 붙일 필터 값 */
function instanceQuery(tab) {
    const f = AppState.filters[tab] || {};
    return { instance: f.instance || '', customer: f.customer || '' };
}

/** 화면에서 직접 거르는 목록(다운타임·메모)용 */
function matchInstanceFilter(tab, item) {
    const f = AppState.filters[tab] || {};
    if (f.instance && item.instance_id !== f.instance) return false;
    if (f.customer && item.customer !== f.customer) return false;
    return true;
}

/** "instance_id::name" 키에서 이름 부분 */
function mnKeyName(key) {
    const i = String(key || '').indexOf('::');
    return i < 0 ? String(key || '') : String(key).slice(i + 2);
}

function isStale(item) {
    return Boolean(item && Number(item.collect_stale));
}

function staleBadge(item) {
    if (!isStale(item)) return '';
    const min = Math.round(MN.staleAfter / 60);
    return `<span class="pill pill-stale" title="원격 Nagios에서 ${min}분 넘게 수집하지 못했습니다. 마지막으로 받은 상태라 지금 상태와 다를 수 있습니다.">수집 불가</span>`;
}

/** 개발판: 구분(customer)이 서버 이름과 같으면 굳이 다시 보여 주지 않는다. */
function mnCustomerNote(item) {
    const c = item.customer || '';
    return c && c !== item.instance_name ? c : '';
}

/** 표의 'Nagios 서버' 칸: 색 칩 + 구분 */
function instanceCell(item) {
    const note = mnCustomerNote(item);
    return `<div class="mn-inst">${serverChip(item, {title: (item.instance_name || '') + (note ? ' · ' + note : '')})}${staleBadge(item)}</div>`
        + (note ? `<div class="mn-inst-note">${escapeHtml(note)}</div>` : '');
}

/** (본판 호환) 구분 칸. 개발판 표에서는 쓰지 않는다. */
function customerCell(item) {
    return `<span class="mn-customer">${escapeHtml(item.customer || '-')}</span>`;
}

/** 카드 안에 넣는 한 줄짜리 Nagios 서버 표시 */
function instanceTag(item) {
    return `<span class="mn-inst-tag">${serverChip(item, {small: true})}${staleBadge(item)}</span>`;
}

/** 상태 색 띠: 수집 불가면 회색 */
function mnAccent(item, accent) {
    return isStale(item) ? 'stale' : accent;
}

function mnRowClass(item) {
    return isStale(item) ? 'mn-stale' : '';
}

function mnAgo(ts) {
    if (!ts) return '없음';
    const sec = Math.max(0, Math.floor(Date.now() / 1000) - Number(ts));
    if (sec < 60) return `${sec}초 전`;
    if (sec < 3600) return `${Math.floor(sec / 60)}분 전`;
    return formatDuration(sec) + ' 전';
}

/* -------------------------------------------------------------------------
 * 선택 · 원격 명령
 * 선택 키는 "host:<instance_id>::<호스트>", "service:<instance_id>::<호스트>::<서비스>".
 * 서버가 달라도 이름이 같은 호스트를 따로 고를 수 있게 instance_id를 넣는다.
 * ------------------------------------------------------------------------- */

/** 선택 키에서 instance_id */
function mnKeyInstance(key) {
    const body = String(key || '').replace(/^(host|service):/, '');
    const i = body.indexOf('::');
    return i < 0 ? '' : body.slice(0, i);
}

function mnTargetKey(item, type) {
    return `${type}:${item.target_key}`;
}

/** 호스트·서비스 선택 체크박스 */
function mnCheckbox(item, type, selectType = type) {
    const key = mnTargetKey(item, type);
    const host = item.host_name || '';
    const svc = type === 'service' ? (item.service_description || '') : '';
    const label = `${item.instance_name || ''} ${host}${svc ? ' / ' + svc : ''} 선택`;
    return `<input type="checkbox" class="custom-checkbox" data-select-type="${selectType}" data-target-key="${escapeHtml(key)}"
        data-host="${escapeHtml(host)}" data-service="${escapeHtml(svc)}" data-target-type="${type}"
        data-host-key="${escapeHtml(type === 'host' ? item.target_key : (item.host_target_key || ''))}"
        data-instance-name="${escapeHtml(item.instance_name || '')}"
        data-notifications-enabled="${escapeHtml(String(item.notifications_enabled ?? ''))}"
        data-active-checks-enabled="${escapeHtml(String(item.active_checks_enabled ?? ''))}"
        aria-label="${escapeHtml(label)}" ${AppState.selectedTargets.has(key) ? 'checked' : ''}
        onclick="event.stopPropagation()" onchange="mnSelect(this)">`;
}

function mnSelect(input) {
    const d = input.dataset;
    toggleTargetSelection(d.targetKey, d.targetType || d.selectType, d.host, d.service || '', input.checked,
        d.notificationsEnabled, d.activeChecksEnabled);
    if (input.closest('.service-sub-item')) highlightInlineService(input);
    else if (input.closest('.host-item-card')) highlightCard(input);
    else highlightRow(input);
}

/** 행·카드를 누르면 안의 체크박스를 토글 (링크·버튼·입력란 누를 때는 제외) */
function mnRowToggle(event) {
    // 카드 '안쪽'의 링크·버튼 등을 누른 경우만 건너뛴다. (카드를 감싼 바깥 요소, 예: 서버별 묶음 <details>는 보지 않는다)
    const skip = event.target.closest('a, button, input, select, label, details, summary, .target-memo-preview');
    if (skip && skip !== event.currentTarget && event.currentTarget.contains(skip)) return;
    if (window.getSelection()?.toString()) return;
    event.currentTarget.querySelector('input[type="checkbox"][data-target-key]')?.click();
}

// 호스트그룹 자체를 고르는 체크박스는 설정 편집용이라 쓰지 않는다.
window.renderOverviewGroupCheckbox = () => '';

/**
 * 호스트 이름을 누르면 (viewnagios에서는 설정 편집 서랍) 그 호스트의 서비스 목록으로 간다.
 * hostKey는 "instance_id::host_name".
 */
window.openHostConfigDrawer = (hostKey, service = '') => {
    if (!hostKey) return;
    const f = AppState.filters.services;
    Object.assign(f, {
        page: 1, state: 'ALL', search: '', hostgroup: '', alarmFilter: '',
        host: hostKey, service: service || '', exactTarget: true, showAdvanced: false,
        // 호스트 키에 서버가 들어 있으므로 서버·구분 필터는 푼다 (남아 있으면 다른 서버 호스트가 안 보임)
        instance: '', customer: '',
    });
    document.getElementById('view-services').replaceChildren();
    switchTab('services');
};

/* -------------------------------------------------------------------------
 * 개발판: 뒤로 가기 / 앞으로 가기
 * 화면 상태(탭 + 그 탭의 필터 + 호스트그룹 상세)를 주소(#tab=…&…)에 담고,
 * 화면을 바꿀 때마다 방문 기록을 남긴다. 뒤로 가기를 누르면 그 상태를 되살린다.
 * 자동 새로고침처럼 상태가 같은 다시 그리기는 기록을 남기지 않는다.
 * ------------------------------------------------------------------------- */
/* -------------------------------------------------------------------------
 * 한 쪽에 보여 줄 줄 수 (호스트·서비스·전체 이슈 공통). 고른 값은 화면별로 브라우저에 기억한다.
 * ------------------------------------------------------------------------- */
const MN_PAGE_SIZES = [25, 50, 100, 200];
['hosts', 'services', 'problems'].forEach(tab => {
    let saved = 0;
    try { saved = Number(localStorage.getItem('mn_page_size_' + tab)); } catch (e) { /* 저장소 막힘 */ }
    if (MN_PAGE_SIZES.includes(saved)) AppState.filters[tab].limit = saved;
});

function mnPageSizeSelect(tab) {
    const cur = Number(AppState.filters[tab]?.limit) || 50;
    return `<select class="modal-input mn-filter-select" title="한 쪽에 보여 줄 줄 수" aria-label="한 쪽에 보여 줄 줄 수"
        onchange="setMnPageSize('${tab}', Number(this.value))">
        ${MN_PAGE_SIZES.map(n => `<option value="${n}" ${n === cur ? 'selected' : ''}>${n}줄씩</option>`).join('')}
    </select>`;
}

function setMnPageSize(tab, n) {
    if (!MN_PAGE_SIZES.includes(n)) return;
    const f = AppState.filters[tab];
    f.limit = n;
    try { localStorage.setItem('mn_page_size_' + tab, String(n)); } catch (e) { /* 저장소 막힘 */ }
    clearAllSelections();
    if (tab === 'problems') {
        f.hostPage = f.svcPage = 1;
        mnPushNav();
        renderProblemsContent(window.__problemsData || {});
        return;
    }
    f.page = 1;
    ({ hosts: loadHostsView, services: loadServicesView, logs: loadLogsView })[tab]();
}

/** list를 page쪽(1부터)으로 자른다. 쪽 번호는 범위 안으로 맞춘다. */
function mnPageSlice(list, page, limit) {
    const pages = Math.max(1, Math.ceil(list.length / limit));
    const p = Math.min(Math.max(1, Number(page) || 1), pages);
    return { items: list.slice((p - 1) * limit, p * limit), page: p, pages, offset: (p - 1) * limit };
}

const MN_NAV_TABS = ['tactical', 'hostgroups', 'hosts', 'services', 'problems', 'downtimes', 'servers', 'alarms', 'logs'];
const MN_NAV_SKIP = new Set(['showAdvanced', '_draft', 'limit', 'commentLimit', 'exactTarget']);
// 처음 값 (주소에는 기본값과 다른 것만 적는다)
const MN_NAV_DEFAULTS = JSON.parse(JSON.stringify(AppState.filters));
let mnNavRestoring = false;

function mnNavHash() {
    const tab = AppState.currentTab || 'tactical';
    const q = new URLSearchParams({ tab });
    const f = AppState.filters[tab] || {};
    const def = MN_NAV_DEFAULTS[tab] || {};
    for (const [k, v] of Object.entries(f)) {
        if (MN_NAV_SKIP.has(k) || v === null || v === undefined || typeof v === 'object') continue;
        if (v === def[k] || (v === '' && def[k] === undefined)) continue;
        q.set(k, String(v));
    }
    // 서비스 목록의 "이 호스트만 보기"는 exactTarget과 host가 짝이다
    if (f.exactTarget && f.host) q.set('exactTarget', '1');
    if (tab === 'hostgroups' && AppState.selectedHostgroup) q.set('detail', AppState.selectedHostgroup);
    return '#' + q.toString();
}

/** 지금 화면 상태를 방문 기록에 남긴다 (같으면 아무것도 안 함) */
function mnPushNav() {
    if (mnNavRestoring) return;
    const hash = mnNavHash();
    if (location.hash === hash && history.state?.mnNav) return;
    const url = location.pathname + location.search + hash;
    if (!history.state?.mnNav) {
        // 첫 화면: 기록을 새로 만들지 않고 현재 항목에 상태를 붙인다
        history.replaceState({ mnNav: true }, '', url);
    } else if (history.state.fromSchedule) {
        // 알림 일정 링크로 연 화면: 그 링크 항목을 바꿔 써서, 뒤로 가기 한 번에 대시보드로 돌아가게 한다
        history.replaceState({ mnNav: true }, '', url);
    } else {
        history.pushState({ mnNav: true }, '', url);
    }
}

/** 주소의 상태로 화면을 되살린다. 주소에 tab이 없으면 false */
function mnRestoreNav(hash = location.hash) {
    const q = new URLSearchParams(String(hash).replace(/^#/, ''));
    const tab = q.get('tab');
    if (!tab || !MN_NAV_TABS.includes(tab)) return false;
    const def = MN_NAV_DEFAULTS[tab] || {};
    const f = AppState.filters[tab];
    if (f) {
        for (const [k, v] of Object.entries(def)) {
            if (MN_NAV_SKIP.has(k)) continue; // 줄 수 같은 화면 설정은 되돌리지 않는다
            if (v === null || typeof v !== 'object') f[k] = v;
        }
        for (const [k, v] of q) {
            if (k === 'tab' || k === 'detail') continue;
            if (k === 'exactTarget') { f.exactTarget = true; continue; }
            if (!(k in def)) continue;
            const d = def[k];
            f[k] = typeof d === 'number' ? Number(v) : typeof d === 'boolean' ? v === 'true' : v;
        }
    }
    AppState.selectedHostgroup = tab === 'hostgroups' ? (q.get('detail') || null) : null;
    if (tab === 'tactical' && AppState.returningFromSchedule) {
        AppState.returningFromSchedule = false;
        AppState.preserveScheduleCalendar = true;
    }
    mnNavRestoring = true;
    try {
        if (tab !== 'tactical') document.getElementById(`view-${tab}`)?.replaceChildren();
        switchTab(tab);
    } finally {
        mnNavRestoring = false;
    }
    return true;
}

// 각 탭을 그리는 함수가 불릴 때 상태를 기록한다 (탭 이동·필터·페이지 바꾸기가 모두 여기로 온다)
['loadTacticalView', 'loadHostgroupsView', 'loadHostsView', 'loadServicesView', 'loadProblemsView',
    'loadDowntimesView', 'loadServersView', 'loadAlarmStatsView', 'loadLogsView'].forEach(name => {
    const orig = window[name];
    if (typeof orig !== 'function') return;
    window[name] = function (...args) {
        mnPushNav();
        return orig.apply(this, args);
    };
});
