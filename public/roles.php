<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_permission('roles.manage');

$pdo = db();
$error = null;
$permGroups = get_permission_groups();
$permSubOptions = get_permission_sub_options();
$validPermKeys = all_permission_keys();

$editRole = null;
if (isset($_GET['edit']) && is_numeric($_GET['edit'])) {
    $stmt = $pdo->prepare("SELECT * FROM roles WHERE id = ? LIMIT 1");
    $stmt->execute([(int)$_GET['edit']]);
    $editRole = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($editRole && $editRole['name'] === ROLE_SUPER_ADMIN) {
        flash('error', 'Super Admin role always has full system access and cannot be modified.');
        redirect('public/roles.php');
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'save_role') {
            $roleId = (int)($_POST['role_id'] ?? 0);
            $rawName = strtolower(trim($_POST['name'] ?? ''));
            $slugName = preg_replace('/[^a-z0-9_]+/', '_', $rawName);
            $slugName = trim((string)$slugName, '_');
            $caption = trim($_POST['caption'] ?? '');
            $adminAccess = !empty($_POST['admin_panel_access']) ? 1 : 0;
            $postedPerms = $_POST['permissions'] ?? [];
            if (!is_array($postedPerms)) {
                $postedPerms = [];
            }
            // Whitelist against canonical permission keys only
            $cleanPerms = array_values(array_intersect($validPermKeys, array_map('strval', $postedPerms)));

            if ($slugName === '') {
                throw new InvalidArgumentException('Role Name is required (letters, numbers, underscores).');
            }
            if ($caption === '') {
                throw new InvalidArgumentException('Caption / Display Name is required (e.g. Financial Staff).');
            }

            if ($roleId > 0) {
                $existingStmt = $pdo->prepare("SELECT * FROM roles WHERE id = ? LIMIT 1");
                $existingStmt->execute([$roleId]);
                $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);
                if (!$existing) {
                    throw new RuntimeException('Role not found.');
                }
                if ($existing['name'] === ROLE_SUPER_ADMIN) {
                    throw new RuntimeException('Super Admin role cannot be modified.');
                }

                // System roles keep their canonical slug name
                $finalName = !empty($existing['is_system']) ? $existing['name'] : $slugName;
                if ($finalName !== $existing['name']) {
                    $dup = $pdo->prepare("SELECT id FROM roles WHERE name = ? AND id != ?");
                    $dup->execute([$finalName, $roleId]);
                    if ($dup->fetch()) {
                        throw new InvalidArgumentException("A role with name '{$finalName}' already exists.");
                    }
                }

                $pdo->prepare("
                    UPDATE roles
                    SET name = ?, display_name = ?, caption = ?, admin_panel_access = ?, permissions_json = ?
                    WHERE id = ?
                ")->execute([
                    $finalName,
                    $caption,
                    $caption,
                    $adminAccess,
                    json_encode($cleanPerms),
                    $roleId,
                ]);

                // Immediately invalidate/refresh sessions for all users holding this role
                bump_role_session_versions($roleId);

                log_audit('role', $roleId, 'update', ['name' => $existing['name']], [
                    'name' => $finalName,
                    'admin_panel_access' => $adminAccess,
                    'permissions_count' => count($cleanPerms),
                ]);
                flash('success', "Role '{$caption}' updated! Active staff sessions with this role have been refreshed.");
            } else {
                $dup = $pdo->prepare("SELECT id FROM roles WHERE name = ?");
                $dup->execute([$slugName]);
                if ($dup->fetch()) {
                    throw new InvalidArgumentException("A role with name '{$slugName}' already exists.");
                }

                $pdo->prepare("
                    INSERT INTO roles (name, display_name, caption, description, admin_panel_access, permissions_json, is_system)
                    VALUES (?, ?, ?, ?, ?, ?, 0)
                ")->execute([
                    $slugName,
                    $caption,
                    $caption,
                    $caption,
                    $adminAccess,
                    json_encode($cleanPerms),
                ]);
                $newId = (int)$pdo->lastInsertId();

                log_audit('role', $newId, 'create', null, [
                    'name' => $slugName,
                    'admin_panel_access' => $adminAccess,
                    'permissions_count' => count($cleanPerms),
                ]);
                flash('success', "New role '{$caption}' created successfully.");
            }

            redirect('public/roles.php');

        } elseif ($action === 'delete_role') {
            $roleId = (int)($_POST['role_id'] ?? 0);
            $roleStmt = $pdo->prepare("SELECT * FROM roles WHERE id = ? LIMIT 1");
            $roleStmt->execute([$roleId]);
            $role = $roleStmt->fetch(PDO::FETCH_ASSOC);
            if (!$role) {
                throw new RuntimeException('Role not found.');
            }
            if (!empty($role['is_system']) || in_array($role['name'], [ROLE_SUPER_ADMIN, ROLE_ADMIN, ROLE_STAFF], true)) {
                throw new RuntimeException('Built-in system roles cannot be deleted.');
            }
            $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role_id = ?");
            $cntStmt->execute([$roleId]);
            if ((int)$cntStmt->fetchColumn() > 0) {
                throw new RuntimeException('Cannot delete this role because users are currently assigned to it.');
            }

            $pdo->prepare("DELETE FROM roles WHERE id = ?")->execute([$roleId]);
            log_audit('role', $roleId, 'delete', ['name' => $role['name']], null);
            flash('success', "Role '{$role['display_name']}' deleted.");
            redirect('public/roles.php');
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$roles = $pdo->query("
    SELECT r.*,
           (SELECT COUNT(*) FROM users u WHERE u.role_id = r.id) AS users_count
    FROM roles r
    ORDER BY r.is_system DESC, r.id ASC
")->fetchAll(PDO::FETCH_ASSOC);

$selectedPerms = [];
if ($editRole) {
    $decoded = json_decode((string)($editRole['permissions_json'] ?? ''), true);
    $selectedPerms = is_array($decoded) ? $decoded : default_permissions_for_role($editRole['name']);
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['permissions']) && is_array($_POST['permissions'])) {
    $selectedPerms = $_POST['permissions'];
}

$formName = $editRole ? $editRole['name'] : ($_POST['name'] ?? '');
$formCaption = $editRole ? ($editRole['caption'] ?: $editRole['display_name']) : ($_POST['caption'] ?? '');
$formAdminAccess = $editRole ? ((int)$editRole['admin_panel_access'] === 1) : (isset($_POST['action']) ? !empty($_POST['admin_panel_access']) : true);

$pageTitle = 'Roles & Permissions';
require_once __DIR__ . '/../includes/layout_header.php';
?>

<style>
.perm-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 16px;
    margin-top: 14px;
}
@media (max-width: 1080px) { .perm-grid { grid-template-columns: repeat(2, 1fr); } }
@media (max-width: 680px)  { .perm-grid { grid-template-columns: 1fr; } }

