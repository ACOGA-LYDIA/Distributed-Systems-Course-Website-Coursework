<?php
$currentUser = current_user();
$pageTitle = $pageTitle ?? 'Overview';
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($pageTitle) ?> | CivicPermit</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/style.css?v=2">
</head>
<body>
<div class="app-shell">
    <aside class="sidebar">
        <a class="brand" href="index.php"><span class="brand-mark">C</span><span>Civic<span class="brand-light">Permit</span></span></a>
        <?php if ($currentUser): ?>
            <div class="nav-label">WORKSPACE</div>
            <nav class="side-nav">
                <a class="<?= ($_GET['page'] ?? 'dashboard') === 'dashboard' ? 'active' : '' ?>" href="index.php?page=dashboard"><span class="nav-icon">⌂</span> Overview</a>
                <a class="<?= ($_GET['page'] ?? '') === 'permits' || ($_GET['page'] ?? '') === 'permit' ? 'active' : '' ?>" href="index.php?page=permits"><span class="nav-icon">▤</span> Permits</a>
                <?php if ($currentUser['role'] !== 'applicant'): ?>
                    <a class="<?= ($_GET['page'] ?? '') === 'licenses' ? 'active' : '' ?>" href="index.php?page=licenses"><span class="nav-icon">▣</span> Licenses</a>
                    <a class="<?= ($_GET['page'] ?? '') === 'inspections' ? 'active' : '' ?>" href="index.php?page=inspections"><span class="nav-icon">◷</span> Inspections</a>
                    <a class="<?= ($_GET['page'] ?? '') === 'reports' ? 'active' : '' ?>" href="index.php?page=reports"><span class="nav-icon">▥</span> Reports</a>
                    <?php if ($currentUser['role'] === 'admin'): ?>
                        <a class="<?= ($_GET['page'] ?? '') === 'license-types' ? 'active' : '' ?>" href="index.php?page=license-types"><span class="nav-icon">⚙</span> License types</a>
                        <a class="<?= ($_GET['page'] ?? '') === 'staff' ? 'active' : '' ?>" href="index.php?page=staff"><span class="nav-icon">♙</span> Staff accounts</a>
                    <?php endif; ?>
                <?php endif; ?>
            </nav>
            <div class="sidebar-bottom">
                <div class="profile-mini"><span class="avatar"><?= e(strtoupper(substr($currentUser['full_name'], 0, 1))) ?></span><span><strong><?= e($currentUser['full_name']) ?></strong><small><?= e(ucfirst($currentUser['role'])) ?></small></span></div>
                <form method="post" action="index.php" class="logout-form"><?= csrf_field() ?><input type="hidden" name="action" value="logout"><button class="logout-button" type="submit">Sign out <span>↗</span></button></form>
            </div>
        <?php else: ?>
            <div class="sidebar-intro"><span class="eyebrow">LOCAL GOVERNMENT</span><h2>Permits made simple.</h2><p>One place to apply, track, and manage local permits and licenses.</p></div>
            <div class="sidebar-bottom sidebar-note">A clearer path from application to approval.</div>
        <?php endif; ?>
    </aside>
    <main class="main-content">
        <header class="topbar"><div class="mobile-brand"><span class="brand-mark">C</span> CivicPermit</div><div class="topbar-right"><?php if ($currentUser): ?><span class="topbar-date"><?= e(date('l, F j, Y')) ?></span><span class="avatar avatar-small"><?= e(strtoupper(substr($currentUser['full_name'], 0, 1))) ?></span><form method="post" action="index.php" class="topbar-logout"><?= csrf_field() ?><input type="hidden" name="action" value="logout"><button type="submit">Sign out</button></form><?php else: ?><a href="index.php?page=login">Staff sign in <span>↗</span></a><?php endif; ?></div></header>
        <div class="content-wrap">
            <?php $notice = take_flash(); if ($notice): ?>
                <div class="alert alert-<?= e($notice['type']) ?>"><?= e($notice['message']) ?></div>
            <?php endif; ?>
