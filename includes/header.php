<?php
$user = current_user();
$pharmacyName = app_setting('pharmacy_name', 'PharmaCare');
$logoPath = app_setting('pharmacy_logo_path', '');
$pageTitle = $pageTitle ?? $pharmacyName;
$currentPage = basename($_SERVER['PHP_SELF']);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($pageTitle) ?> | <?= e($pharmacyName) ?></title>
    <script>
        (function () {
            var theme = 'light';
            try {
                var savedTheme = localStorage.getItem('pharmacare-theme');
                if (savedTheme === 'light' || savedTheme === 'dark') {
                    theme = savedTheme;
                }
            } catch (error) {
                console.warn('PharmaCare could not read the saved theme preference.', error);
            }
            document.documentElement.dataset.theme = theme;
        }());
    </script>
    <link rel="stylesheet" href="assets/style.css?v=20261214-16">
</head>
<body class="<?= $user ? 'app-body' : 'auth-body' ?>">
<header class="topbar">
    <?php if (!$user): ?>
        <a class="brand" href="index.php" aria-label="<?= e($pharmacyName) ?> dashboard">
            <span class="brand-mark" aria-hidden="true"><?php if ($logoPath): ?><img class="brand-logo" src="<?= e($logoPath) ?>" alt=""><?php else: ?><svg viewBox="0 0 24 24"><path d="M9 3h6v6h6v6h-6v6H9v-6H3V9h6z"/></svg><?php endif; ?></span>
            <span><strong><?= e($pharmacyName) ?></strong><small>Care, organized.</small></span>
        </a>
    <?php else: ?>
        <button class="sidebar-toggle" type="button" data-sidebar-toggle aria-expanded="false" aria-controls="app-sidebar">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg><span class="sr-only">Toggle navigation</span>
        </button>
        <div class="topbar-title"><span class="eyebrow">Pharmacy workspace</span><strong><?= e($pageTitle) ?></strong></div>
    <?php endif; ?>
    <button class="theme-toggle" type="button" data-theme-toggle aria-label="Switch to dark theme" aria-pressed="false">
        <svg class="theme-icon-light" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2m0 16v2M4.93 4.93l1.42 1.42m11.3 11.3 1.42 1.42M2 12h2m16 0h2M4.93 19.07l1.42-1.42m11.3-11.3 1.42-1.42"/></svg>
        <svg class="theme-icon-dark" viewBox="0 0 24 24" aria-hidden="true"><path d="M20.5 15.5A8.5 8.5 0 0 1 8.5 3.5 8.5 8.5 0 1 0 20.5 15.5Z"/></svg>
        <span data-theme-label>Dark mode</span>
    </button>
    <?php if ($user): ?>
        <div class="user-menu">
            <span class="user-avatar" aria-hidden="true"><?= e(strtoupper(substr(trim((string) $user['name']), 0, 1))) ?></span>
            <span class="user-details"><strong><?= e($user['name']) ?></strong><small><?= e($user['role']) ?> account</small></span>
            <form method="post" action="logout.php" class="user-logout-form">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <button type="submit" class="logout-button">Log out</button>
            </form>
        </div>
    <?php endif; ?>
