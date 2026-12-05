<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/PunchKioskService.php';
require_once __DIR__ . '/../includes/services/AttendanceService.php';

require_permission('staff.view');

// AJAX endpoint for live rotating QR token & staff status
if (($_GET['ajax'] ?? '') === 'live_token') {
    header('Content-Type: application/json');
    $live = PunchKioskService::generateLiveToken();
    echo json_encode($live);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'kiosk_punch') {
        header('Content-Type: application/json');
        try {
            $res = PunchKioskService::punch([
                'mode' => 'kiosk_tap',
                'staff_id' => (int)($_POST['staff_id'] ?? 0),
                'pin' => $_POST['pin'] ?? '',
            ]);
            echo json_encode(['ok' => true, 'data' => $res]);
        } catch (Throwable $e) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'save_kiosk_settings') {
        require_permission('staff.manage');
        PunchKioskService::saveSettings($_POST);
        flash('success', 'Kiosk & Location settings saved.');
        redirect('public/attendance_kiosk.php');
    }

    if ($action === 'regenerate_physical_qr') {
        require_permission('staff.manage');
        PunchKioskService::regeneratePhysicalQrSecret((int)current_user()['id']);
        flash('success', 'Physical Wall QR code regenerated. Please print the new QR poster.');
        redirect('public/attendance_kiosk.php');
    }
}

$today = date('Y-m-d');
$dailySheet = AttendanceService::getDailySheet($today);
$live = PunchKioskService::generateLiveToken();
$kioskCfg = PunchKioskService::getSettings();
$gpsConfigured = ($kioskCfg['class_lat'] !== '' && $kioskCfg['class_lng'] !== '');
$businessName = get_setting('business_name', 'Devangi Sewing Classes');

