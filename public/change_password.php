<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/WhatsAppService.php';
require_once __DIR__ . '/../includes/services/PaymentService.php';
require_login();

$user = current_user();
$error = null;
$success = null;
$chgAuthMode = PaymentService::getAuthMode('change_password');
$otpState = Session::get('_change_pwd_otp_sent');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'send_owner_otp') {
            if ($chgAuthMode === 'password') {
                throw new InvalidArgumentException('Owner WhatsApp OTP is disabled for Change Password in Settings.');
            }
            $res = WhatsAppService::sendPasswordResetOtpToAdmins(
                $user,
                $user['phone'] ?: ($user['email'] ?: $user['name']),
                'Change Password'
            );
            $otpState = [
                'sent_to' => $res['sent_to'],
                'sent_at' => time(),
            ];
            Session::set('_change_pwd_otp_sent', $otpState);
            $success = $res['message'];

        } elseif ($action === 'update_password') {
            $currentPass = $_POST['current_password'] ?? '';
            $newPass = $_POST['new_password'] ?? '';
            $confirmPass = $_POST['confirm_password'] ?? '';
            $otpCode = trim($_POST['otp_code'] ?? '');

            $pdo = db();
            $stmt = $pdo->prepare("SELECT password_hash FROM users WHERE id = ? LIMIT 1");
            $stmt->execute([(int)$user['id']]);
            $hash = (string)$stmt->fetchColumn();

            if (!password_verify($currentPass, $hash)) {
                throw new InvalidArgumentException('Current password is incorrect.');
            }
            if ($newPass !== $confirmPass) {
                throw new InvalidArgumentException('New password and confirm password do not match.');
            }
            if ($newPass === $currentPass) {
                throw new InvalidArgumentException('New password must be different from your current password.');
            }
            $strengthErr = validate_password_strength($newPass);
            if ($strengthErr !== null) {
                throw new InvalidArgumentException($strengthErr);
            }

            if ($chgAuthMode === 'otp') {
                // Require Owner WhatsApp OTP approval
                WhatsAppService::verifyPasswordResetOtp((int)$user['id'], $otpCode);
            }

            $pdo->prepare("UPDATE users SET password_hash = ?, session_version = session_version + 1 WHERE id = ?")
                ->execute([password_hash($newPass, PASSWORD_DEFAULT), (int)$user['id']]);

            // Keep this current session synced with new session_version
            session_regenerate_id(true);
            $_SESSION['user']['session_version'] = (int)$user['session_version'] + 1;
            Session::remove('_change_pwd_otp_sent');

            log_audit('user', (int)$user['id'], 'password_changed_with_owner_otp', null, [
                'ip' => WhatsAppService::getClientIp(),
            ]);

            flash('success', 'Password changed successfully. All other active sessions have been logged out.');
            redirect('public/change_password.php');
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$resendCooldown = 0;
if (!empty($otpState['sent_at'])) {
    $elapsed = time() - (int)$otpState['sent_at'];
    if ($elapsed < 60) {
        $resendCooldown = 60 - $elapsed;
    }
}

$pageTitle = 'Change Password';
require_once __DIR__ . '/../includes/layout_header.php';
?>

<div class="card" style="max-width: 540px; margin: 0 auto;">
    <div class="card-header-bar">
        <div>
            <h2>Change Password</h2>
            <small class="muted">
                <?= $chgAuthMode === 'otp'
                    ? 'Changing your password requires your current password + Owner WhatsApp OTP approval.'
                    : 'Enter your current login password and choose a new strong password.' ?>
            </small>
        </div>
        <span class="badge <?= $chgAuthMode === 'otp' ? 'badge-purple' : 'badge-green' ?>">
            <?= $chgAuthMode === 'otp' ? 'Owner OTP Required' : 'Password Only (No OTP)' ?>
        </span>
    </div>

    <?php if ($success): ?><div class="flash flash-success"><?= e($success) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="flash flash-error"><?= e($error) ?></div><?php endif; ?>

    <?php if ($chgAuthMode === 'otp'): ?>
    <div style="background:var(--bg); border:1px solid var(--border); border-radius:var(--radius); padding:12px 14px; margin-bottom:16px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
        <div style="font-size:12.5px;">
            <strong>Step 1:</strong> Request Approval OTP on Owner's WhatsApp
            <?php if (!empty($otpState['sent_to'])): ?>
                <div class="muted" style="font-size:11.5px; margin-top:2px;">Sent to: <?= e(implode(', ', $otpState['sent_to'])) ?> (valid 5 min)</div>
            <?php endif; ?>
        </div>
        <form method="post" style="margin:0;">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="send_owner_otp">
            <button type="submit" id="chgSendOtpBtn" class="btn btn-sm btn-secondary" <?= $resendCooldown > 0 ? 'disabled' : '' ?>>
                <?= $resendCooldown > 0 ? "Resend ({$resendCooldown}s)" : (!empty($otpState) ? 'Resend Owner OTP' : 'Send Owner OTP') ?>
            </button>
        </form>
    </div>
    <?php endif; ?>

    <form method="post" autocomplete="off">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="update_password">

        <div class="form-group">
            <label for="chg_current">Current Password *</label>
            <input type="password" id="chg_current" name="current_password" required maxlength="128" placeholder="Enter current password">
        </div>
        <?php if ($chgAuthMode === 'otp'): ?>
        <div class="form-group">
            <label for="chg_otp">6-Digit Owner WhatsApp OTP *</label>
            <input type="text" id="chg_otp" name="otp_code" required maxlength="6" pattern="\d{6}" inputmode="numeric"
                   oninput="this.value=this.value.replace(/\D/g,'').slice(0,6)"
                   placeholder="••••••" style="font-weight:700;letter-spacing:5px;text-align:center;">
        </div>
        <?php endif; ?>
        <div class="form-group">
            <label for="chg_new">New Strong Password *</label>
            <input type="password" id="chg_new" name="new_password" required minlength="8" maxlength="128" placeholder="Min 8 chars, letters + numbers">
        </div>
        <div class="form-group">
            <label for="chg_confirm">Confirm New Password *</label>
            <input type="password" id="chg_confirm" name="confirm_password" required minlength="8" maxlength="128" placeholder="Re-enter new password">
        </div>

        <button type="submit" class="btn btn-block"><?= $chgAuthMode === 'otp' ? 'Verify Owner OTP &amp; Update Password' : 'Update Password' ?></button>
    </form>
</div>

<?php if ($resendCooldown > 0): ?>
<script>
(function() {
    var sec = <?= (int)$resendCooldown ?>;
    var btn = document.getElementById('chgSendOtpBtn');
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

<?php require_once __DIR__ . '/../includes/layout_footer.php'; ?>
