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

$hasUnreadNotices = false;
$latestUnreadNotice = null;
if ($student) {
    try {
        $pdoHdr = db();
        $pdoHdr->exec("
            CREATE TABLE IF NOT EXISTS student_notice_reads (
                student_id INT PRIMARY KEY,
                last_read_notice_id INT NOT NULL DEFAULT 0,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $stHdrId = (int)$student['id'];
        $stHdrBatch = $student['joined_batch_id'] ?? null;

        $stmtMaxN = $pdoHdr->prepare("SELECT id, title, content, priority, created_at FROM student_notices WHERE batch_id IS NULL OR batch_id = ? ORDER BY id DESC LIMIT 1");
        $stmtMaxN->execute([$stHdrBatch]);
        $topNotice = $stmtMaxN->fetch(PDO::FETCH_ASSOC) ?: null;
        $maxNoticeId = $topNotice ? (int)$topNotice['id'] : 0;

        if ($activePage === 'notices' && $maxNoticeId > 0) {
            $pdoHdr->prepare("
                INSERT INTO student_notice_reads (student_id, last_read_notice_id)
                VALUES (?, ?)
                ON DUPLICATE KEY UPDATE last_read_notice_id = GREATEST(last_read_notice_id, VALUES(last_read_notice_id))
            ")->execute([$stHdrId, $maxNoticeId]);
            $hasUnreadNotices = false;
        } elseif ($maxNoticeId > 0) {
            $stmtRead = $pdoHdr->prepare("SELECT last_read_notice_id FROM student_notice_reads WHERE student_id = ?");
            $stmtRead->execute([$stHdrId]);
            $lastReadId = (int)($stmtRead->fetchColumn() ?: 0);
            if ($maxNoticeId > $lastReadId) {
                $hasUnreadNotices = true;
                $latestUnreadNotice = $topNotice;
            }
        }
    } catch (Throwable $e) {
        $hasUnreadNotices = false;
    }
}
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
            background: radial-gradient(circle at 20% 20%, rgba(37, 99, 235, 0.35) 0%, transparent 45%),
                        radial-gradient(circle at 80% 80%, rgba(16, 185, 129, 0.16) 0%, transparent 45%),
                        linear-gradient(155deg, #070d1f 0%, #0f172a 48%, #1e3a8a 100%);
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 24px;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            transition: opacity 0.42s cubic-bezier(0.22, 1, 0.36, 1),
                        transform 0.42s cubic-bezier(0.22, 1, 0.36, 1),
                        visibility 0.42s ease;
        }
        #devangiSplash.is-hidden {
            opacity: 0;
            transform: scale(1.04);
            visibility: hidden;
            pointer-events: none;
        }
        .ds-logo-wrap {
            position: relative;
            width: 138px;
            height: 138px;
            display: flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 22px;
        }
        .ds-logo-glow {
            position: absolute;
            inset: -12px;
            border-radius: 50%;
            background: radial-gradient(circle, rgba(96, 165, 250, 0.35) 0%, transparent 70%);
            animation: dsGlowPulse 2.2s ease-in-out infinite;
        }
        .ds-spinner-ring {
            position: absolute;
            inset: 0;
            border-radius: 50%;
            border: 3px solid rgba(255, 255, 255, 0.12);
            border-top-color: #60a5fa;
            border-right-color: #34d399;
            animation: dsSpin 0.95s cubic-bezier(0.55, 0.15, 0.45, 0.85) infinite;
        }
        .ds-logo-circle {
            width: 112px;
            height: 112px;
            border-radius: 50%;
            background: #ffffff;
            padding: 7px;
            box-shadow: 0 20px 45px -10px rgba(0, 0, 0, 0.55), 0 0 0 4px rgba(255, 255, 255, 0.08);
            display: flex;
            align-items: center;
            justify-content: center;
            overflow: hidden;
            position: relative;
            z-index: 2;
            animation: dsPulseIn 0.5s cubic-bezier(0.22, 1, 0.36, 1) both;
        }
        .ds-logo-circle img {
            width: 100%;
            height: 100%;
            object-fit: contain;
            border-radius: 50%;
        }
        .ds-brand-name {
            font-size: 1.65rem;
            font-weight: 800;
            color: #ffffff;
            letter-spacing: -0.4px;
            margin: 0 0 4px;
            text-align: center;
            animation: dsFadeUp 0.5s 0.08s cubic-bezier(0.22, 1, 0.36, 1) both;
        }
        .ds-brand-sub {
            font-size: 0.76rem;
            font-weight: 700;
            color: #93c5fd;
            letter-spacing: 2px;
            text-transform: uppercase;
            margin: 0 0 26px;
            text-align: center;
            animation: dsFadeUp 0.5s 0.14s cubic-bezier(0.22, 1, 0.36, 1) both;
        }
        .ds-loader-pill {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            background: rgba(255, 255, 255, 0.1);
            backdrop-filter: blur(12px);
            -webkit-backdrop-filter: blur(12px);
            border: 1px solid rgba(255, 255, 255, 0.18);
            border-radius: 999px;
            padding: 8px 18px;
            box-shadow: 0 8px 20px rgba(0, 0, 0, 0.2);
            font-size: 0.82rem;
            font-weight: 600;
            color: #e2e8f0;
            animation: dsFadeUp 0.5s 0.2s cubic-bezier(0.22, 1, 0.36, 1) both;
        }
        .ds-dots {
            display: inline-flex;
            gap: 4px;
        }
        .ds-dots span {
            width: 6px;
            height: 6px;
            border-radius: 50%;
            background: #60a5fa;
            animation: dsBounce 1.1s infinite ease-in-out both;
        }
        .ds-dots span:nth-child(1) { animation-delay: -0.32s; }
        .ds-dots span:nth-child(2) { animation-delay: -0.16s; background: #34d399; }
        .ds-splash-footer {
            position: absolute;
            bottom: 26px;
            font-size: 0.74rem;
            color: rgba(203, 213, 225, 0.65);
            font-weight: 600;
            letter-spacing: 0.6px;
        }
        @keyframes dsGlowPulse {
            0%, 100% { opacity: 0.55; transform: scale(0.95); }
            50% { opacity: 1; transform: scale(1.06); }
        }
        @keyframes dsFadeUp {
            from { opacity: 0; transform: translateY(10px); }
            to { opacity: 1; transform: translateY(0); }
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

        /* Smooth Tab & Page Transitions */
        .container-app {
            will-change: opacity, transform;
        }
        .container-app.ds-enter-default {
            animation: dsPageEnter 0.32s cubic-bezier(0.22, 1, 0.36, 1) both;
        }
        .container-app.ds-enter-right {
            animation: dsSlideFromRight 0.32s cubic-bezier(0.22, 1, 0.36, 1) both;
        }
        .container-app.ds-enter-left {
            animation: dsSlideFromLeft 0.32s cubic-bezier(0.22, 1, 0.36, 1) both;
        }
        .container-app.ds-tab-exit {
            opacity: 0;
            transform: translateY(6px) scale(0.99);
            transition: opacity 0.14s ease, transform 0.14s ease;
        }
        @keyframes dsPageEnter {
            from { opacity: 0; transform: translateY(10px); }
            to { opacity: 1; transform: translateY(0); }
        }
        @keyframes dsSlideFromRight {
            from { opacity: 0; transform: translateX(18px); }
            to { opacity: 1; transform: translateX(0); }
        }
        @keyframes dsSlideFromLeft {
            from { opacity: 0; transform: translateX(-18px); }
            to { opacity: 1; transform: translateX(0); }
        }
        @media (prefers-reduced-motion: reduce) {
            .container-app.ds-enter-default,
            .container-app.ds-enter-right,
            .container-app.ds-enter-left {
                animation: none !important;
            }
        }

        /* Native Pull-to-Refresh Indicator */
        #dsPullRefresh {
            position: fixed;
            top: 66px;
            left: 50%;
            transform: translate(-50%, -22px) scale(0.65);
            z-index: 1050;
            display: flex;
            align-items: center;
            gap: 8px;
            background: rgba(255, 255, 255, 0.96);
            backdrop-filter: blur(14px);
            -webkit-backdrop-filter: blur(14px);
            border: 1px solid #e2e8f0;
            border-radius: 999px;
            padding: 7px 13px 7px 8px;
            box-shadow: 0 10px 26px -6px rgba(15, 23, 42, 0.18);
            opacity: 0;
            pointer-events: none;
            transition: opacity 0.18s ease, transform 0.24s cubic-bezier(0.22, 1, 0.36, 1);
        }
        #dsPullRefresh.is-pulling {
            transition: none;
        }
        #dsPullRefresh.is-ready {
            border-color: #93c5fd;
            box-shadow: 0 12px 28px -6px rgba(37, 99, 235, 0.28);
        }
        #dsPullRefresh.is-refreshing {
            opacity: 1 !important;
            transform: translate(-50%, 6px) scale(1) !important;
        }
        .ds-ptr-icon {
            width: 26px;
            height: 26px;
            border-radius: 50%;
            background: #eff6ff;
            color: #1e3a8a;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 0.95rem;
            transition: background-color 0.2s ease, color 0.2s ease, transform 0.15s ease;
        }
        #dsPullRefresh.is-ready .ds-ptr-icon {
            background: #1e3a8a;
            color: #ffffff;
        }
        #dsPullRefresh.is-refreshing .ds-ptr-icon svg {
            animation: dsSpin 0.75s linear infinite;
        }
        .ds-ptr-label {
            font-size: 0.76rem;
            font-weight: 700;
            color: #0f172a;
            white-space: nowrap;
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
<div id="dsPullRefresh" aria-hidden="true">
    <div class="ds-ptr-icon" id="dsPtrIcon">
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round">
            <path d="M21 12a9 9 0 1 1-2.64-6.36"/>
            <polyline points="21 3 21 9 15 9"/>
        </svg>
    </div>
    <span class="ds-ptr-label" id="dsPtrLabel">ખેંચો રિફ્રેશ કરવા</span>
</div>

<!-- Instant Brand Splash (First App Open Only) -->
<div id="devangiSplash" role="status" aria-live="polite">
    <div class="ds-logo-wrap">
        <div class="ds-logo-glow"></div>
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
    var topBar = document.getElementById('dsTopProgress');
    var firstOpen = !document.documentElement.classList.contains('ds-no-splash');
    var splashStartedAt = Date.now();
    var skeletonTimer = null;

    function hideSplash() {
        if (!splash) return;
        var elapsed = Date.now() - splashStartedAt;
        var delay = firstOpen ? Math.max(0, 520 - elapsed) : 0;
        setTimeout(function() {
            splash.classList.add('is-hidden');
        }, delay);
    }

    function startContentSkeleton(clickedNavItem) {
        var container = document.querySelector('.container-app');
        if (clickedNavItem) {
            var allNav = Array.prototype.slice.call(document.querySelectorAll('.mobile-bottom-nav .nav-item'));
            var currentIdx = allNav.findIndex(function(el) { return el.classList.contains('active'); });
            var nextIdx = allNav.indexOf(clickedNavItem);
            try {
                if (currentIdx !== -1 && nextIdx !== -1 && currentIdx !== nextIdx) {
                    sessionStorage.setItem('ds_tab_dir', nextIdx > currentIdx ? 'right' : 'left');
                } else {
                    sessionStorage.removeItem('ds_tab_dir');
                }
            } catch (e) {}

            allNav.forEach(function(item) {
                item.classList.remove('active');
            });
            clickedNavItem.classList.add('active');
        }
        if (container) {
            container.classList.add('ds-tab-exit');
        }
        clearTimeout(skeletonTimer);
        skeletonTimer = setTimeout(function() {
            if (topBar) topBar.classList.add('is-active');
            if (container) {
                container.classList.remove('ds-tab-exit');
                document.body.classList.add('ds-content-loading');
            }
        }, 120);
    }

    function stopContentSkeleton() {
        clearTimeout(skeletonTimer);
        document.body.classList.remove('ds-content-loading');
        var container = document.querySelector('.container-app');
        if (container) {
            container.classList.remove('ds-tab-exit');
        }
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

        var container = document.querySelector('.container-app');
        if (container) {
            var dir = null;
            try {
                dir = sessionStorage.getItem('ds_tab_dir');
                sessionStorage.removeItem('ds_tab_dir');
            } catch (e) {}
            container.classList.add(dir === 'right' ? 'ds-enter-right' : (dir === 'left' ? 'ds-enter-left' : 'ds-enter-default'));
        }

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

        // Native Pull-to-Refresh on Touch Devices
        var ptr = document.getElementById('dsPullRefresh');
        var ptrIcon = document.getElementById('dsPtrIcon');
        var ptrLabel = document.getElementById('dsPtrLabel');
        if (ptr && container) {
            var startY = 0;
            var pulling = false;
            var pullDist = 0;
            var threshold = 72;

            document.addEventListener('touchstart', function(e) {
                if (e.touches.length !== 1 || window.scrollY > 0 || document.body.classList.contains('modal-open')) return;
                startY = e.touches[0].clientY;
                pulling = true;
                pullDist = 0;
            }, { passive: true });

            document.addEventListener('touchmove', function(e) {
                if (!pulling) return;
                if (window.scrollY > 0) {
                    pulling = false;
                    return;
                }
                var dy = e.touches[0].clientY - startY;
                if (dy <= 6) return;

                pullDist = Math.min(108, dy * 0.46);
                var progress = Math.min(1, pullDist / threshold);

                ptr.classList.add('is-pulling');
                ptr.style.opacity = String(Math.min(1, progress * 1.15));
                ptr.style.transform = 'translate(-50%, ' + (-18 + pullDist * 0.34).toFixed(1) + 'px) scale(' + (0.72 + progress * 0.28).toFixed(3) + ')';
                if (ptrIcon) {
                    ptrIcon.style.transform = 'rotate(' + Math.round(progress * 270) + 'deg)';
                }
                container.style.transition = 'none';
                container.style.transform = 'translateY(' + (pullDist * 0.28).toFixed(1) + 'px)';

                if (pullDist >= threshold) {
                    ptr.classList.add('is-ready');
                    if (ptrLabel) ptrLabel.textContent = 'છોડો રિફ્રેશ કરવા';
                } else {
                    ptr.classList.remove('is-ready');
                    if (ptrLabel) ptrLabel.textContent = 'ખેંચો રિફ્રેશ કરવા';
                }
            }, { passive: true });

            document.addEventListener('touchend', function() {
                if (!pulling) return;
                pulling = false;
                ptr.classList.remove('is-pulling');
                container.style.transition = 'transform 0.26s cubic-bezier(0.22, 1, 0.36, 1)';
                container.style.transform = '';

                if (pullDist >= threshold) {
                    ptr.classList.remove('is-ready');
                    ptr.classList.add('is-refreshing');
                    if (ptrIcon) ptrIcon.style.transform = '';
                    if (ptrLabel) ptrLabel.textContent = 'રિફ્રેશ થઈ રહ્યું છે...';
                    if (topBar) topBar.classList.add('is-active');
                    setTimeout(function() {
                        window.location.reload();
                    }, 340);
                } else {
                    ptr.style.opacity = '0';
                    ptr.style.transform = 'translate(-50%, -22px) scale(0.65)';
                    ptr.classList.remove('is-ready');
                }
                pullDist = 0;
            }, { passive: true });
        }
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
        <a href="/public/student/notices.php" class="text-secondary text-decoration-none position-relative me-2 fs-5 d-inline-flex align-items-center justify-content-center" title="Notices" aria-label="Notices">
            <i class="bi bi-bell"></i>
            <?php if ($hasUnreadNotices): ?>
                <span class="ds-bell-dot" aria-label="Unread notice"></span>
            <?php endif; ?>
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
