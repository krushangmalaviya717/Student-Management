<?php
$pageTitle = 'લોગિન - Devangi Student';
$activePage = 'login';
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/student_auth.php';

if (is_student_logged_in()) {
    redirect('public/student/dashboard.php');
    exit;
}

$error = null;
$success = null;
$otpState = $_SESSION['student_login_otp_state'] ?? null;
$isOtpActive = $otpState && (($otpState['sent_at'] ?? 0) > time() - 300);

$step = $_POST['step'] ?? ($isOtpActive ? 'verify_otp' : 'enter_mobile');
$identifier = trim($_POST['identifier'] ?? ($otpState['identifier'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if (!Session::verifyCsrf()) {
        $error = 'સેશન સમાપ્ત થયું છે. કૃપા કરીને પેજ રિફ્રેશ કરીને ફરી પ્રયાસ કરો.';
    } elseif ($action === 'send_otp' || $action === 'resend_otp') {
        $res = send_student_login_otp($identifier);
        if ($res['success']) {
            $step = 'verify_otp';
            $otpState = $_SESSION['student_login_otp_state'] ?? null;
            $success = "તમારા WhatsApp નંબર (" . htmlspecialchars($res['masked_mobile']) . ") પર ૬ આંકડાનો OTP મોકલેલ છે. (5 મિનિટ માટે માન્ય)";
        } else {
            $error = $res['error'];
            $step = ($action === 'resend_otp' && $isOtpActive) ? 'verify_otp' : 'enter_mobile';
        }
    } elseif ($action === 'verify_otp') {
        $otpCode = trim($_POST['otp_code'] ?? '');
        $error = verify_student_login_otp($identifier, $otpCode);
        if (!$error) {
            redirect('public/student/dashboard.php');
            exit;
        }
        $step = 'verify_otp';
    } elseif ($action === 'change_mobile') {
        unset($_SESSION['student_login_otp_state']);
        $otpState = null;
        $step = 'enter_mobile';
    }
}

$resendWait = $otpState ? max(0, 60 - (time() - (int)($otpState['sent_at'] ?? 0))) : 0;
$expiryRemaining = $otpState ? max(0, ((int)($otpState['expires_at'] ?? ((int)($otpState['sent_at'] ?? 0) + 300))) - time()) : 0;

require_once __DIR__ . '/includes/header.php';
?>

<div class="login-screen">
    
    <div class="login-header">
        <div class="login-logo">
            <img src="/public/student/assets/logo.png" alt="Devangi Student">
        </div>
        <h1 class="login-title">Devangi Student</h1>
        <p class="login-subtitle">Devangi Sewing Classes • સ્ટુડન્ટ પોર્ટલ</p>
    </div>

    <!-- PWA Install Banner (Prominent on mobile browser) -->
    <div id="pwaInstallCard" class="pwa-install-card">
        <div class="d-flex align-items-center gap-3">
            <div style="background: #ffffff; width: 48px; height: 48px; border-radius: 14px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; padding: 3px; box-shadow: 0 4px 10px rgba(0,0,0,0.15);">
                <img src="/public/student/assets/logo.png" alt="Devangi Student" style="width: 100%; height: 100%; object-fit: contain; border-radius: 10px;">
            </div>
            <div>
                <div class="fw-bold" style="font-size: 1.05rem;">Devangi Student App</div>
                <div class="opacity-75" style="font-size: 0.82rem;">ફોનમાં એપની જેમ વાપરવા માટે હોમ સ્ક્રીન પર ઇન્સ્ટોલ કરો</div>
            </div>
        </div>
        <button type="button" class="pwa-install-big-btn pwa-install-trigger" onclick="triggerPwaInstall();">
            <i class="bi bi-download fs-5"></i>
            <span>મોબાઈલ એપ ઇન્સ્ટોલ કરો (Install App)</span>
        </button>
    </div>

    <div class="login-card">
        
        <div class="d-flex align-items-center justify-content-center gap-2 mb-3 pb-2 border-bottom" style="border-color: #f1f5f9 !important;">
            <span class="badge rounded-pill px-3 py-2 fw-bold" style="background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; font-size: 0.84rem;">
                <i class="bi bi-whatsapp me-1"></i> WhatsApp OTP Login
            </span>
        </div>

        <?php if ($error): ?>
            <div class="alert alert-danger py-2 small rounded-3 mb-3" style="background: #FEF2F2; color: #991B1B; border: 1px solid #F87171;">
                <i class="bi bi-exclamation-circle-fill me-1"></i> <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="alert alert-success py-2 small rounded-3 mb-3" style="background: #ECFDF5; color: #065F46; border: 1px solid #A7F3D0;">
                <i class="bi bi-check-circle-fill me-1"></i> <?= htmlspecialchars($success) ?>
            </div>
        <?php endif; ?>

        <!-- ================= WHATSAPP OTP LOGIN ================= -->
        <div id="otpSection">
            
            <?php if ($step === 'enter_mobile'): ?>
                <!-- Step 1: Enter Mobile Number -->
                <form method="POST" action="" id="sendOtpForm" onsubmit="dsLockSubmitBtn(this, 'OTP મોકલાઈ રહ્યો છે...');">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(Session::csrfToken()) ?>">
                    <input type="hidden" name="action" value="send_otp">
                    <input type="hidden" name="login_mode" value="otp">

                    <div class="form-group mb-3">
                        <label class="form-label">મોબાઈલ નંબર (Mobile Number) *</label>
                        <div class="position-relative">
                            <span class="position-absolute fw-bold text-muted" style="top: 15px; left: 16px; font-size: 0.95rem;">+91</span>
                            <input type="tel" name="identifier" class="form-control-app" style="padding-left: 55px; font-size: 1.05rem; letter-spacing: 0.5px;" placeholder="10 આંકડાનો મોબાઈલ નંબર" required autofocus value="<?= htmlspecialchars($identifier) ?>" maxlength="10" pattern="\d{10}" inputmode="numeric" oninput="this.value=this.value.replace(/\D/g,'').slice(0,10)">
                        </div>
                        <small class="text-muted mt-1 d-block" style="font-size: 0.76rem;">
                            <i class="bi bi-info-circle me-1"></i> તમારા રજીસ્ટર્ડ નંબરના WhatsApp પર ૬ આંકડાનો OTP મોકલવામાં આવશે.
                        </small>
                    </div>

                    <button type="submit" class="btn-app" style="background: linear-gradient(135deg, #059669 0%, #10b981 100%); box-shadow: 0 6px 16px -4px rgba(5,150,105,0.4);">
                        <i class="bi bi-whatsapp fs-5 me-1"></i> વોટ્સએપ પર OTP મેળવો (Send OTP)
                    </button>
                </form>

            <?php else: ?>
                <!-- Step 2: Verify WhatsApp OTP -->
                <form method="POST" action="" id="verifyOtpForm" onsubmit="dsLockSubmitBtn(this, 'ચકાસણી થઈ રહી છે...');">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(Session::csrfToken()) ?>">
                    <input type="hidden" name="action" value="verify_otp">
                    <input type="hidden" name="login_mode" value="otp">
                    <input type="hidden" name="identifier" value="<?= htmlspecialchars($identifier) ?>">

                    <div class="p-3 rounded-3 mb-3" style="background: #F0FDF4; border: 1.5px solid #BBF7D0;">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <div class="small text-muted" style="font-size: 0.74rem;">OTP મોકલેલ નંબર:</div>
                                <div class="fw-bold text-success font-monospace" style="font-size: 0.98rem;">
                                    +91 <?= htmlspecialchars(!empty($otpState['mobile']) ? WhatsAppService::maskPhone($otpState['mobile']) : $identifier) ?>
                                </div>
                            </div>
                            <button type="submit" name="action" value="change_mobile" formnovalidate class="btn btn-sm btn-link text-decoration-none text-primary fw-semibold p-0" style="font-size: 0.8rem;">
                                <i class="bi bi-pencil-square me-1"></i> નંબર બદલો
                            </button>
                        </div>
                        <div class="mt-2 pt-2 border-top d-flex justify-content-between align-items-center" style="border-color: #BBF7D0 !important; font-size: 0.75rem;">
                            <span class="text-muted"><i class="bi bi-shield-lock me-1"></i> OTP માન્યતા (5 મિનિટ):</span>
                            <span id="otpExpiryBadge" class="fw-bold text-success font-monospace">--:--</span>
                        </div>
                    </div>

                    <div class="form-group mb-3">
                        <label class="form-label text-center d-block fw-bold" style="font-size: 0.92rem;">WhatsApp પર આવેલ ૬ આંકડાનો OTP દાખલ કરો</label>
                        <input type="text" name="otp_code" id="otpCodeInput" class="form-control-app text-center fw-bold" style="font-size: 1.4rem; letter-spacing: 6px; height: 52px;" placeholder="• • • • • •" required autofocus maxlength="6" pattern="\d{6}" inputmode="numeric" autocomplete="one-time-code" oninput="dsHandleOtpInput(this)" value="">
                        <div class="d-flex justify-content-between align-items-center mt-2 px-1">
                            <span id="otpTimerText" class="text-muted small" style="font-size: 0.78rem; <?= $resendWait <= 0 ? 'display:none;' : '' ?>">
                                <i class="bi bi-clock me-1"></i> <span id="countdownVal"><?= (int)$resendWait ?></span> સેકન્ડમાં ફરી મોકલી શકાશે
                            </span>
                            <button type="submit" name="action" value="resend_otp" id="resendOtpBtn" formnovalidate class="btn btn-sm btn-link text-decoration-none p-0 fw-bold" style="font-size: 0.8rem; <?= $resendWait > 0 ? 'display: none;' : 'display: inline-block;' ?>">
                                <i class="bi bi-arrow-clockwise me-1"></i> ફરી OTP મોકલો (Resend OTP)
                            </button>
                        </div>
                    </div>

                    <button type="submit" id="verifyOtpBtn" class="btn-app mb-2">
                        ચકાસો અને લોગિન કરો <i class="bi bi-arrow-right ms-1"></i>
                    </button>
                </form>

                <script>
                (function() {
                    var sec = <?= (int)$resendWait ?>;
                    var timerEl = document.getElementById('countdownVal');
                    var timerText = document.getElementById('otpTimerText');
                    var resendBtn = document.getElementById('resendOtpBtn');
                    if (sec > 0) {
                        var interval = setInterval(function() {
                            sec--;
                            if (timerEl) timerEl.textContent = Math.max(0, sec);
                            if (sec <= 0) {
                                clearInterval(interval);
                                if (timerText) timerText.style.display = 'none';
                                if (resendBtn) resendBtn.style.display = 'inline-block';
                            }
                        }, 1000);
                    }

                    var expSec = <?= (int)$expiryRemaining ?>;
                    var expEl = document.getElementById('otpExpiryBadge');
                    function renderExp() {
                        if (!expEl) return;
                        if (expSec <= 0) {
                            expEl.textContent = 'Expired';
                            expEl.classList.remove('text-success');
                            expEl.classList.add('text-danger');
                            return;
                        }
                        var m = Math.floor(expSec / 60);
                        var s = expSec % 60;
                        expEl.textContent = String(m).padStart(2, '0') + ':' + String(s).padStart(2, '0');
                    }
                    renderExp();
                    if (expSec > 0) {
                        var expTimer = setInterval(function() {
                            expSec--;
                            renderExp();
                            if (expSec <= 0) clearInterval(expTimer);
                        }, 1000);
                    }
                })();
                </script>
            <?php endif; ?>

        </div>

    </div>

    <!-- New Student / Unregistered Visitor Section -->
    <div class="visitor-card">
        <div class="text-center mb-3">
            <div class="fw-bold text-dark" style="font-size: 1rem;">નવા વિદ્યાર્થી છો? (Not Registered Yet?)</div>
            <div class="text-muted" style="font-size: 0.8rem;">રજીસ્ટ્રેશન વગર પણ તમે એડમિશન ફોર્મ ભરી શકો છો અને ક્લાસની બધી માહિતી જોઈ શકો છો</div>
        </div>
        <div class="d-grid gap-2">
            <a href="/public/student/apply.php" class="visitor-btn-primary">
                <i class="bi bi-pencil-square fs-5"></i>
                <span>નવું એડમિશન ફોર્મ ભરો (New Form)</span>
            </a>
            <a href="/public/student/info.php" class="visitor-btn-outline">
                <i class="bi bi-info-circle fs-5"></i>
                <span>ક્લાસની ફી, બેચ સમય અને નિયમો જુઓ</span>
            </a>
        </div>
    </div>

    <div class="text-center mt-4 text-muted" style="font-size: 0.8rem;">
        &copy; <?= date('Y') ?> Devangi Sewing Classes. All rights reserved.
    </div>

</div>

<script>
function dsLockSubmitBtn(form, loadingText) {
    if (!form || form.dataset.dsSubmitted === '1') return false;
    var activeBtn = document.activeElement;
    if (activeBtn && activeBtn.type === 'submit' && (activeBtn.value === 'change_mobile' || activeBtn.value === 'resend_otp')) {
        return true;
    }
    form.dataset.dsSubmitted = '1';
    var primaryBtn = form.querySelector('button[type="submit"]:not([name="action"])');
    if (primaryBtn) {
        setTimeout(function() {
            primaryBtn.disabled = true;
            primaryBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>' + loadingText;
        }, 0);
    }
    return true;
}

function dsHandleOtpInput(input) {
    input.value = input.value.replace(/\D/g, '').slice(0, 6);
    if (input.value.length === 6) {
        var form = document.getElementById('verifyOtpForm');
        if (form && form.dataset.dsSubmitted !== '1') {
            dsLockSubmitBtn(form, 'ચકાસણી થઈ રહી છે...');
            form.submit();
        }
    }
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
