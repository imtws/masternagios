<!DOCTYPE html>
<html lang="ko">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>MasterNagios</title>
    <link rel="icon" type="image/svg+xml" href="assets/img/favicon.svg">
    <script>
        try { if (localStorage.getItem('viewnagios_theme') === 'dark') document.documentElement.dataset.theme = 'dark'; } catch {}
    </script>
    <script src="assets/js/common/theme.js?v=<?php echo time(); ?>" defer></script>
    <?php
$cssModules = [
    'variables.css',
    'base.css',
    'layout.css',
    'dashboard.css',
    'hostgroups.css',
    'tables.css',
    'drawers.css'
];
$cssVer = time();
foreach ($cssModules as $cMod): ?>
    <link rel="stylesheet" href="assets/css/modules/<?php echo $cMod; ?>?v=<?php echo $cssVer; ?>">
<?php endforeach; ?>
    <link rel="stylesheet" href="assets/css/viewnagios.css?v=<?php echo time(); ?>">
    <link rel="stylesheet" href="assets/css/master.css?v=<?php echo time(); ?>">
</head>
<body class="masternagios">

<div class="app-container">
    <?php require __DIR__ . '/partials/sidebar.php'; ?>

    <!-- Main Content Area -->
    <main class="main-area">
        <?php require __DIR__ . '/partials/header.php'; ?>

        <!-- Dynamic Body Views -->
        <div class="content-body">
            <div id="view-tactical" class="tab-view"></div>
            <div id="view-hostgroups" class="tab-view" style="display: none;"></div>
            <div id="view-hosts" class="tab-view" style="display: none;"></div>
            <div id="view-services" class="tab-view" style="display: none;"></div>
            <div id="view-problems" class="tab-view" style="display: none;"></div>
            <div id="view-downtimes" class="tab-view" style="display: none;"></div>
            <div id="view-servers" class="tab-view" style="display: none;"></div>
            <div id="view-alarms" class="tab-view" style="display: none;"></div>
            <div id="view-logs" class="tab-view" style="display: none;"></div>
        </div>
    </main>
</div>

<?php require __DIR__ . '/partials/modals.php'; ?>

<?php
$jsModules = [
    'core.js',
    'ui.js',
    'dashboard.js',
    'hostgroups.js',
    'hosts.js',
    'services.js',
    'issues.js',
    'downtimes.js',
    'servers.js',
    'alarmstats.js',
    'logs.js',
    'master.js'
];
$jsVer = time(); ?>
<script src="assets/js/common/auth.js?v=<?php echo $jsVer; ?>"></script>
<script src="assets/js/common/toast.js?v=<?php echo $jsVer; ?>"></script>
<script src="assets/js/common/chip.js?v=<?php echo $jsVer; ?>"></script>
<?php foreach ($jsModules as $mod): ?>
<script src="assets/js/modules/<?php echo $mod; ?>?v=<?php echo $jsVer; ?>"></script>
<?php endforeach; ?>
</body>
</html>