.perm-card {
    background: var(--card-bg);
    border: 1px solid var(--border);
    border-top: 3px solid var(--primary);
    border-radius: var(--radius-lg);
    padding: 14px 16px;
    box-shadow: 0 1px 2px rgba(15, 23, 42, 0.03);
}
.perm-card-head {
    display: flex;
    align-items: center;
    gap: 9px;
    padding-bottom: 10px;
    margin-bottom: 10px;
    border-bottom: 1px solid var(--border);
    font-weight: 700;
    font-size: 13.5px;
    color: var(--text);
    cursor: pointer;
    user-select: none;
}
.perm-card-list {
    display: flex;
    flex-direction: column;
    gap: 8px;
}
.perm-item {
    display: flex;
    align-items: center;
    gap: 9px;
    font-size: 13px;
    color: var(--text-body);
    cursor: pointer;
    user-select: none;
    margin: 0;
}
.perm-item:hover { color: var(--primary-hover); }
.perm-card input[type="checkbox"] {
    width: 15px;
    height: 15px;
    accent-color: var(--primary);
    cursor: pointer;
    flex-shrink: 0;
}

/* Toggle Switch matching screenshot */
.switch-row {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-top: 6px;
}
.switch-toggle {
    position: relative;
    display: inline-block;
    width: 44px;
    height: 24px;
    flex-shrink: 0;
}
.switch-toggle input {
    opacity: 0;
    width: 0;
    height: 0;
}
.switch-slider {
    position: absolute;
    cursor: pointer;
    inset: 0;
    background-color: #cbd5e1;
    border-radius: 999px;
    transition: 0.2s;
}
.switch-slider:before {
    position: absolute;
    content: "";
    height: 18px;
    width: 18px;
    left: 3px;
    bottom: 3px;
    background-color: #fff;
    border-radius: 50%;
    transition: 0.2s;
    box-shadow: 0 1px 3px rgba(0,0,0,0.2);
}
.switch-toggle input:checked + .switch-slider {
    background-color: var(--primary);
}
.switch-toggle input:checked + .switch-slider:before {
    transform: translateX(20px);
}
.perm-item-wrap {
    display: flex;
    flex-direction: column;
}
.perm-item-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}
.perm-sub-toggle {
    background: #f1f5f9;
    border: 1px solid #cbd5e1;
    color: #334155;
    border-radius: 6px;
    font-size: 11px;
    font-weight: 600;
    padding: 2px 8px;
    cursor: pointer;
    white-space: nowrap;
}
.perm-sub-toggle:hover {
    background: #e2e8f0;
}
.perm-sub-list {
    margin: 4px 0 6px 22px;
    padding: 6px 10px;
    border-left: 2px solid #cbd5e1;
    background: #f8fafc;
    border-radius: 0 8px 8px 0;
    display: none;
    flex-direction: column;
    gap: 4px;
}
.perm-sub-list.open {
    display: flex;
}
</style>

