/* =========================================================================
 * 알람 통계 (개발판)
 * 원격 Nagios의 알림 기록(nagios.log)을 조회해 알람 최다 빈도 순위로 보여 준다.
 * 마스터에 이력을 쌓지 않고, 서버가 보관 중인 로그를 그때그때 읽는다 (서버·기간별 5분 캐시).
 * ========================================================================= */

AppState.filters.alarms = Object.assign({ period: '7d', from: '', to: '', instance: '', top: 20, view: 'services' }, AppState.filters.alarms || {});

/** KST 기준 YYYY-MM-DD (offset: 오늘에서 며칠 전) */
function alarmDate(offset = 0) {
    return formatUnixTime(Date.now() / 1000 - offset * 86400).slice(0, 10);
}

let alarmStatsSeq = 0;

const ALARM_KIND_LABEL = { down: 'DOWN', unreachable: 'UNREACH', critical: 'CRIT', warning: 'WARN', unknown: 'UNKN' };

async function loadAlarmStatsView(silent = false, refresh = false) {
    // 자동 새로고침(30초)으로는 다시 읽지 않는다. 원격 로그 조회가 무겁고, 서버 쪽 캐시도 5분이다.
    if (silent) return;
    const container = document.getElementById('view-alarms');
    const f = AppState.filters.alarms;
    const seq = ++alarmStatsSeq;

    container.innerHTML = `
        <div class="filter-bar" style="flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;">
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                <div class="segmented-control" role="group" aria-label="기간">
                    ${Object.entries({ today: '오늘', '7d': '최근 7일', '30d': '최근 30일', custom: '기간 지정' }).map(([k, v]) =>
                        `<button class="segment-btn ${f.period === k ? 'active' : ''}" aria-pressed="${f.period === k}" onclick="setAlarmStatsPeriod('${k}')">${v}</button>`).join('')}
                </div>
                ${f.period === 'custom' ? `<form class="mn-al-range" onsubmit="event.preventDefault(); applyAlarmStatsRange(this)">
                    <input type="date" name="from" class="modal-input" value="${escapeHtml(f.from)}" min="${alarmDate(90)}" max="${alarmDate(0)}" aria-label="시작일" required>
                    <span class="text-sub">~</span>
                    <input type="date" name="to" class="modal-input" value="${escapeHtml(f.to)}" min="${alarmDate(90)}" max="${alarmDate(0)}" aria-label="종료일" required>
                    <button type="submit" class="btn btn-primary btn-sm">조회</button>
                    <span class="text-sub text-xs">최대 31일 · 90일 전까지</span>
                </form>` : ''}
            </div>
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                ${instanceSelect('alarms', 'Nagios 서버 (전체)')}
                <select class="modal-input mn-filter-select" title="순위 개수" onchange="setAlarmStatsFilter('top', Number(this.value))">
                    ${[10, 20, 50, 100].map(n => `<option value="${n}" ${Number(f.top) === n ? 'selected' : ''}>Top ${n}</option>`).join('')}
                </select>
                <button class="btn btn-secondary btn-sm" onclick="loadAlarmStatsView(false, true)" title="원격 서버에서 알림 기록을 지금 다시 읽습니다">다시 조회</button>
            </div>
        </div>
        <div id="alarmStatsBody"><div class="toss-card p-12 text-center text-muted">
            원격 Nagios 서버의 알림 기록을 읽는 중입니다…<br>
            <span class="text-xs">처음 30일을 볼 때는 수십 초 걸릴 수 있습니다. 지난 날짜는 한 번 읽으면 다시 읽지 않고, 오늘 분만 5분마다 새로 읽습니다.</span>
        </div></div>`;

    try {
        const q = new URLSearchParams({ action: 'alarm_stats', period: f.period, top: f.top });
        if (f.period === 'custom') { q.set('from', f.from); q.set('to', f.to); }
        if (f.instance) q.set('instance', f.instance);
        if (refresh) q.set('refresh', '1');
        const res = await fetch(`api.php?${q}`);
        const json = await res.json();
        if (seq !== alarmStatsSeq) return; // 그새 조건이 바뀜
        if (!json.success) throw new Error(json.message || '조회 실패');
        renderAlarmStats(json);
        if (refresh) showToast('알람 통계', '원격 서버에서 알림 기록을 다시 읽었습니다.', 'success');
    } catch (e) {
        if (seq !== alarmStatsSeq) return;
        document.getElementById('alarmStatsBody').innerHTML =
            `<div class="toss-card p-6 text-center" style="color:var(--status-crit)">알람 통계를 불러오지 못했습니다: ${escapeHtml(e.message)}</div>`;
    }
}

