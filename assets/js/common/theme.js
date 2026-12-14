/* =========================================================================
 * 다크/라이트 모드 전환 (뷰어·관리 화면 공통)
 * 첫 화면 깜빡임을 막으려고 <head>에서 저장값을 먼저 적용하고, 여기서는 버튼만 연결한다.
 * 저장 키는 viewnagios_theme ('dark' | 'light'). 다른 탭에서 바꿔도 따라 바뀐다.
 * ========================================================================= */
(function () {
    const KEY = 'viewnagios_theme';
    const root = document.documentElement;

    function apply(dark) {
        if (dark) root.dataset.theme = 'dark';
        else delete root.dataset.theme;
        document.querySelectorAll('#themeToggle').forEach(b => {
            b.setAttribute('aria-pressed', String(dark));
            b.title = dark ? '라이트 모드로 전환' : '다크 모드로 전환';
        });
    }

    function init() {
        apply(root.dataset.theme === 'dark');
        document.querySelectorAll('#themeToggle').forEach(b => b.addEventListener('click', () => {
            const dark = root.dataset.theme !== 'dark';
            apply(dark);
            try { localStorage.setItem(KEY, dark ? 'dark' : 'light'); } catch {}
        }));
        window.addEventListener('storage', e => { if (e.key === KEY) apply(e.newValue === 'dark'); });
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();
