/* =========================================================================
 * Nagios 서버 현황 (MasterNagios)
 * 원격 Nagios 서버마다 수집 상태, Nagios 데몬 상태(programstatus), 모니터링 집계를 보여 준다.
 * 값은 모두 수집기가 매분 받아 온 것이다. 화면을 열 때 원격 서버에 직접 묻지 않는다.
 * ========================================================================= */

function mnStatPill(label, value, cls) {
    return `<span class="mn-srv-stat ${cls}"><span class="mn-srv-stat-value">${Number(value || 0).toLocaleString()}</span><span class="mn-srv-stat-label">${label}</span></span>`;
}

function mnFlagRow(label, value, stale) {
    if (value === undefined || value === null || value === '') return '';
    const on = String(value) === '1';
    const cls = stale ? 'pill-pending' : on ? 'pill-ok' : 'pill-crit';
    return `<div class="mn-srv-kv"><span>${label}</span><span class="pill-dot ${cls}"><span class="status-dot"></span>${on ? '활성화' : '비활성화'}</span></div>`;
}

function mnGoInstance(tab, instanceId, extra = {}) {
    const f = AppState.filters[tab];
    Object.assign(f, { instance: instanceId, customer: '' }, extra);
    if ('page' in f) f.page = 1;
    document.getElementById(`view-${tab}`).replaceChildren();
    switchTab(tab);
}

function renderServerCard(i) {
    const now = Math.floor(Date.now() / 1000);
    const p = i.programstatus || {};
    const t = i.tactical || { hosts: {}, services: {}, problems: {} };
    const h = t.hosts || {}, s = t.services || {}, pr = t.problems || {};
    const id = escapeHtml(i.instance_id);
    let state, stateCls;
    if (!i.has_data) { state = '수집 전'; stateCls = 'is-stale'; }
    else if (i.stale) { state = '수집 불가'; stateCls = 'is-stale'; }
    else if (i.last_error) { state = '최근 실패'; stateCls = 'is-warn'; }
    else { state = '정상 수집'; stateCls = 'is-ok'; }
    const daemon = i.has_data && !i.stale ? '<span class="pill pill-ok">RUNNING</span>' : '<span class="pill pill-stale">확인 불가</span>';

    return `<article class="toss-card mn-srv-card ${stateCls}" data-status-accent="${i.stale || !i.has_data ? 'stale' : (pr.actionable_total > 0 ? 'critical' : '')}">
        <header class="mn-srv-head">
            <div>
                <h3 class="mn-srv-name">${serverChip(i, {withName: true})}</h3>
                <div class="mn-srv-sub">${i.customer && i.customer !== i.name ? escapeHtml(i.customer) + " · " : ""}Nagios ${escapeHtml(i.nagios_version || '-')} · <span class="font-mono">${id}</span></div>
            </div>
            <span class="mn-srv-state">${state}</span>
        </header>

        ${i.stale && i.has_data ? `<div class="mn-srv-alert">마지막 수집 성공 후 ${mnAgo(i.last_success)}이 지났습니다. 아래 값은 그때 받은 상태입니다.</div>` : ''}
        ${i.last_error ? `<div class="mn-srv-error"><strong>수집 오류</strong> ${escapeHtml(i.last_error)}${i.consecutive_failures > 1 ? ` (연속 ${i.consecutive_failures}회)` : ''}</div>` : ''}
        ${i.objects_error ? `<div class="mn-srv-warn"><strong>설정 정보 갱신 실패</strong> 이전 값 사용 · ${escapeHtml(i.objects_error)}</div>` : ''}

        <div class="mn-srv-grid">
            <section>
                <h4>모니터링 현황</h4>
                <div class="mn-srv-stats">
                    ${mnStatPill('호스트', i.hosts, '')}
                    ${mnStatPill('UP', h.up, 'ok')}
                    ${mnStatPill('DOWN', h.down, h.down ? 'crit' : '')}
                    ${mnStatPill('UNREACH', h.unreachable, h.unreachable ? 'crit' : '')}
                </div>
                <div class="mn-srv-stats">
                    ${mnStatPill('서비스', i.services, '')}
                    ${mnStatPill('OK', s.ok, 'ok')}
                    ${mnStatPill('WARN', s.warning, s.warning ? 'warn' : '')}
                    ${mnStatPill('CRIT', s.critical, s.critical ? 'crit' : '')}
                    ${mnStatPill('UNKN', s.unknown, s.unknown ? 'unknown' : '')}
                </div>
                <div class="mn-srv-stats">
                    ${mnStatPill('미처리 장애', pr.actionable_total, pr.actionable_total ? 'crit' : 'ok')}
                    ${mnStatPill('알람Off', pr.muted_notif, '')}
                    ${mnStatPill('점검Off', pr.check_off, '')}
                    ${mnStatPill('다운타임', pr.in_downtime, '')}
                    ${mnStatPill('ACK', pr.acknowledged, '')}
                </div>
            </section>
            <section>
                <h4>Nagios 데몬 ${daemon}</h4>
                <div class="mn-srv-kv"><span>PID</span><span class="font-mono">${escapeHtml(p.nagios_pid || '-')}</span></div>
                <div class="mn-srv-kv"><span>가동 시간</span><span>${p.program_start ? formatDuration(now - Number(p.program_start)) : '-'}</span></div>
                <div class="mn-srv-kv"><span>시작 시각</span><span class="font-mono">${p.program_start ? formatUnixTime(p.program_start) : '-'}</span></div>
                ${mnFlagRow('알람 발송', p.enable_notifications, i.stale)}
                ${mnFlagRow('서비스 체크', p.active_service_checks_enabled, i.stale)}
                ${mnFlagRow('호스트 체크', p.active_host_checks_enabled, i.stale)}
                ${mnFlagRow('이벤트 핸들러', p.enable_event_handlers, i.stale)}
                ${mnFlagRow('플래핑 감지', p.enable_flap_detection, i.stale)}
            </section>
            <section>
                <h4>수집</h4>
                <div class="mn-srv-kv"><span>마지막 성공</span><span class="font-mono">${i.last_success ? formatUnixTime(i.last_success) : '없음'}</span></div>
                <div class="mn-srv-kv"><span></span><span class="text-sub">${i.last_success ? mnAgo(i.last_success) : ''}</span></div>
                <div class="mn-srv-kv"><span>마지막 시도</span><span class="font-mono">${i.last_attempt ? formatUnixTime(i.last_attempt) : '-'}</span></div>
                <div class="mn-srv-kv"><span>수집 소요</span><span>${i.last_duration_ms != null ? (i.last_duration_ms / 1000).toFixed(1) + '초' : '-'}</span></div>
                <div class="mn-srv-kv"><span>설정 정보 수집</span><span class="font-mono">${i.objects_collected_at ? formatUnixTime(i.objects_collected_at) : '-'}</span></div>
                <div class="mn-srv-kv"><span>Nagios 상태 갱신</span><span class="font-mono">${p.last_data_update ? formatUnixTime(p.last_data_update) : '-'}</span></div>
            </section>
        </div>

        <footer class="mn-srv-actions">
            <button type="button" class="btn btn-secondary btn-sm" data-id="${id}" onclick="mnGoInstance('hostgroups', this.dataset.id)">호스트그룹</button>
            <button type="button" class="btn btn-secondary btn-sm" data-id="${id}" onclick="mnGoInstance('hosts', this.dataset.id, {state: 'ALL'})">호스트</button>
            <button type="button" class="btn btn-secondary btn-sm" data-id="${id}" onclick="mnGoInstance('services', this.dataset.id, {state: 'ALL', host: '', exactTarget: false})">서비스</button>
            <button type="button" class="btn btn-primary btn-sm" data-id="${id}" onclick="mnGoInstance('problems', this.dataset.id, {handled: 'unhandled'})">미처리 장애 ${Number(pr.actionable_total || 0)}건</button>
        </footer>
    </article>`;
}