function setAlarmStatsPeriod(period) {
    const f = AppState.filters.alarms;
    if (period === 'custom' && (!f.from || !f.to)) {
        // 처음 고르면 최근 7일로 채워 두고 바로 보여 준다
        f.from = alarmDate(6);
        f.to = alarmDate(0);
    }
    setAlarmStatsFilter('period', period);
}

function applyAlarmStatsRange(form) {
    const from = form.elements.from.value, to = form.elements.to.value;
    if (!from || !to) return;
    if (from > to) { showToast('기간 지정', '시작일이 종료일보다 뒤입니다.', 'warning'); return; }
    const days = Math.round((Date.parse(to) - Date.parse(from)) / 86400000) + 1;
    if (days > 31) { showToast('기간 지정', `기간은 최대 31일까지 볼 수 있습니다 (지금 ${days}일).`, 'warning'); return; }
    Object.assign(AppState.filters.alarms, { from, to });
    loadAlarmStatsView();
}

function setAlarmStatsFilter(key, value) {
    AppState.filters.alarms[key] = value;
    loadAlarmStatsView();
}

/** 집계 행(name 필드)을 서버 칩으로: 관리 화면에서 고른 색·칩 이름을 쓰도록 서버 목록에서 찾는다 */
function alarmInstChip(i) {
    return serverChip({ instance_id: i.instance_id, instance_name: i.name });
}

function alarmTime(ts) {
    return ts ? formatUnixTime(ts).slice(5, 16) : '-';
}

function alarmStatePill(state) {
    if (!state) return '<span class="text-sub text-xs" title="현재 설정에 없는 대상입니다">삭제됨</span>';
    const cls = { OK: 'pill-ok', UP: 'pill-up', WARNING: 'pill-warn', CRITICAL: 'pill-crit', UNKNOWN: 'pill-unknown', DOWN: 'pill-down', UNREACHABLE: 'pill-down' }[state] || 'pill-pending';
    return `<span class="pill ${cls}">${escapeHtml(state)}</span>`;
}

/** 장애 종류별 건수 막대 (이름표가 같이 붙어 색만으로 구분하지 않는다) */
/** 장애 지속 시간 합. 기간 끝까지 안 풀린 장애가 있으면 표시 */
function alarmDuration(r) {
    const txt = r.duration < 60 ? '1분 미만' : formatDuration(r.duration);
    return r.ongoing ? `${txt} <span class="mn-al-kind is-critical" title="조회 기간 끝까지 복구 알림이 없었습니다">계속 중</span>` : txt;
}

function alarmKindSplit(row) {
    const parts = [['critical', row.critical], ['warning', row.warning], ['unknown', row.unknown]].filter(([, n]) => n > 0);
    return parts.map(([k, n]) => `<span class="mn-al-kind is-${k}">${ALARM_KIND_LABEL[k]} ${n.toLocaleString()}</span>`).join('');
}

