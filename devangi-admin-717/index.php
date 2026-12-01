<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

if (is_logged_in()) {
    redirect('public/dashboard.php');
}

$error = null;
$successFlash = null;
foreach (get_flashes() as $f) {
    if ($f['type'] === 'success') {
        $successFlash = $f['message'];
    } elseif ($f['type'] === 'error') {
        $error = $f['message'];
    }
}

$saOtpState = Session::get('_sa_otp_login');
if (isset($_GET['sa_restart'])) {
    Session::remove('_sa_otp_login');
    redirect('devangi-admin-717/index.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $saAction = $_POST['sa_action'] ?? '';
    if ($saAction === 'send_otp' || $saAction === 'resend_otp') {
        $saPhone = trim($_POST['sa_phone'] ?? '');
        try {
            send_super_admin_login_otp($saPhone);
            $saOtpState = Session::get('_sa_otp_login');
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    } elseif ($saAction === 'verify_otp') {
        $saPhone = trim($_POST['sa_phone'] ?? '');
        $saOtp = trim($_POST['sa_otp'] ?? '');
        $err = verify_super_admin_login_otp($saPhone, $saOtp);
        if (!$err) {
            redirect('public/dashboard.php');
        }
        $error = $err;
    } else {
        $identifier = trim($_POST['identifier'] ?? ($_POST['email'] ?? ''));
        $password = $_POST['password'] ?? '';
        // If Super Admin number entered, automatically trigger WhatsApp OTP
        if (normalize_login_phone($identifier) === SUPER_ADMIN_LOGIN_PHONE) {
            try {
                send_super_admin_login_otp($identifier);
                $saOtpState = Session::get('_sa_otp_login');
            } catch (Throwable $e) {
                $error = $e->getMessage();
            }
        } else {
            $error = attempt_login($identifier, $password);
            if (!$error) {
                redirect('public/dashboard.php');
            }
        }
    }
}
$businessName = get_setting('business_name', 'Devangi Sewing Classes');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Class Admin Login - <?= e($businessName) ?></title>
<link rel="stylesheet" href="<?= url('public/assets/css/app.css') ?>">
<style>
.pwd-wrap { position: relative; }
.pwd-wrap input { padding-right: 42px; }
.pwd-toggle {
    position: absolute;
    right: 10px;
    top: 50%;
    transform: translateY(-50%);
    background: none;
    border: none;
    color: var(--muted);
    cursor: pointer;
    padding: 4px;
    display: inline-flex;
    align-items: center;
}
.pwd-toggle:hover { color: var(--primary); }
.login-links {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-top: 14px;
    font-size: 12.5px;
}
.login-links a {
    color: var(--primary);
    font-weight: 600;
    text-decoration: none;
}
.login-links a:hover { text-decoration: underline; }
.sa-otp-box {
    background: #f0fdf4;
    border: 1px solid #bbf7d0;
    border-radius: 8px;
    padding: 10px 12px;
    margin-bottom: 14px;
    font-size: 12.5px;
    color: #166534;
}
</style>
</head>
<body>
<div class="login-wrap">
  <div class="login-card">
    <h1><?= e($businessName) ?></h1>
    <p>Admin &amp; Staff Portal — Sign in with your registered Email or Mobile Number.</p>
    <?php if ($successFlash): ?><div class="flash flash-success"><?= e($successFlash) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="flash flash-error"><?= e($error) ?></div><?php endif; ?>

    <?php if (!empty($saOtpState) && time() <= (int)($saOtpState['expires_at'] ?? 0)): ?>
        <div class="sa-otp-box">
            WhatsApp OTP sent to <strong><?= e(substr($saOtpState['phone'], 0, 2) . '******' . substr($saOtpState['phone'], -2)) ?></strong>. Valid for 5 minutes.
        </div>
        <form method="post" autocomplete="off">
            <?= csrf_field() ?>
            <input type="hidden" name="sa_action" value="verify_otp">
            <input type="hidden" name="sa_phone" value="<?= e($saOtpState['phone']) ?>">
            <div class="form-group">
                <label for="sa_otp_input">Enter 6-Digit WhatsApp OTP *</label>
                <input type="text" id="sa_otp_input" name="sa_otp" inputmode="numeric" maxlength="6" pattern="\d{6}" required autofocus
                       placeholder="6-digit OTP" style="letter-spacing: 4px; font-weight: 700; font-size: 16px; text-align: center;">
            </div>
            <button type="submit" class="btn btn-block" style="margin-top: 6px;">Verify OTP &amp; Log In</button>
        </form>
        <div class="login-links">
            <form method="post" style="display:inline; margin:0;">
                <?= csrf_field() ?>
                <input type="hidden" name="sa_action" value="resend_otp">
                <input type="hidden" name="sa_phone" value="<?= e($saOtpState['phone']) ?>">
                <button type="submit" style="background:none; border:none; padding:0; color:var(--primary); font-weight:600; font-size:12.5px; cursor:pointer;">Resend OTP</button>
            </form>
            <a href="<?= url('devangi-admin-717/index.php?sa_restart=1') ?>">Back to Login</a>
        </div>
    <?php else: ?>
        <form method="post" autocomplete="off" id="unifiedLoginForm">
            <?= csrf_field() ?>
            <input type="hidden" name="sa_action" id="saActionField" value="">
            <input type="hidden" name="sa_phone" id="saPhoneField" value="">
            <div class="form-group">
                <label for="login_identifier">Email or 10-Digit Mobile Number</label>
                <input type="text" id="login_identifier" name="identifier" required autofocus
                       maxlength="150"
                       value="<?= e($_POST['identifier'] ?? '') ?>"
                       placeholder="admin@example.com or 98XXXXXXXX">
            </div>
            <div class="form-group" id="passwordGroup">
                <label for="login_password">Password</label>
                <div class="pwd-wrap">
                    <input type="password" id="login_password" name="password" required maxlength="128" placeholder="Enter your password">
                    <button type="button" class="pwd-toggle" onclick="togglePwd('login_password')" aria-label="Show/hide password" title="Show/hide password">
                        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                    </button>
                </div>
            </div>
            <div id="otpNoticeHint" style="display:none; background:#f0fdf4; border:1px solid #bbf7d0; border-radius:8px; padding:9px 12px; margin-bottom:12px; font-size:12.5px; color:#166534;">
                A 6-digit login OTP will be sent to your WhatsApp.
            </div>
            <button type="submit" class="btn btn-block" id="loginSubmitBtn" style="margin-top: 6px;">Log In</button>
        </form>
        <div class="login-links" id="loginFooterLinks">
            <a href="<?= url('devangi-admin-717/forgot_password.php') ?>">Forgot / Reset Password?</a>
            <button type="button" id="toggleOtpModeBtn" onclick="toggleOtpLoginMode()" style="background:none; border:none; padding:0; color:var(--primary); font-weight:600; font-size:12.5px; cursor:pointer;">Use WhatsApp OTP</button>
        </div>
    <?php endif; ?>
  </div>
</div>
<script>
function togglePwd(id) {
    var inp = document.getElementById(id);
    if (inp) inp.type = (inp.type === 'password') ? 'text' : 'password';
}
var isOtpMode = false;
function toggleOtpLoginMode() {
    isOtpMode = !isOtpMode;
    var pwdGroup = document.getElementById('passwordGroup');
    var pwdInp = document.getElementById('login_password');
    var otpHint = document.getElementById('otpNoticeHint');
    var submitBtn = document.getElementById('loginSubmitBtn');
    var saAction = document.getElementById('saActionField');
    var saPhone = document.getElementById('saPhoneField');
    var toggleBtn = document.getElementById('toggleOtpModeBtn');
    var inp = document.getElementById('login_identifier');

    if (isOtpMode) {
        if (pwdGroup) pwdGroup.style.display = 'none';
        if (pwdInp) pwdInp.required = false;
        if (otpHint) otpHint.style.display = 'block';
        if (submitBtn) submitBtn.textContent = 'Send WhatsApp OTP';
        if (saAction) saAction.value = 'send_otp';
        if (saPhone && inp) saPhone.value = inp.value.replace(/\D+/g, '').slice(-10);
        if (toggleBtn) toggleBtn.textContent = 'Use Password';
    } else {
        if (pwdGroup) pwdGroup.style.display = 'block';
        if (pwdInp) pwdInp.required = true;
        if (otpHint) otpHint.style.display = 'none';
        if (submitBtn) submitBtn.textContent = 'Log In';
        if (saAction) saAction.value = '';
        if (saPhone) saPhone.value = '';
        if (toggleBtn) toggleBtn.textContent = 'Use WhatsApp OTP';
    }
}
(function() {
    var inp = document.getElementById('login_identifier');
    var saPhone = document.getElementById('saPhoneField');
    if (!inp) return;

    inp.addEventListener('input', function() {
        if (/^\d+$/.test(this.value) && this.value.length > 10) {
            this.value = this.value.slice(0, 10);
        }
        if (isOtpMode && saPhone) {
            saPhone.value = this.value.replace(/\D+/g, '').slice(-10);
        }
        this.setCustomValidity('');
    });

    if (inp.form) {
        inp.form.addEventListener('submit', function(e) {
            var val = inp.value.trim();
            if (isOtpMode && saPhone) {
                saPhone.value = val.replace(/\D+/g, '').slice(-10);
            }
            if (val !== '' && val.indexOf('@') === -1 && /^\d+$/.test(val) && val.length !== 10) {
                inp.setCustomValidity('Please enter a valid 10-digit mobile number or an email address.');
                inp.reportValidity();
                e.preventDefault();
            } else {
                inp.setCustomValidity('');
            }
        });
    }
})();
</script>
</body>
</html>