async function loadServersView(silent = false) {
    const container = document.getElementById('view-servers');
    if (!silent && !container.innerHTML.trim()) {
        container.innerHTML = '<div class="toss-card p-12 text-center text-muted">Nagios 서버 현황 로딩 중...</div>';
    }
    try {
        const res = await fetch('api.php?action=tactical');
        const json = await res.json();
        if (!json.success) throw new Error(json.message || '조회 실패');
        mnSetInstances(json);
        mnUpdateSidebar(json);
        const list = json.instances || [];
        const live = list.filter(i => i.has_data && !i.stale).length;
        const stale = list.length - live;
        const failing = list.filter(i => i.last_error).length;
        const t = json.tactical || {};
        container.innerHTML = `
            ${renderStaleBanner(list)}
            <div class="stats-grid mn-srv-summary">
                <div class="stat-card"><div class="stat-header"><span>Nagios 서버</span></div><div class="stat-value">${list.length}대</div>
                    <div class="stat-breakdown-vertical"><div class="stat-breakdown-row"><span class="pill-dot pill-ok"><span class="status-dot"></span>정상 수집 ${live}대</span></div>
                    ${stale ? `<div class="stat-breakdown-row"><span class="pill pill-stale">수집 불가 ${stale}대</span></div>` : ''}</div></div>
                <div class="stat-card"><div class="stat-header"><span>최근 수집 실패</span></div><div class="stat-value" style="${failing ? 'color:var(--status-crit)' : ''}">${failing}대</div>
                    <div class="stat-breakdown-vertical"><div class="stat-breakdown-row text-sub text-xs">${MN.staleAfter / 60}분 넘게 실패하면 수집 불가로 바뀝니다.</div></div></div>
                <div class="stat-card"><div class="stat-header"><span>전체 호스트</span></div><div class="stat-value">${Number(t.hosts?.total || 0).toLocaleString()}</div>
                    <div class="stat-breakdown-vertical"><div class="stat-breakdown-row"><span class="pill-dot pill-down"><span class="status-dot"></span>${t.hosts?.down || 0} Down</span></div></div></div>
                <div class="stat-card"><div class="stat-header"><span>전체 서비스</span></div><div class="stat-value">${Number(t.services?.total || 0).toLocaleString()}</div>
                    <div class="stat-breakdown-vertical"><div class="stat-breakdown-row"><span class="pill-dot pill-crit"><span class="status-dot"></span>${t.services?.critical || 0} Crit</span></div></div></div>
            </div>
            <p class="text-sub text-xs" style="margin:0 0 12px;">각 원격 Nagios에서 수집기가 매분 받아 온 값입니다 (statusjson.cgi programstatus·hostlist·servicelist). 화면 갱신 ${escapeHtml(json.timestamp_str || '')}.
                서버 추가·수정·사용 중지는 <a href="admin/">Nagios 서버 관리</a>에서 합니다.</p>
            <div class="mn-srv-list">${list.length ? list.map(renderServerCard).join('') : '<div class="toss-card p-12 text-center text-muted">등록된 Nagios 서버가 없습니다. <a href="admin/">Nagios 서버 관리</a>에서 등록하세요.</div>'}</div>`;
    } catch (e) {
        if (!silent) container.innerHTML = `<div class="toss-card p-6 text-center text-red-600">Nagios 서버 현황 로딩 실패: ${escapeHtml(e.message)}</div>`;
    }
}
