<?php
/**
 * Shared Delete Modal Authorization Field (OTP / Login Password / Both)
 * Expected variables:
 *   $delAuthSendFn   (string) JS call for Send OTP button
 *   $delAuthInputId  (string) Input element ID (default: 'delSecretPin')
 *   $delAuthSendBtnId(string) Send OTP button ID (default: 'delSendOtpBtn')
 *   $delAuthStatusId (string) Status banner ID (default: 'delOtpStatus')
 */
$delMode = class_exists('PaymentService') ? PaymentService::getAuthMode('payment_delete') : 'otp';
$inpId = $delAuthInputId ?? 'delSecretPin';
$btnId = $delAuthSendBtnId ?? 'delSendOtpBtn';
$stsId = $delAuthStatusId ?? 'delOtpStatus';
$sendCall = $delAuthSendFn ?? "sendDeletePaymentOtp('payment')";
?>
<div class="form-group">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;gap:8px;">
        <label for="<?= e($inpId) ?>" style="margin-bottom:0;">
            <?php if ($delMode === 'password'): ?>
                Your Login Password *
            <?php elseif ($delMode === 'both'): ?>
                Login Password or WhatsApp OTP *
            <?php else: ?>
                Owner WhatsApp OTP *
            <?php endif; ?>
        </label>
        <?php if ($delMode === 'otp' || $delMode === 'both'): ?>
            <button type="button" id="<?= e($btnId) ?>" class="btn btn-sm btn-secondary" onclick="<?= e($sendCall) ?>">Send OTP</button>
        <?php endif; ?>
    </div>

    <?php if ($delMode === 'otp' || $delMode === 'both'): ?>
        <div id="<?= e($stsId) ?>" style="display:none;font-size:12px;font-weight:600;padding:6px 10px;border-radius:6px;margin-bottom:8px;"></div>
    <?php endif; ?>

    <?php if ($delMode === 'otp'): ?>
        <input type="text" id="<?= e($inpId) ?>" name="secret_pin" required maxlength="6" pattern="\d{6}" inputmode="numeric"
               oninput="this.value=this.value.replace(/\D/g,'').slice(0,6)"
               placeholder="6-digit Owner WhatsApp OTP"
               style="font-weight:700;letter-spacing:4px;text-align:center;" autocomplete="off">
    <?php elseif ($delMode === 'password'): ?>
        <input type="password" id="<?= e($inpId) ?>" name="secret_pin" required
               placeholder="Enter your login password" autocomplete="current-password">
    <?php else: ?>
        <input type="password" id="<?= e($inpId) ?>" name="secret_pin" required
               placeholder="Enter login password OR 6-digit OTP" autocomplete="current-password">
        <small class="muted" style="display:block;margin-top:4px;font-size:11.5px;">Enter your login password directly, or click Send OTP for Owner WhatsApp OTP.</small>
    <?php endif; ?>
</div>