</header>
<?php if ($user): ?>
<aside class="sidebar" id="app-sidebar">
    <a class="brand" href="dashboard.php" aria-label="<?= e($pharmacyName) ?> dashboard">
        <span class="brand-mark" aria-hidden="true"><?php if ($logoPath): ?><img class="brand-logo" src="<?= e($logoPath) ?>" alt=""><?php else: ?><svg viewBox="0 0 24 24"><path d="M9 3h6v6h6v6h-6v6H9v-6H3V9h6z"/></svg><?php endif; ?></span>
        <span><strong><?= e($pharmacyName) ?></strong><small>Care, organized.</small></span>
    </a>
    <div class="sidebar-section-label">Workspace</div>
    <nav class="navigation" aria-label="Main navigation">
        <a href="dashboard.php" class="<?= in_array($currentPage, ['index.php', 'dashboard.php'], true) ? 'active' : '' ?>"><span class="nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-6v-6h-4v6H4a1 1 0 0 1-1-1V10Z"/></svg></span>Dashboard</a>
        <?php if (in_array($user['role'], ['Admin', 'Pharmacist'], true)): ?>
            <a href="medicines.php" class="<?= $currentPage === 'medicines.php' ? 'active' : '' ?>"><span class="nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m10 3 11 11a5 5 0 0 1-7 7L3 10a5 5 0 0 1 7-7Z"/><path d="m8 13 5-5"/></svg></span>Medicines</a>
        <?php endif; ?>
        <a href="inventory.php" class="<?= $currentPage === 'inventory.php' ? 'active' : '' ?>"><span class="nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m3 7 9-4 9 4-9 4-9-4Z"/><path d="m3 7v10l9 4 9-4V7M12 11v10"/></svg></span>Inventory</a>
        <a href="notifications.php" class="<?= $currentPage === 'notifications.php' ? 'active' : '' ?>"><span class="nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9m-8 12a2 2 0 0 0 4 0"/></svg></span>Notifications<?php $notificationCount = notification_count(); if ($notificationCount > 0): ?><span class="notification-badge" aria-label="<?= $notificationCount ?> active notifications"><?= $notificationCount > 99 ? '99+' : $notificationCount ?></span><?php endif; ?></a>
        <?php if (in_array($user['role'], ['Admin', 'Cashier', 'Manager'], true)): ?>
            <a href="customers.php" class="<?= $currentPage === 'customers.php' ? 'active' : '' ?>"><span class="nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="9" cy="8" r="4"/><path d="M2 21v-2a7 7 0 0 1 14 0v2m1-13a4 4 0 0 1 0 8m2 2a5 5 0 0 1 3 5"/></svg></span>Customers</a>
        <?php endif; ?>
        <?php if (in_array($user['role'], ['Admin', 'Cashier'], true)): ?>
            <a href="sales.php" class="<?= $currentPage === 'sales.php' ? 'active' : '' ?>"><span class="nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 3h14v18l-3.5-2-3.5 2-3.5-2L5 21V3Z"/><path d="M8 8h8m-8 4h8m-8 4h4"/></svg></span>Sales &amp; billing</a>
        <?php endif; ?>
        <?php if ($user['role'] === 'Admin'): ?>
            <a href="purchases.php" class="<?= $currentPage === 'purchases.php' ? 'active' : '' ?>"><span class="nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M3 4h2l2.4 11.5a2 2 0 0 0 2 1.5h8.8a2 2 0 0 0 1.9-1.4L22 9H7"/><circle cx="10" cy="21" r="1"/><circle cx="18" cy="21" r="1"/></svg></span>Purchases</a>
            <a href="suppliers.php" class="<?= $currentPage === 'suppliers.php' ? 'active' : '' ?>"><span class="nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M3 6h12v12H3zM15 10h4l3 3v5h-7z"/><circle cx="7.5" cy="19" r="2"/><circle cx="18.5" cy="19" r="2"/></svg></span>Suppliers</a>
            <a href="users.php" class="<?= $currentPage === 'users.php' ? 'active' : '' ?>"><span class="nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="9" cy="8" r="4"/><path d="M2 21v-2a7 7 0 0 1 14 0v2m1-13a4 4 0 0 1 0 8m2 2a5 5 0 0 1 3 5"/></svg></span>Team &amp; access</a>
        <?php endif; ?>
        <?php if (in_array($user['role'], ['Admin', 'Manager'], true)): ?>
            <a href="reports.php" class="<?= $currentPage === 'reports.php' ? 'active' : '' ?>"><span class="nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 20V10m8 10V4m8 16v-7"/></svg></span>Reports</a>
            <a href="activity.php" class="<?= $currentPage === 'activity.php' ? 'active' : '' ?>"><span class="nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M3 12h4l3-8 4 16 3-8h4"/></svg></span>Activity log</a>
        <?php endif; ?>
        <?php if ($user['role'] === 'Admin'): ?>
            <a href="settings.php" class="<?= $currentPage === 'settings.php' ? 'active' : '' ?>"><span class="nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 8a4 4 0 1 0 0 8 4 4 0 0 0 0-8Zm0-6v3m0 14v3m10-10h-3M5 12H2m17.1-7.1-2.1 2.1M7 17l-2.1 2.1m14.2 0L17 17M7 7 4.9 4.9"/></svg></span>Settings</a>
        <?php endif; ?>
        <a href="change_password.php" class="<?= $currentPage === 'change_password.php' ? 'active' : '' ?>"><span class="nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3m-4 5v2"/></svg></span>Change password</a>
    </nav>
    <div class="sidebar-note"><span class="sidebar-note-dot"></span><span><strong>Workspace active</strong><small>Inventory and billing ready</small></span></div>
</aside>
<button class="sidebar-backdrop" type="button" data-sidebar-close aria-label="Close navigation"></button>
<?php endif; ?>
<main class="container">
    <?php if ($message = flash('success')): ?>
        <div class="notice success"><?= e($message) ?></div>
    <?php endif; ?>
    <?php if ($message = flash('error')): ?>
        <div class="notice error"><?= e($message) ?></div>
    <?php endif; ?>
