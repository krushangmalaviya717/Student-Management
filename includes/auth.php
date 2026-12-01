<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/Session.php';
require_once __DIR__ . '/permissions.php';

/** Roles, from least to most privileged. */
const ROLE_STAFF = 'staff';
const ROLE_ADMIN = 'admin';
const ROLE_SUPER_ADMIN = 'super_admin';

/**
 * Normalize an Indian mobile number to 10 digits if possible, or null if not a phone number.
 */
function normalize_login_phone(string $input): ?string
{
    $trimmed = trim($input);
    if ($trimmed === '' || str_contains($trimmed, '@')) {
        return null;
    }
    $digits = preg_replace('/\D/', '', $trimmed);
    if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
        $digits = substr($digits, 2);
    } elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) {
        $digits = substr($digits, 1);
    }
    if (strlen($digits) === 10 && preg_match('/^[6-9]\d{9}$/', $digits)) {
        return $digits;
    }
    return null;
}

/**
 * Backend-enforced password strength validation (never trust frontend alone).
 */
function validate_password_strength(string $password): ?string
{
    if (strlen($password) < 8) {
        return 'Password must be at least 8 characters long.';
    }
    if (strlen($password) > 128) {
        return 'Password is too long.';
    }
    if (!preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
        return 'Password must include at least one letter and one number.';
    }
    $weakList = ['12345678', '123456789', 'password', 'password1', 'admin123', 'admin1234', 'qwerty123', 'devangi123'];
    if (in_array(strtolower($password), $weakList, true)) {
        return 'That password is too common. Please choose a stronger password.';
    }
    return null;
}

/**
 * Increment session_version for a user to immediately invalidate active sessions.
 */
function bump_user_session_version(int $userId): void
{
    db()->prepare("UPDATE users SET session_version = session_version + 1 WHERE id = ?")->execute([$userId]);
}

/**
 * Increment session_version for all users in a role (e.g., when permissions change).
 */
function bump_role_session_versions(int $roleId): void
{
    db()->prepare("UPDATE users SET session_version = session_version + 1 WHERE role_id = ?")->execute([$roleId]);
}

/**
 * Fetch fresh user + role permissions from DB once per request.
 * If the user was deactivated, staff status was disabled, admin_panel_access was revoked,
 * or session_version changed (e.g. password reset), immediately log them out!
 */