<div class="page-header">
    <p class="page-header-subtitle">Create custom staff roles and control exact module &amp; action access across the Admin Panel.</p>
    <div class="action-group">
        <a href="<?= url('public/staff.php') ?>" class="btn btn-sm btn-secondary">Staff Directory</a>
        <a href="<?= url('public/users.php') ?>" class="btn btn-sm btn-secondary">User Management</a>
    </div>
</div>

<?php if ($error): ?><div class="flash flash-error"><?= e($error) ?></div><?php endif; ?>

<!-- Existing Roles List -->
<div class="card">
    <div class="card-header-bar">
        <div>
            <h2>Configured Roles</h2>
            <small class="muted">Click Edit on any role (except Super Admin) to customize staff permissions.</small>
        </div>
        <span class="badge badge-secondary"><?= count($roles) ?> roles</span>
    </div>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Caption</th>
                    <th>Role Key</th>
                    <th>Admin Access</th>
                    <th>Permissions</th>
                    <th>Users</th>
                    <th class="text-right">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($roles as $r):
                    $isSuper = ($r['name'] === ROLE_SUPER_ADMIN);
                    $rPerms = $isSuper ? $validPermKeys : (json_decode((string)($r['permissions_json'] ?? ''), true) ?: []);
                ?>
                <tr>
                    <td style="font-weight:700; color:var(--text);">
                        <?= e($r['caption'] ?: $r['display_name']) ?>
                        <?php if (!empty($r['is_system'])): ?>
                            <span class="badge badge-gray" style="margin-left:6px;">System</span>
                        <?php endif; ?>
                    </td>
                    <td><code><?= e($r['name']) ?></code></td>
                    <td>
                        <?php if ((int)$r['admin_panel_access'] === 1): ?>
                            <span class="badge badge-green">Enabled</span>
                        <?php else: ?>
                            <span class="badge badge-red">Blocked</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($isSuper): ?>
                            <span class="badge badge-purple">All Permissions (Full)</span>
                        <?php else: ?>
                            <span class="badge badge-secondary"><?= count($rPerms) ?> / <?= count($validPermKeys) ?></span>
                        <?php endif; ?>
                    </td>
                    <td><?= (int)$r['users_count'] ?></td>
                    <td class="text-right" style="white-space:nowrap;">
                        <?php if (!$isSuper): ?>
                            <a href="<?= url('public/roles.php?edit=' . (int)$r['id'] . '#roleFormCard') ?>" class="btn btn-sm btn-secondary">Edit Permissions</a>
                            <?php if (empty($r['is_system']) && (int)$r['users_count'] === 0): ?>
                                <form method="post" style="display:inline;margin:0;" onsubmit="return confirm('Delete this custom role?');">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="delete_role">
                                    <input type="hidden" name="role_id" value="<?= (int)$r['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                                </form>
                            <?php endif; ?>
                        <?php else: ?>
                            <span class="muted" style="font-size:12px;">Locked</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Create / Edit Role Card (Screenshot-inspired layout) -->
