<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/PunchKioskService.php';
require_once __DIR__ . '/../includes/services/StaffService.php';

$kioskCfg = PunchKioskService::getSettings();
$urlToken = trim($_GET['token'] ?? '');
$businessName = get_setting('business_name', 'Devangi Sewing Classes');

// Check active staff list for first-time registration dropdown if needed
$pdo = db();
$allActiveStaff = $pdo->query("SELECT id, name, phone, punch_device_token FROM staff WHERE status = 'active' ORDER BY name ASC")->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    try {
        verify_csrf();
        $res = PunchKioskService::punch([
            'mode' => 'mobile_qr',
            'phone' => $_POST['phone'] ?? '',
            'pin' => $_POST['pin'] ?? '',
            'token' => $_POST['token'] ?? '',
            'device_token' => $_POST['device_token'] ?? '',
            'lat' => $_POST['lat'] ?? null,
            'lng' => $_POST['lng'] ?? null,
        ]);
        echo json_encode(['ok' => true, 'data' => $res]);
    } catch (Throwable $e) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
<title>Staff Punch - <?= e($businessName) ?></title>
<link rel="stylesheet" href="<?= url('public/assets/css/app.css') ?>">
<style>
body { background: #0f172a; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 16px; margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; color: #fff; }
.punch-card { background: #1e293b; border: 1px solid #334155; border-radius: 20px; padding: 26px 20px; width: 100%; max-width: 390px; text-align: center; box-shadow: 0 16px 40px rgba(0,0,0,0.4); }
.punch-badge { display: inline-flex; align-items: center; gap: 6px; padding: 4px 12px; border-radius: 999px; font-size: 11.5px; font-weight: 700; background: #065f46; color: #a7f3d0; margin-bottom: 12px; }
.punch-time { font-size: 34px; font-weight: 900; color: #38bdf8; margin: 8px 0; font-variant-numeric: tabular-nums; letter-spacing: -0.5px; }
.staff-chip { background: #0f172a; border: 1px solid #475569; border-radius: 14px; padding: 12px 14px; margin: 16px 0; text-align: left; }
.big-punch-btn { width: 100%; height: 60px; border-radius: 14px; font-size: 18px; font-weight: 800; border: none; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 10px; transition: transform 0.1s, opacity 0.2s; box-shadow: 0 8px 24px rgba(79,70,229,0.35); }
.btn-punch-in { background: linear-gradient(135deg, #10b981, #059669); color: #fff; }
.btn-punch-out { background: linear-gradient(135deg, #6366f1, #4f46e5); color: #fff; }
.big-punch-btn:active { transform: scale(0.98); }
.big-punch-btn:disabled { opacity: 0.6; cursor: not-allowed; }
.alert-box { padding: 12px; border-radius: 12px; margin-bottom: 14px; font-size: 13.5px; text-align: left; line-height: 1.4; }
.alert-err { background: #450a0a; border: 1px solid #7f1d1d; color: #fecaca; }
.alert-ok { background: #064e3b; border: 1px solid #065f46; color: #a7f3d0; }
.loc-pill { font-size: 11.5px; color: #94a3b8; display: inline-flex; align-items: center; gap: 4px; margin-top: 14px; }
</style>
</head>
<body>
<div class="punch-card">
    <div class="punch-badge">
        <svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor"><circle cx="12" cy="12" r="10"/></svg>
        Class Wi-Fi Connected
    </div>

    <h1 style="margin: 0; font-size: 20px; font-weight: 700; color: #f8fafc;"><?= e($businessName) ?></h1>
    <div class="punch-time" id="clockDisplay"><?= date('h:i:s A') ?></div>
    <div style="font-size: 13px; color: #94a3b8;"><?= date('l, d M Y') ?></div>

    <div id="punchAlert" class="alert-box alert-err" style="display:none;"></div>
    <div id="punchSuccess" class="alert-box alert-ok" style="display:none; text-align:center;"></div>

    <div id="punchMain">
        <!-- Staff Identity Box (Recognized automatically on this phone after 1st time) -->
        <div class="staff-chip" id="recognizedBox" style="display:none;">
            <div style="font-size: 11px; text-transform: uppercase; color: #94a3b8; font-weight: 700; letter-spacing: 0.5px;">Registered Staff Phone</div>
            <div style="display:flex; justify-content:space-between; align-items:center; margin-top:3px;">
                <div>
                    <div id="dispStaffName" style="font-size: 16px; font-weight: 800; color: #fff;"></div>
                    <div id="dispStaffPhone" style="font-size: 12.5px; color: #38bdf8; font-weight: 600;"></div>
                </div>
                <button type="button" onclick="switchStaffPhone()" style="background:none; border:none; color:#94a3b8; font-size:11px; text-decoration:underline; cursor:pointer; padding:4px;">Change</button>
            </div>
        </div>

        <!-- First time phone setup: select your name once -->
        <div id="firstTimeSetup" style="display:none; text-align:left; margin:16px 0;">
            <label style="display:block; font-size:12.5px; font-weight:700; color:#cbd5e1; margin-bottom:6px;">Select Your Name (1st Time Only)</label>
            <select id="sel_staff_phone" style="width:100%; height:46px; border-radius:12px; background:#0f172a; color:#fff; border:1px solid #475569; padding:0 12px; font-size:14px; font-weight:600;">
                <option value="">-- Select Your Name --</option>
                <?php foreach ($allActiveStaff as $st): ?>
                    <option value="<?= e($st['phone']) ?>" data-name="<?= e($st['name']) ?>" data-bound="<?= !empty($st['punch_device_token']) ? '1' : '0' ?>">
                        <?= e($st['name']) ?> (<?= substr($st['phone'], 0, 5) ?>...<?= substr($st['phone'], -2) ?>)
                    </option>
                <?php endforeach; ?>
            </select>
            <div style="font-size:11px; color:#94a3b8; margin-top:5px;">This phone will be locked to your account so only you can mark your attendance.</div>
        </div>

        <!-- 1-TAP BIG PUNCH BUTTON -->
        <button type="button" id="punchActionBtn" class="big-punch-btn btn-punch-in" onclick="doOneTapPunch()">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
            <span>Tap to Mark Attendance</span>
        </button>
    </div>

    <div class="loc-pill">
        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>
        <span>Class Geo-Location &amp; Phone Verified</span>
    </div>
</div>

<script>
var csrfToken = <?= json_encode(csrf_token()) ?>;
var urlToken = <?= json_encode($urlToken) ?>;
var gpsRequired = <?= $kioskCfg['gps_enabled'] ? 'true' : 'false' ?>;

function getDeviceToken() {
    var key = 'devangi_staff_hw_uuid';
    var tok = localStorage.getItem(key);
    if (!tok || tok.length < 24) {
        tok = 'phone_' + Math.random().toString(36).substring(2) + Date.now().toString(36) + Math.random().toString(36).substring(2);
        localStorage.setItem(key, tok);
    }
    return tok;
}

function updateClock() {
    document.getElementById('clockDisplay').textContent = new Date().toLocaleTimeString('en-IN', { hour12: true });
}
setInterval(updateClock, 1000);

// Initialize Staff Identity on this mobile
(function initPhoneIdentity() {
    var savedPhone = localStorage.getItem('devangi_my_phone');
    var savedName = localStorage.getItem('devangi_my_name');

    if (savedPhone) {
        document.getElementById('recognizedBox').style.display = 'block';
        document.getElementById('firstTimeSetup').style.display = 'none';
        document.getElementById('dispStaffName').textContent = savedName || 'Staff Member';
        document.getElementById('dispStaffPhone').textContent = savedPhone;
    } else {
        document.getElementById('recognizedBox').style.display = 'none';
        document.getElementById('firstTimeSetup').style.display = 'block';
    }
})();

function switchStaffPhone() {
    localStorage.removeItem('devangi_my_phone');
    localStorage.removeItem('devangi_my_name');
    document.getElementById('recognizedBox').style.display = 'none';
    document.getElementById('firstTimeSetup').style.display = 'block';
}

function doOneTapPunch() {
    var al = document.getElementById('punchAlert');
    var suc = document.getElementById('punchSuccess');
    var btn = document.getElementById('punchActionBtn');
    al.style.display = 'none';
    suc.style.display = 'none';

    var phone = localStorage.getItem('devangi_my_phone');
    if (!phone) {
        var sel = document.getElementById('sel_staff_phone');
        phone = sel.value;
        if (!phone) {
            al.style.display = 'block';
            al.textContent = 'Please select your name first.';
            return;
        }
        var opt = sel.options[sel.selectedIndex];
        var sName = opt ? opt.getAttribute('data-name') : 'Staff Member';
        localStorage.setItem('devangi_my_phone', phone);
        localStorage.setItem('devangi_my_name', sName);
    }

    btn.disabled = true;
    btn.innerHTML = '<span>Verifying Location &amp; Device...</span>';

    // Check GPS Geo-Fence if enabled
    if (gpsRequired && navigator.geolocation) {
        navigator.geolocation.getCurrentPosition(
            function(pos) {
                executePunch(phone, pos.coords.latitude, pos.coords.longitude);
            },
            function(err) {
                // If GPS permission denied on mobile
                btn.disabled = false;
                btn.innerHTML = '<span>Tap to Mark Attendance</span>';
                al.style.display = 'block';
                al.textContent = 'Location permission is required to ensure you are inside the class: ' + err.message;
            },
            { enableHighAccuracy: true, timeout: 8000 }
        );
    } else {
        executePunch(phone, null, null);
    }
}

function executePunch(phone, lat, lng) {
    var btn = document.getElementById('punchActionBtn');
    var al = document.getElementById('punchAlert');
    var suc = document.getElementById('punchSuccess');

    var fd = new FormData();
    fd.append('csrf_token', csrfToken);
    fd.append('phone', phone);
    fd.append('token', urlToken);
    fd.append('device_token', getDeviceToken());
    if (lat !== null && lng !== null) {
        fd.append('lat', lat);
        fd.append('lng', lng);
    }

    fetch('', { method: 'POST', body: fd })
        .then(function(r) { return r.json(); })
        .then(function(res) {
            btn.disabled = false;
            if (res.ok) {
                var d = res.data;
                document.getElementById('punchMain').style.display = 'none';
                suc.style.display = 'block';
                if (d.action === 'punch_in') {
                    suc.innerHTML =
                        '<div style="font-size:38px; margin-bottom:4px;">✓</div>' +
                        '<div style="font-size:19px; font-weight:800; color:#fff;">Punched IN Successfully!</div>' +
                        '<div style="font-size:15px; font-weight:700; color:#38bdf8; margin:6px 0;">' + d.staff_name + '</div>' +
                        '<div style="font-size:26px; font-weight:900; color:#fff; margin:6px 0;">' + d.time + '</div>' +
                        '<div style="font-size:12.5px; color:#a7f3d0;">' + d.status_note + '</div>';
                } else {
                    suc.innerHTML =
                        '<div style="font-size:38px; margin-bottom:4px;">👋</div>' +
                        '<div style="font-size:19px; font-weight:800; color:#fff;">Punched OUT Successfully!</div>' +
                        '<div style="font-size:15px; font-weight:700; color:#38bdf8; margin:6px 0;">' + d.staff_name + '</div>' +
                        '<div style="font-size:22px; font-weight:800; color:#fff; margin:6px 0;">In: ' + d.in_time + ' &rarr; Out: ' + d.time + '</div>' +
                        '<div style="font-size:13px; color:#a7f3d0;">Total Worked: <strong>' + d.working_hours + ' hrs</strong></div>';
                }
            } else {
                btn.innerHTML = '<span>Tap to Mark Attendance</span>';
                al.style.display = 'block';
                al.textContent = res.error || 'Attendance could not be marked.';
            }
        })
        .catch(function() {
            btn.disabled = false;
            btn.innerHTML = '<span>Tap to Mark Attendance</span>';
            al.style.display = 'block';
            al.textContent = 'Network error. Please make sure you are connected to the class Wi-Fi.';
        });
}
</script>
</body>
</html>
