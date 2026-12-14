/* =========================================================================
 * 세션이 끝난 뒤의 API 요청(401 + X-Login-Required)을 받으면 페이지를 다시 연다.
 * 서버가 로그인 화면으로 보내고, 로그인하면 보던 화면으로 돌아온다 (뷰어·관리 화면 공통).
 * ========================================================================= */
(function () {
    const originalFetch = window.fetch.bind(window);
    let leaving = false;

    window.fetch = async (...args) => {
        const res = await originalFetch(...args);
        if (res.status === 401 && res.headers.get('X-Login-Required') === '1') {
            if (!leaving) {
                leaving = true;
                window.location.reload();
            }
            return new Promise(() => {});   // 페이지가 바뀌므로 호출한 쪽에 오류를 띄우지 않는다
        }
        return res;
    };
})();