<div class="card" id="roleFormCard">
    <div class="card-header-bar">
        <div>
            <h2><?= $editRole ? 'Edit Role: ' . e($editRole['display_name']) : 'New Role' ?></h2>
            <small class="muted"><?= $editRole ? 'Update role permissions. Changes apply immediately to all staff with this role.' : 'Create a new role and choose which modules & actions it can access.' ?></small>
        </div>
        <?php if ($editRole): ?>
            <a href="<?= url('public/roles.php') ?>" class="btn btn-sm btn-secondary">+ Create New Role</a>
        <?php endif; ?>
    </div>

    <form method="post" action="">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_role">
        <input type="hidden" name="role_id" value="<?= $editRole ? (int)$editRole['id'] : 0 ?>">

        <div class="row" style="max-width: 720px;">
            <div class="form-group col-full">
                <label for="role_name">Name *</label>
                <input type="text" id="role_name" name="name" required
                       value="<?= e($formName) ?>"
                       <?= ($editRole && !empty($editRole['is_system'])) ? 'readonly style="background:var(--bg);"' : '' ?>
                       oninput="this.value=this.value.toLowerCase().replace(/[^a-z0-9_]+/g,'_')"
                       placeholder="e.g. financial_staff">
                <small class="muted" style="display:block; margin-top:4px;">The title must be distinctive. Use underline (_) instead of a space.</small>
            </div>

            <div class="form-group col-full">
                <label for="role_caption">Caption *</label>
                <input type="text" id="role_caption" name="caption" required
                       value="<?= e($formCaption) ?>"
                       placeholder="E.g. Financial Staff">
            </div>

            <div class="form-group col-full">
                <div class="switch-row">
                    <label class="switch-toggle">
                        <input type="checkbox" name="admin_panel_access" value="1" <?= $formAdminAccess ? 'checked' : '' ?>>
                        <span class="switch-slider"></span>
                    </label>
                    <div>
                        <div style="font-weight:600; font-size:13.5px; color:var(--text);">Admin Panel Access</div>
                        <small class="muted">Turn it on for creating admins or staff who can log into the portal.</small>
                    </div>
                </div>
            </div>
        </div>

        <hr style="border:none; border-top:1px solid var(--border); margin:18px 0;">

        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
            <div>
                <h3 style="margin:0; font-size:15px;">Permissions</h3>
                <small class="muted">Check menus, sub-menus, and actions that you want to permit the user.</small>
            </div>
            <div class="action-group">
                <button type="button" class="btn btn-sm btn-secondary" onclick="toggleAllPermissions(true)">Check All</button>
                <button type="button" class="btn btn-sm btn-secondary" onclick="toggleAllPermissions(false)">Uncheck All</button>
            </div>
        </div>

        <div class="perm-grid">
            <?php foreach ($permGroups as $groupKey => $group): ?>
                <div class="perm-card" data-group="<?= e($groupKey) ?>">
                    <label class="perm-card-head">
                        <input type="checkbox" class="group-master-cb" data-group="<?= e($groupKey) ?>" onchange="toggleGroupPermissions('<?= e($groupKey) ?>', this.checked)">
                        <span><?= e($group['title']) ?></span>
                    </label>
                    <div class="perm-card-list">
                        <?php foreach ($group['items'] as $permKey => $permLabel):
                            $subCfg = $permSubOptions[$permKey] ?? null;
                            $subItems = $subCfg ? $subCfg['items'] : [];
                            $requiresParent = $subCfg ? !empty($subCfg['requires_parent']) : true;
                            $hasCheckedChild = false;
                            foreach (array_keys($subItems) as $ck) {
                                if (in_array($ck, $selectedPerms, true)) {
                                    $hasCheckedChild = true;
                                    break;
                                }
                            }
                            $parentChecked = in_array($permKey, $selectedPerms, true);
                        ?>
                            <div class="perm-item-wrap">
                                <div class="perm-item-row">
                                    <label class="perm-item" style="flex:1;">
                                        <input type="checkbox"
                                               class="perm-item-cb <?= $subItems ? 'perm-parent-cb' : '' ?>"
                                               data-group="<?= e($groupKey) ?>"
                                               data-perm-key="<?= e($permKey) ?>"
                                               data-requires-parent="<?= $requiresParent ? '1' : '0' ?>"
                                               name="permissions[]"
                                               value="<?= e($permKey) ?>"
                                               <?= $parentChecked ? 'checked' : '' ?>
                                               onchange="onParentPermChange('<?= e($groupKey) ?>', '<?= e($permKey) ?>', this.checked)">
                                        <span><?= e($permLabel) ?></span>
                                    </label>
                                    <?php if ($subItems): ?>
                                        <button type="button" class="perm-sub-toggle" data-sub-btn="<?= e($permKey) ?>" onclick="toggleSubOptions('<?= e($permKey) ?>')">
                                            <?= $hasCheckedChild ? '▾' : '▸' ?> Sub (<?= count($subItems) ?>)
                                        </button>
                                    <?php endif; ?>
                                </div>
                                <?php if ($subItems): ?>
                                    <div class="perm-sub-list <?= $hasCheckedChild ? 'open' : '' ?>" id="sub-list-<?= e($permKey) ?>">
                                        <?php foreach ($subItems as $childKey => $childLabel):
                                            $childChecked = in_array($childKey, $selectedPerms, true) || (!$requiresParent && $parentChecked);
                                        ?>
                                            <label class="perm-item" style="font-size:12.5px;">
                                                <input type="checkbox"
                                                       class="perm-item-cb perm-child-cb"
                                                       data-group="<?= e($groupKey) ?>"
                                                       data-parent-key="<?= e($permKey) ?>"
                                                       data-requires-parent="<?= $requiresParent ? '1' : '0' ?>"
                                                       name="permissions[]"
                                                       value="<?= e($childKey) ?>"
                                                       <?= $childChecked ? 'checked' : '' ?>
                                                       onchange="onChildPermChange('<?= e($groupKey) ?>', '<?= e($permKey) ?>')">
                                                <span><?= e($childLabel) ?></span>
                                            </label>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <div style="margin-top:20px; display:flex; gap:10px;">
            <button type="submit" class="btn" style="min-width:140px;">Save Role</button>
            <?php if ($editRole): ?>
                <a href="<?= url('public/roles.php') ?>" class="btn btn-secondary">Cancel</a>
            <?php endif; ?>
        </div>
    </form>
