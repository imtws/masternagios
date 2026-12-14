/* =========================================================================
 * Nagios 서버 색 칩 (개발판)
 * 관리 화면에서 고른 색(color)·짧은 이름(short_name)을 쓰고, 비어 있으면
 * instance_id로 정해지는 기본 색과 표시 이름을 쓴다. 뷰어와 관리 화면이 같이 쓴다.
 * ========================================================================= */
(function () {
    // 상태색(빨강·주황·노랑·초록)과 헷갈리지 않는 색만 쓴다.
    const PALETTE = ['#2563eb', '#7c3aed', '#0891b2', '#db2777', '#4338ca', '#0f766e', '#9333ea', '#475569', '#0284c7', '#a21caf', '#92400e', '#1e3a8a'];
    let assigned = {};

    function hash(text) {
        let h = 0;
        for (const ch of String(text || '')) h = (h * 31 + ch.codePointAt(0)) >>> 0;
        return h;
    }

    /**
     * 서버 목록을 알려 주면 자동 색이 서로 겹치지 않게 나눠 준다.
     * instance_id 해시 자리부터 비어 있는 색을 찾으므로, 서버를 추가해도 기존 서버 색은 거의 바뀌지 않는다.
     * 직접 고른 색(color)은 다른 서버의 자동 색 후보에서 뺀다.
     */
    function setKnown(list) {
        assigned = {};
        const used = new Set(list.map(i => String(i.color || '').toLowerCase()).filter(c => PALETTE.includes(c)));
        [...list].filter(i => !/^#[0-9a-f]{6}$/i.test(String(i.color || '')))
            .sort((a, b) => String(a.instance_id).localeCompare(String(b.instance_id)))
            .forEach(i => {
                let k = hash(i.instance_id) % PALETTE.length;
                for (let n = 0; n < PALETTE.length && used.has(PALETTE[k]); n++) k = (k + 1) % PALETTE.length;
                assigned[i.instance_id] = PALETTE[k];
                used.add(PALETTE[k]);
            });
    }

    /** 자동 색: instance_id가 같으면 늘 같은 색 */
    function autoColor(id) {
        return assigned[id] || PALETTE[hash(id) % PALETTE.length];
    }

    function colorOf(inst) {
        const c = String(inst?.color || '').toLowerCase();
        return /^#[0-9a-f]{6}$/.test(c) ? c : autoColor(inst?.instance_id);
    }

    /** 배경색 위에 읽히는 글자색 (WCAG 상대 휘도 기준) */
    function textOn(hex) {
        const n = parseInt(hex.slice(1), 16);
        const lin = v => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; };
        const L = 0.2126 * lin(n >> 16 & 255) + 0.7152 * lin(n >> 8 & 255) + 0.0722 * lin(n & 255);
        return (1.05 / (L + 0.05)) >= ((L + 0.05) / 0.05) ? '#ffffff' : '#111827';
    }

    function esc(s) {
        return String(s ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
    }

    /**
     * inst: {instance_id, name, short_name, color} 또는 행 데이터({instance_id, instance_name, ...})
     * 행 데이터면 MN.instances에서 색·짧은 이름을 찾아 쓴다.
     */
    function serverChip(inst, opts = {}) {
        if (!inst) return '';
        let src = inst;
        if (('instance_name' in inst || !('name' in inst)) && window.MN && Array.isArray(MN.instances)) {
            src = MN.instances.find(i => i.instance_id === inst.instance_id) || { instance_id: inst.instance_id, name: inst.instance_name };
        }
        const color = colorOf(src);
        const name = src.name || src.instance_name || src.instance_id || '-';
        const label = src.short_name || name;
        const title = opts.title ?? name;
        const chip = `<span class="mn-chip${opts.small ? ' mn-chip-sm' : ''}" style="--chip:${color};--chip-fg:${textOn(color)}" title="${esc(title)}">${esc(label)}</span>`;
        // withName: 칩 이름이 표시 이름과 다를 때만 표시 이름을 옆에 붙인다 (같은 글자 두 번 방지)
        if (opts.withName && src.short_name && src.short_name !== name) {
            return chip + ` <span class="mn-chip-name">${esc(name)}</span>`;
        }
        return chip;
    }

    window.MNChip = { PALETTE, autoColor, colorOf, textOn, setKnown };
    window.serverChip = serverChip;
})();
