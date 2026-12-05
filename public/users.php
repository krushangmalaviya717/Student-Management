<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/StaffService.php';
require_permission('users.manage');

$pdo = db();
$error = null;
$actorIsSuper = is_super_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        $action = $_POST['action'] ?? '';
        if ($action === 'create_user') {
            $name = trim($_POST['name'] ?? '');
            $email = trim($_POST['email'] ?? '') ?: null;
            $rawPhone = trim($_POST['phone'] ?? '');
            $phone10 = $rawPhone !== '' ? normalize_login_phone($rawPhone) : null;
            $password = $_POST['password'] ?? '';
            $roleId = (int)($_POST['role_id'] ?? 0);

            if ($name === '') {
                throw new InvalidArgumentException('Full name is required.');
            }
            if ($email === null && $phone10 === null) {
                throw new InvalidArgumentException('Please enter either an Email Address or a valid 10-digit Mobile Number.');
            }
            if ($rawPhone !== '' && $phone10 === null) {
                throw new InvalidArgumentException('Please enter a valid 10-digit mobile number.');
            }
            $strengthErr = validate_password_strength($password);
            if ($strengthErr !== null) {
                throw new InvalidArgumentException($strengthErr);
            }

            $roleStmt = $pdo->prepare("SELECT id, name FROM roles WHERE id = ? LIMIT 1");
            $roleStmt->execute([$roleId]);
            $targetRole = $roleStmt->fetch(PDO::FETCH_ASSOC);
            if (!$targetRole) {
                throw new InvalidArgumentException('Selected role does not exist.');
            }
            if ($targetRole['name'] === ROLE_SUPER_ADMIN) {
                throw new RuntimeException('Additional Super Admin accounts cannot be created.');
            }

            if ($email !== null) {
                $chk = $pdo->prepare("SELECT id FROM users WHERE LOWER(email) = LOWER(?) LIMIT 1");
                $chk->execute([$email]);
                if ($chk->fetch()) {
                    throw new InvalidArgumentException('That email address is already registered.');
                }
            }
            if ($phone10 !== null) {
                $chk = $pdo->prepare("SELECT id FROM users WHERE RIGHT(REPLACE(REPLACE(REPLACE(COALESCE(phone,''), ' ', ''), '-', ''), '+', ''), 10) = ? LIMIT 1");
                $chk->execute([$phone10]);
                if ($chk->fetch()) {
                    throw new InvalidArgumentException('That mobile number is already registered.');
                }
            }

            $stmt = $pdo->prepare("INSERT INTO users (role_id, name, email, phone, password_hash, status) VALUES (?,?,?,?,?,'active')");
            $stmt->execute([
                $roleId,
                $name,
                $email,
                $phone10,
                password_hash($password, PASSWORD_DEFAULT),
            ]);
            log_audit('user', (int)$pdo->lastInsertId(), 'create', null, ['email' => $email, 'phone' => $phone10, 'role_id' => $roleId]);
            StaffService::syncAdminUsersToStaff();
            flash('success', 'User created successfully.');

        } elseif ($action === 'toggle_status') {
            $uid = (int)($_POST['user_id'] ?? 0);
            if ($uid === (int)current_user()['id']) {
                throw new RuntimeException('You cannot deactivate your own account.');
            }
            $uStmt = $pdo->prepare("SELECT u.id, r.name AS role_name FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ? LIMIT 1");
            $uStmt->execute([$uid]);
            $targetUser = $uStmt->fetch(PDO::FETCH_ASSOC);
            if (!$targetUser) {
                throw new RuntimeException('User not found.');
            }
            if ($targetUser['role_name'] === ROLE_SUPER_ADMIN && !$actorIsSuper) {
                throw new RuntimeException('Only Super Admin can modify a Super Admin account.');
            }

            $pdo->prepare("UPDATE users SET status = IF(status='active','inactive','active'), session_version = session_version + 1 WHERE id = ?")->execute([$uid]);
            $pdo->prepare("UPDATE staff s JOIN users u ON u.id = s.user_id SET s.status = u.status WHERE u.id = ?")->execute([$uid]);
            log_audit('user', $uid, 'toggle_status', null, null);
            flash('success', 'User status updated and active sessions refreshed.');

        } elseif ($action === 'change_role') {
            $uid = (int)($_POST['user_id'] ?? 0);
            $newRoleId = (int)($_POST['role_id'] ?? 0);
            if ($uid === (int)current_user()['id']) {
                throw new RuntimeException('You cannot change your own role.');
            }
            $uStmt = $pdo->prepare("SELECT u.id, r.name AS role_name FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ? LIMIT 1");
            $uStmt->execute([$uid]);
            $targetUser = $uStmt->fetch(PDO::FETCH_ASSOC);
            if (!$targetUser) {
                throw new RuntimeException('User not found.');
            }
            $rStmt = $pdo->prepare("SELECT id, name, display_name FROM roles WHERE id = ? LIMIT 1");
            $rStmt->execute([$newRoleId]);
            $newRole = $rStmt->fetch(PDO::FETCH_ASSOC);
            if (!$newRole) {
                throw new InvalidArgumentException('Invalid role selected.');
            }
            if ($targetUser['role_name'] === ROLE_SUPER_ADMIN && !$actorIsSuper) {
                throw new RuntimeException('Only Super Admin can modify a Super Admin account.');
            }
            if ($newRole['name'] === ROLE_SUPER_ADMIN) {
                throw new RuntimeException('Cannot promote another user to Super Admin.');
            }

            $pdo->prepare("UPDATE users SET role_id = ?, session_version = session_version + 1 WHERE id = ?")->execute([$newRoleId, $uid]);
            log_audit('user', $uid, 'change_role', ['old_role' => $targetUser['role_name']], ['new_role' => $newRole['name']]);
            flash('success', "User role updated to {$newRole['display_name']}.");
        }
        redirect('public/users.php');
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$users = $pdo->query("SELECT u.*, r.display_name AS role_display, r.name AS role_name FROM users u JOIN roles r ON r.id = u.role_id ORDER BY u.created_at DESC")->fetchAll(PDO::FETCH_ASSOC);
$roles = $pdo->query("SELECT * FROM roles ORDER BY is_system DESC, id ASC")->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'User Management';
require_once __DIR__ . '/../includes/layout_header.php';
?>

