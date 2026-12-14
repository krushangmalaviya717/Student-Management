<?php
/**
 * Include this at the top of every protected page AFTER calling require_login()
 * (or require_admin()/require_super_admin()) and setting $pageTitle.
 */
$pageTitle = $pageTitle ?? 'Dashboard';
$user = current_user();
$currentScript = $_SERVER['PHP_SELF'] ?? '';
$isStudentsNav = str_contains($currentScript, 'students_list.php')
    || str_contains($currentScript, 'student_profile.php')
    || str_contains($currentScript, 'edit_student.php');
$cssFile = __DIR__ . '/../public/assets/css/app.css';
$cssVer = file_exists($cssFile) ? (string)filemtime($cssFile) : '1';
$businessName = get_setting('business_name', 'Devangi Sewing Classes');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= e($pageTitle) ?> - <?= e($businessName) ?></title>
<link rel="stylesheet" href="<?= url('public/assets/css/app.css?v=' . $cssVer) ?>">
</head>
<body>
<div class="app-shell" id="appShell">
    <div class="sidebar-backdrop" id="sidebarBackdrop"></div>
    <aside class="sidebar" id="appSidebar" aria-label="Main navigation">
        <div class="sidebar-header">
            <?php
            $brandParts = explode(' ', trim($businessName), 2);
            $brandMain = $brandParts[0] ?? 'Devangi';
            $brandSub = $brandParts[1] ?? '';
            ?>
            <div class="brand"><?= e($brandMain) ?><?php if ($brandSub !== ''): ?><span><?= e($brandSub) ?></span><?php endif; ?></div>
            <button type="button" class="sidebar-close" id="sidebarClose" aria-label="Close navigation">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
            </button>
        </div>
        <nav>
            <?php if (has_permission('dashboard.view')): ?>
            <div class="sidebar-section">Overview</div>
            <a href="<?= url('public/dashboard.php') ?>" class="<?= str_contains($currentScript, 'dashboard.php') ? 'active' : '' ?>">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>
                <span>Dashboard</span>
            </a>
            <?php endif; ?>

            <?php if (has_any_permission(['students.view', 'students.create', 'students.waiting_list', 'batches.view'])): ?>
            <div class="sidebar-section">Students &amp; Batches</div>
            <?php if (has_permission('students.view')): ?>
            <a href="<?= url('public/students_list.php') ?>" class="<?= $isStudentsNav ? 'active' : '' ?>">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                <span>Students</span>
            </a>
            <?php endif; ?>
            <?php if (has_permission('students.create')): ?>
            <a href="<?= url('public/student_register.php') ?>" class="<?= str_contains($currentScript, 'student_register.php') ? 'active' : '' ?>">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><line x1="20" y1="8" x2="20" y2="14"/><line x1="23" y1="11" x2="17" y2="11"/></svg>
                <span>New Registration</span>
            </a>
            <?php endif; ?>
            <?php if (has_permission('students.waiting_list')): ?>
            <a href="<?= url('public/waiting_list.php') ?>" class="<?= str_contains($currentScript, 'waiting_list.php') ? 'active' : '' ?>">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                <span>Waiting List</span>
            </a>
            <?php endif; ?>
            <?php if (has_any_permission(['students.view', 'students.waiting_list'])): ?>
            <a href="<?= url('public/alumni_practice.php') ?>" class="<?= str_contains($currentScript, 'alumni_practice.php') ? 'active' : '' ?>">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>
                <span>Alumni Practice</span>
            </a>
            <?php endif; ?>
            <?php if (has_permission('batches.view')): ?>
            <a href="<?= url('public/batches.php') ?>" class="<?= str_contains($currentScript, 'batches.php') ? 'active' : '' ?>">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="7" width="20" height="14" rx="2" ry="2"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/></svg>
                <span>Batches</span>
            </a>
            <?php endif; ?>
            <?php endif; ?>

            <?php if (has_any_permission(['staff.view', 'staff.attendance', 'staff.payroll', 'holidays.manage'])): ?>
            <div class="sidebar-section">Staff &amp; Calendar</div>
            <?php if (has_any_permission(['staff.view', 'staff.attendance', 'staff.payroll'])): ?>
            <a href="<?= url('public/staff.php') ?>" class="<?= str_contains($currentScript, 'staff') ? 'active' : '' ?>">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                <span>Staff</span>
            </a>
            <?php endif; ?>
            <?php if (has_permission('holidays.manage')): ?>
            <a href="<?= url('public/holidays.php') ?>" class="<?= str_contains($currentScript, 'holidays.php') ? 'active' : '' ?>">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                <span>Holidays</span>
            </a>
            <?php endif; ?>
            <?php endif; ?>

            <?php if (has_any_permission(['payments.collect', 'payments.history', 'payments.manual_receipt', 'expenses.view', 'reports.view'])): ?>
            <div class="sidebar-section">Finance &amp; Reports</div>
            <?php if (has_permission('payments.collect')): ?>
            <a href="<?= url('public/payments.php') ?>" class="<?= str_contains($currentScript, 'payments.php') ? 'active' : '' ?>">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg>
                <span>Payments</span>
            </a>
            <?php endif; ?>
            <?php if (has_permission('payments.history')): ?>
            <a href="<?= url('public/payment_history.php') ?>" class="<?= str_contains($currentScript, 'payment_history.php') ? 'active' : '' ?>">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                <span>Payment History</span>
            </a>
            <?php endif; ?>
            <?php if (has_permission('payments.manual_receipt')): ?>
            <a href="<?= url('public/manual_receipt.php') ?>" class="<?= str_contains($currentScript, 'manual_receipt.php') ? 'active' : '' ?>">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><polyline points="10 9 9 9 8 9"/></svg>
                <span>Manual Receipt</span>
            </a>
            <?php endif; ?>
            <?php if (has_permission('expenses.view')): ?>
            <a href="<?= url('public/expenses.php') ?>" class="<?= str_contains($currentScript, 'expenses.php') ? 'active' : '' ?>">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 1v22"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
                <span>Expenses &amp; Closing</span>
            </a>
            <?php endif; ?>
            <?php if (has_permission('reports.view')): ?>
            <a href="<?= url('public/reports.php') ?>" class="<?= str_contains($currentScript, 'reports.php') ? 'active' : '' ?>">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>
                <span>Reports</span>
            </a>
            <?php endif; ?>
            <?php endif; ?>

            <?php if (has_any_permission(['requests.manage', 'notices.manage'])): ?>
            <div class="sidebar-section">Communication</div>
            <?php if (has_permission('requests.manage')): ?>
            <a href="<?= url('public/student_requests.php') ?>" class="<?= str_contains($currentScript, 'student_requests.php') ? 'active' : '' ?>">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
                <span>Student Requests</span>
            </a>
            <?php endif; ?>
            <?php if (has_permission('notices.manage')): ?>
            <a href="<?= url('public/notices_admin.php') ?>" class="<?= str_contains($currentScript, 'notices_admin.php') ? 'active' : '' ?>">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
                <span>Notices</span>
            </a>
            <?php endif; ?>
            <?php if (has_any_permission(['students.view', 'notices.manage'])): ?>
            <a href="<?= url('public/learning_catalog.php') ?>" class="<?= str_contains($currentScript, 'learning_catalog.php') ? 'active' : '' ?>">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg>
                <span>Learning &amp; Designs</span>
            </a>
            <?php endif; ?>
            <?php endif; ?>

            <?php if (has_any_permission(['roles.manage', 'users.manage', 'settings.manage', 'audit.view', 'import.manage'])): ?>
            <div class="sidebar-section">Administration</div>
            <?php if (has_permission('roles.manage')): ?>
            <a href="<?= url('public/roles.php') ?>" class="<?= str_contains($currentScript, 'roles.php') ? 'active' : '' ?>">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                <span>Roles &amp; Permissions</span>
            </a>
            <?php endif; ?>
            <?php if (has_permission('users.manage')): ?>
            <a href="<?= url('public/users.php') ?>" class="<?= str_contains($currentScript, 'users.php') ? 'active' : '' ?>">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><line x1="18" y1="8" x2="23" y2="13"/><line x1="23" y1="8" x2="18" y2="13"/></svg>
                <span>User Management</span>
            </a>
            <?php endif; ?>
            <?php if (has_any_permission(['settings.manage', 'settings.form_fields', 'settings.branding', 'settings.fees', 'settings.course', 'settings.numbering', 'settings.whatsapp'])): ?>
            <a href="<?= url('public/settings.php') ?>" class="<?= str_contains($currentScript, 'settings.php') ? 'active' : '' ?>">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
                <span>Settings</span>
            </a>
            <?php endif; ?>
            <?php if (has_permission('audit.view')): ?>
            <a href="<?= url('public/audit_log.php') ?>" class="<?= str_contains($currentScript, 'audit_log.php') ? 'active' : '' ?>">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><polyline points="10 9 9 9 8 9"/></svg>
                <span>Audit Log</span>
            </a>
            <?php endif; ?>
            <?php if (has_permission('import.manage')): ?>
            <a href="<?= url('public/import.php') ?>" class="<?= str_contains($currentScript, 'import.php') ? 'active' : '' ?>">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                <span>Data Import</span>
            </a>
            <?php endif; ?>
            <?php endif; ?>

            <a href="<?= url('public/student/login.php') ?>" target="_blank" class="sidebar-portal-link">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="5" y="2" width="14" height="20" rx="2" ry="2"/><line x1="12" y1="18" x2="12.01" y2="18"/></svg>
                <span>Student Portal</span>
            </a>
        </nav>
    </aside>
    <div class="main">
        <header class="topbar">
            <div class="topbar-left">
                <button type="button" class="sidebar-toggle" id="sidebarToggle" aria-label="Open navigation">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
                </button>
                <h1><?= e($pageTitle) ?></h1>
            </div>
            <div class="user-menu">
                <span><?= e($user['name']) ?> <small><?= e($user['role_display']) ?></small></span>
                <a href="<?= url('public/change_password.php') ?>" class="btn-link" style="margin-right:6px;">Password</a>
                <a href="<?= url('public/logout.php') ?>" class="btn-link">Logout</a>
            </div>
        </header>
        <main class="content">
        <?php foreach (get_flashes() as $f): ?>
            <div class="flash flash-<?= e($f['type']) ?>"><?= e($f['message']) ?></div>
        <?php endforeach; ?>