function refresh_current_user(): ?array
{
    static $cached = false;
    static $freshUser = null;

    if (!isset($_SESSION['user']['id'])) {
        return null;
    }
    if ($cached) {
        return $freshUser;
    }
    $cached = true;

    $sessionUser = $_SESSION['user'];
    $userId = (int)$sessionUser['id'];
    $sessionVer = (int)($sessionUser['session_version'] ?? 1);

    try {
        // Ensure RBAC schema is ready before querying new columns
        if (function_exists('load_all_settings')) {
            load_all_settings();
        }

        $stmt = db()->prepare("
            SELECT u.id, u.role_id, u.name, u.email, u.phone, u.status, u.session_version,
                   r.name AS role_name, r.display_name AS role_display,
                   r.admin_panel_access, r.permissions_json,
                   s.id AS staff_id, s.status AS staff_status
            FROM users u
            JOIN roles r ON r.id = u.role_id
            LEFT JOIN staff s ON s.user_id = u.id
            WHERE u.id = ?
            LIMIT 1
        ");
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (
            !$row ||
            $row['status'] !== 'active' ||
            (int)$row['admin_panel_access'] !== 1 ||
            (int)$row['session_version'] !== $sessionVer ||
            ($row['staff_id'] !== null && $row['staff_status'] !== 'active')
        ) {
            Session::logout();
            $freshUser = null;
            return null;
        }

        if ($row['role_name'] === ROLE_SUPER_ADMIN) {
            $perms = all_permission_keys();
        } else {
            $decoded = json_decode((string)($row['permissions_json'] ?? ''), true);
            $perms = is_array($decoded) ? $decoded : default_permissions_for_role($row['role_name']);
        }

        $freshUser = [
            'id' => (int)$row['id'],
            'role_id' => (int)$row['role_id'],
            'name' => $row['name'],
            'email' => $row['email'],
            'phone' => $row['phone'],
            'status' => $row['status'],
            'session_version' => (int)$row['session_version'],
            'role_name' => $row['role_name'],
            'role_display' => $row['role_display'],
            'staff_id' => $row['staff_id'] ? (int)$row['staff_id'] : null,
            'permissions' => $perms,
        ];
        $_SESSION['user'] = $freshUser;
        return $freshUser;
    } catch (Throwable $e) {
        return $sessionUser;
    }
}

function current_user(): ?array
{
    return refresh_current_user();
}

function is_logged_in(): bool
{
    return current_user() !== null;
}

function current_role(): ?string
{
    return current_user()['role_name'] ?? null;
}

function is_super_admin(): bool
{
    return current_role() === ROLE_SUPER_ADMIN;
}

function is_admin_or_above(): bool
{
    return in_array(current_role(), [ROLE_ADMIN, ROLE_SUPER_ADMIN], true);
}

function has_permission(string $permission): bool
{
    $user = current_user();
    if (!$user) {
        return false;
    }
    if (($user['role_name'] ?? '') === ROLE_SUPER_ADMIN) {
        return true;
    }
    return in_array($permission, $user['permissions'] ?? [], true);
}

function has_any_permission(array $permissions): bool
{
    foreach ($permissions as $perm) {
        if (has_permission($perm)) {
            return true;
        }
    }
    return false;
}

/** Call at the top of any page that requires login. */
function require_login(): void
{
    if (!is_logged_in()) {
        redirect('devangi-admin-717/');
        exit;
    }
}

/** Call at the top of any page requiring a specific RBAC permission. */
function require_permission(string $permission): void
{
    require_login();
    if (!has_permission($permission)) {
        render_forbidden_page($permission);
    }
}

/** Call at the top of any page restricted to Admin/Super Admin (legacy fallback). */
function require_admin(): void
{
    require_login();
    if (!is_admin_or_above()) {
        render_forbidden_page();
    }
}

/** Call at the top of any page restricted to Super Admin only. */
function require_super_admin(): void
{
    require_login();
    if (!is_super_admin()) {
        render_forbidden_page();
    }
}

function render_forbidden_page(?string $missingPerm = null): void
{
    http_response_code(403);
    $pageTitle = 'Access Denied';
    if (file_exists(__DIR__ . '/layout_header.php') && is_logged_in()) {
        require_once __DIR__ . '/layout_header.php';
        echo '<div class="card" style="max-width:540px;margin:40px auto;text-align:center;padding:36px 24px;">';
        echo '<div style="width:52px;height:52px;border-radius:50%;background:var(--danger-bg);color:var(--danger);display:inline-flex;align-items:center;justify-content:center;margin-bottom:14px;">';
        echo '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>';
        echo '</div>';
        echo '<h2 style="margin:0 0 8px;">403 — Access Denied</h2>';
        echo '<p class="muted" style="margin:0 0 20px;">You do not have permission to access this module. Contact your Super Admin if you need access.</p>';
        echo '<a href="' . e(url('public/dashboard.php')) . '" class="btn">Back to Dashboard</a>';
        echo '</div>';
        require_once __DIR__ . '/layout_footer.php';
        exit;
    }
    die('Access denied (403). You do not have permission to view this page.');
}

/**
 * Find a user account by Email OR 10-digit Mobile Number (checks users.phone and staff.phone).
 */
function find_user_by_identifier(string $identifier): ?array
{
    $identifier = trim($identifier);
    if ($identifier === '') {
        return null;
    }

    if (function_exists('load_all_settings')) {
        load_all_settings();
    }

    $pdo = db();
    $selectCols = "
        SELECT u.id, u.role_id, u.name, u.email, u.phone, u.password_hash, u.status, u.session_version,
               r.name AS role_name, r.display_name AS role_display,
               r.admin_panel_access, r.permissions_json,
               s.id AS staff_id, s.status AS staff_status
        FROM users u
        JOIN roles r ON r.id = u.role_id
        LEFT JOIN staff s ON s.user_id = u.id
    ";

    if (filter_var($identifier, FILTER_VALIDATE_EMAIL)) {
        $stmt = $pdo->prepare($selectCols . " WHERE LOWER(u.email) = LOWER(?) LIMIT 1");
        $stmt->execute([$identifier]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    $phone10 = normalize_login_phone($identifier);
    if ($phone10 !== null) {
        $stmt = $pdo->prepare($selectCols . "
            WHERE RIGHT(REPLACE(REPLACE(REPLACE(COALESCE(u.phone,''), ' ', ''), '-', ''), '+', ''), 10) = ?
               OR RIGHT(REPLACE(REPLACE(REPLACE(COALESCE(s.phone,''), ' ', ''), '-', ''), '+', ''), 10) = ?
            LIMIT 1
        ");
        $stmt->execute([$phone10, $phone10]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    return null;
}

/**
 * Attempt login using Email or Mobile Number + Password.
 * Enforces DB-backed brute-force lockout, password_verify, active status, and admin_panel_access.
 */
function attempt_login(string $identifier, string $password): ?string
{
    require_once __DIR__ . '/services/WhatsAppService.php';

    $identifier = trim($identifier);
    if ($identifier === '' || $password === '') {
        return 'Please enter your email/mobile number and password.';
    }

    $ip = WhatsAppService::getClientIp();
    $ipKey = 'login_ip_' . $ip;
    $idKey = 'login_id_' . substr(hash('sha256', strtolower($identifier)), 0, 32);

    $ipLock = WhatsAppService::getLockoutRemaining($ipKey);
    if ($ipLock > 0) {
        $mins = (int)ceil($ipLock / 60);
        return "Too many failed login attempts from your IP. Please try again in {$mins} minute(s).";
    }
    $idLock = WhatsAppService::getLockoutRemaining($idKey);
    if ($idLock > 0) {
        $mins = (int)ceil($idLock / 60);
        return "This account is temporarily locked due to failed attempts. Try again in {$mins} minute(s).";
    }

    $user = find_user_by_identifier($identifier);

    if ($user && $user['role_name'] === ROLE_SUPER_ADMIN) {
        WhatsAppService::recordVerifyFailure($ipKey, 8, 900, 900);
        WhatsAppService::recordVerifyFailure($idKey, 5, 900, 900);
        log_audit('user', (int)$user['id'], 'login_failed', null, [
            'identifier' => substr($identifier, 0, 100),
            'ip' => $ip,
            'reason' => 'super_admin_password_blocked',
        ]);
        return 'Invalid email/mobile number or password.';
    }

    if (!$user || !password_verify($password, $user['password_hash'])) {
        WhatsAppService::recordVerifyFailure($ipKey, 8, 900, 900);
        WhatsAppService::recordVerifyFailure($idKey, 5, 900, 900);
        log_audit('user', $user ? (int)$user['id'] : null, 'login_failed', null, [
            'identifier' => substr($identifier, 0, 100),
            'ip' => $ip,
        ]);
        return 'Invalid email/mobile number or password.';
    }

    if ($user['status'] !== 'active' || ($user['staff_id'] !== null && $user['staff_status'] !== 'active')) {
        return 'This account is inactive. Contact your Super Admin.';
    }

    if ((int)$user['admin_panel_access'] !== 1) {
        return 'Your role does not have Admin Panel access. Contact your Super Admin.';
    }

    // Rehash password automatically if algorithm/cost upgraded
    if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
        db()->prepare("UPDATE users SET password_hash = ? WHERE id = ?")
            ->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
    }

    WhatsAppService::clearRateLimit($ipKey);
    WhatsAppService::clearRateLimit($idKey);

    if ($user['role_name'] === ROLE_SUPER_ADMIN) {
        $perms = all_permission_keys();
    } else {
        $decoded = json_decode((string)($user['permissions_json'] ?? ''), true);
        $perms = is_array($decoded) ? $decoded : default_permissions_for_role($user['role_name']);
    }

    $sessionPayload = [
        'id' => (int)$user['id'],
        'role_id' => (int)$user['role_id'],
        'name' => $user['name'],
        'email' => $user['email'],
        'phone' => $user['phone'],
        'status' => $user['status'],
        'session_version' => (int)$user['session_version'],
        'role_name' => $user['role_name'],
        'role_display' => $user['role_display'],
        'staff_id' => $user['staff_id'] ? (int)$user['staff_id'] : null,
        'permissions' => $perms,
    ];

    Session::login($sessionPayload);
    // Rotate CSRF token on privilege transition / login
    Session::remove('csrf_token');
    Session::csrfToken();

    db()->prepare("UPDATE users SET last_login_at = NOW() WHERE id = ?")->execute([$user['id']]);
    log_audit('user', (int)$user['id'], 'login', null, ['ip' => $ip]);

    return null; // success
}

const SUPER_ADMIN_LOGIN_PHONE = '9725340354';

/**
 * Send 6-digit WhatsApp OTP for Super Admin login (ONLY to authorized number 9725340354).
 */
function send_super_admin_login_otp(string $phoneInput): array
{
    require_once __DIR__ . '/services/WhatsAppService.php';

    $phone10 = normalize_login_phone($phoneInput);
    if ($phone10 !== SUPER_ADMIN_LOGIN_PHONE) {
        throw new RuntimeException('Unable to send OTP. Please check your registered mobile number.');
    }

    $ip = WhatsAppService::getClientIp();
    $existing = Session::get('_sa_otp_login');
    if ($existing && !empty($existing['sent_at']) && (time() - (int)$existing['sent_at']) < 30) {
        $wait = 30 - (time() - (int)$existing['sent_at']);
        throw new RuntimeException("Please wait {$wait} second(s) before requesting another OTP.");
    }

    WhatsAppService::consumeSendQuota(
        'sa_otp_send_ip_' . $ip,
        8,
        900,
        900,
        'Too many OTP requests from your IP. Please wait {wait} seconds.'
    );
    WhatsAppService::consumeSendQuota(
        'sa_otp_send_phone_' . $phone10,
        5,
        900,
        900,
        'Too many OTP requests for this number. Please wait {wait} seconds.'
    );

    $stmt = db()->prepare("
        SELECT u.id, u.name, u.status, r.name AS role_name
        FROM users u
        JOIN roles r ON r.id = u.role_id
        WHERE r.name = ? AND u.status = 'active'
        ORDER BY u.id ASC LIMIT 1
    ");
    $stmt->execute([ROLE_SUPER_ADMIN]);
    $saUser = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$saUser) {
        throw new RuntimeException('No active Super Admin account found.');
    }

    $otpCode = (string)random_int(100000, 999999);
    Session::set('_sa_otp_login', [
        'user_id' => (int)$saUser['id'],
        'phone' => $phone10,
        'otp_hash' => password_hash($otpCode, PASSWORD_DEFAULT),
        'sent_at' => time(),
        'expires_at' => time() + 300,
    ]);

    $res = WhatsAppService::sendSuperAdminLoginOtp($phone10, $otpCode, $saUser['name']);
    if (empty($res['success'])) {
        Session::remove('_sa_otp_login');
        throw new RuntimeException($res['message'] ?? 'Failed to send WhatsApp OTP. Check WhatsApp API settings.');
    }

    log_audit('user', (int)$saUser['id'], 'super_admin_otp_requested', null, [
        'phone' => $phone10,
        'ip' => $ip,
    ]);

    return [
        'phone' => $phone10,
        'masked' => WhatsAppService::maskPhone($phone10),
        'message' => '6-digit WhatsApp OTP sent to ' . WhatsAppService::maskPhone($phone10) . '. Valid for 5 minutes.',
    ];
}

/**
 * Verify Super Admin WhatsApp OTP and log in as Super Admin.
 */
function verify_super_admin_login_otp(string $phoneInput, string $otpCode): ?string
{
    require_once __DIR__ . '/services/WhatsAppService.php';

    $phone10 = normalize_login_phone($phoneInput);
    if ($phone10 !== SUPER_ADMIN_LOGIN_PHONE) {
        return 'Unauthorized mobile number.';
    }

    $otpCode = preg_replace('/\D+/', '', trim($otpCode));
    if (strlen($otpCode) !== 6) {
        return 'Please enter the 6-digit WhatsApp OTP.';
    }

    $ip = WhatsAppService::getClientIp();
    $ipKey = 'sa_otp_verify_ip_' . $ip;
    $lockRem = WhatsAppService::getLockoutRemaining($ipKey);
    if ($lockRem > 0) {
        $mins = (int)ceil($lockRem / 60);
        return "Too many failed OTP attempts. Please try again in {$mins} minute(s).";
    }

    $state = Session::get('_sa_otp_login');
    if (!$state || ($state['phone'] ?? '') !== $phone10) {
        return 'No active OTP session found. Please request a new WhatsApp OTP.';
    }
    if (time() > (int)($state['expires_at'] ?? 0)) {
        Session::remove('_sa_otp_login');
        return 'WhatsApp OTP has expired. Please request a new OTP.';
    }

    if (!password_verify($otpCode, (string)($state['otp_hash'] ?? ''))) {
        WhatsAppService::recordVerifyFailure($ipKey, 5, 600, 900);
        log_audit('user', (int)$state['user_id'], 'super_admin_otp_failed', null, ['ip' => $ip]);
        return 'Invalid WhatsApp OTP. Please check and try again.';
    }

    $stmt = db()->prepare("
        SELECT u.id, u.role_id, u.name, u.email, u.phone, u.status, u.session_version,
               r.name AS role_name, r.display_name AS role_display,
               r.admin_panel_access,
               s.id AS staff_id, s.status AS staff_status
        FROM users u
        JOIN roles r ON r.id = u.role_id
        LEFT JOIN staff s ON s.user_id = u.id
        WHERE u.id = ? AND r.name = ? AND u.status = 'active'
        LIMIT 1
    ");
    $stmt->execute([(int)$state['user_id'], ROLE_SUPER_ADMIN]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user || (int)$user['admin_panel_access'] !== 1) {
        return 'Super Admin account is inactive or unavailable.';
    }

    WhatsAppService::clearRateLimit($ipKey);
    WhatsAppService::clearRateLimit('sa_otp_send_ip_' . $ip);
    WhatsAppService::clearRateLimit('sa_otp_send_phone_' . $phone10);
    Session::remove('_sa_otp_login');

    $sessionPayload = [
        'id' => (int)$user['id'],
        'role_id' => (int)$user['role_id'],
        'name' => $user['name'],
        'email' => $user['email'],
        'phone' => $user['phone'],
        'status' => $user['status'],
        'session_version' => (int)$user['session_version'],
        'role_name' => $user['role_name'],
        'role_display' => $user['role_display'],
        'staff_id' => $user['staff_id'] ? (int)$user['staff_id'] : null,
        'permissions' => all_permission_keys(),
    ];

    Session::login($sessionPayload);
    Session::remove('csrf_token');
    Session::csrfToken();

    db()->prepare("UPDATE users SET last_login_at = NOW() WHERE id = ?")->execute([$user['id']]);
    log_audit('user', (int)$user['id'], 'login_super_admin_otp', null, ['ip' => $ip, 'phone' => $phone10]);

    return null;
}

function logout(): void
{
    if (isset($_SESSION['user'])) {
        log_audit('user', (int)$_SESSION['user']['id'], 'logout', null, null);
    }
    Session::logout();
}

/**
 * Write an audit log entry. old/new values should be associative arrays or null.
 */
function log_audit(string $entityType, ?int $entityId, string $action, ?array $old, ?array $new): void
{
    $userId = $_SESSION['user']['id'] ?? null;
    $stmt = db()->prepare(
        "INSERT INTO audit_logs (user_id, entity_type, entity_id, action, old_values, new_values, ip_address)
         VALUES (?, ?, ?, ?, ?, ?, ?)"
    );
    $stmt->execute([
        $userId,
        $entityType,
        $entityId,
        $action,
        $old ? json_encode($old, JSON_UNESCAPED_UNICODE) : null,
        $new ? json_encode($new, JSON_UNESCAPED_UNICODE) : null,
        $_SERVER['REMOTE_ADDR'] ?? null,
    ]);
}
