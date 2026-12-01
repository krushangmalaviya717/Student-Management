<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/WhatsAppService.php';

if (is_logged_in()) {
    redirect('public/dashboard.php');
}

$error = null;
$success = null;
$resetState = Session::get('_pwd_reset_state');

if (isset($_GET['restart'])) {
    Session::remove('_pwd_reset_state');
    redirect('devangi-admin-717/forgot_password.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $stepAction = $_POST['step_action'] ?? '';

    try {
        if ($stepAction === 'request_otp') {
            $identifier = trim($_POST['identifier'] ?? '');
            if ($identifier === '') {
                throw new InvalidArgumentException('Please enter your registered Email or 10-digit Mobile Number.');
            }

            $user = find_user_by_identifier($identifier);
            if (!$user || $user['role_name'] === ROLE_SUPER_ADMIN || $user['status'] !== 'active' || (int)$user['admin_panel_access'] !== 1 || ($user['staff_id'] !== null && $user['staff_status'] !== 'active')) {
                throw new RuntimeException('No active admin/staff account found for that email or mobile number.');
            }

            $res = WhatsAppService::sendPasswordResetOtpToAdmins($user, $identifier, 'Password Reset');
            $resetState = [
                'user_id' => (int)$user['id'],
                'user_name' => $user['name'],
                'role_display' => $user['role_display'],
                'identifier' => $identifier,
                'sent_to' => $res['sent_to'],
                'sent_at' => time(),
            ];
            Session::set('_pwd_reset_state', $resetState);
            log_audit('user', (int)$user['id'], 'password_reset_otp_requested', null, [
                'identifier' => $identifier,
                'sent_to' => $res['sent_to'],
                'ip' => WhatsAppService::getClientIp(),
            ]);
            $success = $res['message'];

        } elseif ($stepAction === 'resend_otp') {
            if (empty($resetState['user_id'])) {
                throw new RuntimeException('Session expired. Please enter your email or mobile number again.');
            }
            $user = find_user_by_identifier($resetState['identifier']);
            if (!$user || (int)$user['id'] !== (int)$resetState['user_id'] || $user['status'] !== 'active') {
                Session::remove('_pwd_reset_state');
                throw new RuntimeException('Account is no longer active.');
            }
            $res = WhatsAppService::sendPasswordResetOtpToAdmins($user, $resetState['identifier'], 'Password Reset (Resend)');
            $resetState['sent_at'] = time();
            $resetState['sent_to'] = $res['sent_to'];
            Session::set('_pwd_reset_state', $resetState);
            $success = $res['message'];

        } elseif ($stepAction === 'verify_reset') {
            if (empty($resetState['user_id'])) {
                throw new RuntimeException('Session expired. Please request a new Owner OTP.');
            }
            $targetUserId = (int)$resetState['user_id'];
            $otpCode = trim($_POST['otp_code'] ?? '');
            $newPass = $_POST['new_password'] ?? '';
            $confirmPass = $_POST['confirm_password'] ?? '';

            if ($newPass !== $confirmPass) {
                throw new InvalidArgumentException('New password and confirm password do not match.');
            }
            $strengthErr = validate_password_strength($newPass);
            if ($strengthErr !== null) {
                throw new InvalidArgumentException($strengthErr);
            }

            // Verify Owner WhatsApp OTP (throws on invalid/expired/rate-limited)
            WhatsAppService::verifyPasswordResetOtp($targetUserId, $otpCode);

            // Update password & invalidate all active sessions for this user
            $pdo = db();
            $pdo->prepare("UPDATE users SET password_hash = ?, session_version = session_version + 1 WHERE id = ?")
                ->execute([password_hash($newPass, PASSWORD_DEFAULT), $targetUserId]);

            log_audit('user', $targetUserId, 'password_reset_via_owner_otp', null, [
                'ip' => WhatsAppService::getClientIp(),
            ]);

            Session::remove('_pwd_reset_state');
            flash('success', 'Password updated successfully! Please log in with your new password.');
            redirect('devangi-admin-717/');
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$businessName = get_setting('business_name', 'Devangi Sewing Classes');
$resendCooldown = 0;
if (!empty($resetState['sent_at'])) {
    $elapsed = time() - (int)$resetState['sent_at'];
    if ($elapsed < 60) {
        $resendCooldown = 60 - $elapsed;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Reset Password - <?= e($businessName) ?></title>
<link rel="stylesheet" href="<?= url('public/assets/css/app.css') ?>">
<style>
.otp-input-big {
    font-weight: 700;
    font-size: 19px;
    letter-spacing: 6px;
    text-align: center;
}
.owner-notice {
    background: var(--primary-light);
    border: 1px solid var(--primary-border);
    border-radius: var(--radius);
    padding: 10px 12px;
    font-size: 12.5px;
    color: var(--primary-hover);
    margin-bottom: 14px;
}
.pwd-hint {
    font-size: 11.5px;
    color: var(--muted);
    margin-top: 4px;
}
</style>
</head>
<body>
<div class="login-wrap">
  <div class="login-card">
    <h1>Reset Password</h1>
    <p>For security, password reset OTPs are sent <strong>only to the Owner's WhatsApp</strong> (never to staff numbers).</p>

    <?php if ($success): ?><div class="flash flash-success"><?= e($success) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="flash flash-error"><?= e($error) ?></div><?php endif; ?>

    <?php if (empty($resetState['user_id'])): ?>
        <!-- STEP 1: Identify account -->
        <form method="post" autocomplete="off">
            <?= csrf_field() ?>
            <input type="hidden" name="step_action" value="request_otp">
            <div class="form-group">
                <label for="reset_identifier">Registered Email or 10-Digit Mobile Number</label>
                <input type="text" id="reset_identifier" name="identifier" required autofocus maxlength="150"
                       value="<?= e($_POST['identifier'] ?? '') ?>"
                       placeholder="staff@example.com or 98XXXXXXXX">
            </div>
            <button type="submit" class="btn btn-block">Send OTP to Owner WhatsApp</button>
        </form>
    <?php else: ?>
        <!-- STEP 2: Verify Owner OTP & Set Strong Password -->
        <div class="owner-notice">
            <div><strong>Account:</strong> <?= e($resetState['user_name']) ?> (<?= e($resetState['role_display']) ?>)</div>
            <div style="margin-top:2px;"><strong>Owner WhatsApp:</strong> <?= e(implode(', ', $resetState['sent_to'] ?? [])) ?> &bull; Valid 5 min</div>
        </div>

        <form method="post" autocomplete="off">
            <?= csrf_field() ?>
            <input type="hidden" name="step_action" value="verify_reset">
            <div class="form-group">
                <label for="otp_code">6-Digit Owner WhatsApp OTP *</label>
                <input type="text" id="otp_code" name="otp_code" class="otp-input-big" required autofocus
                       maxlength="6" pattern="\d{6}" inputmode="numeric"
                       oninput="this.value=this.value.replace(/\D/g,'').slice(0,6)"
                       placeholder="••••••">
            </div>
            <div class="form-group">
                <label for="new_password">New Strong Password *</label>
                <input type="password" id="new_password" name="new_password" required minlength="8" maxlength="128" placeholder="Min 8 chars, letters + numbers">
                <div class="pwd-hint">Minimum 8 characters with at least 1 letter and 1 number.</div>
            </div>
            <div class="form-group">
                <label for="confirm_password">Confirm New Password *</label>
                <input type="password" id="confirm_password" name="confirm_password" required minlength="8" maxlength="128" placeholder="Re-enter new password">
            </div>
            <button type="submit" class="btn btn-block">Verify Owner OTP &amp; Reset Password</button>
        </form>

        <div style="display:flex; justify-content:space-between; align-items:center; margin-top:12px; gap:8px;">
            <form method="post" style="margin:0;">
                <?= csrf_field() ?>
                <input type="hidden" name="step_action" value="resend_otp">
                <button type="submit" id="resendOtpBtn" class="btn btn-sm btn-secondary" <?= $resendCooldown > 0 ? 'disabled' : '' ?>>
                    <?= $resendCooldown > 0 ? "Resend ({$resendCooldown}s)" : 'Resend Owner OTP' ?>
                </button>
            </form>
            <a href="<?= url('devangi-admin-717/forgot_password.php?restart=1') ?>" style="font-size:12.5px; color:var(--muted);">Change Account</a>
        </div>
    <?php endif; ?>

    <div style="text-align:center; margin-top:16px; font-size:12.5px;">
        <a href="<?= url('devangi-admin-717/') ?>" style="color:var(--primary); font-weight:600; text-decoration:none;">&larr; Back to Login</a>
    </div>
  </div>
</div>

<?php if ($resendCooldown > 0): ?>
<script>
(function() {
    var sec = <?= (int)$resendCooldown ?>;
    var btn = document.getElementById('resendOtpBtn');
    if (!btn) return;
    var t = setInterval(function() {
        sec--;
        if (sec <= 0) {
            clearInterval(t);
            btn.disabled = false;
            btn.textContent = 'Resend Owner OTP';
        } else {
            btn.textContent = 'Resend (' + sec + 's)';
        }
    }, 1000);
})();
</script>
<?php endif; ?>
<script>
(function() {
    var inp = document.getElementById('reset_identifier');
    if (!inp) return;
    inp.addEventListener('input', function() {
        if (/^\d+$/.test(this.value) && this.value.length > 10) {
            this.value = this.value.slice(0, 10);
        }
        this.setCustomValidity('');
    });
    if (inp.form) {
        inp.form.addEventListener('submit', function(e) {
            var val = inp.value.trim();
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