</div>

<script>
function toggleSubOptions(parentKey) {
    var list = document.getElementById('sub-list-' + parentKey);
    var btn = document.querySelector('[data-sub-btn="' + parentKey + '"]');
    if (!list) return;
    var isOpen = list.classList.toggle('open');
    if (btn) {
        btn.textContent = (isOpen ? '▾' : '▸') + btn.textContent.slice(1);
    }
}

function onParentPermChange(groupKey, parentKey, checked) {
    var children = document.querySelectorAll('.perm-child-cb[data-parent-key="' + parentKey + '"]');
    if (children.length > 0) {
        var parentEl = document.querySelector('.perm-parent-cb[data-perm-key="' + parentKey + '"]');
        var reqParent = parentEl && parentEl.getAttribute('data-requires-parent') === '1';
        if (!reqParent || !checked) {
            children.forEach(function(c) { c.checked = checked; });
        }
        if (checked) {
            var list = document.getElementById('sub-list-' + parentKey);
            var btn = document.querySelector('[data-sub-btn="' + parentKey + '"]');
            if (list && !list.classList.contains('open')) {
                list.classList.add('open');
                if (btn) btn.textContent = '▾' + btn.textContent.slice(1);
            }
        }
    }
    syncGroupMasterState(groupKey);
}

function onChildPermChange(groupKey, parentKey) {
    var parentEl = document.querySelector('.perm-parent-cb[data-perm-key="' + parentKey + '"]');
    var children = Array.from(document.querySelectorAll('.perm-child-cb[data-parent-key="' + parentKey + '"]'));
    if (parentEl && children.length > 0) {
        var reqParent = parentEl.getAttribute('data-requires-parent') === '1';
        var checkedCount = children.filter(function(c) { return c.checked; }).length;
        if (reqParent) {
            if (checkedCount > 0) parentEl.checked = true;
            parentEl.indeterminate = false;
        } else {
            parentEl.checked = (checkedCount === children.length);
            parentEl.indeterminate = (checkedCount > 0 && checkedCount < children.length);
        }
    }
    syncGroupMasterState(groupKey);
}

function toggleGroupPermissions(groupKey, checked) {
    document.querySelectorAll('.perm-item-cb[data-group="' + groupKey + '"]').forEach(function(cb) {
        cb.checked = checked;
        cb.indeterminate = false;
    });
    syncGroupMasterState(groupKey);
}

function syncGroupMasterState(groupKey) {
    var items = Array.from(document.querySelectorAll('.perm-item-cb[data-group="' + groupKey + '"]'));
    var master = document.querySelector('.group-master-cb[data-group="' + groupKey + '"]');
    if (!master || items.length === 0) return;
    var checkedCount = items.filter(function(c) { return c.checked; }).length;
    master.checked = (checkedCount === items.length);
    master.indeterminate = (checkedCount > 0 && checkedCount < items.length);
}

function toggleAllPermissions(checked) {
    document.querySelectorAll('.perm-item-cb').forEach(function(cb) {
        cb.checked = checked;
        cb.indeterminate = false;
    });
    document.querySelectorAll('.group-master-cb').forEach(function(m) {
        syncGroupMasterState(m.getAttribute('data-group'));
    });
}

document.addEventListener('DOMContentLoaded', function() {
    document.querySelectorAll('.perm-parent-cb').forEach(function(p) {
        var pk = p.getAttribute('data-perm-key');
        var gk = p.getAttribute('data-group');
        if (p.getAttribute('data-requires-parent') === '0') {
            onChildPermChange(gk, pk);
        }
    });
    document.querySelectorAll('.group-master-cb').forEach(function(m) {
        syncGroupMasterState(m.getAttribute('data-group'));
    });
});
</script>

<?php require_once __DIR__ . '/../includes/layout_footer.php'; ?>
