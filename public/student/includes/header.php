<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../includes/functions.php';
require_once __DIR__ . '/../../../includes/student_auth.php';

$student = current_student();
$activePage = $activePage ?? 'dashboard';
$showPublicHeader = $showPublicHeader ?? false;
$backUrl = $backUrl ?? ($student ? '/public/student/dashboard.php' : '/public/student/login.php');
$showBackBtn = $showBackBtn ?? ($activePage !== 'dashboard' && $activePage !== 'login');
?>
<!DOCTYPE html>
<html lang="gu">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title><?= htmlspecialchars($pageTitle ?? 'Devangi Student') ?></title>
    
    <!-- PWA Manifest & Meta Tags -->
    <link rel="manifest" href="/public/student/manifest.json?v=9">
    <meta name="theme-color" content="#1e3a8a">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="Devangi Student">
    <link rel="icon" type="image/png" sizes="192x192" href="/public/student/assets/icon-192.png?v=9">
    <link rel="apple-touch-icon" href="/public/student/assets/icon-192.png?v=9">
    <link rel="apple-touch-icon" sizes="180x180" href="/public/student/assets/icon-192.png?v=9">

    <script>
    try {
        if (sessionStorage.getItem('devangi_splash_seen') === '1') {
            document.documentElement.classList.add('ds-no-splash');
        }
    } catch (e) {}
    </script>

    <!-- Critical Inline Splash & Skeleton Loader CSS -->
    <style>
        html, body {
            background-color: #f8fafc;
            margin: 0;
            padding: 0;
        }
        html.ds-no-splash #devangiSplash {
            display: none !important;
        }
        #devangiSplash {
            position: fixed;
            inset: 0;
            z-index: 99999;
            background: radial-gradient(circle at 50% 30%, #ffffff 0%, #f1f5f9 65%, #e2e8f0 100%);
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 24px;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            transition: opacity 0.35s ease, visibility 0.35s ease;
        }
        #devangiSplash.is-hidden {
            opacity: 0;
            visibility: hidden;
            pointer-events: none;
        }
        .ds-logo-wrap {
            position: relative;
            width: 132px;
            height: 132px;
            display: flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 20px;
        }
        .ds-spinner-ring {
            position: absolute;
            inset: 0;
            border-radius: 50%;
            border: 3.5px solid rgba(30, 58, 138, 0.12);
            border-top-color: #1e3a8a;
            border-right-color: #2563eb;
            animation: dsSpin 1s linear infinite;
            transition: opacity 0.25s ease;
        }
        .ds-logo-circle {
            width: 110px;
            height: 110px;
            border-radius: 50%;
            background: #ffffff;
            padding: 6px;
            box-shadow: 0 16px 36px -8px rgba(15, 23, 42, 0.18);
            border: 1px solid rgba(226, 232, 240, 0.9);
            display: flex;
            align-items: center;
            justify-content: center;
            overflow: hidden;
            animation: dsPulseIn 0.45s cubic-bezier(0.22, 1, 0.36, 1) both;
        }
        .ds-logo-circle img {
            width: 100%;
            height: 100%;
            object-fit: contain;
            border-radius: 50%;
        }
        .ds-brand-name {
            font-size: 1.55rem;
            font-weight: 800;
            color: #0f172a;
            letter-spacing: -0.3px;
            margin: 0 0 4px;
            text-align: center;
        }
        .ds-brand-sub {
            font-size: 0.78rem;
            font-weight: 700;
            color: #64748b;
            letter-spacing: 1.6px;
            text-transform: uppercase;
            margin: 0 0 22px;
            text-align: center;
        }
        .ds-loader-pill {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 999px;
            padding: 7px 16px;
            box-shadow: 0 4px 12px rgba(15, 23, 42, 0.06);
            font-size: 0.82rem;
            font-weight: 600;
            color: #1e3a8a;
        }
        .ds-dots {
            display: inline-flex;
            gap: 4px;
        }
        .ds-dots span {
            width: 6px;
            height: 6px;
            border-radius: 50%;
            background: #2563eb;
            animation: dsBounce 1.1s infinite ease-in-out both;
        }
        .ds-dots span:nth-child(1) { animation-delay: -0.32s; }
        .ds-dots span:nth-child(2) { animation-delay: -0.16s; }
        .ds-splash-footer {
            position: absolute;
            bottom: 24px;
            font-size: 0.75rem;
            color: #94a3b8;
            font-weight: 600;
            letter-spacing: 0.4px;
        }

        /* Slim Top Progress Bar (Instagram / YouTube style) */
        #dsTopProgress {
            position: fixed;
            top: 0;
            left: 0;
            height: 3px;
            width: 0%;
            background: linear-gradient(90deg, #1e3a8a, #2563eb, #60a5fa);
            z-index: 100000;
            opacity: 0;
            pointer-events: none;
            transition: width 0.35s ease, opacity 0.2s ease;
        }
        #dsTopProgress.is-active {
            opacity: 1;
            width: 78%;
        }

        /* Instagram-style Content Skeleton Shimmer */
        #devangiContentSkeleton {
            display: none;
            padding: 4px 0 16px;
        }
        body.ds-content-loading .container-app > *:not(#devangiContentSkeleton) {
            display: none !important;
        }
        body.ds-content-loading #devangiContentSkeleton {
            display: block !important;
            animation: dsSkelFadeIn 0.16s ease;
        }
        .ds-skel-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 16px;
            padding: 16px;
            margin-bottom: 14px;
            box-shadow: 0 2px 8px -2px rgba(15, 23, 42, 0.04);
        }
        .ds-skel-row {
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .ds-skel-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 12px;
            margin-bottom: 14px;
        }
        .ds-skel-box {
            background: linear-gradient(90deg, #e2e8f0 25%, #f1f5f9 50%, #e2e8f0 75%);
            background-size: 200% 100%;
            animation: dsShimmer 1.25s infinite linear;
            border-radius: 8px;
        }
        .ds-skel-circle {
            width: 48px;
            height: 48px;
            border-radius: 50%;
            flex-shrink: 0;
        }
        @keyframes dsShimmer {
            0% { background-position: 200% 0; }
            100% { background-position: -200% 0; }
        }
        @keyframes dsSkelFadeIn {
            from { opacity: 0; }
            to { opacity: 1; }
        }
        @keyframes dsSpin {
            to { transform: rotate(360deg); }
        }
        @keyframes dsPulseIn {
            from { opacity: 0; transform: scale(0.88); }
            to { opacity: 1; transform: scale(1); }
        }
        @keyframes dsBounce {
            0%, 80%, 100% { transform: scale(0.55); opacity: 0.45; }
            40% { transform: scale(1); opacity: 1; }
        }
    </style>

    <!-- Load PWA script early in head so beforeinstallprompt is never missed -->
    <script src="/public/student/install.js?v=<?= time() ?>"></script>
    <script>
    function studentGoBack(e, fallbackUrl) {
        if (window.history.length > 1 && document.referrer && document.referrer.indexOf(window.location.host) !== -1) {
            if (e) e.preventDefault();
            window.history.back();
            return false;
        }
        return true;
    }
    </script>

    <!-- Bootstrap 5 CSS & Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
    
    <!-- Custom Student CSS with Cache Busting -->
    <link rel="stylesheet" href="/public/student/assets/css/student.css?v=<?= time() ?>">
</head>
<body>

<div id="dsTopProgress"></div>

<!-- Instant Brand Splash (First App Open Only) -->
<div id="devangiSplash" role="status" aria-live="polite">
    <div class="ds-logo-wrap">
        <div class="ds-spinner-ring" id="dsSpinnerRing"></div>
        <div class="ds-logo-circle">
            <img src="/public/student/assets/logo.png" alt="Devangi Student Logo">
        </div>
    </div>
    <div class="ds-brand-name">Devangi Student</div>
    <div class="ds-brand-sub">Devangi Sewing Classes</div>
    <div class="ds-loader-pill" id="dsLoaderPill">
        <div class="ds-dots"><span></span><span></span><span></span></div>
        <span id="dsLoaderText">લોડ થઈ રહ્યું છે...</span>
    </div>
    <div class="ds-splash-footer">Student Management Portal</div>
</div>
<script>
(function() {
    var splash = document.getElementById('devangiSplash');
    var loaderText = document.getElementById('dsLoaderText');
    var topBar = document.getElementById('dsTopProgress');
    var firstOpen = !document.documentElement.classList.contains('ds-no-splash');

    var skeletonTimer = null;

    function hideSplash() {
        if (!splash) return;
        splash.classList.add('is-hidden');
    }

    function startContentSkeleton(clickedNavItem) {
        if (clickedNavItem) {
            document.querySelectorAll('.mobile-bottom-nav .nav-item').forEach(function(item) {
                item.classList.remove('active');
            });
            clickedNavItem.classList.add('active');
        }
        clearTimeout(skeletonTimer);
        skeletonTimer = setTimeout(function() {
            if (topBar) topBar.classList.add('is-active');
            if (document.querySelector('.container-app')) {
                document.body.classList.add('ds-content-loading');
            }
        }, 150);
    }

    function stopContentSkeleton() {
        clearTimeout(skeletonTimer);
        document.body.classList.remove('ds-content-loading');
        if (topBar) {
            topBar.classList.remove('is-active');
            topBar.style.width = '0%';
        }
    }

    if (firstOpen) {
        if (document.readyState === 'complete') {
            try { sessionStorage.setItem('devangi_splash_seen', '1'); } catch (e) {}
            hideSplash();
        } else {
            window.addEventListener('load', function() {
                try { sessionStorage.setItem('devangi_splash_seen', '1'); } catch (e) {}
                hideSplash();
            });
            setTimeout(hideSplash, 4500);
        }
    } else {
        hideSplash();
    }

    window.addEventListener('pageshow', function(e) {
        if (e.persisted) {
            hideSplash();
            stopContentSkeleton();
        }
    });

    document.addEventListener('DOMContentLoaded', function() {
        stopContentSkeleton();

        document.addEventListener('click', function(e) {
            var a = e.target.closest('a[href]');
            if (!a) return;
            var href = a.getAttribute('href') || '';
            if (a.target === '_blank' || href.startsWith('#') || href.startsWith('javascript:') || href.startsWith('tel:') || href.startsWith('mailto:')) return;
            if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;

            var navItem = a.closest('.mobile-bottom-nav .nav-item');
            startContentSkeleton(navItem);
        });

        document.addEventListener('submit', function(e) {
            var form = e.target;
            if (form && form.target === '_blank') return;
            if (topBar) topBar.classList.add('is-active');
        });
    });
})();
</script>

<?php if ($student): ?>
<!-- Top Header -->
<header class="app-header">
    <div class="header-left">
        <?php if ($showBackBtn): ?>
            <a href="<?= htmlspecialchars($backUrl) ?>" onclick="return studentGoBack(event, '<?= htmlspecialchars($backUrl) ?>');" class="header-back-btn" aria-label="Back" title="પાછા જાઓ (Back)">
                <i class="bi bi-arrow-left"></i>
            </a>
        <?php endif; ?>
        <a href="/public/student/dashboard.php" class="brand">
            <?php if (!$showBackBtn): ?><img src="/public/student/assets/logo.png" alt="Devangi Student" class="brand-logo-img"><?php endif; ?>
            <span>Devangi Student</span>
        </a>
    </div>
    <div class="header-actions">
        <!-- PWA Install button in header -->
        <button id="pwaInstallBtn" type="button" class="btn btn-sm btn-light text-primary rounded-pill px-3 fw-bold pwa-install-trigger" style="font-size: 0.8rem;" onclick="triggerPwaInstall();">
            <i class="bi bi-download me-1"></i> Install App
        </button>
        <a href="/public/student/notices.php" class="text-secondary text-decoration-none position-relative me-2 fs-5" title="Notices">
            <i class="bi bi-bell"></i>
        </a>
        <a href="/public/student/logout.php" class="text-secondary text-decoration-none fs-5" title="Logout">
            <i class="bi bi-box-arrow-right"></i>
        </a>
    </div>
</header>
<?php elseif ($showPublicHeader): ?>
<!-- Public Visitor Top Header with Back Button -->
<header class="app-header">
    <div class="header-left">
        <a href="<?= htmlspecialchars($backUrl) ?>" onclick="return studentGoBack(event, '<?= htmlspecialchars($backUrl) ?>');" class="header-back-btn" aria-label="Back" title="પાછા જાઓ (Back)">
            <i class="bi bi-arrow-left"></i>
        </a>
        <a href="/public/student/login.php" class="brand">
            <img src="/public/student/assets/logo.png" alt="Devangi Student" class="brand-logo-img">
            <span>Devangi Student</span>
        </a>
    </div>
    <div class="header-actions">
        <a href="/public/student/login.php" class="btn btn-sm btn-outline-primary rounded-pill px-3 fw-bold" style="font-size: 0.8rem;">
            <i class="bi bi-box-arrow-in-right me-1"></i> Login
        </a>
    </div>
</header>
<?php endif; ?>

<?php if ($student): ?>
<div class="container-app">
    <!-- Instagram-style Content Skeleton Shimmer (shown during tab switches / page loads) -->
    <div id="devangiContentSkeleton" aria-hidden="true">
        <div class="ds-skel-card">
            <div class="ds-skel-row">
                <div class="ds-skel-box ds-skel-circle"></div>
                <div style="flex:1;">
                    <div class="ds-skel-box" style="height:14px;width:55%;margin-bottom:8px;"></div>
                    <div class="ds-skel-box" style="height:11px;width:38%;"></div>
                </div>
            </div>
        </div>
        <div class="ds-skel-grid">
            <div class="ds-skel-card" style="margin-bottom:0;">
                <div class="ds-skel-box" style="height:12px;width:60%;margin-bottom:10px;"></div>
                <div class="ds-skel-box" style="height:22px;width:45%;"></div>
            </div>
            <div class="ds-skel-card" style="margin-bottom:0;">
                <div class="ds-skel-box" style="height:12px;width:60%;margin-bottom:10px;"></div>
                <div class="ds-skel-box" style="height:22px;width:45%;"></div>
            </div>
        </div>
        <div class="ds-skel-card">
            <div class="ds-skel-box" style="height:14px;width:42%;margin-bottom:14px;"></div>
            <div class="ds-skel-box" style="height:12px;width:92%;margin-bottom:10px;"></div>
            <div class="ds-skel-box" style="height:12px;width:78%;margin-bottom:10px;"></div>
            <div class="ds-skel-box" style="height:12px;width:64%;"></div>
        </div>
        <div class="ds-skel-card">
            <div class="ds-skel-box" style="height:14px;width:50%;margin-bottom:12px;"></div>
            <div class="ds-skel-box" style="height:44px;width:100%;border-radius:10px;"></div>
        </div>
    </div>
<?php endif; ?>
