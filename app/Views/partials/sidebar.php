<?php
/**
 * 왼쪽 메뉴. 통합 뷰어(index.php)와 관리 화면(admin/)이 같이 쓴다.
 *   $navMode   'viewer'(기본) | 'admin'
 *   $adminView 'instances' | 'audit' (관리 화면일 때 현재 메뉴)
 * 관리 화면에서는 뷰어 탭 버튼을 ../#tab=<탭> 링크로 바꿔 그린다.
 */
$navMode = $navMode ?? 'viewer';
$adminView = $adminView ?? '';
$inAdmin = $navMode === 'admin';
$adminBase = $inAdmin ? './' : 'admin/';
?>
    <!-- Sidebar Navigation -->
    <aside class="sidebar">
        <div class="sidebar-brand">
            <div class="brand-logo">M</div>
            <div class="brand-text">
                <h1>MasterNagios<?php if (defined('MASTERNAGIOS_VARIANT')): ?> <span class="mn-dev-badge">개발판</span><?php endif; ?></h1>
            </div>
        </div>

        <nav class="sidebar-nav">
            <div class="nav-section-title">모니터링</div>
            <?php if ($inAdmin): ?><a class="nav-item" href="../#tab=tactical" style="text-decoration:none;"><?php else: ?><button class="nav-item active" data-tab="tactical"><?php endif; ?>
                <div class="nav-item-content">
                    <svg class="svg-icon" viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7"></rect><rect x="14" y="3" width="7" height="7"></rect><rect x="14" y="14" width="7" height="7"></rect><rect x="3" y="14" width="7" height="7"></rect></svg>
                    <span>대시보드</span>
                </div>
            <?php if ($inAdmin): ?></a><?php else: ?></button><?php endif; ?>
            <?php if ($inAdmin): ?><a class="nav-item" href="../#tab=hostgroups" style="text-decoration:none;"><?php else: ?><button class="nav-item" data-tab="hostgroups"><?php endif; ?>
                <div class="nav-item-content">
                    <svg class="svg-icon" viewBox="0 0 24 24"><polygon points="12 2 2 7 12 12 22 7 12 2"></polygon><polyline points="2 17 12 22 22 17"></polyline><polyline points="2 12 12 17 22 12"></polyline></svg>
                    <span>호스트그룹 오버뷰</span>
                </div>
            <?php if ($inAdmin): ?></a><?php else: ?></button><?php endif; ?>
            <?php if ($inAdmin): ?><a class="nav-item" href="../#tab=problems" style="text-decoration:none;"><?php else: ?><button class="nav-item" data-tab="problems"><?php endif; ?>
                <div class="nav-item-content">
                    <svg class="svg-icon" viewBox="0 0 24 24"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path><line x1="12" y1="9" x2="12" y2="13"></line><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>
                    <span>전체 이슈 현황</span>
                </div>
            <?php if ($inAdmin): ?></a><?php else: ?></button><?php endif; ?>
            <?php if ($inAdmin): ?><a class="nav-item" href="../#tab=hosts" style="text-decoration:none;"><?php else: ?><button class="nav-item" data-tab="hosts"><?php endif; ?>
                <div class="nav-item-content">
                    <svg class="svg-icon" viewBox="0 0 24 24"><rect x="2" y="2" width="20" height="8" rx="2" ry="2"></rect><rect x="2" y="14" width="20" height="8" rx="2" ry="2"></rect><line x1="6" y1="6" x2="6.01" y2="6"></line><line x1="6" y1="18" x2="6.01" y2="18"></line></svg>
                    <span>호스트</span>
                </div>
            <?php if ($inAdmin): ?></a><?php else: ?></button><?php endif; ?>
            <?php if ($inAdmin): ?><a class="nav-item" href="../#tab=services" style="text-decoration:none;"><?php else: ?><button class="nav-item" data-tab="services"><?php endif; ?>
                <div class="nav-item-content">
                    <svg class="svg-icon" viewBox="0 0 24 24"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"></polyline></svg>
                    <span>서비스</span>
                </div>
            <?php if ($inAdmin): ?></a><?php else: ?></button><?php endif; ?>
            <?php if ($inAdmin): ?><a class="nav-item" href="../#tab=downtimes" style="text-decoration:none;"><?php else: ?><button class="nav-item" data-tab="downtimes"><?php endif; ?>
                <div class="nav-item-content">
                    <svg class="svg-icon" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
                    <span>다운타임 & 메모 현황</span>
                </div>
            <?php if ($inAdmin): ?></a><?php else: ?></button><?php endif; ?>
            <?php if ($inAdmin): ?><a class="nav-item" href="../#tab=logs" style="text-decoration:none;"><?php else: ?><button class="nav-item" data-tab="logs"><?php endif; ?>
                <div class="nav-item-content">
                    <svg class="svg-icon" viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="8" y1="13" x2="16" y2="13"></line><line x1="8" y1="17" x2="16" y2="17"></line></svg>
                    <span>이벤트 로그</span>
                </div>
            <?php if ($inAdmin): ?></a><?php else: ?></button><?php endif; ?>
            <?php if ($inAdmin): ?><a class="nav-item" href="../#tab=alarms" style="text-decoration:none;"><?php else: ?><button class="nav-item" data-tab="alarms"><?php endif; ?>
                <div class="nav-item-content">
                    <svg class="svg-icon" viewBox="0 0 24 24"><line x1="18" y1="20" x2="18" y2="10"></line><line x1="12" y1="20" x2="12" y2="4"></line><line x1="6" y1="20" x2="6" y2="14"></line></svg>
                    <span>알람 통계</span>
                </div>
            <?php if ($inAdmin): ?></a><?php else: ?></button><?php endif; ?>
            <?php if ($inAdmin): ?><a class="nav-item" href="../#tab=servers" style="text-decoration:none;"><?php else: ?><button class="nav-item" data-tab="servers"><?php endif; ?>
                <div class="nav-item-content">
                    <svg class="svg-icon" viewBox="0 0 24 24"><rect x="2" y="3" width="20" height="14" rx="2"></rect><line x1="8" y1="21" x2="16" y2="21"></line><line x1="12" y1="17" x2="12" y2="21"></line></svg>
                    <span>Nagios 서버 현황</span>
                </div>
            <?php if ($inAdmin): ?></a><?php else: ?></button><?php endif; ?>

            <div class="nav-section-title" style="margin-top: 14px;">관리</div>
            <a class="nav-item <?= $adminView === 'instances' ? 'active' : '' ?>" href="<?= $adminBase ?>" style="text-decoration:none;">
                <div class="nav-item-content">
                    <svg class="svg-icon" viewBox="0 0 24 24"><rect x="2" y="2" width="20" height="8" rx="2" ry="2"></rect><rect x="2" y="14" width="20" height="8" rx="2" ry="2"></rect><line x1="6" y1="6" x2="6.01" y2="6"></line><line x1="6" y1="18" x2="6.01" y2="18"></line></svg>
                    <span>Nagios 서버 관리</span>
                </div>
            </a>
            <a class="nav-item <?= $adminView === 'audit' ? 'active' : '' ?>" href="<?= $adminBase ?>?view=audit" style="text-decoration:none;">
                <div class="nav-item-content">
                    <svg class="svg-icon" viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line></svg>
                    <span>감사 로그</span>
                </div>
            </a>
        </nav>

        <?php if (!$inAdmin): ?>
        <div class="sidebar-footer">
            <div class="daemon-pill">
                <div class="pulse-dot"></div>
                <span id="daemonStatusText">수집 상태 확인 중…</span>
            </div>
        </div>
        <?php endif; ?>
    </aside>