// Build LAN-reachable base URL so phones on same Wi-Fi can scan QR even if PC opened localhost
$punchUrl = url('public/staff_punch.php');
$lanIp = @getHostByName(getHostName());
if ($lanIp && $lanIp !== '127.0.0.1') {
    // Replace localhost or 127.0.0.1 with PC's local Wi-Fi IP so phones can connect directly
    $punchBaseUrl = preg_replace('#^(https?://)(localhost|127\.0\.0\.1)#i', '$1' . $lanIp, $punchUrl);
} else {
    $punchBaseUrl = $punchUrl;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Attendance Kiosk - <?= e($businessName) ?></title>
<link rel="stylesheet" href="<?= url('public/assets/css/app.css') ?>">
<style>
body { background: #0f172a; color: #f8fafc; min-height: 100vh; margin: 0; font-family: inherit; }
.kiosk-shell { max-width: 1180px; margin: 0 auto; padding: 20px; }
.kiosk-topbar { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; margin-bottom: 20px; }
.kiosk-title h1 { margin: 0; font-size: 22px; color: #fff; }
.kiosk-title p { margin: 3px 0 0; font-size: 13px; color: #94a3b8; }
.kiosk-clock { font-size: 26px; font-weight: 800; color: #38bdf8; font-variant-numeric: tabular-nums; }
.kiosk-grid { display: grid; grid-template-columns: 380px 1fr; gap: 20px; align-items: start; }
@media (max-width: 900px) { .kiosk-grid { grid-template-columns: 1fr; } }
.kiosk-card { background: #1e293b; border: 1px solid #334155; border-radius: 16px; padding: 22px; }
.qr-box { background: #ffffff; padding: 16px; border-radius: 14px; display: inline-flex; align-items: center; justify-content: center; margin: 12px auto; min-width: 220px; min-height: 220px; }
.live-code-pill { display: inline-block; background: #0f172a; border: 1px solid #38bdf8; color: #38bdf8; font-size: 28px; font-weight: 800; letter-spacing: 6px; padding: 8px 20px; border-radius: 12px; margin-top: 8px; }
.staff-tap-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(210px, 1fr)); gap: 12px; }
.staff-tap-card { background: #0f172a; border: 1px solid #334155; border-radius: 12px; padding: 14px; cursor: pointer; transition: all 0.15s; text-align: left; color: #f8fafc; width: 100%; }
.staff-tap-card:hover { border-color: #6366f1; transform: translateY(-2px); }
.staff-tap-name { font-weight: 700; font-size: 15px; }
.staff-tap-meta { font-size: 12px; color: #94a3b8; margin-top: 3px; }
.tap-status { display: inline-block; margin-top: 8px; padding: 3px 9px; border-radius: 999px; font-size: 11px; font-weight: 700; }
.ts-pending { background: #334155; color: #cbd5e1; }
.ts-in { background: #065f46; color: #6ee7b7; }
.ts-done { background: #1e3a8a; color: #93c5fd; }
.kiosk-modal-bg { position: fixed; inset: 0; background: rgba(2,6,23,0.75); display: none; align-items: center; justify-content: center; z-index: 999; padding: 16px; }
.kiosk-modal-bg.active { display: flex; }
.kiosk-modal { background: #1e293b; border: 1px solid #475569; border-radius: 16px; padding: 22px; width: 100%; max-width: 380px; color: #fff; }
.pin-input { width: 100%; font-size: 24px; letter-spacing: 8px; text-align: center; padding: 10px; border-radius: 10px; border: 1px solid #475569; background: #0f172a; color: #fff; font-weight: 800; }
</style>
</head>
<body>
<div class="kiosk-shell">
    <div class="kiosk-topbar">
        <div class="kiosk-title">
            <h1><?= e($businessName) ?> — Attendance Kiosk</h1>
            <p>Scan QR from your phone OR tap your name below to Punch In / Out (<?= date('d M Y, l') ?>)</p>
        </div>
        <div style="display:flex; align-items:center; gap:12px;">
            <div class="kiosk-clock" id="liveClock"><?= date('h:i:s A') ?></div>
            <?php if (has_permission('staff.manage')): ?>
                <button type="button" class="btn btn-sm btn-secondary" onclick="document.getElementById('kioskSettingsModal').classList.add('active')">Settings</button>
            <?php endif; ?>
            <a href="<?= url('public/staff_attendance.php') ?>" class="btn btn-sm">Admin Sheet</a>
        </div>
    </div>

    <?php foreach (get_flashes() as $f): ?>
        <div class="flash flash-<?= e($f['type']) ?>" style="margin-bottom:14px;"><?= e($f['message']) ?></div>
    <?php endforeach; ?>

    <!-- Physical Wall QR Poster Banner -->
    <div class="kiosk-card" style="margin-bottom:20px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:14px; border-color: <?= $gpsConfigured ? '#059669' : '#b91c1c' ?>;">
        <div>
            <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                <span style="font-size:15px; font-weight:800; color:#fff;">Physical Wall QR (Print Once, Auto-Rotates Daily)</span>
                <span style="background:#1e3a8a; color:#bfdbfe; font-size:11px; font-weight:700; padding:3px 10px; border-radius:999px;">
                    Today's Dynamic Key: <?= strtoupper(substr(PunchKioskService::getDailyDynamicToken(), 0, 8)) ?>
                </span>
                <?php if ($gpsConfigured): ?>
                    <span style="background:#065f46; color:#a7f3d0; font-size:11px; font-weight:700; padding:3px 10px; border-radius:999px;">
                        GPS Geo-Fence Active (<?= (int)$kioskCfg['radius_meters'] ?>m)
                    </span>
                <?php else: ?>
                    <span style="background:#7f1d1d; color:#fecaca; font-size:11px; font-weight:700; padding:3px 10px; border-radius:999px;">
                        GPS Location Not Set Yet!
                    </span>
                <?php endif; ?>
            </div>
            <div style="font-size:12.5px; color:#94a3b8; margin-top:4px;">
                Staff scan this 1 printed QR with their own phone — auto-detects staff, checks class GPS location, and marks attendance immediately.
                <?php if (!$gpsConfigured && has_permission('staff.manage')): ?>
                    <button type="button" onclick="document.getElementById('kioskSettingsModal').classList.add('active')" style="background:none; border:none; color:#38bdf8; text-decoration:underline; cursor:pointer; padding:0; font-size:12.5px; font-weight:700;">Set Class GPS Location now</button>
                <?php endif; ?>
            </div>
        </div>
        <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
            <a href="<?= url('public/print_staff_qr.php') ?>" target="_blank" class="btn btn-sm" style="background:#10b981; color:#fff; border:none;">
                Print Physical QR Poster
            </a>
            <?php if (has_permission('staff.manage')): ?>
                <form method="post" style="margin:0;" onsubmit="return confirm('Regenerate Physical QR? The old printed QR poster will stop working.');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="regenerate_physical_qr">
                    <button type="submit" class="btn btn-sm btn-secondary">Regenerate QR</button>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <div class="kiosk-grid">
        <!-- Left: Dynamic QR Code -->
        <div class="kiosk-card" style="text-align:center;">
            <div style="font-size:13px; text-transform:uppercase; letter-spacing:1px; color:#38bdf8; font-weight:700;">
                Scan With Phone Camera
            </div>
            <div class="qr-box" id="qrBox"></div>
            <div style="font-size:12px; color:#94a3b8;">
                Refreshes automatically in <strong id="qrCountdown" style="color:#fff;"><?= (int)$live['expires_in'] ?></strong>s
            </div>

            <div style="margin-top:16px; padding-top:14px; border-top:1px solid #334155;">
                <div style="font-size:12px; color:#94a3b8;">Or enter Live Class Code on Punch Page:</div>
                <div class="live-code-pill" id="liveCodePill"><?= e($live['code']) ?></div>
                <div style="font-size:11px; color:#64748b; margin-top:8px; word-break:break-all;">
                    Phone URL: <?= e($punchBaseUrl) ?>
                </div>
            </div>
        </div>

        <!-- Right: Quick Tap on Class PC / Tablet -->
        <div class="kiosk-card">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px;">
                <div>
                    <h2 style="margin:0; font-size:17px; color:#fff;">Quick Tap Punch (Reception Screen)</h2>
                    <p style="margin:2px 0 0; font-size:12px; color:#94a3b8;">Tap your name and enter your 4-digit Attendance PIN (default: last 4 digits of mobile)</p>
                </div>
            </div>

            <div class="staff-tap-grid">
                <?php foreach ($dailySheet['staff'] as $st): ?>
                    <?php
                    $att = $st['attendance'];
                    $hasIn = !empty($att['check_in_time']) && $st['is_marked'];
                    $hasOut = !empty($att['check_out_time']) && $st['is_marked'];
                    $badgeCls = 'ts-pending';
                    $badgeTxt = 'Tap to Punch IN';
                    if ($hasIn && !$hasOut) {
                        $badgeCls = 'ts-in';
                        $badgeTxt = 'IN: ' . date('h:i A', strtotime($att['check_in_time'])) . ' • Tap for OUT';
                    } elseif ($hasIn && $hasOut) {
                        $badgeCls = 'ts-done';
                        $badgeTxt = 'Done: ' . date('h:i A', strtotime($att['check_in_time'])) . ' - ' . date('h:i A', strtotime($att['check_out_time']));
                    }
                    ?>
                    <button type="button" class="staff-tap-card" onclick='openTapModal(<?= (int)$st['id'] ?>, <?= json_encode($st['name']) ?>, <?= json_encode($badgeTxt) ?>)'>
                        <div class="staff-tap-name"><?= e($st['name']) ?></div>
                        <div class="staff-tap-meta">
                            <?= e($st['designation']) ?>
                            <?= ($st['duty_type'] ?? 'full_day') === 'half_day' ? ' · Half Day' : '' ?>
                        </div>
                        <span class="tap-status <?= $badgeCls ?>"><?= e($badgeTxt) ?></span>
                    </button>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>

<!-- Quick Tap PIN Modal -->
<div class="kiosk-modal-bg" id="tapModal">
    <div class="kiosk-modal">
        <h3 id="tapStaffName" style="margin:0 0 4px; font-size:18px;">Staff Punch</h3>
        <p id="tapStaffHint" style="margin:0 0 14px; font-size:12.5px; color:#94a3b8;"></p>
        <div id="tapAlert" style="display:none; padding:10px; border-radius:8px; margin-bottom:12px; font-size:13px;"></div>
        <form id="tapForm" onsubmit="submitTapPunch(event)">
            <input type="hidden" id="tap_staff_id" value="">
            <label style="display:block; font-size:12px; color:#cbd5e1; margin-bottom:6px;">Enter Attendance PIN</label>
            <input type="password" id="tap_pin" class="pin-input" maxlength="6" inputmode="numeric" required placeholder="••••">
            <div style="display:flex; gap:10px; margin-top:16px;">
                <button type="button" class="btn btn-secondary" style="flex:1;" onclick="closeTapModal()">Cancel</button>
                <button type="submit" class="btn" id="tapSubmitBtn" style="flex:1;">Confirm Punch</button>
            </div>
        </form>
    </div>
</div>

<?php if (has_permission('staff.manage')): ?>
<!-- Kiosk Settings Modal -->
<div class="kiosk-modal-bg" id="kioskSettingsModal">
    <div class="kiosk-modal" style="max-width:440px;">
        <h3 style="margin:0 0 12px; font-size:17px;">Kiosk &amp; Location Settings</h3>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_kiosk_settings">
            <div style="margin-bottom:12px;">
                <label style="display:flex; align-items:center; gap:8px; cursor:pointer; font-size:13.5px;">
                    <input type="checkbox" name="require_kiosk_token" value="1" <?= $kioskCfg['require_kiosk_token'] ? 'checked' : '' ?>>
                    <span>Require Live 60s QR / Class Code for Mobile Punch</span>
                </label>
            </div>
            <div style="margin-bottom:12px; padding-top:10px; border-top:1px solid #334155;">
                <label style="display:flex; align-items:center; gap:8px; cursor:pointer; font-size:13.5px;">
                    <input type="checkbox" name="allow_punch_out" value="1" <?= $kioskCfg['allow_punch_out'] ? 'checked' : '' ?>>
                    <span>Enable Punch-Out on 2nd QR Scan (off = Punch-In only)</span>
                </label>
            </div>
            <div style="margin-bottom:12px; padding-top:10px; border-top:1px solid #334155;">
                <label style="display:flex; align-items:center; gap:8px; cursor:pointer; font-size:13.5px;">
                    <input type="checkbox" name="gps_enabled" value="1" <?= $kioskCfg['gps_enabled'] ? 'checked' : '' ?>>
                    <span>Require Class GPS Geo-Fence (requires HTTPS on mobile)</span>
                </label>
            </div>
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px; margin-bottom:10px;">
                <div>
                    <label style="font-size:12px; color:#94a3b8;">Class Latitude</label>
                    <input type="text" name="class_lat" id="cfg_lat" value="<?= e($kioskCfg['class_lat']) ?>" style="width:100%; padding:8px; border-radius:8px; border:1px solid #475569; background:#0f172a; color:#fff;">
                </div>
                <div>
                    <label style="font-size:12px; color:#94a3b8;">Class Longitude</label>
                    <input type="text" name="class_lng" id="cfg_lng" value="<?= e($kioskCfg['class_lng']) ?>" style="width:100%; padding:8px; border-radius:8px; border:1px solid #475569; background:#0f172a; color:#fff;">
                </div>
            </div>
            <div style="display:flex; gap:10px; align-items:end; margin-bottom:14px;">
                <div style="flex:1;">
                    <label style="font-size:12px; color:#94a3b8;">Allowed Radius (meters)</label>
                    <input type="number" name="radius_meters" value="<?= (int)$kioskCfg['radius_meters'] ?>" min="20" max="2000" style="width:100%; padding:8px; border-radius:8px; border:1px solid #475569; background:#0f172a; color:#fff;">
                </div>
                <button type="button" class="btn btn-sm btn-secondary" onclick="fillCurrentGps()">Use Current Location</button>
            </div>
            <div style="display:flex; gap:10px;">
                <button type="button" class="btn btn-secondary" style="flex:1;" onclick="document.getElementById('kioskSettingsModal').classList.remove('active')">Close</button>
                <button type="submit" class="btn" style="flex:1;">Save Settings</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js"></script>
<script>
var punchBaseUrl = <?= json_encode($punchBaseUrl) ?>;
var currentToken = <?= json_encode($live['token']) ?>;
var countdown = <?= (int)$live['expires_in'] ?>;
var csrfToken = <?= json_encode(csrf_token()) ?>;

function renderQr(token) {
    var box = document.getElementById('qrBox');
    box.innerHTML = '';
    var fullUrl = punchBaseUrl + '?token=' + encodeURIComponent(token);
    if (typeof QRCode !== 'undefined') {
        new QRCode(box, { text: fullUrl, width: 196, height: 196, correctLevel: QRCode.CorrectLevel.M });
    } else {
        box.innerHTML = '<div style="color:#0f172a;font-size:13px;padding:10px;">QR library offline.<br>Use Live Code below.</div>';
    }
}
renderQr(currentToken);

var isRefreshingToken = false;
var wasTabHidden = false;

function refreshLiveToken() {
    if (isRefreshingToken || document.hidden) return;
    isRefreshingToken = true;
    fetch('?ajax=live_token')
        .then(function(r) { return r.json(); })
        .then(function(d) {
            currentToken = d.token;
            countdown = d.expires_in;
            document.getElementById('liveCodePill').textContent = d.code;
            document.getElementById('qrCountdown').textContent = Math.max(0, countdown);
            renderQr(currentToken);
        })
        .catch(function() { countdown = 15; })
        .finally(function() { isRefreshingToken = false; });
}

document.addEventListener('visibilitychange', function() {
    if (document.hidden) {
        wasTabHidden = true;
    } else if (wasTabHidden) {
        wasTabHidden = false;
        refreshLiveToken();
    }
});

setInterval(function() {
    if (document.hidden) return; // Pause all API calls & timers in background
    var now = new Date();
    document.getElementById('liveClock').textContent = now.toLocaleTimeString('en-IN', { hour12: true });
    countdown--;
    if (countdown <= 0) {
        refreshLiveToken();
    }
    document.getElementById('qrCountdown').textContent = Math.max(0, countdown);
}, 1000);

function openTapModal(id, name, hint) {
    document.getElementById('tap_staff_id').value = id;
    document.getElementById('tapStaffName').textContent = name;
    document.getElementById('tapStaffHint').textContent = hint;
    document.getElementById('tap_pin').value = '';
    var al = document.getElementById('tapAlert');
    al.style.display = 'none';
    document.getElementById('tapModal').classList.add('active');
    setTimeout(function() { document.getElementById('tap_pin').focus(); }, 100);
}
function closeTapModal() {
    document.getElementById('tapModal').classList.remove('active');
}
function submitTapPunch(e) {
    e.preventDefault();
    var btn = document.getElementById('tapSubmitBtn');
    var al = document.getElementById('tapAlert');
    btn.disabled = true;
    var fd = new FormData();
    fd.append('csrf_token', csrfToken);
    fd.append('action', 'kiosk_punch');
    fd.append('staff_id', document.getElementById('tap_staff_id').value);
    fd.append('pin', document.getElementById('tap_pin').value);

    fetch('', { method: 'POST', body: fd })
        .then(function(r) { return r.json(); })
        .then(function(res) {
            btn.disabled = false;
            al.style.display = 'block';
            if (res.ok) {
                al.style.background = '#065f46';
                al.style.color = '#d1fae5';
                var d = res.data;
                al.textContent = (d.action === 'punch_in'
                    ? 'Punched IN at ' + d.time + ' (' + d.status_note + ')'
                    : 'Punched OUT at ' + d.time + ' (Worked: ' + d.working_hours + ' hrs)');
                setTimeout(function() { window.location.reload(); }, 1400);
            } else {
                al.style.background = '#7f1d1d';
                al.style.color = '#fecaca';
                al.textContent = res.error || 'Punch failed.';
            }
        })
        .catch(function() {
            btn.disabled = false;
            al.style.display = 'block';
            al.style.background = '#7f1d1d';
            al.textContent = 'Network error.';
        });
}
function fillCurrentGps() {
    if (!navigator.geolocation) { alert('Geolocation not supported.'); return; }
    navigator.geolocation.getCurrentPosition(function(pos) {
        document.getElementById('cfg_lat').value = pos.coords.latitude.toFixed(6);
        document.getElementById('cfg_lng').value = pos.coords.longitude.toFixed(6);
    }, function(err) {
        alert('Could not get GPS: ' + err.message);
    }, { enableHighAccuracy: true });
}
</script>
</body>
</html>
