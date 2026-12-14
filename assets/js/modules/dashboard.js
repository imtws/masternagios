/* =========================================================================
 * TACTICAL OVERVIEW (MasterNagios: 여러 수집 서버 합산)
 * ========================================================================= */

function mnDaemonSummaryText(instances) {
    if (!instances.length) return '등록된 Nagios 서버 없음';
    const stale = instances.filter(i => i.stale).length;
    return stale
        ? `Nagios 서버 ${instances.length}대 · 수집 불가 ${stale}대`
        : `Nagios 서버 ${instances.length}대 · 모두 정상 수집`;
}

function mnUpdateSidebar(json) {
    const tac = json.tactical;
    const problemCount = (tac.hosts.problems || 0) + (tac.services.problems || 0);
    const navProbBadge = document.getElementById('navProblemsBadge');
    if (navProbBadge) {
        navProbBadge.textContent = problemCount;
        navProbBadge.style.display = problemCount > 0 ? 'inline-block' : 'none';
    }
    const instances = json.instances || [];
    const daemonText = document.getElementById('daemonStatusText');
    if (daemonText) daemonText.textContent = mnDaemonSummaryText(instances);
    const dot = document.querySelector('.daemon-pill .pulse-dot');
    if (dot) dot.style.background = instances.some(i => i.stale) || !instances.length ? '#6b7280' : '';
}

async function loadTacticalSummary() {
    try {
        const res = await fetch('api.php?action=tactical');
        const json = await res.json();
        if (!json.success) return;
        mnSetInstances(json);
        mnUpdateSidebar(json);
    } catch (e) {
        console.error('Failed to load tactical summary', e);
    }
}

/* -------------------------------------------------------------------------
 * 개발판: 대시보드 경고는 '실제 알람이 나가는 장애(미처리 장애)'만 띄운다.
 * 수집 불가는 경고가 아니라 아래 서버 매트릭스의 '수집' 칸과 사이드바에만 보인다.
 * 수집을 중지한 서버는 애초에 목록에 없다.
 * ------------------------------------------------------------------------- */
function renderAlarmBanner(instances) {
    const rows = instances
        .filter(i => i.has_data && !i.stale && Number(i.tactical?.problems?.actionable_total) > 0)
        .sort((a, b) => b.tactical.problems.actionable_total - a.tactical.problems.actionable_total);
    if (!rows.length) return '';
    const total = rows.reduce((n, i) => n + Number(i.tactical.problems.actionable_total), 0);
    return `<div class="mn-alarm-banner" role="alert">
        <div class="mn-alarm-title"><span class="mn-alarm-dot"></span>실제 알람 발생 중 <strong>${total.toLocaleString()}건</strong></div>
        <div class="mn-alarm-list">${rows.map(i => {
            const p = i.tactical.problems;
            return `<button type="button" class="mn-alarm-item" data-id="${escapeHtml(i.instance_id)}"
                onclick="mnGoInstance('problems', this.dataset.id, {handled: 'unhandled'})" title="${escapeHtml(i.name)} 미처리 장애 보기">
                ${serverChip(i)} <span>호스트 ${p.actionable_hosts} · 서비스 ${p.actionable_services}</span></button>`;
        }).join('')}</div>
    </div>`;
}

/* 개발판: 서버 매트릭스 (서버 = 행) */
function mnMatrixSortKey(i) {
    const t = i.tactical || {}, h = t.hosts || {}, s = t.services || {}, p = t.problems || {};
    if (!i.has_data) return [3, 0, 0, 0];
    if (i.stale) return [2, 0, 0, 0];
    return [0, -(p.actionable_total || 0), -((h.down || 0) + (h.unreachable || 0) + (s.critical || 0)), -(s.warning || 0)];
}

function mnMatrixCell(value, cls, instanceId, tab, extra, title) {
    const n = Number(value || 0);
    if (!n) return `<td class="mn-mx-num is-zero">0</td>`;
    return `<td class="mn-mx-num"><button type="button" class="mn-mx-btn ${cls}" data-id="${escapeHtml(instanceId)}" data-extra="${escapeHtml(JSON.stringify(extra))}"
        title="${escapeHtml(title)}" onclick="mnGoInstance('${tab}', this.dataset.id, JSON.parse(this.dataset.extra))">${n.toLocaleString()}</button></td>`;
}

