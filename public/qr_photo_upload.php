<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/functions.php';

$token = trim((string)($_GET['token'] ?? ''));
$isValid = false;
$statusMsg = 'Invalid QR code link.';

if (preg_match('/^[a-f0-9]{32}$/', $token)) {
    try {
        $stmt = db()->prepare("
            SELECT status, (expires_at < NOW()) AS is_expired
            FROM qr_photo_sessions
            WHERE token = ?
            LIMIT 1
        ");
        $stmt->execute([$token]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $statusMsg = 'QR session not found or expired. Please scan a fresh QR code from the laptop.';
        } elseif (!empty($row['is_expired'])) {
            $statusMsg = 'This QR code has expired (10 min limit). Please generate a new QR code on the laptop.';
        } elseif ($row['status'] === 'consumed') {
            $statusMsg = 'Photo has already been sent using this QR code.';
        } else {
            $isValid = true;
        }
    } catch (Throwable $e) {
        $statusMsg = 'Unable to verify QR session.';
    }
}

$businessName = get_setting('business_name', 'Devangi Sewing Classes');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
<title>Upload Photo - <?= e($businessName) ?></title>
<style>
* { box-sizing: border-box; -webkit-tap-highlight-color: transparent; }
body {
    margin: 0;
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Inter, sans-serif;
    background: linear-gradient(160deg, #eff6ff 0%, #f8fafc 55%, #f1f5f9 100%);
    color: #0f172a;
    min-height: 100vh;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 18px;
}
.card {
    background: #ffffff;
    border-radius: 20px;
    box-shadow: 0 14px 36px rgba(15, 23, 42, 0.09);
    border: 1px solid #e2e8f0;
    padding: 26px 20px 22px;
    width: 100%;
    max-width: 400px;
    text-align: center;
}
.brand-badge {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    background: #eff6ff;
    color: #1d4ed8;
    border: 1px solid #dbeafe;
    padding: 5px 12px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 600;
    margin-bottom: 12px;
}
.title { font-size: 20px; font-weight: 700; margin: 0 0 4px; color: #0f172a; letter-spacing: -0.01em; }
.sub { font-size: 13.5px; color: #64748b; margin: 0 0 22px; line-height: 1.45; }
.btn-stack { display: flex; flex-direction: column; gap: 12px; }
.btn {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 9px;
    width: 100%;
    padding: 14px 18px;
    border-radius: 12px;
    border: none;
    font-size: 15px;
    font-weight: 600;
    cursor: pointer;
    text-decoration: none;
    transition: transform 0.08s ease, opacity 0.15s ease;
}
.btn:active { transform: scale(0.98); }
.btn-primary {
    background: linear-gradient(135deg, #2563eb 0%, #1d4ed8 100%);
    color: #ffffff;
    box-shadow: 0 6px 14px rgba(37, 99, 235, 0.24);
}
.btn-secondary {
    background: #f8fafc;
    color: #1e293b;
    border: 1px solid #cbd5e1;
}
.btn-success {
    background: linear-gradient(135deg, #16a34a 0%, #15803d 100%);
    color: #ffffff;
    box-shadow: 0 6px 14px rgba(22, 163, 74, 0.24);
}
.btn:disabled { opacity: 0.6; cursor: not-allowed; }
.preview-wrap {
    display: none;
    margin: 4px 0 18px;
    border: 1px solid #e2e8f0;
    border-radius: 14px;
    padding: 10px;
    background: #f8fafc;
}
.preview-wrap img {
    max-width: 100%;
    max-height: 290px;
    border-radius: 10px;
    display: block;
    margin: 0 auto;
    object-fit: contain;
}
.alert {
    padding: 13px 14px;
    border-radius: 12px;
    font-size: 13.5px;
    line-height: 1.5;
    margin-top: 14px;
}
.alert-err { background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; }
.alert-ok { background: #f0fdf4; color: #166534; border: 1px solid #bbf7d0; font-weight: 600; }
</style>
</head>
<body>
<div class="card">
    <div class="brand-badge"><?= e($businessName) ?></div>
    <h1 class="title">Student Photo Upload</h1>
    <p class="sub">Capture or select student photo to send directly to the registration form.</p>

    <?php if (!$isValid): ?>
        <div class="alert alert-err"><?= e($statusMsg) ?></div>
    <?php else: ?>
        <div id="pickerSection" class="btn-stack">
            <label class="btn btn-primary" for="cameraInput">
                <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></svg>
                <span>Take Photo</span>
            </label>
            <input type="file" id="cameraInput" accept="image/*" capture="environment" style="display:none;">

            <label class="btn btn-secondary" for="galleryInput">
                <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
                <span>Choose from Gallery</span>
            </label>
            <input type="file" id="galleryInput" accept="image/*" style="display:none;">
        </div>

        <div id="previewWrap" class="preview-wrap">
            <img id="previewImg" src="" alt="Selected Photo">
        </div>

        <div id="sendSection" style="display:none; flex-direction:column; gap:10px;">
            <button type="button" id="sendBtn" class="btn btn-success" onclick="sendToLaptop()">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
                <span>Send Photo</span>
            </button>
            <button type="button" class="btn btn-secondary" onclick="resetPicker()">
                <span>Change Photo</span>
            </button>
        </div>

        <div id="statusBox"></div>
    <?php endif; ?>
</div>

<?php if ($isValid): ?>
<script>
const qrToken = <?= json_encode($token) ?>;
const uploadEndpoint = <?= json_encode(url('api/qr_photo.php?action=upload')) ?>;
let compressedDataUrl = '';

function handleFile(file) {
    if (!file) return;
    document.getElementById('statusBox').innerHTML = '';
    const reader = new FileReader();
    reader.onload = function(ev) {
        const img = new Image();
        img.onload = function() {
            const maxDim = 1000;
            let w = img.width;
            let h = img.height;
            if (w > maxDim || h > maxDim) {
                if (w >= h) {
                    h = Math.round(h * (maxDim / w));
                    w = maxDim;
                } else {
                    w = Math.round(w * (maxDim / h));
                    h = maxDim;
                }
            }
            const canvas = document.createElement('canvas');
            canvas.width = w;
            canvas.height = h;
            const ctx = canvas.getContext('2d');
            ctx.drawImage(img, 0, 0, w, h);
            compressedDataUrl = canvas.toDataURL('image/jpeg', 0.85);

            document.getElementById('previewImg').src = compressedDataUrl;
            document.getElementById('previewWrap').style.display = 'block';
            document.getElementById('pickerSection').style.display = 'none';
            document.getElementById('sendSection').style.display = 'flex';
        };
        img.src = ev.target.result;
    };
    reader.readAsDataURL(file);
}

document.getElementById('cameraInput').addEventListener('change', function(e) {
    handleFile(e.target.files[0]);
});
document.getElementById('galleryInput').addEventListener('change', function(e) {
    handleFile(e.target.files[0]);
});

function resetPicker() {
    compressedDataUrl = '';
    document.getElementById('cameraInput').value = '';
    document.getElementById('galleryInput').value = '';
    document.getElementById('previewWrap').style.display = 'none';
    document.getElementById('sendSection').style.display = 'none';
    document.getElementById('pickerSection').style.display = 'flex';
    document.getElementById('statusBox').innerHTML = '';
}

async function sendToLaptop() {
    if (!compressedDataUrl) return;
    const btn = document.getElementById('sendBtn');
    const statusBox = document.getElementById('statusBox');
    btn.disabled = true;
    btn.querySelector('span').textContent = 'Sending...';
    statusBox.innerHTML = '';

    try {
        const body = new URLSearchParams();
        body.append('token', qrToken);
        body.append('image_data', compressedDataUrl);

        const res = await fetch(uploadEndpoint, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString()
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            throw new Error(data.message || 'Upload failed.');
        }

        document.getElementById('sendSection').style.display = 'none';
        statusBox.innerHTML = '<div class="alert alert-ok">Photo sent! It will appear on the laptop automatically.</div>';
    } catch (err) {
        btn.disabled = false;
        btn.querySelector('span').textContent = 'Send Photo';
        statusBox.innerHTML = '<div class="alert alert-err">' + err.message + '</div>';
    }
}
</script>
<?php endif; ?>
</body>
</html>