function renderAlarmStats(d) {
    const body = document.getElementById('alarmStatsBody');
    const f = AppState.filters.alarms;
    const t = d.totals;
    const failed = d.instances.filter(i => i.ok === false);
    const staleErr = d.instances.filter(i => i.stale_error);
    const partial = d.instances.filter(i => i.ok !== false && i.failed_days > 0);
    const maxInst = Math.max(1, ...d.instances.map(i => i.alarms));
    const fetched = Math.max(...d.instances.filter(i => i.fetched_at).map(i => i.fetched_at));

    const warn = failed.length || staleErr.length || partial.length ? `<div class="mn-al-warn" role="status">
        ${failed.length ? `<div><strong>알림 기록을 못 읽은 서버 ${failed.length}대</strong> (통계에서 빠짐):
            ${failed.map(i => `${alarmInstChip(i)} <span class="text-sub">${escapeHtml(i.error || '')}</span>`).join(' · ')}</div>` : ''}
        ${partial.length ? `<div><strong>일부 날짜를 못 읽은 서버</strong> (그날은 빠짐): ${partial.map(i => `${alarmInstChip(i)} <span class="text-sub">${i.failed_days}/${i.days}일 · ${escapeHtml(i.error || '')}</span>`).join(' · ')}</div>` : ''}
        ${staleErr.length ? `<div><strong>이전 조회 결과로 표시:</strong> ${staleErr.map(i => `${alarmInstChip(i)} <span class="text-sub">${escapeHtml(i.stale_error)}</span>`).join(' · ')}</div>` : ''}
    </div>` : '';

    const view = f.view === 'hosts' ? 'hosts' : 'services';

    body.innerHTML = `
        ${warn}
        <div class="stats-grid mn-al-stats">
            <div class="stat-card"><div><div class="stat-header"><span>발송된 알람</span><span class="text-sub text-xs">${escapeHtml(d.period === 'custom' ? '기간 지정' : d.period_label)}</span></div>
                <div class="stat-value" style="color:var(--status-crit)">${t.alarms.toLocaleString()}</div></div>
                <div class="stat-breakdown-vertical"><div class="stat-breakdown-row text-xs text-sub">
                    ${Object.entries(t.kinds).filter(([, n]) => n).map(([k, n]) => `${ALARM_KIND_LABEL[k]} ${n.toLocaleString()}`).join(' · ') || '없음'}</div></div></div>
            <div class="stat-card"><div><div class="stat-header"><span>장애 건수</span><span class="text-sub text-xs">참고</span></div><div class="stat-value">${t.incidents.toLocaleString()}</div></div>
                <div class="stat-breakdown-vertical"><div class="stat-breakdown-row text-xs text-sub">복구까지 이어진 알람을 1건으로 · 1건당 평균 ${t.incidents ? (t.alarms / t.incidents).toFixed(1) : 0}번 · 복구 알림 ${t.recoveries.toLocaleString()}건 별도</div></div></div>
            <div class="stat-card"><div><div class="stat-header"><span>알람 발생 서비스</span></div><div class="stat-value">${t.services.toLocaleString()}</div></div>
                <div class="stat-breakdown-vertical"><div class="stat-breakdown-row text-xs text-sub">호스트 ${t.hosts.toLocaleString()}대</div></div></div>
            <div class="stat-card"><div><div class="stat-header"><span>조회 기간</span></div>
                <div class="stat-value" style="font-size:15px;line-height:1.5">${formatUnixTime(d.range[0]).slice(0, 16)}<br>~ ${formatUnixTime(d.range[1]).slice(0, 16)}</div></div>
                <div class="stat-breakdown-vertical"><div class="stat-breakdown-row text-xs text-sub">오늘 분 원격 조회 ${Number.isFinite(fetched) ? mnAgo(fetched) : '-'} · 여러 담당자에게 간 같은 알람은 1번</div></div></div>
        </div>

        <div class="mn-al-grid">
            <section class="toss-card">
                <div class="toss-card-header"><h2 class="toss-card-title">Nagios 서버별 알람</h2></div>
                <div class="toss-card-body mn-al-bars">
                    ${d.instances.map(i => `
                        <button type="button" class="mn-al-bar-row" data-id="${escapeHtml(i.instance_id)}" ${i.ok === false ? 'disabled' : ''}
                            onclick="setAlarmStatsFilter('instance', AppState.filters.alarms.instance === this.dataset.id ? '' : this.dataset.id)"
                            title="${escapeHtml(i.name)}: 알람 ${i.alarms.toLocaleString()}번 · 장애 ${(i.incidents || 0).toLocaleString()}건 · 복구 ${i.recoveries.toLocaleString()}건 · 원격 조회 ${(i.elapsed_ms / 1000 || 0).toFixed(1)}초${i.ok === false ? ' · 조회 실패' : ''}">
                            <span class="mn-al-bar-label">${alarmInstChip(i)}</span>
                            <span class="mn-al-bar-track"><span class="mn-al-bar-fill" style="width:${(i.alarms / maxInst * 100).toFixed(1)}%"></span></span>
                            <span class="mn-al-bar-value">${i.ok === false ? '<span class="text-sub">조회 실패</span>' : i.alarms.toLocaleString()}</span>
                        </button>`).join('')}
                </div>
            </section>
            <section class="toss-card">
                <div class="toss-card-header"><h2 class="toss-card-title">일별 알람</h2><span class="text-sub text-xs">막대에 마우스를 올리면 서버별 건수 · 숫자는 가장 많은 날</span></div>
                <div class="toss-card-body">${renderAlarmColumns(d.daily.map(x => ({
                    label: x.date.slice(5).replace('-', '/'), value: x.total,
                    tip: `<strong>${x.date}</strong> 알람 ${x.total.toLocaleString()}번` + Object.entries(x.by_instance).sort((a, b) => b[1] - a[1])
                        .map(([id, n]) => `<div class="mn-al-tip-row">${serverChip({ instance_id: id, instance_name: '' })}<span>${n.toLocaleString()}</span></div>`).join(''),
                })), d.daily.length > 10 ? Math.ceil(d.daily.length / 8) : 1)}</div>
                <div class="toss-card-header" style="border-top:1px solid var(--toss-border-light,var(--toss-border));"><h2 class="toss-card-title">시간대별 알람</h2><span class="text-sub text-xs">KST</span></div>
                <div class="toss-card-body">${renderAlarmColumns(d.hourly.map((n, h) => ({
                    label: String(h), value: n, tip: `<strong>${h}시대</strong> 알람 ${n.toLocaleString()}번`,
                })), 3)}</div>
            </section>
        </div>

        <section class="toss-card">
            <div class="toss-card-header">
                <h2 class="toss-card-title">알람 최다 빈도 순위 <span class="text-sub" style="font-weight:600;">Top ${d.top}</span></h2>
                <div class="segmented-control" role="group" aria-label="순위 기준">
                    <button class="segment-btn ${view === 'services' ? 'active' : ''}" aria-pressed="${view === 'services'}" onclick="AppState.filters.alarms.view='services'; renderAlarmStats(window.__alarmStats)">서비스</button>
                    <button class="segment-btn ${view === 'hosts' ? 'active' : ''}" aria-pressed="${view === 'hosts'}" onclick="AppState.filters.alarms.view='hosts'; renderAlarmStats(window.__alarmStats)">호스트</button>
                </div>
            </div>
            <div class="toss-table-wrap">${view === 'hosts' ? renderAlarmHostTable(d.top_hosts) : renderAlarmServiceTable(d.top_services)}</div>
        </section>`;
    window.__alarmStats = d;
    bindAlarmTooltips(body);
}

