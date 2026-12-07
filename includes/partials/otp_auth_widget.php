<?php
/**
 * Shared Owner WhatsApp OTP / Login Password Authorization Widget
 * Expected variables:
 *   $otpSendFn (string): JS function name to call when sending WhatsApp OTP
 *   $authScope (string, optional): 'payment' (default) or 'payment_delete'
 */
$waCfg = WhatsAppService::getConfig();
$maskedList = [];
if ($waCfg['mobile_1'] !== '') $maskedList[] = WhatsAppService::maskPhone($waCfg['mobile_1']);
if ($waCfg['mobile_2'] !== '') $maskedList[] = WhatsAppService::maskPhone($waCfg['mobile_2']);
$sendFn = $otpSendFn ?? 'sendPaymentWhatsAppOtp';
$authScope = $authScope ?? 'payment';
$authMode = class_exists('PaymentService') ? PaymentService::getAuthMode($authScope) : 'otp';
$authUser = function_exists('current_user') ? current_user() : null;
$initialMode = ($authMode === 'otp') ? 'otp' : 'password';
?>
<style>
.auth-card {
    background: var(--surface, #fff);
    border: 1px solid var(--border, #e2e8f0);
    border-radius: var(--radius-lg, 12px);
    padding: 15px 16px;
    margin-top: 14px;
    box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
}
.auth-card-top {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 10px;
}
.auth-title {
    display: flex;
    align-items: center;
    gap: 7px;
    font-weight: 700;
    font-size: 13.5px;
    color: var(--text, #0f172a);
}
.auth-otp-badge {
    font-size: 11px;
    font-weight: 700;
    color: #047857;
    background: #ecfdf5;
    border: 1px solid #a7f3d0;
    padding: 2px 8px;
    border-radius: 999px;
}
.wa-send-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
    background: #f8fafc;
    border: 1px solid var(--border, #e2e8f0);
    border-radius: 9px;
    padding: 10px 12px;
    margin-bottom: 12px;
}
.wa-send-btn {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    background: #059669;
    color: #fff;
    border: none;
    border-radius: 7px;
    padding: 7px 13px;
    font-size: 12.5px;
    font-weight: 600;
    cursor: pointer;
    transition: background 0.15s ease, opacity 0.15s ease;
    white-space: nowrap;
}
.wa-send-btn:hover:not(:disabled) { background: #047857; }
.wa-send-btn:disabled { opacity: 0.65; cursor: not-allowed; }
.wa-status-banner {
    display: none;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    font-size: 12px;
    font-weight: 600;
    padding: 8px 11px;
    border-radius: 8px;
    margin-bottom: 12px;
}
.otp-expiry-pill {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 11.5px;
    font-weight: 700;
    padding: 2px 8px;
    border-radius: 999px;
    background: rgba(255,255,255,0.85);
    border: 1px solid currentColor;
    white-space: nowrap;
}
.otp-digit-grid {
    display: grid;
    grid-template-columns: repeat(6, 1fr);
    gap: 8px;
    margin-bottom: 7px;
}
.otp-digit-box {
    width: 100%;
    height: 46px;
    text-align: center;
    font-size: 19px;
    font-weight: 700;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    border: 1.5px solid var(--border-input, #cbd5e1);
    border-radius: 9px;
    background: var(--surface, #fff);
    color: var(--text, #0f172a);
    transition: border-color 0.15s ease, box-shadow 0.15s ease;
    padding: 0;
}
.otp-digit-box:focus {
    outline: none;
    border-color: var(--primary, #4f46e5);
    box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.14);
}
.otp-digit-box.filled {
    border-color: #10b981;
    background: #f0fdf4;
}
.otp-helper-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    font-size: 11.5px;
    color: var(--muted, #64748b);
}
.auth-mode-switch {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 6px;
    background: #f1f5f9;
    padding: 4px;
    border-radius: 9px;
    margin-bottom: 12px;
}
.auth-mode-btn {
    border: none;
    background: transparent;
    border-radius: 7px;
    padding: 6px 10px;
    font-size: 12px;
    font-weight: 600;
    color: var(--muted, #64748b);
    cursor: pointer;
    transition: all 0.15s ease;
}
.auth-mode-btn.active {
    background: #fff;
    color: var(--text, #0f172a);
    box-shadow: 0 1px 2px rgba(15, 23, 42, 0.08);
}
.auth-pwd-wrap {
    position: relative;
}
.auth-pwd-wrap input {
    width: 100%;
    padding-right: 40px;
    height: 42px;
    font-size: 14px;
}
.auth-pwd-toggle {
    position: absolute;
    right: 8px;
    top: 50%;
    transform: translateY(-50%);
    background: none;
    border: none;
    color: var(--muted, #64748b);
    cursor: pointer;
    padding: 4px;
    display: inline-flex;
    align-items: center;
}
</style>

<div class="auth-card" id="otpAuthCard">
    <input type="hidden" name="secret_pin" id="secretPinInput" value="">

    <div class="auth-card-top">
        <div class="auth-title">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#059669" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
            <span id="authCardTitleText">
                <?= $authMode === 'password' ? 'Staff / Admin Login Password *' : ($authMode === 'both' ? 'Authorization (Password or OTP) *' : 'Owner WhatsApp OTP *') ?>
            </span>
        </div>
        <span class="auth-otp-badge" id="authCardBadgeText">
            <?= $authMode === 'password' ? 'Login Password • No OTP' : ($authMode === 'both' ? 'Password or 5-Min OTP' : '5-Min Validity • OTP Only') ?>
        </span>
    </div>

    <?php if ($authMode === 'both'): ?>
    <div class="auth-mode-switch" id="authModeSwitch">
        <button type="button" class="auth-mode-btn active" id="authTabPwd" onclick="setAuthWidgetMode('password')">Login Password</button>
        <button type="button" class="auth-mode-btn" id="authTabOtp" onclick="setAuthWidgetMode('otp')">WhatsApp OTP</button>
    </div>
    <?php endif; ?>

    <?php if ($authMode === 'password' || $authMode === 'both'): ?>
    <div id="authPasswordPane" style="<?= $initialMode === 'password' ? '' : 'display:none;' ?>">
        <div style="font-size: 12px; color: var(--muted, #64748b); margin-bottom: 8px;">
            Enter your login password<?php if ($authUser): ?> for <strong style="color: var(--text, #0f172a);"><?= e($authUser['name'] ?? 'Current User') ?></strong><?php endif; ?>:
        </div>
        <div class="auth-pwd-wrap">
            <input type="password" id="authPasswordInput" placeholder="Enter your login password" autocomplete="current-password" oninput="syncAuthSecret()">
            <button type="button" class="auth-pwd-toggle" onclick="toggleAuthPwdVis()" title="Show/Hide Password" aria-label="Show or hide password">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
            </button>
        </div>
        <div class="otp-helper-row" style="margin-top: 6px;">
            <span>No WhatsApp OTP message will be sent.</span>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($authMode === 'otp' || $authMode === 'both'): ?>
    <div id="authOtpPane" style="<?= $initialMode === 'otp' ? '' : 'display:none;' ?>">
        <div class="wa-send-row">
            <div style="font-size: 12px; color: var(--muted, #64748b); line-height: 1.35;">
                <?php if (!empty($maskedList)): ?>
                    OTP will be sent to Owner WhatsApp:<br>
                    <strong style="color: var(--text, #0f172a);"><?= e(implode(' & ', $maskedList)) ?></strong>
                <?php else: ?>
                    Owner WhatsApp not configured. <a href="<?= url('public/settings.php') ?>" style="font-weight: 600;">Configure in Settings</a>
                <?php endif; ?>
            </div>
            <button type="button" id="sendWaOtpBtn" onclick="<?= e($sendFn) ?>()" class="wa-send-btn">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M22 2L11 13"/><path d="M22 2l-7 20-4-9-9-4 20-7z"/></svg>
                <span id="sendWaOtpLabel">Send WhatsApp OTP</span>
            </button>
        </div>

        <div id="waOtpStatusBox" class="wa-status-banner">
            <span id="waOtpStatusText"></span>
            <span id="waOtpExpiryPill" class="otp-expiry-pill" style="display: none;">05:00</span>
        </div>

        <div class="otp-digit-grid" id="otpDigitGrid">
            <?php for ($i = 0; $i < 6; $i++): ?>
                <input type="text" class="otp-digit-box" maxlength="1" inputmode="numeric" pattern="\d" autocomplete="off" aria-label="OTP digit <?= $i + 1 ?>">
            <?php endfor; ?>
        </div>

        <div class="otp-helper-row">
            <span id="otpDigitProgress">Enter 6-digit OTP from Owner's WhatsApp</span>
            <button type="button" onclick="clearOtpBoxes()" style="background:none;border:none;color:var(--muted,#64748b);font-size:11.5px;cursor:pointer;padding:0;text-decoration:underline;">Clear</button>
        </div>
    </div>
    <?php endif; ?>
</div>

<script>
(function() {
    window.configuredAuthMode = <?= json_encode($authMode) ?>;
    window.currentAuthMode = <?= json_encode($initialMode) ?>;
    var expiryTimer = null;
    var cooldownTimer = null;

    window.toggleAuthPwdVis = function() {
        var inp = document.getElementById('authPasswordInput');
        if (!inp) return;
        inp.type = (inp.type === 'password') ? 'text' : 'password';
    };

    window.setAuthWidgetMode = function(mode) {
        window.currentAuthMode = mode;
        var pwdPane = document.getElementById('authPasswordPane');
        var otpPane = document.getElementById('authOtpPane');
        var tabPwd = document.getElementById('authTabPwd');
        var tabOtp = document.getElementById('authTabOtp');
        if (pwdPane) pwdPane.style.display = (mode === 'password') ? 'block' : 'none';
        if (otpPane) otpPane.style.display = (mode === 'otp') ? 'block' : 'none';
        if (tabPwd) tabPwd.classList.toggle('active', mode === 'password');
        if (tabOtp) tabOtp.classList.toggle('active', mode === 'otp');
        syncAuthSecret();
        focusAuthInput();
    };

    window.syncAuthSecret = function() {
        var hidden = document.getElementById('secretPinInput');
        if (!hidden) return;
        if (window.currentAuthMode === 'password') {
            var pwdEl = document.getElementById('authPasswordInput');
            hidden.value = pwdEl ? pwdEl.value : '';
            return;
        }
        var code = '';
        document.querySelectorAll('#otpDigitGrid .otp-digit-box').forEach(function(b) {
            code += b.value.replace(/\D/g, '');
            b.classList.toggle('filled', b.value.length === 1);
        });
        hidden.value = code;
        var prog = document.getElementById('otpDigitProgress');
        if (prog) {
            prog.textContent = (code.length === 6) ? '6/6 digits entered ✓' : (code.length + '/6 digits entered');
            prog.style.color = (code.length === 6) ? '#059669' : '';
        }
        if (typeof window.onOtpCodeChanged === 'function') {
            window.onOtpCodeChanged(code);
        }
    };

    window.clearOtpBoxes = function() {
        var boxes = document.querySelectorAll('#otpDigitGrid .otp-digit-box');
        boxes.forEach(function(b) { b.value = ''; b.classList.remove('filled'); });
        syncAuthSecret();
        if (boxes[0]) boxes[0].focus();
    };

    window.focusAuthInput = function() {
        if (window.currentAuthMode === 'password') {
            var pwdEl = document.getElementById('authPasswordInput');
            if (pwdEl) pwdEl.focus();
            return;
        }
        var boxes = document.querySelectorAll('#otpDigitGrid .otp-digit-box');
        for (var i = 0; i < boxes.length; i++) {
            if (!boxes[i].value) { boxes[i].focus(); return; }
        }
        if (boxes[0]) boxes[0].focus();
    };

    window.startOtpTimers = function(cooldownSec, expirySec) {
        var btn = document.getElementById('sendWaOtpBtn');
        var lbl = document.getElementById('sendWaOtpLabel');
        var expPill = document.getElementById('waOtpExpiryPill');

        if (cooldownTimer) clearInterval(cooldownTimer);
        var c = cooldownSec || 60;
        btn.disabled = true;
        lbl.textContent = 'Resend (' + c + 's)';
        cooldownTimer = setInterval(function() {
            c--;
            if (c <= 0) {
                clearInterval(cooldownTimer);
                btn.disabled = false;
                lbl.textContent = 'Resend OTP';
            } else {
                lbl.textContent = 'Resend (' + c + 's)';
            }
        }, 1000);

        if (expiryTimer) clearInterval(expiryTimer);
        var e = expirySec || 300;
        if (expPill) {
            expPill.style.display = 'inline-block';
            expPill.style.color = '#166534';
            function renderExp() {
                if (e <= 0) {
                    expPill.textContent = 'Expired';
                    expPill.style.color = '#991b1b';
                    return;
                }
                var m = Math.floor(e / 60);
                var s = e % 60;
                expPill.textContent = String(m).padStart(2, '0') + ':' + String(s).padStart(2, '0');
                if (e <= 60) expPill.style.color = '#b45309';
            }
            renderExp();
            expiryTimer = setInterval(function() {
                e--;
                renderExp();
                if (e <= 0) clearInterval(expiryTimer);
            }, 1000);
        }
    };

    var boxes = document.querySelectorAll('#otpDigitGrid .otp-digit-box');
    boxes.forEach(function(box, idx) {
        box.addEventListener('input', function() {
            var clean = this.value.replace(/\D/g, '');
            if (clean.length > 1) {
                for (var j = 0; j < 6 && (idx + j) < boxes.length; j++) {
                    boxes[idx + j].value = clean[j] || '';
                }
                var nextIdx = Math.min(boxes.length - 1, idx + clean.length);
                boxes[nextIdx].focus();
            } else {
                this.value = clean;
                if (clean.length === 1 && idx < boxes.length - 1) {
                    boxes[idx + 1].focus();
                }
            }
            syncAuthSecret();
        });
        box.addEventListener('keydown', function(e) {
            if (e.key === 'Backspace' && !this.value && idx > 0) {
                boxes[idx - 1].value = '';
                boxes[idx - 1].focus();
                syncAuthSecret();
            } else if (e.key === 'ArrowLeft' && idx > 0) {
                boxes[idx - 1].focus();
            } else if (e.key === 'ArrowRight' && idx < boxes.length - 1) {
                boxes[idx + 1].focus();
            }
        });
        box.addEventListener('paste', function(e) {
            var pasted = (e.clipboardData || window.clipboardData).getData('text').replace(/\D/g, '').slice(0, 6);
            if (pasted.length > 0) {
                e.preventDefault();
                for (var k = 0; k < boxes.length; k++) {
                    boxes[k].value = pasted[k] || '';
                }
                boxes[Math.min(5, pasted.length - 1)].focus();
                syncAuthSecret();
            }
        });
    });
})();
</script>
