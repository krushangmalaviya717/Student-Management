<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/PunchKioskService.php';

require_permission('staff.view');

$businessName = get_setting('business_name', 'Devangi Sewing Classes');
$kioskCfg = PunchKioskService::getSettings();
$physicalSecret = PunchKioskService::getPhysicalQrSecret();

$punchUrl = url('public/staff_punch.php');
$lanIp = @getHostByName(getHostName());
if ($lanIp && $lanIp !== '127.0.0.1') {
    $punchBaseUrl = preg_replace('#^(https?://)(localhost|127\.0\.0\.1)#i', '$1' . $lanIp, $punchUrl);
} else {
    $punchBaseUrl = $punchUrl;
}
$fullQrUrl = $punchBaseUrl . '?qr=' . urlencode($physicalSecret);
$gpsConfigured = ($kioskCfg['class_lat'] !== '' && $kioskCfg['class_lng'] !== '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Print Staff Attendance QR - <?= e($businessName) ?></title>
<style>
* { box-sizing: border-box; }
body {
    margin: 0;
    padding: 24px;
    background: #f1f5f9;
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
    color: #0f172a;
}
.toolbar {
    max-width: 680px;
    margin: 0 auto 20px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
}
.btn {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 10px 18px;
    border-radius: 10px;
    font-size: 14px;
    font-weight: 700;
    text-decoration: none;
    border: none;
    cursor: pointer;
    background: #4f46e5;
    color: #fff;
}
.btn-sec {
    background: #e2e8f0;
    color: #1e293b;
}
.warn-banner {
    max-width: 680px;
    margin: 0 auto 18px;
    background: #fef2f2;
    border: 1px solid #fecaca;
    color: #991b1b;
    padding: 12px 16px;
    border-radius: 12px;
    font-size: 13.5px;
    line-height: 1.45;
}
.poster {
    max-width: 680px;
    margin: 0 auto;
    background: #ffffff;
    border: 3px solid #0f172a;
    border-radius: 24px;
    padding: 36px 32px;
    text-align: center;
    box-shadow: 0 20px 45px rgba(15, 23, 42, 0.12);
}
.poster-tag {
    display: inline-block;
    background: #0f172a;
    color: #38bdf8;
    font-size: 12px;
    font-weight: 800;
    letter-spacing: 1.5px;
    text-transform: uppercase;
    padding: 6px 16px;
    border-radius: 999px;
    margin-bottom: 14px;
}
.poster h1 {
    margin: 0;
    font-size: 30px;
    font-weight: 900;
    color: #0f172a;
}
.poster-sub {
    margin: 8px 0 24px;
    font-size: 16px;
    color: #475569;
    font-weight: 600;
}
.qr-frame {
    display: inline-flex;
    padding: 20px;
    border: 3px dashed #94a3b8;
    border-radius: 20px;
    background: #ffffff;
    margin-bottom: 22px;
}
.steps-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 12px;
    text-align: left;
    margin-top: 10px;
}
.step-box {
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 14px;
    padding: 14px;
}
.step-num {
    display: inline-flex;
    width: 24px;
    height: 24px;
    align-items: center;
    justify-content: center;
    background: #4f46e5;
    color: #fff;
    border-radius: 50%;
    font-size: 12px;
    font-weight: 800;
    margin-bottom: 6px;
}
.step-title {
    font-size: 13.5px;
    font-weight: 800;
    color: #0f172a;
    margin-bottom: 4px;
}
.step-desc {
    font-size: 12px;
    color: #475569;
    line-height: 1.4;
}
.security-note {
    margin-top: 22px;
    padding: 12px 16px;
    background: #ecfdf5;
    border: 1px solid #a7f3d0;
    border-radius: 12px;
    color: #065f46;
    font-size: 13px;
    font-weight: 700;
}
@media print {
    body { background: #fff; padding: 0; }
    .toolbar, .warn-banner { display: none !important; }
    .poster { box-shadow: none; border-width: 2px; max-width: 100%; }
}
</style>
</head>
<body>

<div class="toolbar">
    <a href="<?= url('public/attendance_kiosk.php') ?>" class="btn btn-sec">&larr; Back to Kiosk</a>
    <button type="button" class="btn" onclick="window.print()">Print QR Poster</button>
</div>

<?php if (!$gpsConfigured): ?>
<div class="warn-banner">
    <strong>Important:</strong> Class GPS Location is not set yet! Before staff scan this QR, go to
    <a href="<?= url('public/attendance_kiosk.php') ?>" style="color:#991b1b; font-weight:800;">Attendance Kiosk &rarr; Settings</a>
    and click <strong>"Use Current Location"</strong> so staff can only mark attendance inside the class.
</div>
<?php endif; ?>

<div class="poster">
    <div class="poster-tag">Staff Attendance Point</div>
    <h1><?= e($businessName) ?></h1>
    <div class="poster-sub">Scan This QR Code With Your Phone Camera</div>

    <div class="qr-frame" id="physicalQrBox"></div>

    <div class="steps-grid">
        <div class="step-box">
            <div class="step-num">1</div>
            <div class="step-title">Scan QR at Class</div>
            <div class="step-desc">Open your phone camera or QR scanner and scan this code.</div>
        </div>
        <div class="step-box">
            <div class="step-num">2</div>
            <div class="step-title">1st Time Link</div>
            <div class="step-desc">Select your name &amp; enter your 4-digit PIN once to lock your phone.</div>
        </div>
        <div class="step-box">
            <div class="step-num">3</div>
            <div class="step-title">Auto Attendance</div>
            <div class="step-desc">Every day after, scanning automatically detects you &amp; marks attendance!</div>
        </div>
    </div>

    <div class="security-note">
        GPS Location &amp; Personal Phone Lock Active — Attendance works ONLY at the class &amp; ONLY from your own phone.
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js"></script>
<script>
new QRCode(document.getElementById('physicalQrBox'), {
    text: <?= json_encode($fullQrUrl) ?>,
    width: 270,
    height: 270,
    correctLevel: QRCode.CorrectLevel.H
});
</script>
</body>
</html>