<!-- Page Header -->
<div class="page-header">
    <div>
        <p class="page-header-subtitle">Create admin &amp; staff login accounts (Email or Mobile), assign roles, and manage access.</p>
    </div>
    <?php if (has_permission('roles.manage')): ?>
    <div class="action-group">
        <a href="<?= url('public/roles.php') ?>" class="btn btn-sm btn-secondary">Manage Roles &amp; Permissions</a>
    </div>
    <?php endif; ?>
</div>

<?php if ($error): ?><div class="flash flash-error"><?= e($error) ?></div><?php endif; ?>

<!-- Add User Card -->
<div class="card">
    <div class="card-header-bar">
        <div>
            <h2>Add User</h2>
            <p class="muted" style="margin: 2px 0 0; font-size: 12.5px;">Create a new administrator or staff portal account (login works with Email or Mobile Number).</p>
        </div>
    </div>

    <form method="post" class="row">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="create_user">

        <div class="form-group">
            <label for="usr_name">Full Name *</label>
            <input type="text" id="usr_name" name="name" required placeholder="e.g. Priya Shah">
        </div>
        <div class="form-group">
            <label for="usr_phone">10-Digit Mobile Number</label>
            <input type="text" id="usr_phone" name="phone" maxlength="10" pattern="\d{10}" inputmode="numeric"
                   oninput="this.value=this.value.replace(/\D/g,'').slice(0,10)"
                   placeholder="98XXXXXXXX">
        </div>
        <div class="form-group">
            <label for="usr_email">Email Address (Optional if Mobile set)</label>
            <input type="email" id="usr_email" name="email" placeholder="user@example.com">
        </div>
        <div class="form-group">
            <label for="usr_password">Strong Password *</label>
            <input type="password" id="usr_password" name="password" required minlength="8" maxlength="128" placeholder="Min 8 chars, letters + numbers">
        </div>
        <div class="form-group">
            <label for="usr_role">Role *</label>
            <select id="usr_role" name="role_id">
                <?php foreach ($roles as $r): ?>
                    <?php if ($r['name'] === ROLE_SUPER_ADMIN) continue; ?>
                    <option value="<?= (int)$r['id'] ?>"><?= e($r['display_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="form-actions col-full" style="margin-top: 4px;">
            <button class="btn" type="submit">Create User</button>
        </div>
    </form>
</div>

<!-- System Users Table -->
<div class="card">
    <div class="card-header-bar">
        <div>
            <h2>System Users</h2>
        </div>
        <span class="badge badge-secondary"><?= count($users) ?> user<?= count($users) === 1 ? '' : 's' ?></span>
    </div>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Email / Mobile</th>
                    <th>Role</th>
                    <th>Status</th>
                    <th>Last Login</th>
                    <th class="text-right">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$users): ?>
                    <tr>
                        <td colspan="6" class="muted" style="text-align: center; padding: 30px;">No users found.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($users as $u): ?>
                        <?php
                        $isSelf = ((int)$u['id'] === (int)current_user()['id']);
                        $isTargetSuper = ($u['role_name'] === ROLE_SUPER_ADMIN);
                        $canEditTarget = !$isSelf && (!$isTargetSuper || $actorIsSuper);
                        ?>
                        <tr>
                            <td style="font-weight: 600; color: var(--text);">
                                <?= e($u['name']) ?>
                                <?php if ($isSelf): ?>
                                    <span class="badge badge-purple" style="margin-left: 6px;">You</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($isTargetSuper): ?>
                                    <div style="font-weight: 600; color: var(--text);">
                                        📱 <?= e(SUPER_ADMIN_LOGIN_PHONE) ?>
                                        <span class="badge badge-green" style="margin-left: 4px; font-size: 10.5px;">WhatsApp OTP Only</span>
                                    </div>
                                    <?php if (!empty($u['email'])): ?>
                                        <div class="muted" style="font-size:11.5px;"><?= e($u['email']) ?> (Email login disabled)</div>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <div><?= $u['email'] ? e($u['email']) : '<span class="muted">-</span>' ?></div>
                                    <?php if (!empty($u['phone'])): ?>
                                        <div class="muted" style="font-size:12px;">📱 <?= e($u['phone']) ?></div>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($canEditTarget): ?>
                                    <form method="post" style="display:inline-flex; gap:6px; align-items:center; margin:0;">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="change_role">
                                        <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                        <select name="role_id" onchange="this.form.submit()" style="padding:4px 8px; font-size:12px; height:auto;">
                                            <?php foreach ($roles as $r): ?>
                                                <?php if ($r['name'] === ROLE_SUPER_ADMIN && !$actorIsSuper) continue; ?>
                                                <option value="<?= (int)$r['id'] ?>" <?= (int)$r['id'] === (int)$u['role_id'] ? 'selected' : '' ?>><?= e($r['display_name']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </form>
                                <?php else: ?>
                                    <span class="badge badge-gray"><?= e($u['role_display']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge badge-<?= $u['status'] === 'active' ? 'green' : 'red' ?>">
                                    <?= ucfirst($u['status']) ?>
                                </span>
                            </td>
                            <td style="font-variant-numeric: tabular-nums; color: var(--muted);">
                                <?= $u['last_login_at'] ? format_date($u['last_login_at']) : 'Never' ?>
                            </td>
                            <td class="text-right" style="white-space: nowrap;">
                                <form method="post" style="display: inline; margin: 0;">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="toggle_status">
                                    <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                    <button class="btn btn-sm btn-secondary" type="submit" <?= !$canEditTarget ? 'disabled' : '' ?>>
                                        <?= $u['status'] === 'active' ? 'Deactivate' : 'Activate' ?>
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/layout_footer.php'; ?>
