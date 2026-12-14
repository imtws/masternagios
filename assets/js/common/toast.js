/* =========================================================================
 * 공통 알림(토스트): 뷰어와 관리 화면이 같이 쓴다.
 *   showToast('지금 수집', '3대 수집을 마쳤습니다.', 'success' | 'warning' | 'error')
 * 오른쪽 위에 아이콘·제목·내용·닫기 버튼으로 뜨고, 성공 4초·경고 6초·오류 8초 뒤 사라진다.
 * 마우스를 올려 두면 사라지지 않는다. 한 번에 최대 5개까지 쌓인다.
 * ========================================================================= */
(function () {
    const ICONS = {
        error: '<svg class="toast-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"></circle><line x1="15" y1="9" x2="9" y2="15"></line><line x1="9" y1="9" x2="15" y2="15"></line></svg>',
        warning: '<svg class="toast-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path><line x1="12" y1="9" x2="12" y2="13"></line><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>',
        success: '<svg class="toast-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg>',
    };
    const DURATION = { success: 4200, warning: 6000, error: 8000 };
    const MAX = 5;
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    function container() {
        let c = document.querySelector('.toast-container');
        if (!c) {
            c = document.createElement('div');
            c.className = 'toast-container';
            document.body.appendChild(c);
        }
        c.setAttribute('role', 'status');
        c.setAttribute('aria-live', 'polite');
        return c;
    }

    function dismiss(el) {
        if (!el.isConnected || el.classList.contains('hide')) return;
        el.classList.replace('show', 'hide');
        el.addEventListener('transitionend', () => el.remove(), { once: true });
        setTimeout(() => el.remove(), 600); // 전환 효과가 없을 때 대비
    }

    window.showToast = function (title, message, type = 'success') {
        if (!ICONS[type]) type = 'success';
        const c = container();
        while (c.children.length >= MAX) c.firstElementChild.remove();

        const el = document.createElement('div');
        el.className = `toast toast-${type}`;
        el.innerHTML = `${ICONS[type]}
            <div class="toast-content">
                <div class="toast-title">${esc(title)}</div>
                ${message ? `<div class="toast-message">${esc(message)}</div>` : ''}
            </div>
            <button type="button" class="toast-close" aria-label="알림 닫기">&times;</button>`;
        el.querySelector('.toast-close').addEventListener('click', () => dismiss(el));
        c.appendChild(el);
        el.offsetHeight; // 시작 위치를 먼저 그려야 전환 효과가 보인다
        el.classList.add('show');

        let timer = setTimeout(() => dismiss(el), DURATION[type]);
        el.addEventListener('mouseenter', () => clearTimeout(timer));
        el.addEventListener('mouseleave', () => { timer = setTimeout(() => dismiss(el), 2500); });
        return el;
    };
})();