function renderServerMatrix(instances) {
    const rows = [...instances].sort((a, b) => {
        const ka = mnMatrixSortKey(a), kb = mnMatrixSortKey(b);
        for (let x = 0; x < ka.length; x++) if (ka[x] !== kb[x]) return ka[x] - kb[x];
        return String(a.name).localeCompare(String(b.name), 'ko');
    });
    const svcQ = state => ({state, host: '', service: '', search: '', exactTarget: false, alarmFilter: ''});
    return `<section class="toss-card mn-matrix">
        <div class="toss-card-header">
            <h2 class="toss-card-title">Nagios 서버별 현황</h2>
            <span class="text-sub text-xs">미처리 장애 많은 순 · 숫자를 누르면 해당 목록으로 이동</span>
        </div>
        <div class="toss-table-wrap">
            <table class="toss-table mn-matrix-table">
                <thead><tr>
                    <th>Nagios 서버</th>
                    <th class="mn-mx-num" title="실제 알람이 나가는 장애">미처리 장애</th>
                    <th class="mn-mx-num">호스트 DOWN</th>
                    <th class="mn-mx-num">UNREACH</th>
                    <th class="mn-mx-num">서비스 CRIT</th>
                    <th class="mn-mx-num">WARN</th>
                    <th class="mn-mx-num">UNKN</th>
                    <th class="mn-mx-num" title="알람Off·점검Off·다운타임·ACK·재확인 중·알림 시간 외">알람 안 나는 장애</th>
                    <th class="mn-mx-num">호스트 / 서비스</th>
                    <th>수집</th>
                </tr></thead>
                <tbody>${rows.map(i => {
                    const t = i.tactical || {}, h = t.hosts || {}, s = t.services || {}, p = t.problems || {};
                    const id = i.instance_id;
                    const live = i.has_data && !i.stale;
                    const quiet = (p.total || 0) - (p.actionable_total || 0);
                    const collect = !i.has_data ? '<span class="pill pill-stale">수집 전</span>'
                        : i.stale ? `<span class="pill pill-stale" title="${escapeHtml(i.last_error || '')}">수집 불가 · ${mnAgo(i.last_success)}</span>`
                        : i.last_error ? `<span class="pill pill-warn" title="${escapeHtml(i.last_error)}">최근 실패</span>`
                        : `<span class="mn-mx-ok">정상</span> <span class="text-sub text-xs">${mnAgo(i.last_success)}</span>`;
                    return `<tr class="${live ? '' : 'mn-stale'}" data-status-accent="${!live ? 'stale' : (p.actionable_total ? 'critical' : '')}">
                        <td><button type="button" class="mn-mx-name" data-id="${escapeHtml(id)}" onclick="mnGoInstance('hostgroups', this.dataset.id)" title="${escapeHtml(i.name)} 호스트그룹 보기">${serverChip(i, {withName: true})}</button></td>
                        ${live ? mnMatrixCell(p.actionable_total, 'is-crit is-strong', id, 'problems', {handled: 'unhandled'}, '미처리 장애 보기') : '<td class="mn-mx-num is-zero">-</td>'}
                        ${live ? mnMatrixCell(h.down, 'is-crit', id, 'hosts', {state: 'DOWN', search: ''}, 'DOWN 호스트 보기') : '<td class="mn-mx-num is-zero">-</td>'}
                        ${live ? mnMatrixCell(h.unreachable, 'is-crit', id, 'hosts', {state: 'UNREACHABLE', search: ''}, 'UNREACHABLE 호스트 보기') : '<td class="mn-mx-num is-zero">-</td>'}
                        ${live ? mnMatrixCell(s.critical, 'is-crit', id, 'services', svcQ('CRITICAL'), 'CRITICAL 서비스 보기') : '<td class="mn-mx-num is-zero">-</td>'}
                        ${live ? mnMatrixCell(s.warning, 'is-warn', id, 'services', svcQ('WARNING'), 'WARNING 서비스 보기') : '<td class="mn-mx-num is-zero">-</td>'}
                        ${live ? mnMatrixCell(s.unknown, 'is-unknown', id, 'services', svcQ('UNKNOWN'), 'UNKNOWN 서비스 보기') : '<td class="mn-mx-num is-zero">-</td>'}
                        ${live ? mnMatrixCell(quiet, 'is-muted', id, 'problems', {handled: 'all'}, '전체 장애 보기') : '<td class="mn-mx-num is-zero">-</td>'}
                        <td class="mn-mx-num text-sub">${Number(i.hosts || 0).toLocaleString()} / ${Number(i.services || 0).toLocaleString()}</td>
                        <td>${collect}</td>
                    </tr>`;
                }).join('')}</tbody>
            </table>
        </div>
    </section>`;
}