/** 세로 막대 (한 계열, 한 색). labelEvery: 라벨을 몇 개마다 찍을지 */
function renderAlarmColumns(items, labelEvery = 1) {
    const max = Math.max(1, ...items.map(i => i.value));
    const peak = items.reduce((m, i) => i.value > m.value ? i : m, items[0] || { value: 0 });
    return `<div class="mn-al-cols" role="img" aria-label="${escapeHtml(items.map(i => `${i.label} ${i.value}건`).join(', '))}">
        <div class="mn-al-cols-plot">${items.map((i, idx) => `
            <div class="mn-al-col" tabindex="0" data-tip="${escapeHtml(i.tip)}">
                ${i === peak && i.value ? `<span class="mn-al-col-peak">${i.value.toLocaleString()}</span>` : ''}
                <span class="mn-al-col-bar ${i.value ? '' : 'is-zero'}" style="height:${(i.value / max * 100).toFixed(1)}%"></span>
                <span class="mn-al-col-label">${idx % labelEvery === 0 ? escapeHtml(i.label) : ''}</span>
            </div>`).join('')}
        </div></div>`;
}

function bindAlarmTooltips(root) {
    let tip = document.getElementById('mnAlarmTip');
    if (!tip) {
        tip = document.createElement('div');
        tip.id = 'mnAlarmTip';
        tip.className = 'mn-al-tip';
        tip.setAttribute('role', 'tooltip');
        document.body.appendChild(tip);
    }
    const show = el => {
        tip.innerHTML = el.dataset.tip;
        tip.style.display = 'block';
        const r = el.getBoundingClientRect();
        const w = tip.offsetWidth, h = tip.offsetHeight;
        tip.style.left = Math.max(8, Math.min(window.innerWidth - w - 8, r.left + r.width / 2 - w / 2)) + 'px';
        tip.style.top = Math.max(8, r.top - h - 8) + 'px';
    };
    const hide = () => { tip.style.display = 'none'; };
    root.querySelectorAll('[data-tip]').forEach(el => {
        el.addEventListener('mouseenter', () => show(el));
        el.addEventListener('focus', () => show(el));
        el.addEventListener('mouseleave', hide);
        el.addEventListener('blur', hide);
    });
}

