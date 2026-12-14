/**
 * MasterNagios - Nagios 서버 관리 화면
 */
(() => {
    'use strict';

    const API = 'api.php';
    const $ = (sel, root = document) => root.querySelector(sel);

    const state = {
        instances: [],
        selected: new Set(),   // 체크한 instance_id
        testedFingerprint: null,
        forceFingerprint: null,
        audit: { page: 1, search: '' },
    };

    function escapeHtml(v) {
        return String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    }

    function fmtTime(epoch) {
        if (!epoch) return '-';
        const d = new Date(epoch * 1000);
        const p = n => String(n).padStart(2, '0');
        return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}:${p(d.getSeconds())}`;
    }

    function fmtAgo(epoch, now) {
        if (!epoch) return '';
        const s = Math.max(0, now - epoch);
        if (s < 60) return `${s}초 전`;
        if (s < 3600) return `${Math.floor(s / 60)}분 전`;
        if (s < 86400) return `${Math.floor(s / 3600)}시간 전`;
        return `${Math.floor(s / 86400)}일 전`;
    }

    /** 뷰어와 같은 알림 (assets/js/common/toast.js) */
    function toast(title, message, type = 'success') {
        window.showToast(title, message, type);
    }

    async function api(action, body = null, query = {}) {
        const qs = new URLSearchParams({ action, ...query });
        const opts = { cache: 'no-store', headers: { Accept: 'application/json' } };
        if (body !== null) {
            opts.method = 'POST';
            opts.headers['Content-Type'] = 'application/json';
            opts.headers['X-Requested-With'] = 'masternagios';
            opts.body = JSON.stringify({ action, ...body });
        }
        const res = await fetch(`${API}?${qs}`, opts);
        let data;
        try {
            data = await res.json();
        } catch {
            throw Object.assign(new Error(`서버 응답을 해석할 수 없습니다 (HTTP ${res.status})`), { data: null });
        }
        if (!res.ok || data.success === false) {
            throw Object.assign(new Error(data.message || `HTTP ${res.status}`), { data });
        }
        return data;
    }

    /* ---------------------------------------------------------------- 목록 */

    /**
     * 수집 오류 요약. 요청마다 한 줄씩("query: 오류") 오므로, 같은 오류면 한 줄로 묶고 아니면 첫 줄 + 외 N건.
     * 전체 내용은 title(마우스 올림)로 본다.
     */
    function summarizeError(err) {
        const lines = String(err).split('\n').map(l => l.trim()).filter(Boolean);
        if (lines.length <= 1) return lines[0] || '';
        const reasons = lines.map(l => l.replace(/^[a-z]+\.[a-z]+:\s*/, ''));
        if (reasons.every(r => r === reasons[0])) return `요청 ${lines.length}건 모두 실패: ${reasons[0]}`;
        return `${lines[0]} (외 ${lines.length - 1}건)`;
    }

    function collectCell(inst, now) {
        const c = inst.collect || {};
        if (!inst.enabled) return '<span class="pill pill-pending">사용 안 함</span>';
        if (!c.last_attempt) return '<span class="pill pill-pending">수집 전</span><div class="text-muted admin-sub">cron 실행을 기다리는 중</div>';

        const parts = [];
        if (c.stale) {
            parts.push('<span class="pill admin-pill-stale">수집 불가</span>');
        } else if (c.last_error) {
            parts.push('<span class="pill pill-warn">최근 실패</span>');
        } else {
            parts.push('<span class="pill pill-ok">정상</span>');
        }
        parts.push(`<div class="admin-sub">마지막 성공: ${c.last_success ? `${fmtTime(c.last_success)} <span class="text-muted">(${fmtAgo(c.last_success, now)})</span>` : '<b>없음</b>'}</div>`);
        parts.push(`<div class="admin-sub text-muted">마지막 시도: ${fmtTime(c.last_attempt)}${c.last_duration_ms != null ? ` · ${c.last_duration_ms}ms` : ''}</div>`);
        if (c.last_error) {
            parts.push(`<div class="admin-error-text" title="${escapeHtml(c.last_error)}">${escapeHtml(summarizeError(c.last_error))}</div>`);
        }
        if (c.objects_error) {
            parts.push(`<div class="admin-warn-text">설정 정보 수집 실패, 이전 값 사용 (${fmtTime(c.objects_collected_at)} 수집분)<br>${escapeHtml(c.objects_error)}</div>`);
        }
        return parts.join('');
    }

    function renderInstances(data) {
        const tbody = $('#instanceRows');
        const now = data.now;

        const notice = $('#globalNotice');
        const notices = [];
        if (!data.key.ok) notices.push(`암호화 키 오류: ${data.key.message}`);
        const enabled = data.instances.filter(i => i.enabled);
        const stale = enabled.filter(i => i.collect?.stale && i.collect?.last_attempt);
        if (stale.length) notices.push(`수집 불가 상태(${data.stale_after_sec / 60}분 넘게 수집 실패)인 서버가 ${stale.length}대 있습니다: ${stale.map(i => i.name).join(', ')}`);
        if (enabled.length && !data.collector) notices.push('수집기가 아직 한 번도 실행되지 않았습니다. cron 등록을 확인하세요 (README 참고).');
        else if (enabled.length && data.collector && now - data.collector.finished_at > data.stale_after_sec) {
            notices.push(`수집기가 ${fmtAgo(data.collector.finished_at, now)} 이후 실행되지 않았습니다. cron을 확인하세요.`);
        }
        notice.hidden = notices.length === 0;
        notice.innerHTML = notices.map(n => `<div>${escapeHtml(n)}</div>`).join('');

        $('#collectorStatus').textContent = data.collector
            ? `수집기 마지막 실행: ${fmtTime(data.collector.finished_at)} (${fmtAgo(data.collector.finished_at, now)}) · ${data.collector.instances}대 중 실패 ${data.collector.failed}대`
            : '수집기 실행 기록 없음';

        if (!data.instances.length) {
            tbody.innerHTML = '<tr><td colspan="10" class="text-muted admin-empty">등록된 Nagios 서버가 없습니다. 오른쪽 위 "Nagios 서버 추가"로 등록하세요.</td></tr>';
            syncSelection();
            return;
        }

        tbody.innerHTML = data.instances.map(inst => {
            const c = inst.collect || {};
            const counts = c.counts || {};
            const fx = inst.fixtures;
            const checked = state.selected.has(inst.instance_id);
            return `<tr data-id="${escapeHtml(inst.instance_id)}" class="admin-row ${checked ? 'is-selected' : ''}">
                <td><input type="checkbox" class="custom-checkbox" data-select="${escapeHtml(inst.instance_id)}" aria-label="${escapeHtml(inst.name)} 선택" ${checked ? 'checked' : ''}></td>
                <td><div class="font-semibold">${serverChip(inst, {withName: true})}</div><div class="text-muted admin-sub font-mono">${escapeHtml(inst.instance_id)}</div></td>
                <td>${escapeHtml(inst.customer)}</td>
                <td><div class="font-mono admin-url">${escapeHtml(inst.base_url)}${inst.source === 'export' ? '<span class="admin-source-tag" title="내보내기 스크립트로 status.dat 수집">Nagios 3 내보내기</span>' : ''}</div><div class="text-muted admin-sub">${escapeHtml(inst.username)}</div></td>
                <td>${inst.verify_tls ? '검증' : '<span class="admin-warn-text">검증 안 함</span>'}</td>
                <td>${inst.enabled ? '사용' : '<span class="text-muted">안 함</span>'}</td>
                <td class="admin-collect-cell">${collectCell(inst, now)}</td>
                <td class="font-mono">${escapeHtml(c.nagios_version || '-')}</td>
                <td>${counts.hosts ?? '-'} / ${counts.services ?? '-'}</td>
                <td>${fx ? `${fmtTime(fx.saved_at)}${fx.all_ok ? '' : '<div class="admin-warn-text">일부 실패</div>'}` : '<span class="text-muted">-</span>'}</td>
            </tr>`;
        }).join('');
        syncSelection();
    }

    async function loadInstances() {
        try {
            const data = await api('list');
            state.instances = data.instances;
            MNChip.setKnown(state.instances);
            renderInstances(data);
        } catch (e) {
            $('#instanceRows').innerHTML = `<tr><td colspan="10" class="admin-error-text admin-empty">${escapeHtml(e.message)}</td></tr>`;
        }
    }

    /* ---------------------------------------------------------------- 등록·편집 */

    const form = $('#instanceForm');
    const dialog = $('#instanceDialog');

    function formValues() {
        const fd = new FormData(form);
        return {
            instance_id: fd.get('instance_id') || '',
            name: (fd.get('name') || '').trim(),
            customer: (fd.get('customer') || '').trim(),
            base_url: (fd.get('base_url') || '').trim(),
            source: fd.get('source') || 'jsoncgi',
            color: fd.get('color') || '',
            short_name: (fd.get('short_name') || '').trim(),
            username: (fd.get('username') || '').trim(),
            password: fd.get('password') || '',
            verify_tls: form.elements.verify_tls.checked,
            enabled: form.elements.enabled.checked,
        };
    }

    // 연결에 영향을 주는 값만 지문에 넣는다 (이름·고객사·사용 여부는 테스트 결과와 무관)
    function connFingerprint(v) {
        return JSON.stringify([v.instance_id, v.base_url, v.source, v.username, v.password, v.verify_tls]);
    }

    function updateSourceHint() {
        const exp = form.elements.source.value === 'export';
        $('#sourceHint').textContent = exp
            ? 'Nagios 3.x처럼 JSON CGI가 없는 서버. 원격 서버의 Nagios 웹 디렉터리에 masternagios-export.php를 올려야 합니다 (base URL 한 단계 위, 예: http://서버/nagios/masternagios-export.php).'
            : 'Nagios 4.x 내장 statusjson.cgi · objectjson.cgi로 수집합니다.';
    }
    form.elements.source.addEventListener('change', updateSourceHint);

    /* 서버 칩: 팔레트 + 직접 고르기 + 자동 */
    function chipTarget() {
        return {
            instance_id: form.elements.instance_id.value || form.elements.name.value || 'new',
            name: form.elements.name.value.trim() || '새 서버',
            short_name: form.elements.short_name.value.trim(),
            color: form.elements.color.value,
        };
    }

    function renderChipControls() {
        const cur = form.elements.color.value;
        const auto = MNChip.autoColor(chipTarget().instance_id);
        const custom = cur && !MNChip.PALETTE.includes(cur);
        $('#chipSwatches').innerHTML =
            `<button type="button" class="admin-swatch admin-swatch-auto" data-color="" aria-pressed="${!cur}" title="instance ID로 정해지는 기본 색">
                <span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:${auto};vertical-align:-1px;"></span> 자동</button>`
            + MNChip.PALETTE.map(c => `<button type="button" class="admin-swatch" style="--sw:${c}" data-color="${c}" aria-pressed="${cur === c}" aria-label="색 ${c}"></button>`).join('')
            + `<input type="color" class="admin-color-input" id="chipCustomColor" value="${custom ? cur : (cur || auto)}" title="직접 고르기"${custom ? ' data-active="1"' : ''}>`;
        $('#chipPreview').innerHTML = serverChip(chipTarget());
    }

    $('#chipSwatches').addEventListener('click', e => {
        const b = e.target.closest('[data-color]');
        if (!b) return;
        form.elements.color.value = b.dataset.color;
        state.formDirty = true;
        renderChipControls();
    });
    $('#chipSwatches').addEventListener('input', e => {
        if (e.target.id !== 'chipCustomColor') return;
        form.elements.color.value = e.target.value.toLowerCase();
        state.formDirty = true;
        $('#chipPreview').innerHTML = serverChip(chipTarget());
        $('#chipSwatches').querySelectorAll('.admin-swatch').forEach(s => s.setAttribute('aria-pressed', 'false'));
    });
    form.elements.short_name.addEventListener('input', () => { $('#chipPreview').innerHTML = serverChip(chipTarget()); });
    form.elements.name.addEventListener('input', () => { $('#chipPreview').innerHTML = serverChip(chipTarget()); });

    // 저장 버튼: 누르면 서버가 연결 테스트 후 저장한다. 실패하면 '연결 실패해도 저장'으로 한 번 더 확인받는다.
    function setSaveMode(force) {
        state.forceFingerprint = force ? connFingerprint(formValues()) : null;
        const btn = $('#saveBtn');
        btn.textContent = force ? '연결 실패해도 저장' : '저장';
        btn.classList.toggle('btn-primary', !force);
        btn.classList.toggle('btn-danger-soft', force);
    }

    function setFormError(msg) {
        const box = $('#formError');
        box.hidden = !msg;
        box.textContent = msg || '';
    }

    function showTestResult(t) {
        const box = $('#testResult');
        box.hidden = false;
        box.className = `admin-test-result ${t.ok ? 'is-ok' : 'is-fail'}`;
        box.innerHTML = t.ok
            ? `<b>연결 성공</b> · Nagios ${escapeHtml(t.nagios_version || '버전 확인 안 됨')} · 응답 ${t.elapsed_ms}ms`
            : `<b>연결 실패</b> · ${escapeHtml(t.error || '알 수 없는 오류')}${t.http_code ? ` (HTTP ${t.http_code})` : ''} · ${t.elapsed_ms}ms`;
    }

    function resetTest() {
        state.testedFingerprint = null;
        $('#testResult').hidden = true;
        setSaveMode(false);
    }

    function openForm(inst = null) {
        form.reset();
        setFormError('');
        resetTest();
        const isEdit = !!inst;
        $('#instanceDialogTitle').textContent = isEdit ? `Nagios 서버 편집: ${inst.name}` : 'Nagios 서버 추가';
        form.elements.instance_id.value = inst?.instance_id || '';
        form.elements.name.value = inst?.name || '';
        form.elements.customer.value = inst?.customer || '';
        form.elements.base_url.value = inst?.base_url || '';
        form.elements.source.value = inst?.source || 'jsoncgi';
        form.elements.short_name.value = inst?.short_name || '';
        form.elements.color.value = inst?.color || '';
        $('#customerList').innerHTML = [...new Set(state.instances.map(i => i.customer).filter(Boolean))]
            .map(c => `<option value="${escapeHtml(c)}"></option>`).join('');
        renderChipControls();
        updateSourceHint();
        $('#instanceDialogSub').textContent = isEdit ? `${inst.customer} · ${inst.instance_id}` : '원격 Nagios 접속 정보';
        form.elements.username.value = inst?.username || '';
        form.elements.verify_tls.checked = inst ? !!inst.verify_tls : true;
        form.elements.enabled.checked = inst ? !!inst.enabled : true;
        $('#passwordHint').hidden = !isEdit;
        $('#passwordRequired').hidden = isEdit;
        form.elements.password.placeholder = isEdit ? '변경할 때만 입력' : '';
        state.formDirty = false;
        dialog.showModal();
        form.elements.name.focus();
    }

    form.addEventListener('input', () => {
        const fp = connFingerprint(formValues());
        if ((state.testedFingerprint !== null && state.testedFingerprint !== fp)
            || (state.forceFingerprint && state.forceFingerprint !== fp)) {
            resetTest();
            setFormError('');
        }
    });

    $('#testBtn').addEventListener('click', async () => {
        const v = formValues();
        const btn = $('#testBtn');
        setFormError('');
        resetTest();
        btn.disabled = true;
        btn.textContent = '테스트 중…';
        try {
            const data = await api('test', v);
            showTestResult(data.test);
            if (data.test.ok) state.testedFingerprint = connFingerprint(v);
        } catch (e) {
            setFormError(e.message);
        } finally {
            btn.disabled = false;
            btn.textContent = '연결 테스트';
        }
    });

    $('#saveBtn').addEventListener('click', async () => {
        const v = formValues();
        const force = state.forceFingerprint !== null && state.forceFingerprint === connFingerprint(v);
        const btn = $('#saveBtn');
        setFormError('');
        btn.disabled = true;
        btn.textContent = force ? '저장 중…' : '연결 확인 후 저장 중…';
        try {
            const data = await api('save', force ? { ...v, force: true } : v);
            dialog.close();
            const failed = data.test && !data.test.ok;
            toast(v.instance_id ? 'Nagios 서버 수정' : 'Nagios 서버 등록',
                `${v.name}을(를) ${v.instance_id ? '수정' : '등록'}했습니다.`
                + (failed ? '\n연결은 아직 실패 상태라 화면에 "수집 불가"로 표시됩니다.' : '\n다음 수집(1분 이내)부터 반영됩니다.'),
                failed ? 'warning' : 'success');
            loadInstances();
        } catch (e) {
            if (e.data?.test) showTestResult(e.data.test);
            if (e.data?.can_force) {
                setFormError('연결 테스트에 실패했습니다. 그래도 저장하려면 "연결 실패해도 저장"을 누르세요.');
                setSaveMode(true);
            } else {
                setFormError(e.message);
                setSaveMode(false);
            }
        } finally {
            btn.disabled = false;
            if (!state.forceFingerprint) btn.textContent = '저장';
            else btn.textContent = '연결 실패해도 저장';
        }
    });

    $('#cancelBtn').addEventListener('click', () => dialog.close());
    $('#drawerCloseBtn').addEventListener('click', () => dialog.close());
    // 입력 중인 내용이 사라지지 않도록 서랍은 닫기·취소 버튼으로만 닫는다.
    //  - 바깥 클릭으로 닫지 않는다 (입력칸에서 드래그하다 바깥에서 놓아도 닫히던 문제)
    //  - Enter로 폼이 제출되며 닫히지 않게 막는다 (form method="dialog")
    //  - Esc는 테스트·저장 중이거나 입력한 내용이 있으면 무시한다
    form.addEventListener('submit', (e) => e.preventDefault());
    dialog.addEventListener('cancel', (e) => {
        const busy = $('#testBtn').disabled || $('#saveBtn').disabled;
        if (busy || state.formDirty) e.preventDefault();
    });
    form.addEventListener('input', () => { state.formDirty = true; });
    $('#addInstanceBtn').addEventListener('click', () => openForm());
    $('#reloadBtn').addEventListener('click', () => (document.body.dataset.adminView === 'audit' ? loadAudit() : loadInstances()));

    /* ---------------------------------------------------------------- 행 작업 */

    function confirmDialog(title, text) {
        const dlg = $('#confirmDialog');
        $('#confirmTitle').textContent = title;
        $('#confirmText').textContent = text;
        return new Promise(resolve => {
            const ok = $('#confirmOk');
            const done = result => {
                ok.removeEventListener('click', onOk);
                dlg.removeEventListener('close', onClose);
                resolve(result);
            };
            const onOk = () => { done(true); dlg.close(); };
            const onClose = () => done(false);
            ok.addEventListener('click', onOk);
            dlg.addEventListener('close', onClose);
            dlg.showModal();
        });
    }

    function renderFixtureResult(m) {
        const rows = Object.entries(m.files).map(([key, f]) => `<tr>
            <td class="font-mono">${escapeHtml(f.file || '(본문 없음)')}</td>
            <td>${f.ok ? '<span class="pill pill-ok">성공</span>' : '<span class="pill pill-crit">실패</span>'}</td>
            <td>${f.http_code || '-'}</td>
            <td>${f.elapsed_ms}ms</td>
            <td>${(f.bytes / 1024).toFixed(1)} KB</td>
            <td class="admin-error-text">${escapeHtml(f.error || '')}</td>
        </tr>`).join('');
        $('#fixtureBody').innerHTML = `
            <p class="modal-desc">${escapeHtml(m.instance_name)} (${escapeHtml(m.customer)}) · ${escapeHtml(m.saved_at_str)} · Nagios ${escapeHtml(m.nagios_version || '버전 확인 안 됨')}</p>
            <p class="modal-desc">저장 위치: <code class="font-mono">${escapeHtml(m.dir)}</code></p>
            <div class="toss-table-wrap"><table class="toss-table">
                <thead><tr><th>파일</th><th>결과</th><th>HTTP</th><th>응답 시간</th><th>크기</th><th>오류</th></tr></thead>
                <tbody>${rows}</tbody>
            </table></div>`;
        $('#fixtureDialog').showModal();
    }

    /* ---------------------------------------------------------------- 체크박스 선택 · 일괄 작업 */

    function selectedInstances() {
        return state.instances.filter(i => state.selected.has(i.instance_id));
    }

    /** 목록이 다시 그려진 뒤 선택 상태·하단 바를 맞춘다 (지워진 서버는 선택에서 뺀다). */
    function syncSelection() {
        const ids = new Set(state.instances.map(i => i.instance_id));
        [...state.selected].forEach(id => { if (!ids.has(id)) state.selected.delete(id); });
        const n = state.selected.size;
        const all = $('#selectAllInstances');
        all.checked = n > 0 && n === state.instances.length;
        all.indeterminate = n > 0 && n < state.instances.length;
        const bar = $('#adminActionBar');
        bar.classList.toggle('show', n > 0);
        bar.inert = n === 0;
        $('#adminSelectedCount').textContent = `${n}대 선택됨`;
        $('#bulkEditBtn').hidden = n !== 1;
        const sel = selectedInstances();
        bar.querySelector('[data-bulk="enable"]').hidden = sel.every(i => i.enabled);
        bar.querySelector('[data-bulk="disable"]').hidden = sel.every(i => !i.enabled);
    }

    function setSelected(id, on) {
        if (on) state.selected.add(id); else state.selected.delete(id);
        const row = document.querySelector(`#instanceRows tr[data-id="${CSS.escape(id)}"]`);
        if (row) {
            row.classList.toggle('is-selected', on);
            row.querySelector('input[data-select]').checked = on;
        }
        syncSelection();
    }

    $('#instanceRows').addEventListener('change', ev => {
        const cb = ev.target.closest('input[data-select]');
        if (cb) setSelected(cb.dataset.select, cb.checked);
    });
    // 행 아무 곳이나 누르면 선택 토글 (글자 드래그 선택 중에는 제외)
    $('#instanceRows').addEventListener('click', ev => {
        if (ev.target.closest('input, a, button') || window.getSelection()?.toString()) return;
        const row = ev.target.closest('tr[data-id]');
        if (row) setSelected(row.dataset.id, !state.selected.has(row.dataset.id));
    });
    $('#selectAllInstances').addEventListener('change', ev => {
        state.instances.forEach(i => setSelected(i.instance_id, ev.target.checked));
    });

    async function bulk(button, work) {
        const bar = $('#adminActionBar');
        const buttons = bar.querySelectorAll('button');
        const label = button.textContent;
        buttons.forEach(b => { b.disabled = true; });
        button.textContent = '처리 중…';
        try {
            await work();
        } finally {
            buttons.forEach(b => { b.disabled = false; });
            button.textContent = label;
            loadInstances();
            loadAudit();
        }
    }

    $('#adminActionBar').addEventListener('click', async ev => {
        const btn = ev.target.closest('button[data-bulk]');
        if (!btn) return;
        const act = btn.dataset.bulk;
        const sel = selectedInstances();
        const ids = sel.map(i => i.instance_id);
        const names = sel.map(i => i.name).join(', ');

        if (act === 'clear') {
            ids.forEach(id => setSelected(id, false));
        } else if (act === 'edit') {
            if (sel.length === 1) openForm(sel[0]);
        } else if (act === 'enable' || act === 'disable') {
            await bulk(btn, async () => {
                try {
                    const data = await api('set_enabled', { instance_ids: ids, enabled: act === 'enable' });
                    const label = act === 'enable' ? '수집 사용' : '수집 중지';
                    toast(label, data.changed ? `${data.changed}대를 ${label}로 바꿨습니다.` : `이미 모두 ${label} 상태입니다.`);
                } catch (e) { toast(act === 'enable' ? '수집 사용' : '수집 중지', e.message, 'error'); }
            });
        } else if (act === 'collect') {
            await bulk(btn, async () => {
                try {
                    const data = await api('collect_now', { instance_ids: ids });
                    const failed = data.results.filter(r => !r.ok);
                    const okCount = data.results.length - failed.length;
                    if (failed.length) {
                        toast('지금 수집', `성공 ${okCount}대, 실패 ${failed.length}대\n`
                            + failed.map(r => `${r.name}: ${String(r.error || '').split('\n')[0]}`).join('\n'),
                            okCount ? 'warning' : 'error');
                    } else {
                        toast('지금 수집', `${data.results.length}대 수집을 마쳤습니다.`);
                    }
                } catch (e) { toast('지금 수집', e.message, 'error'); }
            });
        } else if (act === 'fixtures') {
            await bulk(btn, async () => {
                for (const inst of sel) {
                    try {
                        const data = await api('save_fixtures', { instance_id: inst.instance_id });
                        if (sel.length === 1) renderFixtureResult(data.manifest);
                        else toast('원본 응답 저장', `${inst.name}: ${data.manifest.all_ok ? '저장했습니다.' : '일부 응답을 받지 못했습니다.'}`, data.manifest.all_ok ? 'success' : 'warning');
                    } catch (e) { toast('원본 응답 저장', `${inst.name}: ${e.message}`, 'error'); }
                }
            });
        } else if (act === 'delete') {
            const ok = await confirmDialog(`Nagios 서버 ${sel.length}대 삭제`,
                `${names}을(를) 삭제합니다. 수집한 스냅샷도 함께 지웁니다. 저장해 둔 원본 응답 파일(data/fixtures)은 남습니다.`);
            if (!ok) return;
            await bulk(btn, async () => {
                let done = 0;
                for (const inst of sel) {
                    try {
                        await api('delete', { instance_id: inst.instance_id });
                        state.selected.delete(inst.instance_id);
                        done++;
                    } catch (e) { toast('Nagios 서버 삭제', `${inst.name}: ${e.message}`, 'error'); }
                }
                if (done) toast('Nagios 서버 삭제', `${done}대를 삭제했습니다.`);
            });
        }
    });

    document.querySelectorAll('dialog [data-close]').forEach(b => b.addEventListener('click', () => b.closest('dialog').close()));

    /* ---------------------------------------------------------------- 감사 로그 */

    function auditDetail(item) {
        const p = item.params || {};
        if (p.changes) {
            return Object.entries(p.changes).map(([k, v]) =>
                typeof v === 'object' && v !== null
                    ? `${k}: ${JSON.stringify(v.from)} → ${JSON.stringify(v.to)}`
                    : `${k}: ${v}`).join('\n') || '변경 없음';
        }
        return Object.entries(p).map(([k, v]) => `${k}: ${typeof v === 'object' ? JSON.stringify(v) : v}`).join('\n');
    }

    async function loadAudit() {
        const tbody = $('#auditRows');
        try {
            const data = await api('audit_logs', null, { page: state.audit.page, limit: 20, search: state.audit.search });
            tbody.innerHTML = data.items.length ? data.items.map(item => `<tr>
                <td class="font-mono">${escapeHtml(item.datetime)}</td>
                <td>${escapeHtml(item.user)}</td>
                <td>${escapeHtml(item.action_label)}</td>
                <td>${(item.targets || []).map(t => escapeHtml(t.name || t.instance_id || '')).join('<br>')}</td>
                <td class="admin-pre">${escapeHtml(auditDetail(item))}</td>
            </tr>`).join('') : '<tr><td colspan="5" class="text-muted admin-empty">기록이 없습니다.</td></tr>';

            const pager = $('#auditPager');
            pager.innerHTML = data.total_pages > 1 ? `
                <button type="button" class="btn btn-secondary btn-sm" data-page="${data.page - 1}" ${data.page <= 1 ? 'disabled' : ''}>이전</button>
                <span class="text-muted">${data.page} / ${data.total_pages} (총 ${data.total}건)</span>
                <button type="button" class="btn btn-secondary btn-sm" data-page="${data.page + 1}" ${data.page >= data.total_pages ? 'disabled' : ''}>다음</button>` : '';
        } catch (e) {
            tbody.innerHTML = `<tr><td colspan="5" class="admin-error-text admin-empty">${escapeHtml(e.message)}</td></tr>`;
        }
    }

    $('#auditPager').addEventListener('click', ev => {
        const b = ev.target.closest('button[data-page]');
        if (!b) return;
        state.audit.page = Number(b.dataset.page);
        loadAudit();
    });

    let auditTimer = null;
    $('#auditSearch').addEventListener('input', ev => {
        clearTimeout(auditTimer);
        auditTimer = setTimeout(() => {
            state.audit.search = ev.target.value.trim();
            state.audit.page = 1;
            loadAudit();
        }, 300);
    });

    // 왼쪽 메뉴의 '원격 서버 관리'와 '감사 로그'는 같은 페이지의 두 화면이다.
    const auditView = document.body.dataset.adminView === 'audit';
    if (auditView) {
        loadAudit();
        setInterval(loadAudit, 30000);
    } else {
        loadInstances();
        // 수집 상태를 30초마다 갱신 (열린 대화상자에는 영향 없음)
        setInterval(loadInstances, 30000);
    }
})();
