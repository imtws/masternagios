<?php
/** 로그인 전에도 보이는 안내 화면 (로그아웃 완료, 로그인 오류). Auth::message()가 부른다. */
/** @var string $title */ /** @var string $text */ /** @var string $linkLabel */ /** @var string $base */
$e = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?><!DOCTYPE html>
<html lang="ko">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $e($title) ?> - MasterNagios</title>
    <link rel="icon" type="image/svg+xml" href="<?= $e($base) ?>/assets/img/favicon.svg">
    <script>
        try { if (localStorage.getItem('viewnagios_theme') === 'dark') document.documentElement.dataset.theme = 'dark'; } catch {}
    </script>
    <link rel="stylesheet" href="<?= $e($base) ?>/assets/css/modules/variables.css">
    <link rel="stylesheet" href="<?= $e($base) ?>/assets/css/viewnagios.css">
    <style>
        .auth-page { min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 24px; background: var(--toss-bg); }
        .auth-card { width: 100%; max-width: 400px; padding: 32px; text-align: center; }
        .auth-card h1 { font-size: 18px; font-weight: 700; color: var(--toss-text-main); }
        .auth-card p { margin-top: 10px; font-size: 14px; line-height: 1.6; color: var(--toss-text-sub); word-break: keep-all; overflow-wrap: anywhere; }
        .auth-card .btn { margin-top: 22px; text-decoration: none; }
    </style>
</head>
<body>
<main class="auth-page">
    <div class="toss-card auth-card">
        <h1><?= $e($title) ?></h1>
        <?php if ($text !== ''): ?><p><?= nl2br($e($text)) ?></p><?php endif; ?>
        <?php if ($linkLabel !== ''): ?><a class="btn btn-primary" href="<?= $e($base) ?>/"><?= $e($linkLabel) ?></a><?php endif; ?>
    </div>
</main>
</body>
</html>