function renderStaleBanner(instances) {
    const stale = instances.filter(i => i.stale);
    if (!stale.length) return '';
    const min = Math.round(MN.staleAfter / 60);
    return `<div class="mn-stale-banner" role="alert">
        <div><strong>수집 불가 서버 ${stale.length}대:</strong> ${stale.map(i => escapeHtml(i.name)).join(', ')}<br>
        ${min}분 넘게 새 상태를 받지 못했습니다 (<a href="#" onclick="event.preventDefault(); switchTab('servers')">Nagios 서버 현황</a>). 이 서버의 항목은 회색 <span class="pill pill-stale">수집 불가</span> 표시와 함께 마지막으로 받은 상태를 보여 주며,
        아래 합계의 UP/OK·장애 수에서는 빼고 '수집 불가'로 따로 셉니다.</div>
    </div>`;
}

async function loadTacticalView(silent = false) {
    const container = document.getElementById('view-tactical');
    if (!silent && !container.innerHTML.trim()) {
        container.innerHTML = '<div class="toss-card p-12 text-center text-muted">대시보드 데이터 로딩 중...</div>';
    }

    try {
        const res = await fetch('api.php?action=tactical');
        const json = await res.json();
        if (!json.success) {
            if (!silent) {
                container.innerHTML = '<div class="toss-card p-6 text-center text-red-600">대시보드 로딩 실패: ' + escapeHtml(json.message || "오류") + '</div>';
            }
            return;
        }
        mnSetInstances(json);
        mnUpdateSidebar(json);

        const tac = json.tactical;
        const instances = json.instances || [];
        const live = instances.filter(i => i.has_data && !i.stale);
        const sumFlag = key => live.filter(i => String(i.programstatus?.[key]) === '1').length;
        const staleBox = n => n > 0 ? `<div class="stat-breakdown-row"><span class="pill pill-stale">수집 불가 ${Number(n).toLocaleString()}</span></div>` : '';

        const pStats = tac.problems || {};
        const actionableTotal = pStats.actionable_total !== undefined ? pStats.actionable_total : (tac.hosts.problems + tac.services.problems);
        const actionableHosts = pStats.actionable_hosts !== undefined ? pStats.actionable_hosts : tac.hosts.problems;
        const actionableSvcs = pStats.actionable_services !== undefined ? pStats.actionable_services : tac.services.problems;
        const totalProblemCount = pStats.total !== undefined ? pStats.total : (tac.hosts.down + tac.services.critical + tac.services.warning);

        const existingSchedule = silent || AppState.preserveScheduleCalendar
            ? container.querySelector('#dashboardNotificationSchedule') : null;
        AppState.preserveScheduleCalendar = false;
        container.innerHTML = `
            ${renderAlarmBanner(instances)}
            <div class="stats-grid">
                <!-- 1. 전체 호스트그룹 -->
                <div class="stat-card" style="cursor: pointer;" onclick="switchTab('hostgroups')" title="호스트그룹 오버뷰 바로가기">
                    <div>
                        <div class="stat-header">
                            <span>전체 호스트그룹</span>
                            ${(tac.hostgroups && tac.hostgroups.problems > 0)
                                ? `<span class="pill-dot pill-warn"><span class="status-dot"></span>장애 ${tac.hostgroups.problems}개</span>`
                                : `<span class="pill-dot pill-ok"><span class="status-dot"></span>전체 정상</span>`}
                        </div>
                        <div class="stat-value">${((tac.hostgroups ? tac.hostgroups.total : 0) || (AppState.cachedData.hostgroupsConfig?.length || 0)).toLocaleString()}</div>
                    </div>
                    <div class="stat-breakdown-vertical">
                        <div class="stat-breakdown-row"><span class="pill-dot pill-ok"><span class="status-dot"></span>정상: ${tac.hostgroups ? tac.hostgroups.normal : '-'}개</span></div>
                        <div class="stat-breakdown-row"><span class="pill-dot ${tac.hostgroups && tac.hostgroups.problems > 0 ? 'pill-crit' : 'pill-ok'}"><span class="status-dot"></span>장애 포함: ${tac.hostgroups ? tac.hostgroups.problems : 0}개</span></div>
                        ${staleBox(tac.hostgroups?.stale)}
                    </div>
                </div>

                <!-- 2. 전체 호스트 (세로 뱃지) -->
                <div class="stat-card" style="cursor: pointer;" onclick="switchTab('hosts'); setHostsStateFilter('ALL');" title="호스트 목록 바로가기">
                    <div>
                        <div class="stat-header">
                            <span>전체 호스트</span>
                            <span class="pill-dot pill-up"><span class="status-dot"></span>${tac.hosts.up} UP</span>
                        </div>
                        <div class="stat-value">${tac.hosts.total.toLocaleString()}</div>
                    </div>
                    <div class="stat-breakdown-vertical">
                        <div class="stat-breakdown-row"><span class="pill-dot pill-down" title="Down: 체크 실패한 전체 호스트"><span class="status-dot"></span>${tac.hosts.down} Down</span></div>
                        <div class="stat-breakdown-row"><span class="pill-dot pill-unreachable" title="호스트 Unreachable"><span class="status-dot"></span>${tac.hosts.unreachable} Unreach</span></div>
                        <div class="stat-breakdown-row"><span class="pill-dot pill-pending" title="호스트 Pending"><span class="status-dot"></span>${tac.hosts.pending} Pending</span></div>
                        ${staleBox(tac.hosts.stale)}
                    </div>
                </div>

                <!-- 3. 전체 서비스 (세로 뱃지) -->
                <div class="stat-card" style="cursor: pointer;" onclick="switchTab('services'); setServicesStateFilter('ALL');" title="전체 서비스 목록 바로가기">
                    <div>
                        <div class="stat-header">
                            <span>전체 서비스</span>
                            <span class="pill-dot pill-ok"><span class="status-dot"></span>${tac.services.ok} OK</span>
                        </div>
                        <div class="stat-value">${tac.services.total.toLocaleString()}</div>
                    </div>
                    <div class="stat-breakdown-vertical">
                        <div class="stat-breakdown-row"><span class="pill-dot pill-crit" title="서비스 Critical"><span class="status-dot"></span>${tac.services.critical} Crit</span></div>
                        <div class="stat-breakdown-row"><span class="pill-dot pill-warn" title="서비스 Warning"><span class="status-dot"></span>${tac.services.warning} Warn</span></div>
                        <div class="stat-breakdown-row"><span class="pill-dot pill-unknown" title="서비스 Unknown"><span class="status-dot"></span>${tac.services.unknown} Unkw</span></div>
                        ${staleBox(tac.services.stale)}
                    </div>
                </div>

                <!-- 4. 총 미처리 장애 (4번째 배치) -->
                <div class="stat-card status-card" data-status-accent="${actionableTotal > 0 ? 'critical' : ''}" style="cursor: pointer;" onclick="switchTab('problems'); setProblemsHandledFilter('unhandled');" title="미처리 장애: 알람Off·점검Off·다운타임·ACK·플래핑·재확인 중(SOFT)·알림 시간 외를 뺀 실제 알람 발송 장애">
                    <div>
                        <div class="stat-header">
                            <span>총 미처리 장애</span>
                        </div>
                        <div class="stat-value" style="color: var(--status-crit);">${actionableTotal.toLocaleString()}</div>
                    </div>
                    <div class="stat-breakdown-vertical">
                        <div class="stat-breakdown-row"><span class="pill-dot pill-down" title="알람 발생 미처리 호스트"><span class="status-dot"></span>미처리 호스트: ${actionableHosts}대</span></div>
                        <div class="stat-breakdown-row"><span class="pill-dot pill-crit" title="알람 발생 미처리 서비스"><span class="status-dot"></span>미처리 서비스: ${actionableSvcs}건</span></div>
                    </div>
                </div>

                <!-- 5. 전체 이슈 현황 (5번째 배치) -->
                <div class="stat-card" style="cursor: pointer;" onclick="switchTab('problems'); setProblemsHandledFilter('all');" title="전체 이슈 현황 바로가기 (경고, 장애, 알람 제외 포함)">
                    <div>
                        <div class="stat-header">
                            <span>전체 이슈 현황</span>
                        </div>
                        <div class="stat-value" style="color: var(--toss-text-main);">${totalProblemCount.toLocaleString()}</div>
                    </div>
                    <div class="stat-breakdown-vertical">
                        <div class="stat-breakdown-row"><span class="pill-dot pill-down" title="전체 장애 호스트"><span class="status-dot"></span>호스트 장애: ${pStats.total_hosts !== undefined ? pStats.total_hosts : tac.hosts.problems}대</span></div>
                        <div class="stat-breakdown-row"><span class="pill-dot pill-crit" title="전체 장애 서비스"><span class="status-dot"></span>서비스 장애: ${pStats.total_services !== undefined ? pStats.total_services : tac.services.problems}건</span></div>
                        <div class="stat-breakdown-row" style="gap: 3px; margin-top: 3px; flex-wrap: wrap;">
                            <span class="pill pill-crit" style="font-size: 9.5px; padding: 1px 4px; line-height: 1.2;" title="알람 비활성화 항목">알람Off ${pStats.muted_notif || 0}</span>
                            <span class="pill" style="font-size: 9.5px; padding: 1px 4px; line-height: 1.2; background: #f3f4f6; color: #4b5563; border: 1px solid #d1d5db;" title="점검(active check)이 꺼져 있어 알람이 나지 않는 장애">점검Off ${pStats.check_off || 0}</span>
                            <span class="pill pill-pending" style="font-size: 9.5px; padding: 1px 4px; line-height: 1.2;" title="다운타임 적용 항목">다운타임 ${pStats.in_downtime || 0}</span>
                            <span class="pill pill-warn" style="font-size: 9.5px; padding: 1px 4px; line-height: 1.2;" title="재확인 중(SOFT)이라 아직 알람이 나가지 않은 장애">재확인 ${pStats.soft || 0}</span>
                            ${pStats.out_of_period ? `<span class="pill" style="font-size: 9.5px; padding: 1px 4px; line-height: 1.2;" title="알림 시간대 밖이라 지금은 알람이 나가지 않는 장애">시간외 ${pStats.out_of_period}</span>` : ''}
                            ${pStats.global_off ? `<span class="pill pill-crit" style="font-size: 9.5px; padding: 1px 4px; line-height: 1.2;" title="서버 전체 알람 발송이 꺼진 Nagios 서버의 장애">서버알람Off ${pStats.global_off}</span>` : ''}
                            <span class="pill" style="font-size: 9.5px; padding: 1px 4px; line-height: 1.2; background: var(--status-unknown-bg, #e0e7ff); color: var(--status-unknown, #4338ca); border: 1px solid #c7d2fe; font-weight: 600;" title="장애 확인(ACK) 처리된 항목">ACK ${pStats.acknowledged || 0}</span>
                        </div>
                    </div>
                </div>

                <!-- 6. 데몬 시스템 현황: 수집기가 받아 온 각 서버의 programstatus -->
                <div class="stat-card" style="cursor: pointer;" onclick="switchTab('servers')" title="Nagios 서버 현황으로 이동">
                    <div>
                        <div class="stat-header">
                            <span>데몬 시스템 현황</span>
                            ${instances.length && live.length === instances.length
                                ? '<span class="pill-dot pill-ok"><span class="status-dot"></span>RUNNING</span>'
                                : '<span class="pill pill-stale">확인 불가 ' + (instances.length - live.length) + '</span>'}
                        </div>
                        <div class="stat-value" style="font-size: 20px;">${live.length} / ${instances.length}대</div>
                    </div>
                    <div class="stat-breakdown-vertical">
                        <div class="stat-breakdown-row"><span class="pill-dot ${sumFlag('enable_notifications') === live.length ? 'pill-ok' : 'pill-crit'}"><span class="status-dot"></span>알람 발송 활성: ${sumFlag('enable_notifications')}/${live.length}</span></div>
                        <div class="stat-breakdown-row"><span class="pill-dot ${sumFlag('active_service_checks_enabled') === live.length ? 'pill-ok' : 'pill-crit'}"><span class="status-dot"></span>체크 실행 활성: ${sumFlag('active_service_checks_enabled')}/${live.length}</span></div>
                    </div>
                </div>
            </div>

            ${renderServerMatrix(instances)}

            <section class="toss-card notification-schedule">
                <div class="toss-card-header">
                    <h2 class="toss-card-title">알림 일정</h2>
                    <span class="text-sub text-xs">KST</span>
                </div>
                <div id="dashboardNotificationSchedule" class="toss-card-body">일정을 불러오는 중…</div>
            </section>

        `;
        const schedule = container.querySelector('#dashboardNotificationSchedule');
        if (existingSchedule) schedule.replaceWith(existingSchedule);
        else loadNotificationSchedule(schedule);
    } catch (e) {
        if (!silent) {
            container.innerHTML = `<div class="toss-card p-6 text-center text-red-600">대시보드 로딩 실패: ${e.message}</div>`;
        }
    }
}

