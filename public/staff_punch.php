<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/PunchKioskService.php';
require_once __DIR__ . '/../includes/services/StaffService.php';

$kioskCfg = PunchKioskService::getSettings();
$urlQr = trim($_GET['qr'] ?? '');
$urlToken = trim($_GET['token'] ?? '');
$urlSetup = trim($_GET['setup'] ?? '');
$businessName = get_setting('business_name', 'Devangi Sewing Classes');
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

$deviceCookieName = 'devangi_staff_device';
$cookieDeviceToken = trim((string)($_COOKIE[$deviceCookieName] ?? ''));

function set_staff_device_cookie(string $token, bool $isHttps): void
{
    setcookie('devangi_staff_device', $token, [
        'expires' => time() + (2 * 365 * 24 * 60 * 60),
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    try {
        verify_csrf();
        $action = $_POST['action'] ?? 'punch';

        if ($action === 'identify_device') {
            $tok = trim((string)($_POST['device_token'] ?? $cookieDeviceToken));
            $staff = $tok !== '' ? PunchKioskService::findStaffByDeviceToken($tok) : null;
            if ($staff) {
                set_staff_device_cookie((string)$staff['punch_device_token'], $isHttps);
                echo json_encode([
                    'ok' => true,
                    'recognized' => true,
                    'staff_name' => $staff['name'],
                    'designation' => $staff['designation'],
                ]);
            } else {
                echo json_encode(['ok' => true, 'recognized' => false]);
            }
            exit;
        }

        if ($action === 'admin_bind_phone') {
            $setupTok = trim((string)($_POST['setup_token'] ?? ''));
            $devTok = $cookieDeviceToken !== '' ? $cookieDeviceToken : trim((string)($_POST['device_token'] ?? ''));
            if (strlen($devTok) < 16) {
                $devTok = bin2hex(random_bytes(24));
            }
            $bound = PunchKioskService::bindStaffPhoneBySetupToken($setupTok, $devTok);
            $savedTok = substr($devTok, 0, 64);
            set_staff_device_cookie($savedTok, $isHttps);
            echo json_encode([
                'ok' => true,
                'staff_name' => $bound['name'],
                'designation' => $bound['designation'],
                'device_token' => $savedTok,
            ]);
            exit;
        }

        $reqQr = trim((string)($_POST['qr'] ?? ''));
        $reqToken = trim((string)($_POST['token'] ?? ''));
        $devTok = $cookieDeviceToken !== '' ? $cookieDeviceToken : trim((string)($_POST['device_token'] ?? ''));

        $res = PunchKioskService::punch([
            'mode' => $reqQr !== '' ? 'physical_qr' : 'mobile_qr',
            'qr' => $reqQr,
            'scan_challenge' => $_POST['scan_challenge'] ?? '',
            'token' => $reqToken,
            'device_token' => $devTok,
            'lat' => $_POST['lat'] ?? null,
            'lng' => $_POST['lng'] ?? null,
            'accuracy' => $_POST['accuracy'] ?? null,
        ]);

        set_staff_device_cookie($devTok, $isHttps);
        $res['device_token'] = $devTok;

        echo json_encode(['ok' => true, 'data' => $res]);
    } catch (Throwable $e) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// Mode 1: Admin 1-Time Phone Setup Link (?setup=...)
$isSetupMode = ($urlSetup !== '');
$setupStaff = null;
$setupError = null;
if ($isSetupMode) {
    try {
        $setupStaff = PunchKioskService::verifyStaffSetupToken($urlSetup);
    } catch (Throwable $e) {
        $setupError = $e->getMessage();
    }
}

// Mode 2: Wall Physical QR or Kiosk QR
$qrError = null;
$isPhysicalQr = ($urlQr !== '');
if (!$isSetupMode) {
    if ($isPhysicalQr) {
        if (!PunchKioskService::verifyPhysicalQr($urlQr)) {
            $qrError = 'Invalid or outdated QR code. Please scan the official QR code posted at the class.';
        } elseif ($kioskCfg['class_lat'] === '' || $kioskCfg['class_lng'] === '') {
            $qrError = 'Class GPS location is not configured yet. Please ask Admin to set Class Location in Attendance Kiosk Settings.';
        }
    } elseif ($urlToken !== '') {
        if (!PunchKioskService::verifyLiveToken($urlToken)) {
            $qrError = 'QR code expired. Please scan the live QR code shown on the Class Screen.';
        }
    } elseif ($kioskCfg['require_kiosk_token']) {
        $qrError = 'Please scan the official Class Attendance QR code with your phone camera.';
    }
}

$recognizedStaff = (!$isSetupMode && $cookieDeviceToken !== '')
    ? PunchKioskService::findStaffByDeviceToken($cookieDeviceToken)
    : null;
$scanChallenge = (!$isSetupMode && !$qrError && $isPhysicalQr)
    ? PunchKioskService::issueScanChallenge()
    : '';
$gpsRequired = $isPhysicalQr || $kioskCfg['gps_enabled'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
<title>Staff Attendance - <?= e($businessName) ?></title>
<style>
* { box-sizing: border-box; }
body { background: #0f172a; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 16px; margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; color: #fff; }
.punch-card { background: #1e293b; border: 1px solid #334155; border-radius: 24px; padding: 28px 22px; width: 100%; max-width: 400px; text-align: center; box-shadow: 0 24px 55px rgba(0,0,0,0.5); }
.punch-badge { display: inline-flex; align-items: center; gap: 6px; padding: 5px 12px; border-radius: 999px; font-size: 11.5px; font-weight: 700; background: #065f46; color: #a7f3d0; margin-bottom: 12px; }
.punch-time { font-size: 34px; font-weight: 900; color: #38bdf8; margin: 6px 0 2px; font-variant-numeric: tabular-nums; letter-spacing: -0.5px; }
.staff-chip { background: #0f172a; border: 1px solid #334155; border-radius: 14px; padding: 14px; margin: 16px 0; text-align: left; }
.big-punch-btn { width: 100%; height: 54px; border-radius: 14px; font-size: 15.5px; font-weight: 800; border: none; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 10px; transition: transform 0.1s, opacity 0.2s; background: linear-gradient(135deg, #10b981, #059669); color: #fff; box-shadow: 0 8px 24px rgba(16,185,129,0.3); }
.big-punch-btn:active { transform: scale(0.98); }
.big-punch-btn:disabled { opacity: 0.6; cursor: not-allowed; }
.alert-box { padding: 14px; border-radius: 14px; margin: 14px 0; font-size: 13.5px; text-align: left; line-height: 1.45; }
.alert-err { background: #450a0a; border: 1px solid #991b1b; color: #fecaca; }
.alert-ok { background: linear-gradient(145deg, #064e3b, #065f46); border: 1px solid #10b981; color: #d1fae5; text-align: center; padding: 24px 18px; animation: popIn 0.45s cubic-bezier(0.16, 1, 0.3, 1); }
.unauth-box { background: linear-gradient(145deg, #3b0764, #1e1b4b); border: 1px solid #7c3aed; border-radius: 18px; padding: 24px 18px; margin-top: 18px; text-align: center; animation: popIn 0.4s ease; }
.unauth-icon { width: 64px; height: 64px; border-radius: 50%; background: rgba(244,63,94,0.18); border: 2px solid #fb7185; color: #fda4af; display: inline-flex; align-items: center; justify-content: center; margin-bottom: 12px; }
.loc-pill { font-size: 11.5px; color: #94a3b8; display: inline-flex; align-items: center; gap: 5px; margin-top: 16px; }
.spinner { width: 38px; height: 38px; border: 4px solid rgba(56,189,248,0.2); border-top-color: #38bdf8; border-radius: 50%; animation: spin 0.8s linear infinite; margin: 14px auto; }

/* Animated Checkmark Ring */
.check-anim-wrap { width: 78px; height: 78px; margin: 0 auto 14px; position: relative; }
.check-svg { width: 78px; height: 78px; display: block; }
.check-circle { stroke: #34d399; stroke-width: 3; fill: rgba(16,185,129,0.18); stroke-dasharray: 166; stroke-dashoffset: 166; animation: strokeDraw 0.55s cubic-bezier(0.65, 0, 0.45, 1) forwards; }
.check-tick { stroke: #ffffff; stroke-width: 4; stroke-linecap: round; stroke-linejoin: round; fill: none; stroke-dasharray: 48; stroke-dashoffset: 48; animation: strokeDraw 0.35s 0.4s cubic-bezier(0.65, 0, 0.45, 1) forwards; }
.pulse-glow { animation: pulseRing 1.8s ease-out infinite; }
.time-pill { display: inline-block; background: rgba(15,23,42,0.55); border: 1px solid rgba(52,211,153,0.45); border-radius: 14px; padding: 10px 22px; margin: 10px 0; font-size: 28px; font-weight: 900; color: #ffffff; letter-spacing: 0.5px; font-variant-numeric: tabular-nums; }

@keyframes spin { to { transform: rotate(360deg); } }
@keyframes strokeDraw { to { stroke-dashoffset: 0; } }
@keyframes popIn { from { opacity: 0; transform: scale(0.92) translateY(8px); } to { opacity: 1; transform: scale(1) translateY(0); } }
@keyframes pulseRing { 0% { box-shadow: 0 0 0 0 rgba(16,185,129,0.5); } 70% { box-shadow: 0 0 0 16px rgba(16,185,129,0); } 100% { box-shadow: 0 0 0 0 rgba(16,185,129,0); } }
</style>
</head>
<body>
<div class="punch-card">
    <div class="punch-badge">
        <svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor"><circle cx="12" cy="12" r="10"/></svg>
        <?= $isSetupMode ? 'Admin Phone Setup' : 'Staff Attendance' ?>
    </div>

    <h1 style="margin: 0; font-size: 19px; font-weight: 700; color: #f8fafc;"><?= e($businessName) ?></h1>
    <div class="punch-time" id="clockDisplay"><?= date('h:i:s A') ?></div>
    <div style="font-size: 12.5px; color: #94a3b8;"><?= date('l, d M Y') ?></div>

    <?php if ($isSetupMode): ?>
        <?php if ($setupError): ?>
            <div class="alert-box alert-err" style="margin-top:18px;">
                <strong>Setup Error:</strong><br><?= e($setupError) ?>
            </div>
        <?php else: ?>
            <div id="setupBox" style="margin-top:16px;">
                <div class="staff-chip">
                    <div style="font-size:11px; color:#38bdf8; font-weight:700; text-transform:uppercase;">Linking Phone For Staff</div>
                    <div style="font-size:19px; font-weight:800; color:#fff; margin-top:4px;"><?= e($setupStaff['name']) ?></div>
                    <div style="font-size:12.5px; color:#94a3b8;"><?= e($setupStaff['designation']) ?></div>
                </div>
                <div id="setupLoader">
                    <div class="spinner"></div>
                    <div style="font-size:13.5px; color:#cbd5e1; font-weight:600;">Registering this phone...</div>
                </div>
                <div id="setupErr" class="alert-box alert-err" style="display:none;"></div>
                <div id="setupOk" class="alert-box alert-ok" style="display:none;"></div>
            </div>
            <script>
            var csrfToken = <?= json_encode(csrf_token()) ?>;
            var setupToken = <?= json_encode($urlSetup) ?>;
            function getOrMakeDeviceToken() {
                var key = 'devangi_staff_hw_uuid';
                var tok = localStorage.getItem(key);
                if (!tok || tok.length < 24) {
                    var arr = new Uint8Array(24);
                    if (window.crypto && window.crypto.getRandomValues) {
                        window.crypto.getRandomValues(arr);
                        tok = Array.from(arr, function(b) { return ('0' + b.toString(16)).slice(-2); }).join('');
                    } else {
                        tok = 'ph_' + Math.random().toString(36).substring(2) + Date.now().toString(36);
                    }
                    localStorage.setItem(key, tok);
                }
                return tok;
            }
            (function bindNow() {
                var fd = new FormData();
                fd.append('csrf_token', csrfToken);
                fd.append('action', 'admin_bind_phone');
                fd.append('setup_token', setupToken);
                fd.append('device_token', getOrMakeDeviceToken());
                fetch('', { method: 'POST', body: fd })
                    .then(function(r) { return r.json(); })
                    .then(function(res) {
                        document.getElementById('setupLoader').style.display = 'none';
                        if (res.ok) {
                            if (res.device_token) localStorage.setItem('devangi_staff_hw_uuid', res.device_token);
                            var ok = document.getElementById('setupOk');
                            ok.style.display = 'block';
                            ok.innerHTML =
                                '<div class="check-anim-wrap"><svg class="check-svg" viewBox="0 0 52 52"><circle class="check-circle" cx="26" cy="26" r="24"/><path class="check-tick" d="M14 27l7 7 16-16"/></svg></div>' +
                                '<div style="font-size:19px; font-weight:800; color:#fff;">Phone Linked Successfully!</div>' +
                                '<div style="font-size:15px; font-weight:700; color:#38bdf8; margin:6px 0;">' + res.staff_name + '</div>' +
                                '<div style="font-size:13px; color:#a7f3d0; line-height:1.45;">This phone is now registered. From now on, just scan the Class Wall QR to mark attendance!</div>';
                        } else {
                            var er = document.getElementById('setupErr');
                            er.style.display = 'block';
                            er.textContent = res.error || 'Could not link phone.';
                        }
                    })
                    .catch(function() {
                        document.getElementById('setupLoader').style.display = 'none';
                        var er = document.getElementById('setupErr');
                        er.style.display = 'block';
                        er.textContent = 'Network error. Please try again.';
                    });
            })();
            </script>
        <?php endif; ?>

    <?php elseif ($qrError): ?>
        <div class="alert-box alert-err" style="margin-top: 18px;">
            <strong>Scan Required:</strong><br><?= e($qrError) ?>
        </div>

    <?php else: ?>
        <div id="punchAlert" class="alert-box alert-err" style="display:none;"></div>
        <div id="punchSuccess" class="alert-box alert-ok" style="display:none;"></div>

        <!-- Auto-Detect & Auto-Punch Box (for Admin-registered staff phones) -->
        <div id="autoPunchBox" style="display: <?= $recognizedStaff ? 'block' : 'none' ?>;">
            <div class="staff-chip">
                <div style="font-size: 10.5px; text-transform: uppercase; color: #38bdf8; font-weight: 700; letter-spacing: 0.6px;">Registered Staff Phone</div>
                <div id="dispStaffName" style="font-size: 18px; font-weight: 800; color: #fff; margin-top: 3px;">
                    <?= $recognizedStaff ? e($recognizedStaff['name']) : '' ?>
                </div>
                <div id="dispStaffDesig" style="font-size: 12.5px; color: #94a3b8;">
                    <?= $recognizedStaff ? e($recognizedStaff['designation']) : '' ?>
                </div>
            </div>

            <div id="autoLoader">
                <div class="spinner"></div>
                <div id="autoStatusText" style="font-size: 13.5px; color: #cbd5e1; font-weight: 600;">
                    Verifying Class Location &amp; Marking Attendance...
                </div>
            </div>

            <button type="button" id="retryPunchBtn" class="big-punch-btn" style="display:none; margin-top:12px;" onclick="runAutoPunch()">
                Retry Location &amp; Mark Attendance
            </button>
        </div>

        <!-- Custom Staff-Only Restricted Screen (when Student or unregistered phone scans) -->
        <div id="staffOnlyScreen" class="unauth-box" style="display:none;">
            <div class="unauth-icon">
                <svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
            </div>
            <div style="font-size: 20px; font-weight: 900; color: #fff; margin-bottom: 8px;">Staff Attendance Only</div>
            <div style="font-size: 14.5px; font-weight: 700; color: #fde68a; margin-bottom: 10px; line-height: 1.45;">
                Aa QR Code matra Staff mate j che.<br>Students mate nathi.
            </div>
            <div style="font-size: 12.5px; color: #cbd5e1; line-height: 1.5;">
                This QR code is strictly for registered Staff phones only. Your phone is not registered by Super Admin.
            </div>
        </div>
    <?php endif; ?>

    <div class="loc-pill">
        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>
        <span>Class Geo-Location &amp; Registered Phone Lock Active</span>
    </div>
</div>

<script>
setInterval(function() {
    var el = document.getElementById('clockDisplay');
    if (el) el.textContent = new Date().toLocaleTimeString('en-IN', { hour12: true });
}, 1000);
</script>

<?php if (!$isSetupMode && !$qrError): ?>
<script>
var csrfToken = <?= json_encode(csrf_token()) ?>;
var urlQr = <?= json_encode($urlQr) ?>;
var scanChallenge = <?= json_encode($scanChallenge) ?>;
var urlToken = <?= json_encode($urlToken) ?>;
var gpsRequired = <?= $gpsRequired ? 'true' : 'false' ?>;
var serverRecognized = <?= $recognizedStaff ? 'true' : 'false' ?>;

function getGpsPosition(onSuccess, onError) {
    if (!gpsRequired) {
        onSuccess(null, null, null);
        return;
    }
    if (!navigator.geolocation) {
        onError('GPS is not supported on this browser.');
        return;
    }
    navigator.geolocation.getCurrentPosition(
        function(pos) {
            onSuccess(pos.coords.latitude, pos.coords.longitude, pos.coords.accuracy);
        },
        function(err) {
            var msg = 'Location permission is required to prove you are at the class.';
            if (!window.isSecureContext) {
                msg += ' (Note: Mobile browsers require HTTPS for GPS.)';
            } else if (err && err.message) {
                msg += ' (' + err.message + ')';
            }
            onError(msg);
        },
        { enableHighAccuracy: true, timeout: 12000, maximumAge: 0 }
    );
}

function showSuccessCard(d) {
    document.getElementById('autoPunchBox').style.display = 'none';
    document.getElementById('staffOnlyScreen').style.display = 'none';
    document.getElementById('punchAlert').style.display = 'none';
    var suc = document.getElementById('punchSuccess');
    suc.style.display = 'block';

    if (d.device_token) {
        localStorage.setItem('devangi_staff_hw_uuid', d.device_token);
    }

    var title = 'Attendance Marked!';
    var timeHtml = '<div class="time-pill">IN: ' + d.time + '</div>';
    var subHtml = d.date + ' &bull; ' + d.status_note;

    if (d.action === 'already_punched_in') {
        title = 'Attendance Already Marked!';
    } else if (d.action === 'punch_out') {
        title = 'Punched OUT Successfully!';
        timeHtml = '<div class="time-pill" style="font-size:20px;">In: ' + d.in_time + ' &rarr; Out: ' + d.time + '</div>';
        subHtml = d.date + ' &bull; Total Worked: <strong>' + d.working_hours + ' hrs</strong>';
    }

    suc.innerHTML =
        '<div class="check-anim-wrap pulse-glow" style="border-radius:50%;">' +
            '<svg class="check-svg" viewBox="0 0 52 52">' +
                '<circle class="check-circle" cx="26" cy="26" r="24"/>' +
                '<path class="check-tick" d="M14 27l7 7 16-16"/>' +
            '</svg>' +
        '</div>' +
        '<div style="font-size:21px; font-weight:900; color:#fff;">' + title + '</div>' +
        '<div style="font-size:18px; font-weight:800; color:#38bdf8; margin:8px 0 4px;">' + d.staff_name + '</div>' +
        (d.designation ? '<div style="font-size:12.5px; color:#a7f3d0; margin-bottom:8px;">' + d.designation + '</div>' : '') +
        timeHtml +
        '<div style="font-size:13px; color:#d1fae5; margin-top:4px;">' + subHtml + '</div>';
}

function showStaffOnlyScreen() {
    document.getElementById('autoPunchBox').style.display = 'none';
    document.getElementById('punchAlert').style.display = 'none';
    document.getElementById('staffOnlyScreen').style.display = 'block';
}

function runAutoPunch() {
    var al = document.getElementById('punchAlert');
    var loader = document.getElementById('autoLoader');
    var retryBtn = document.getElementById('retryPunchBtn');
    al.style.display = 'none';
    loader.style.display = 'block';
    retryBtn.style.display = 'none';
    document.getElementById('autoStatusText').textContent = 'Verifying Class Location (GPS)...';

    getGpsPosition(
        function(lat, lng, accuracy) {
            document.getElementById('autoStatusText').textContent = 'Marking Attendance...';
            var fd = new FormData();
            fd.append('csrf_token', csrfToken);
            fd.append('action', 'punch');
            fd.append('qr', urlQr);
            fd.append('scan_challenge', scanChallenge);
            fd.append('token', urlToken);
            fd.append('device_token', localStorage.getItem('devangi_staff_hw_uuid') || '');
            if (lat !== null && lng !== null) {
                fd.append('lat', lat);
                fd.append('lng', lng);
                if (accuracy !== null) fd.append('accuracy', accuracy);
            }

            fetch('', { method: 'POST', body: fd })
                .then(function(r) { return r.json(); })
                .then(function(res) {
                    if (res.ok) {
                        showSuccessCard(res.data);
                    } else if (res.error === 'UNAUTHORIZED_DEVICE') {
                        showStaffOnlyScreen();
                    } else {
                        loader.style.display = 'none';
                        retryBtn.style.display = 'flex';
                        al.style.display = 'block';
                        al.textContent = res.error || 'Attendance could not be marked.';
                    }
                })
                .catch(function() {
                    loader.style.display = 'none';
                    retryBtn.style.display = 'flex';
                    al.style.display = 'block';
                    al.textContent = 'Network error. Please check your internet / Wi-Fi connection.';
                });
        },
        function(gpsErr) {
            loader.style.display = 'none';
            retryBtn.style.display = 'flex';
            al.style.display = 'block';
            al.textContent = gpsErr;
        }
    );
}

(function boot() {
    if (serverRecognized) {
        runAutoPunch();
        return;
    }
    var localTok = localStorage.getItem('devangi_staff_hw_uuid');
    if (localTok && localTok.length >= 16) {
        var fd = new FormData();
        fd.append('csrf_token', csrfToken);
        fd.append('action', 'identify_device');
        fd.append('device_token', localTok);
        fetch('', { method: 'POST', body: fd })
            .then(function(r) { return r.json(); })
            .then(function(res) {
                if (res.ok && res.recognized) {
                    document.getElementById('dispStaffName').textContent = res.staff_name;
                    document.getElementById('dispStaffDesig').textContent = res.designation || '';
                    document.getElementById('autoPunchBox').style.display = 'block';
                    runAutoPunch();
                } else {
                    showStaffOnlyScreen();
                }
            })
            .catch(function() { showStaffOnlyScreen(); });
    } else {
        showStaffOnlyScreen();
    }
})();
</script>
<?php endif; ?>
</body>
</html>
