<?php
/**
 * StaffService
 * Business logic for Staff & Teacher management, batch assignments, and user credentials.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/../auth.php';

class StaffService
{
    private static bool $scheduleColumnsChecked = false;
    private static bool $usersSynced = false;

    /**
     * Automatically sync any Admin/Staff panel users (from `users` + `roles`)
     * into the `staff` table so they appear in Staff Directory & Attendance
     * without requiring manual duplicate entry.
     */
    public static function syncAdminUsersToStaff(): void
    {
        if (self::$usersSynced) {
            return;
        }
        self::$usersSynced = true;
        self::ensureScheduleColumns();

        $pdo = db();
        $rows = $pdo->query("
            SELECT u.id, u.name, u.phone, u.email, u.status, r.display_name AS role_display
            FROM users u
            JOIN roles r ON r.id = u.role_id
            WHERE r.admin_panel_access = 1
              AND r.name != 'super_admin'
              AND NOT EXISTS (SELECT 1 FROM staff s WHERE s.user_id = u.id)
        ")->fetchAll(PDO::FETCH_ASSOC);

        if (empty($rows)) {
            return;
        }

        $findByPhone = $pdo->prepare("
            SELECT id FROM staff
            WHERE user_id IS NULL
              AND phone != ''
              AND RIGHT(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+', ''), 10) = ?
            LIMIT 1
        ");
        $linkStmt = $pdo->prepare("UPDATE staff SET user_id = ?, email = COALESCE(email, ?), status = ? WHERE id = ?");
        $insStmt = $pdo->prepare("
            INSERT INTO staff (user_id, name, phone, email, designation, status)
            VALUES (?, ?, ?, ?, ?, ?)
        ");

        foreach ($rows as $u) {
            $phone10 = normalize_login_phone((string)($u['phone'] ?? ''));
            $matchedId = 0;
            if ($phone10) {
                $findByPhone->execute([$phone10]);
                $matchedId = (int)$findByPhone->fetchColumn();
            }
            if ($matchedId > 0) {
                $linkStmt->execute([(int)$u['id'], $u['email'] ?: null, $u['status'] ?: 'active', $matchedId]);
            } else {
                $insStmt->execute([
                    (int)$u['id'],
                    $u['name'],
                    $phone10 ?: (string)($u['phone'] ?? ''),
                    $u['email'] ?: null,
                    $u['role_display'] ?: 'Staff',
                    $u['status'] ?: 'active',
                ]);
            }
        }
    }

    /**
     * Ensure duty_type, shift_in_time, shift_out_time columns exist on staff table.
     */
    public static function ensureScheduleColumns(): void
    {
        if (self::$scheduleColumnsChecked) {
            return;
        }
        $pdo = db();
        $chk = $pdo->query("SHOW COLUMNS FROM staff LIKE 'duty_type'")->fetch();
        if (!$chk) {
            $pdo->exec("
                ALTER TABLE staff
                    ADD COLUMN duty_type ENUM('full_day','half_day') NOT NULL DEFAULT 'full_day' AFTER salary_type,
                    ADD COLUMN shift_in_time TIME DEFAULT NULL AFTER duty_type,
                    ADD COLUMN shift_out_time TIME DEFAULT NULL AFTER shift_in_time
            ");
        }
        $chkPin = $pdo->query("SHOW COLUMNS FROM staff LIKE 'punch_pin'")->fetch();
        if (!$chkPin) {
            $pdo->exec("
                ALTER TABLE staff
                    ADD COLUMN punch_pin VARCHAR(10) DEFAULT NULL AFTER shift_out_time,
                    ADD COLUMN punch_device_token VARCHAR(64) DEFAULT NULL AFTER punch_pin
            ");
        }
        self::$scheduleColumnsChecked = true;
    }

    /**
     * Normalize HTML time input (HH:MM or HH:MM:SS) to HH:MM:SS or null.
     */
    private static function normalizeTimeInput(?string $time): ?string
    {
        $time = trim((string)$time);
        if ($time === '') {
            return null;
        }
        if (preg_match('/^(\d{2}):(\d{2})(?::(\d{2}))?$/', $time, $m)) {
            $h = (int)$m[1];
            $i = (int)$m[2];
            $s = isset($m[3]) ? (int)$m[3] : 0;
            if ($h >= 0 && $h <= 23 && $i >= 0 && $i <= 59 && $s >= 0 && $s <= 59) {
                return sprintf('%02d:%02d:%02d', $h, $i, $s);
            }
        }
        return null;
    }

    /**
     * Get list of staff with optional filtering
     */
    public static function getAllStaff(?string $status = null, ?int $batchId = null, ?string $search = null): array
    {
        self::syncAdminUsersToStaff();
        $pdo = db();
        $params = [];
        $where = [];

        if ($status && in_array($status, ['active', 'inactive'], true)) {
            $where[] = "s.status = ?";
            $params[] = $status;
        }

        if ($batchId && $batchId > 0) {
            $where[] = "EXISTS (SELECT 1 FROM staff_batches sb WHERE sb.staff_id = s.id AND sb.batch_id = ?)";
            $params[] = $batchId;
        }

        if ($search !== null && trim($search) !== '') {
            $term = '%' . trim($search) . '%';
            $where[] = "(s.name LIKE ? OR s.phone LIKE ? OR s.email LIKE ? OR s.designation LIKE ? OR s.specialization LIKE ?)";
            $params[] = $term;
            $params[] = $term;
            $params[] = $term;
            $params[] = $term;
            $params[] = $term;
        }

        $whereClause = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';

        $sql = "SELECT s.*, 
                       u.email AS user_email, 
                       u.status AS user_status, 
                       u.role_id AS user_role_id,
                       r.display_name AS user_role_display,
                       u.last_login_at
                FROM staff s
                LEFT JOIN users u ON u.id = s.user_id
                LEFT JOIN roles r ON r.id = u.role_id
                {$whereClause}
                ORDER BY s.status ASC, s.name ASC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $staffList = $stmt->fetchAll();

        // Fetch batch assignments for all staff
        if (!empty($staffList)) {
            $staffIds = array_column($staffList, 'id');
            $inClause = implode(',', array_map('intval', $staffIds));

            $batchStmt = $pdo->query("
                SELECT sb.staff_id, b.id AS batch_id, b.name AS batch_name, b.start_time, b.end_time, b.batch_days, b.capacity
                FROM staff_batches sb
                JOIN batches b ON b.id = sb.batch_id
                WHERE sb.staff_id IN ({$inClause})
                ORDER BY b.start_time ASC
            ");
            $assignments = $batchStmt->fetchAll();

            $batchMap = [];
            foreach ($assignments as $row) {
                $batchMap[$row['staff_id']][] = $row;
            }

            foreach ($staffList as &$st) {
                $st['batches'] = $batchMap[$st['id']] ?? [];
                $batchNames = array_map(function($b) {
                    return $b['batch_name'];
                }, $st['batches']);
                $st['batch_names_str'] = !empty($batchNames) ? implode(', ', $batchNames) : 'કોઈ બેચ ફાળવેલ નથી';
            }
            unset($st);
        }

        return $staffList;
    }

    /**
     * Get single staff member by ID with batch assignments
     */
    public static function getStaffById(int $id): ?array
    {
        self::ensureScheduleColumns();
        $pdo = db();
        $stmt = $pdo->prepare("
            SELECT s.*, 
                   u.email AS user_email, 
                   u.status AS user_status, 
                   u.role_id AS user_role_id,
                   r.display_name AS user_role_display,
                   u.last_login_at
            FROM staff s
            LEFT JOIN users u ON u.id = s.user_id
            LEFT JOIN roles r ON r.id = u.role_id
            WHERE s.id = ?
        ");
        $stmt->execute([$id]);
        $staff = $stmt->fetch();

        if (!$staff) {
            return null;
        }

        $bStmt = $pdo->prepare("SELECT batch_id FROM staff_batches WHERE staff_id = ?");
        $bStmt->execute([$id]);
        $staff['batch_ids'] = $bStmt->fetchAll(PDO::FETCH_COLUMN);

        return $staff;
    }

    /**
     * Create a new staff member
     */
    public static function createStaff(array $data, int $actorId): int
    {
        self::ensureScheduleColumns();
        $pdo = db();
        $pdo->beginTransaction();

        try {
            $name = trim($data['name'] ?? '');
            $phone = trim($data['phone'] ?? '');
            $email = trim($data['email'] ?? '') ?: null;
            $designation = trim($data['designation'] ?? 'Teacher');
            $specialization = trim($data['specialization'] ?? '') ?: null;
            $joiningDate = !empty($data['joining_date']) ? $data['joining_date'] : date('Y-m-d');
            $salary = isset($data['salary']) && is_numeric($data['salary']) ? (float)$data['salary'] : 0.00;
            $salaryType = in_array($data['salary_type'] ?? '', ['monthly', 'per_day', 'per_hour']) ? $data['salary_type'] : 'monthly';
            $dutyType = in_array($data['duty_type'] ?? '', ['full_day', 'half_day'], true) ? $data['duty_type'] : 'full_day';
            $shiftInTime = self::normalizeTimeInput($data['shift_in_time'] ?? null);
            $shiftOutTime = self::normalizeTimeInput($data['shift_out_time'] ?? null);
            $punchPinRaw = preg_replace('/\D/', '', (string)($data['punch_pin'] ?? ''));
            $punchPin = ($punchPinRaw !== '') ? substr($punchPinRaw, 0, 6) : null;
            $address = trim($data['address'] ?? '') ?: null;
            $emergencyContact = trim($data['emergency_contact'] ?? '') ?: null;
            $status = in_array($data['status'] ?? '', ['active', 'inactive'], true) ? $data['status'] : 'active';
            $notes = trim($data['notes'] ?? '') ?: null;

            if ($shiftInTime && $shiftOutTime && strtotime($shiftOutTime) <= strtotime($shiftInTime)) {
                throw new InvalidArgumentException('Shift Out Time must be after Shift In Time.');
            }

            if (empty($name)) {
                throw new InvalidArgumentException('સ્ટાફનું નામ દાખલ કરવું ફરજિયાત છે.');
            }
            if (empty($phone)) {
                throw new InvalidArgumentException('મોબાઇલ નંબર દાખલ કરવો ફરજિયાત છે.');
            }

            $userId = null;
            $createLogin = !empty($data['create_login']);
            $password = $data['password'] ?? '';

            if ($createLogin) {
                $phone10 = normalize_login_phone($phone);
                if (empty($email) && !$phone10) {
                    throw new InvalidArgumentException('સિસ્ટમ લોગિન માટે 10 અંકનો મોબાઇલ નંબર અથવા ઈમેલ આપવો જરૂરી છે.');
                }
                $strengthErr = validate_password_strength($password);
                if ($strengthErr !== null) {
                    throw new InvalidArgumentException($strengthErr);
                }

                // Check if email already used in users table
                if ($email) {
                    $uStmt = $pdo->prepare("SELECT id FROM users WHERE email = ?");
                    $uStmt->execute([$email]);
                    if ($uStmt->fetch()) {
                        throw new InvalidArgumentException("આ ઈમેલ ({$email}) પર પહેલેથી યુઝર એકાઉન્ટ ઉપલબ્ધ છે.");
                    }
                }
                // Check if phone already used in users table
                if ($phone10) {
                    $pStmt = $pdo->prepare("SELECT id FROM users WHERE RIGHT(REPLACE(REPLACE(REPLACE(COALESCE(phone,''), ' ', ''), '-', ''), '+', ''), 10) = ?");
                    $pStmt->execute([$phone10]);
                    if ($pStmt->fetch()) {
                        throw new InvalidArgumentException("આ મોબાઇલ નંબર ({$phone}) પર પહેલેથી લોગિન એકાઉન્ટ ઉપલબ્ધ છે.");
                    }
                }

                // Resolve role ID (Super Admin can choose custom staff role; others get default 'staff' role)
                $staffRoleId = 0;
                $requestedRoleId = (int)($data['role_id'] ?? 0);
                if ($requestedRoleId > 0 && is_super_admin()) {
                    $rChk = $pdo->prepare("SELECT id, name, admin_panel_access FROM roles WHERE id = ? LIMIT 1");
                    $rChk->execute([$requestedRoleId]);
                    $rRow = $rChk->fetch(PDO::FETCH_ASSOC);
                    if ($rRow && $rRow['name'] !== ROLE_SUPER_ADMIN && (int)$rRow['admin_panel_access'] === 1) {
                        $staffRoleId = (int)$rRow['id'];
                    }
                }
                if (!$staffRoleId) {
                    $roleStmt = $pdo->prepare("SELECT id FROM roles WHERE name = 'staff' LIMIT 1");
                    $roleStmt->execute();
                    $staffRoleId = (int)$roleStmt->fetchColumn() ?: 3;
                }

                $insUser = $pdo->prepare("
                    INSERT INTO users (role_id, name, email, phone, password_hash, status)
                    VALUES (?, ?, ?, ?, ?, ?)
                ");
                $insUser->execute([
                    $staffRoleId,
                    $name,
                    $email,
                    $phone10 ?: $phone,
                    password_hash($password, PASSWORD_DEFAULT),
                    $status
                ]);
                $userId = (int)$pdo->lastInsertId();
            }

            // Insert into staff table
            $insStaff = $pdo->prepare("
                INSERT INTO staff (
                    user_id, name, phone, email, designation, specialization,
                    joining_date, salary, salary_type, duty_type, shift_in_time, shift_out_time,
                    punch_pin, address, emergency_contact, status, notes
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $insStaff->execute([
                $userId, $name, $phone, $email, $designation, $specialization,
                $joiningDate, $salary, $salaryType, $dutyType, $shiftInTime, $shiftOutTime,
                $punchPin, $address, $emergencyContact, $status, $notes
            ]);
            $staffId = (int)$pdo->lastInsertId();

            // Insert batch assignments
            $batchIds = $data['batch_ids'] ?? [];
            if (is_array($batchIds) && !empty($batchIds)) {
                $sbStmt = $pdo->prepare("INSERT IGNORE INTO staff_batches (staff_id, batch_id) VALUES (?, ?)");
                foreach ($batchIds as $bId) {
                    $bId = (int)$bId;
                    if ($bId > 0) {
                        $sbStmt->execute([$staffId, $bId]);
                    }
                }
            }

            log_audit('staff', $staffId, 'create', null, [
                'name' => $name,
                'phone' => $phone,
                'designation' => $designation,
                'user_id' => $userId
            ]);

            $pdo->commit();
            return $staffId;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Update an existing staff member
     */
    public static function updateStaff(int $id, array $data, int $actorId): bool
    {
        $pdo = db();
        $pdo->beginTransaction();

        try {
            $existing = self::getStaffById($id);
            if (!$existing) {
                throw new RuntimeException('સ્ટાફ રેકોર્ડ મળ્યો નથી.');
            }

            $name = trim($data['name'] ?? '');
            $phone = trim($data['phone'] ?? '');
            $email = trim($data['email'] ?? '') ?: null;
            $designation = trim($data['designation'] ?? 'Teacher');
            $specialization = trim($data['specialization'] ?? '') ?: null;
            $joiningDate = !empty($data['joining_date']) ? $data['joining_date'] : $existing['joining_date'];
            $salary = isset($data['salary']) && is_numeric($data['salary']) ? (float)$data['salary'] : 0.00;
            $salaryType = in_array($data['salary_type'] ?? '', ['monthly', 'per_day', 'per_hour']) ? $data['salary_type'] : 'monthly';
            $dutyType = in_array($data['duty_type'] ?? '', ['full_day', 'half_day'], true) ? $data['duty_type'] : ($existing['duty_type'] ?? 'full_day');
            $shiftInTime = self::normalizeTimeInput($data['shift_in_time'] ?? null);
            $shiftOutTime = self::normalizeTimeInput($data['shift_out_time'] ?? null);
            $punchPinRaw = preg_replace('/\D/', '', (string)($data['punch_pin'] ?? ''));
            $punchPin = ($punchPinRaw !== '') ? substr($punchPinRaw, 0, 6) : null;
            $address = trim($data['address'] ?? '') ?: null;
            $emergencyContact = trim($data['emergency_contact'] ?? '') ?: null;
            $status = in_array($data['status'] ?? '', ['active', 'inactive'], true) ? $data['status'] : 'active';
            $notes = trim($data['notes'] ?? '') ?: null;

            if ($shiftInTime && $shiftOutTime && strtotime($shiftOutTime) <= strtotime($shiftInTime)) {
                throw new InvalidArgumentException('Shift Out Time must be after Shift In Time.');
            }

            if (empty($name)) {
                throw new InvalidArgumentException('સ્ટાફનું નામ દાખલ કરવું ફરજિયાત છે.');
            }
            if (empty($phone)) {
                throw new InvalidArgumentException('મોબાઇલ નંબર દાખલ કરવો ફરજિયાત છે.');
            }

            $userId = $existing['user_id'];
            $password = $data['password'] ?? '';
            $createLogin = !empty($data['create_login']);

            $phone10 = normalize_login_phone($phone);
            if ($userId) {
                // Update existing user credentials
                if ($email) {
                    $chk = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
                    $chk->execute([$email, $userId]);
                    if ($chk->fetch()) {
                        throw new InvalidArgumentException("આ ઈમેલ ({$email}) અન્ય યુઝર સાથે જોડાયેલ છે.");
                    }
                }
                if ($phone10) {
                    $pChk = $pdo->prepare("SELECT id FROM users WHERE RIGHT(REPLACE(REPLACE(REPLACE(COALESCE(phone,''), ' ', ''), '-', ''), '+', ''), 10) = ? AND id != ?");
                    $pChk->execute([$phone10, $userId]);
                    if ($pChk->fetch()) {
                        throw new InvalidArgumentException("આ મોબાઇલ નંબર ({$phone}) અન્ય લોગિન યુઝર સાથે જોડાયેલ છે.");
                    }
                }

                $userSql = "UPDATE users SET name = ?, email = ?, phone = ?, status = ?";
                $userParams = [$name, $email, $phone10 ?: $phone, $status];

                // Super Admin can update staff's assigned role (never to super_admin)
                $requestedRoleId = (int)($data['role_id'] ?? 0);
                if ($requestedRoleId > 0 && is_super_admin()) {
                    $rChk = $pdo->prepare("SELECT id, name, admin_panel_access FROM roles WHERE id = ? LIMIT 1");
                    $rChk->execute([$requestedRoleId]);
                    $rRow = $rChk->fetch(PDO::FETCH_ASSOC);
                    if ($rRow && $rRow['name'] !== ROLE_SUPER_ADMIN && (int)$rRow['admin_panel_access'] === 1) {
                        $userSql .= ", role_id = ?";
                        $userParams[] = (int)$rRow['id'];
                    }
                }

                if (!empty($password)) {
                    $strengthErr = validate_password_strength($password);
                    if ($strengthErr !== null) {
                        throw new InvalidArgumentException($strengthErr);
                    }
                    $userSql .= ", password_hash = ?, session_version = session_version + 1";
                    $userParams[] = password_hash($password, PASSWORD_DEFAULT);
                } elseif ($status !== $existing['status'] || ($requestedRoleId > 0 && is_super_admin() && $requestedRoleId !== (int)($existing['user_role_id'] ?? 0))) {
                    $userSql .= ", session_version = session_version + 1";
                }
                $userSql .= " WHERE id = ?";
                $userParams[] = $userId;

                $pdo->prepare($userSql)->execute($userParams);
            } elseif ($createLogin) {
                // Create brand new login for staff
                if (empty($email) && !$phone10) {
                    throw new InvalidArgumentException('સિસ્ટમ લોગિન માટે 10 અંકનો મોબાઇલ નંબર અથવા ઈમેલ આપવો જરૂરી છે.');
                }
                $strengthErr = validate_password_strength($password);
                if ($strengthErr !== null) {
                    throw new InvalidArgumentException($strengthErr);
                }

                if ($email) {
                    $uStmt = $pdo->prepare("SELECT id FROM users WHERE email = ?");
                    $uStmt->execute([$email]);
                    if ($uStmt->fetch()) {
                        throw new InvalidArgumentException("આ ઈમેલ ({$email}) પર પહેલેથી યુઝર એકાઉન્ટ ઉપલબ્ધ છે.");
                    }
                }
                if ($phone10) {
                    $pStmt = $pdo->prepare("SELECT id FROM users WHERE RIGHT(REPLACE(REPLACE(REPLACE(COALESCE(phone,''), ' ', ''), '-', ''), '+', ''), 10) = ?");
                    $pStmt->execute([$phone10]);
                    if ($pStmt->fetch()) {
                        throw new InvalidArgumentException("આ મોબાઇલ નંબર ({$phone}) પર પહેલેથી લોગિન એકાઉન્ટ ઉપલબ્ધ છે.");
                    }
                }

                $staffRoleId = 0;
                $requestedRoleId = (int)($data['role_id'] ?? 0);
                if ($requestedRoleId > 0 && is_super_admin()) {
                    $rChk = $pdo->prepare("SELECT id, name, admin_panel_access FROM roles WHERE id = ? LIMIT 1");
                    $rChk->execute([$requestedRoleId]);
                    $rRow = $rChk->fetch(PDO::FETCH_ASSOC);
                    if ($rRow && $rRow['name'] !== ROLE_SUPER_ADMIN && (int)$rRow['admin_panel_access'] === 1) {
                        $staffRoleId = (int)$rRow['id'];
                    }
                }
                if (!$staffRoleId) {
                    $roleStmt = $pdo->prepare("SELECT id FROM roles WHERE name = 'staff' LIMIT 1");
                    $roleStmt->execute();
                    $staffRoleId = (int)$roleStmt->fetchColumn() ?: 3;
                }

                $insUser = $pdo->prepare("
                    INSERT INTO users (role_id, name, email, phone, password_hash, status)
                    VALUES (?, ?, ?, ?, ?, ?)
                ");
                $insUser->execute([
                    $staffRoleId,
                    $name,
                    $email,
                    $phone10 ?: $phone,
                    password_hash($password, PASSWORD_DEFAULT),
                    $status
                ]);
                $userId = (int)$pdo->lastInsertId();
            }

            // Update staff record
            $upd = $pdo->prepare("
                UPDATE staff SET
                    user_id = ?,
                    name = ?,
                    phone = ?,
                    email = ?,
                    designation = ?,
                    specialization = ?,
                    joining_date = ?,
                    salary = ?,
                    salary_type = ?,
                    duty_type = ?,
                    shift_in_time = ?,
                    shift_out_time = ?,
                    punch_pin = ?,
                    address = ?,
                    emergency_contact = ?,
                    status = ?,
                    notes = ?
                WHERE id = ?
            ");
            $upd->execute([
                $userId, $name, $phone, $email, $designation, $specialization,
                $joiningDate, $salary, $salaryType, $dutyType, $shiftInTime, $shiftOutTime,
                $punchPin, $address, $emergencyContact, $status, $notes, $id
            ]);

            // Sync batch assignments
            $pdo->prepare("DELETE FROM staff_batches WHERE staff_id = ?")->execute([$id]);
            $batchIds = $data['batch_ids'] ?? [];
            if (is_array($batchIds) && !empty($batchIds)) {
                $sbStmt = $pdo->prepare("INSERT IGNORE INTO staff_batches (staff_id, batch_id) VALUES (?, ?)");
                foreach ($batchIds as $bId) {
                    $bId = (int)$bId;
                    if ($bId > 0) {
                        $sbStmt->execute([$id, $bId]);
                    }
                }
            }

            log_audit('staff', $id, 'update', $existing, [
                'name' => $name,
                'phone' => $phone,
                'designation' => $designation,
                'status' => $status
            ]);

            $pdo->commit();
            return true;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Toggle active/inactive status
     */
    public static function toggleStatus(int $id, int $actorId): bool
    {
        $pdo = db();
        $staff = self::getStaffById($id);
        if (!$staff) {
            throw new RuntimeException('સ્ટાફ રેકોર્ડ મળ્યો નથી.');
        }

        $newStatus = ($staff['status'] === 'active') ? 'inactive' : 'active';
        $pdo->prepare("UPDATE staff SET status = ? WHERE id = ?")->execute([$newStatus, $id]);

        if (!empty($staff['user_id'])) {
            $pdo->prepare("UPDATE users SET status = ?, session_version = session_version + 1 WHERE id = ?")->execute([$newStatus, $staff['user_id']]);
        }

        log_audit('staff', $id, 'toggle_status', ['old_status' => $staff['status']], ['new_status' => $newStatus]);
        return true;
    }

    /**
     * Delete staff member
     */
    public static function deleteStaff(int $id, int $actorId): bool
    {
        $pdo = db();
        $staff = self::getStaffById($id);
        if (!$staff) {
            throw new RuntimeException('સ્ટાફ રેકોર્ડ મળ્યો નથી.');
        }

        $pdo->prepare("DELETE FROM staff WHERE id = ?")->execute([$id]);

        if (!empty($staff['user_id'])) {
            $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$staff['user_id']]);
        }

        log_audit('staff', $id, 'delete', $staff, null);
        return true;
    }

    /**
     * Get KPI summary metrics
     */
    public static function getKPIs(): array
    {
        $pdo = db();
        $totalStaff = (int)$pdo->query("SELECT COUNT(*) FROM staff")->fetchColumn();
        $activeStaff = (int)$pdo->query("SELECT COUNT(*) FROM staff WHERE status = 'active'")->fetchColumn();
        $inactiveStaff = $totalStaff - $activeStaff;
        
        $assignedBatches = (int)$pdo->query("SELECT COUNT(DISTINCT batch_id) FROM staff_batches sb JOIN staff s ON s.id = sb.staff_id WHERE s.status = 'active'")->fetchColumn();
        
        $monthlyPayroll = (float)$pdo->query("SELECT COALESCE(SUM(salary), 0) FROM staff WHERE status = 'active' AND salary_type = 'monthly'")->fetchColumn();

        return [
            'total_staff' => $totalStaff,
            'active_staff' => $activeStaff,
            'inactive_staff' => $inactiveStaff,
            'assigned_batches' => $assignedBatches,
            'monthly_payroll' => $monthlyPayroll
        ];
    }
}