function renderAlarmServiceTable(rows) {
    if (!rows.length) return '<div class="p-8 text-center text-muted">이 기간에 발생한 서비스 알람이 없습니다.</div>';
    const max = Math.max(1, ...rows.map(r => r.total));
    return `<table class="toss-table mn-al-table">
        <thead><tr><th style="width:44px;">순위</th><th>Nagios 서버</th><th>호스트그룹</th><th>호스트</th><th>서비스</th>
            <th class="mn-mx-num">알람 수</th><th>종류</th><th class="mn-mx-num" title="복구 알림이 올 때까지 이어진 알람을 1건으로 센 수">장애 건수</th><th title="장애가 시작돼서 복구될 때까지 걸린 시간의 합">장애 지속</th><th>현재 상태</th><th>마지막 알림</th><th>마지막 내용</th></tr></thead>
        <tbody>${rows.map((r, i) => `<tr>
            <td class="mn-mx-num font-bold">${i + 1}</td>
            <td>${serverChip(r)}</td>
            <td style="max-width:170px;">${r.hostgroups.length ? renderHostgroupLinks(r) : '<span class="text-sub">-</span>'}</td>
            <td class="font-bold">${r.exists || r.hostgroups.length ? `<button type="button" class="config-name-link font-bold" data-key="${escapeHtml(r.host_target_key)}" onclick="openHostConfigDrawer(this.dataset.key)" title="이 호스트의 서비스 보기">${escapeHtml(r.host)}</button>` : escapeHtml(r.host)}</td>
            <td>${r.exists ? `<button type="button" class="config-name-link" data-key="${escapeHtml(r.host_target_key)}" data-svc="${escapeHtml(r.service)}" onclick="openHostConfigDrawer(this.dataset.key, this.dataset.svc)" title="이 서비스 보기">${escapeHtml(r.service)}</button>` : escapeHtml(r.service)}</td>
            <td class="mn-mx-num"><div class="mn-al-count"><span class="mn-al-count-bar" style="width:${(r.total / max * 100).toFixed(1)}%"></span><strong>${r.total.toLocaleString()}</strong></div></td>
            <td><div class="mn-al-kinds">${alarmKindSplit(r)}</div></td>
            <td class="mn-mx-num text-sm">${r.incidents.toLocaleString()}</td>
            <td class="text-sm">${alarmDuration(r)}</td>
            <td>${alarmStatePill(r.current_state)}</td>
            <td class="font-mono text-xs" title="첫 알림 ${escapeHtml(formatUnixTime(r.first_ts))}">${alarmTime(r.last_ts)}</td>
            <td style="max-width:300px;"><div class="check-output-line truncate" title="${escapeHtml(r.last_output)}">${escapeHtml(r.last_output || '-')}</div></td>
        </tr>`).join('')}</tbody></table>`;
}

function renderAlarmHostTable(rows) {
    if (!rows.length) return '<div class="p-8 text-center text-muted">이 기간에 알람이 발생한 호스트가 없습니다.</div>';
    const max = Math.max(1, ...rows.map(r => r.total));
    return `<table class="toss-table mn-al-table">
        <thead><tr><th style="width:44px;">순위</th><th>Nagios 서버</th><th>호스트그룹</th><th>호스트</th><th>IP 주소</th>
            <th class="mn-mx-num">알람 수</th><th>호스트 / 서비스 알람</th><th class="mn-mx-num" title="복구 알림이 올 때까지 이어진 알람을 1건으로 센 수">장애 건수</th><th title="장애가 시작돼서 복구될 때까지 걸린 시간의 합">장애 지속</th><th>최다 빈도 서비스</th><th>현재 상태</th><th>마지막 알림</th></tr></thead>
        <tbody>${rows.map((r, i) => `<tr>
            <td class="mn-mx-num font-bold">${i + 1}</td>
            <td>${serverChip(r)}</td>
            <td style="max-width:170px;">${r.hostgroups.length ? renderHostgroupLinks(r) : '<span class="text-sub">-</span>'}</td>
            <td class="font-bold">${r.exists ? `<button type="button" class="config-name-link font-bold" data-key="${escapeHtml(r.target_key)}" onclick="openHostConfigDrawer(this.dataset.key)" title="이 호스트의 서비스 보기">${escapeHtml(r.host)}</button>` : escapeHtml(r.host)}</td>
            <td class="font-mono text-sm">${escapeHtml(r.address || '-')}</td>
            <td class="mn-mx-num"><div class="mn-al-count"><span class="mn-al-count-bar" style="width:${(r.total / max * 100).toFixed(1)}%"></span><strong>${r.total.toLocaleString()}</strong></div></td>
            <td class="text-sm">${r.host_alarms.toLocaleString()} / ${r.service_alarms.toLocaleString()}</td>
            <td class="mn-mx-num text-sm">${r.incidents.toLocaleString()}</td>
            <td class="text-sm">${alarmDuration(r)}</td>
            <td class="text-xs">${Object.entries(r.top_services).map(([s, n]) => `<div class="truncate" style="max-width:240px;" title="${escapeHtml(s)}">${escapeHtml(s)} <strong>${n.toLocaleString()}</strong></div>`).join('')}
                ${r.service_count > 3 ? `<div class="text-sub">외 ${r.service_count - 3}개</div>` : ''}</td>
            <td>${alarmStatePill(r.current_state)}</td>
            <td class="font-mono text-xs">${alarmTime(r.last_ts)}</td>
        </tr>`).join('')}</tbody></table>`;
}