/** host는 "instance_id::host_name" 키, label은 화면에 보일 이름 */
function scheduleTargetLink(host, service = '', label = '') {
    label = label || (mnKeyName(host) + (service ? ' / ' + service : ''));
    const query = new URLSearchParams({scheduleHost: host});
    if (service) query.set('scheduleService', service);
    return `<a class="config-name-link schedule-target-link" data-schedule-target href="#${escapeHtml(query.toString())}">${escapeHtml(label)}</a>`;
}

async function loadNotificationSchedule(panel) {
    try {
        const response = await fetch('api.php?action=notification_schedule');
        const data = await response.json();
        if (!response.ok || !data.success) throw new Error('일정을 불러오지 못했습니다.');
        const today = formatUnixTime(Date.now() / 1000).slice(0, 10);
        let selected = today;
        let month = new Date(today.slice(0, 7) + '-01T00:00:00Z');
        const weekdays = ['일', '월', '화', '수', '목', '금', '토'];
        const dayCodes = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];
        const dayMs = 86400000;
        const dayKey = offset => new Date(month.getTime() + offset * dayMs).toISOString().slice(0, 10);

        panel.innerHTML = `
            <div class="notification-calendar">
                <div>
                    <div class="notification-calendar-nav">
                        <button type="button" class="btn btn-secondary btn-sm" data-month="-1" aria-label="이전 달">‹</button>
                        <strong data-month-label></strong>
                        <button type="button" class="btn btn-secondary btn-sm" data-month="1" aria-label="다음 달">›</button>
                        <button type="button" class="btn btn-secondary btn-sm" data-today>오늘</button>
                    </div>
                    <div class="notification-calendar-grid" data-days></div>
                </div>
                <div class="notification-calendar-agenda" data-agenda aria-live="polite"></div>
            </div>
            `;

        const periodByWeekday = dayCodes.map(code => data.periods.filter(period => period.rules[code]?.trim()));

        function renderPeriods() {
            const dayIndex = new Date(selected + 'T00:00:00Z').getUTCDay();
            const dayCode = dayCodes[dayIndex];
            return `<section class="notification-periods" aria-label="Timeperiods">
                <div class="notification-period-title"><strong>Timeperiods · ${selected === today ? '오늘' : '선택 날짜'}</strong><span class="text-sub text-xs">${data.periods.length}개</span></div>
                <p class="text-sub text-xs">${weekdays[dayIndex]}요일 기본 규칙입니다. 예외·제외 규칙은 각 시간대를 펼쳐 확인할 수 있습니다.</p>
                ${data.periods.length ? data.periods.map(period => `
                    <details class="notification-period">
                        <summary><span class="notification-period-row">
                            <span><strong>${escapeHtml(period.name)}</strong> ${instanceTag(period)}
                                ${period.alias && period.alias !== period.name ? `<span class="text-sub">${escapeHtml(period.alias)}</span>` : ''}
                                <small class="text-sub">호스트그룹 ${period.groups.length}개 · 호스트 ${period.hosts.length}대 · 서비스 ${period.services.length}개</small>
                            </span>
                            <span class="notification-period-hours">${escapeHtml(period.rules[dayCode] || '기본 허용 시간 없음')}</span>
                        </span></summary>
                        <dl class="notification-period-rules">
                            ${Object.entries(period.rules).map(([day, range]) => `<dt>${escapeHtml(weekdays[dayCodes.indexOf(day)] || day)}</dt><dd>${escapeHtml(range || '알림 없음')}</dd>`).join('')}
                        </dl>
                        ${[['소속 호스트그룹', period.groups, item => renderHostgroupLinks({hostgroups: [item.name], hostgroup_keys: [item.key]})],
                            ['호스트', period.hosts, item => scheduleTargetLink(item.key, '', item.name)],
                            ['서비스', period.services, item => scheduleTargetLink(item.host_key, item.service, item.host + ' / ' + item.service)]].filter(([, items]) => items.length).map(([title, items, render]) => `
                            <details class="notification-period-targets"><summary>${title} ${items.length}개</summary>
                            <ul>${items.map(item => `<li>${render(item)}</li>`).join('')}</ul></details>
                        `).join('')}
                    </details>
                `).join('') : '<p class="text-muted">등록된 Timeperiods가 없습니다.</p>'}
            </section>`;
        }

        function renderDays() {
            panel.querySelector('[data-month-label]').textContent = `${month.getUTCFullYear()}년 ${month.getUTCMonth() + 1}월`;
            const first = month.getUTCDay();
            const total = new Date(Date.UTC(month.getUTCFullYear(), month.getUTCMonth() + 1, 0)).getUTCDate();
            panel.querySelector('[data-days]').innerHTML = weekdays.map(day => `<span class="text-sub">${day}</span>`).join('')
                + '<span aria-hidden="true"></span>'.repeat(first)
                + Array.from({length: total}, (_, i) => {
                    const key = dayKey(i);
                    const periods = periodByWeekday[(first + i) % 7];
                    const periodLabel = periods.length ? `<span class="notification-calendar-job notification-calendar-period"
                        title="${escapeHtml('Timeperiods 기본 규칙 · ' + periods.map(period => period.name + ' (' + period.instance_name + ')').join(', '))}">
                        ${escapeHtml(periods[0].name)}${periods.length > 1 ? ` +${periods.length - 1}` : ''}
                    </span>` : '';
                    return `<button type="button" data-day="${key}" aria-pressed="${key === selected}"
                        ${key === today ? 'aria-current="date"' : ''} aria-label="${key}${periods.length ? `, Timeperiods 기본 규칙 ${periods.length}개` : ''}">
                        <span class="notification-calendar-date">${i + 1}</span>
                        ${periodLabel}
                    </button>`;
                }).join('');
            panel.querySelector('[data-agenda]').innerHTML = `
                <strong>${selected}</strong>
                <p class="text-sub text-xs">다운타임 기록은 <a href="#tab=logs&type=DOWNTIME_ALERT&period=7d" class="config-name-link">이벤트 로그</a>에서, 지금 걸려 있는 다운타임은 <a href="#tab=downtimes" class="config-name-link">다운타임 &amp; 메모 현황</a>에서 봅니다.</p>
                ${renderPeriods()}`;
        }

        panel.addEventListener('click', event => {
            const link = event.target.closest('[data-schedule-target]');
            if (link && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) {
                event.preventDefault();
                history.pushState({fromSchedule: true}, '', link.hash);
                showLinkedScheduleTarget(getLinkedScheduleTarget());
                return;
            }
            const button = event.target.closest('button');
            if (!button) return;
            if (button.dataset.day) {
                selected = button.dataset.day;
            } else if (button.dataset.month) {
                month = new Date(Date.UTC(month.getUTCFullYear(), month.getUTCMonth() + Number(button.dataset.month), 1));
                selected = dayKey(0);
            } else if (button.hasAttribute('data-today')) {
                selected = today;
                month = new Date(today.slice(0, 7) + '-01T00:00:00Z');
            } else {
                return;
            }
            renderDays();
            if (button.dataset.day) panel.querySelector(`[data-day="${selected}"]`).focus();
        });
        renderDays();
    } catch (error) {
        panel.textContent = '일정을 불러오지 못했습니다. 대시보드를 새로고침해 주세요.';
    }
}
