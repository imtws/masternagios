<?php
/** 오른쪽 위 로그인 사용자(부서·이름)와 로그아웃 버튼. 뷰어와 관리 화면이 같이 쓴다. */
$authUser = Auth::user();
if ($authUser === null) return;
$ue = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$userTitle = implode(' ', array_filter([$authUser['department'], Auth::label($authUser)]));
?>
                <div class="user-badge" title="<?= $ue($userTitle) ?>">
                    <?php if ($authUser['department'] !== ''): ?><span class="user-dept"><?= $ue($authUser['department']) ?></span><?php endif; ?>
                    <span class="user-name"><?= $ue($authUser['name']) ?></span>
                </div>
                <?php if (empty($authUser['dev'])): ?>
                <form method="post" action="<?= $ue(Auth::basePath()) ?>/sso/logout/" class="logout-form">
                    <button type="submit" class="btn btn-secondary btn-sm">로그아웃</button>
                </form>
                <?php endif; ?>
