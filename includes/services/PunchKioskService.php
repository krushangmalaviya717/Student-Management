<?php
/**
 * PunchKioskService
 * Handles automated biometric-style Staff Attendance Kiosk:
 * - Dynamic rotating 60s QR tokens & 4-digit Kiosk codes
 * - Staff PIN & Phone Device-Lock verification
 * - Optional GPS Geo-Fencing
 * - Automatic Punch-In / Punch-Out with Shift In/Out comparison
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/StaffService.php';
require_once __DIR__ . '/AttendanceService.php';

class PunchKioskService
{
    public static function getKioskSecret(): string
    {
        $secret = get_setting('att_kiosk_secret', '');
        if ($secret === '') {
            $secret = bin2hex(random_bytes(16));
            $pdo = db();
            $stmt = $pdo->prepare("
                INSERT INTO settings (setting_key, setting_value, setting_group, description)
                VALUES ('att_kiosk_secret', ?, 'attendance', 'HMAC secret for rotating attendance kiosk QR')
                ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
            ");
            $stmt->execute([$secret]);
        }
        return $secret;
    }

    public static function generateLiveToken(?int $bucket = null): array
    {
        $bucket = $bucket ?? (int)floor(time() / 60);
        $sig = hash_hmac('sha256', (string)$bucket, self::getKioskSecret());
        $token = $bucket . '.' . substr($sig, 0, 16);
        $code = str_pad((string)(hexdec(substr($sig, 0, 6)) % 10000), 4, '0', STR_PAD_LEFT);
        $expiresIn = 60 - (time() % 60);
        return [
            'token' => $token,
            'code' => $code,
            'expires_in' => $expiresIn,
            'bucket' => $bucket,
        ];
    }

    public static function verifyLiveToken(string $tokenOrCode): bool
    {
        $val = trim($tokenOrCode);
        if ($val === '') {
            return false;
        }
        $now = time();
        $nowBucket = (int)floor($now / 60);
        $buckets = [$nowBucket];
        // Allow previous bucket only during first 15s of new minute as network grace
        if (($now % 60) < 15) {
            $buckets[] = $nowBucket - 1;
        }
        foreach ($buckets as $b) {
            $expected = self::generateLiveToken($b);
            if (hash_equals($expected['token'], $val) || hash_equals($expected['code'], $val)) {
                return true;
            }
        }
        return false;
    }

    public static function getPhysicalQrSecret(): string
    {
        $secret = get_setting('att_physical_qr_secret', '');
        if ($secret === '') {
            $secret = bin2hex(random_bytes(16));
            $pdo = db();
            $stmt = $pdo->prepare("
                INSERT INTO settings (setting_key, setting_value, setting_group, description)
                VALUES ('att_physical_qr_secret', ?, 'attendance', 'Static secret for printed physical wall QR')
                ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
            ");
            $stmt->execute([$secret]);
            load_all_settings(true);
        }
        return $secret;
    }

    public static function regeneratePhysicalQrSecret(int $actorId): string
    {
        $secret = bin2hex(random_bytes(16));
        $pdo = db();
        $stmt = $pdo->prepare("
            INSERT INTO settings (setting_key, setting_value, setting_group, description)
            VALUES ('att_physical_qr_secret', ?, 'attendance', 'Static secret for printed physical wall QR')
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
        ");
        $stmt->execute([$secret]);
        load_all_settings(true);
        log_audit('settings', 0, 'regenerate_physical_qr', null, ['actor_id' => $actorId]);
        return $secret;
    }

    public static function verifyPhysicalQr(string $qrSecret): bool
    {
        $val = trim($qrSecret);
        if ($val === '') {
            return false;
        }
        return hash_equals(self::getPhysicalQrSecret(), $val);
    }

    /**
     * Daily auto-rotating token (changes automatically every day at midnight
     * without requiring the printed wall QR poster to be changed).
     */
    public static function getDailyDynamicToken(?string $date = null): string
    {
        $day = $date ?? date('Y-m-d');
        return hash_hmac('sha256', 'daily_qr_' . $day, self::getKioskSecret());
    }

    /**
     * Short-lived (120s) challenge issued when the wall QR is scanned,
     * bound to today's daily dynamic token so requests cannot be replayed on another day.
     */
    public static function issueScanChallenge(): string
    {
        $ts = (string)time();
        $daily = self::getDailyDynamicToken();
        $sig = substr(hash_hmac('sha256', $ts . '|' . $daily, self::getKioskSecret()), 0, 20);
        return $ts . '.' . $sig;
    }

    public static function verifyScanChallenge(string $challenge): bool
    {
        $parts = explode('.', trim($challenge));
        if (count($parts) !== 2) {
            return false;
        }
        [$tsStr, $sig] = $parts;
        if (!ctype_digit($tsStr)) {
            return false;
        }
        $ts = (int)$tsStr;
        $now = time();
        if ($now - $ts > 180 || $ts > $now + 30) {
            return false;
        }
        $daily = self::getDailyDynamicToken();
        $expected = substr(hash_hmac('sha256', $tsStr . '|' . $daily, self::getKioskSecret()), 0, 20);
        return hash_equals($expected, $sig);
    }

    public static function findStaffByDeviceToken(string $deviceToken): ?array
    {
        $tok = substr(trim($deviceToken), 0, 64);
        if (strlen($tok) < 16) {
            return null;
        }
        StaffService::ensureScheduleColumns();
        $pdo = db();
        $stmt = $pdo->prepare("SELECT * FROM staff WHERE punch_device_token = ? AND status = 'active' LIMIT 1");
        $stmt->execute([$tok]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public static function generateStaffSetupToken(int $staffId): string
    {
        $ts = time();
        $payload = $staffId . '.' . $ts;
        $sig = substr(hash_hmac('sha256', $payload, self::getKioskSecret()), 0, 16);
        return $payload . '.' . $sig;
    }

    public static function verifyStaffSetupToken(string $token): array
    {
        $parts = explode('.', trim($token));
        if (count($parts) !== 3) {
            throw new RuntimeException('Invalid phone setup link.');
        }
        [$staffIdStr, $tsStr, $sig] = $parts;
        if (!ctype_digit($staffIdStr) || !ctype_digit($tsStr)) {
            throw new RuntimeException('Invalid phone setup link.');
        }
        $staffId = (int)$staffIdStr;
        $ts = (int)$tsStr;
        if (time() - $ts > 86400 || $ts > time() + 60) {
            throw new RuntimeException('This phone setup link has expired. Please ask Super Admin to generate a new Link Phone QR.');
        }
        $expectedSig = substr(hash_hmac('sha256', $staffIdStr . '.' . $tsStr, self::getKioskSecret()), 0, 16);
        if (!hash_equals($expectedSig, $sig)) {
            throw new RuntimeException('Invalid phone setup link signature.');
        }
        StaffService::ensureScheduleColumns();
        $pdo = db();
        $stmt = $pdo->prepare("SELECT * FROM staff WHERE id = ? AND status = 'active' LIMIT 1");
        $stmt->execute([$staffId]);
        $staff = $stmt->fetch();
        if (!$staff) {
            throw new RuntimeException('Active staff member not found.');
        }
        if (!empty($staff['punch_device_token'])) {
            throw new RuntimeException("{$staff['name']}'s phone is already linked. Ask Super Admin to click 'Unlock Phone' first if replacing the phone.");
        }
        return $staff;
    }

    public static function bindStaffPhoneBySetupToken(string $setupToken, string $deviceToken): array
    {
        $tok = substr(trim($deviceToken), 0, 64);
        if (strlen($tok) < 16) {
            throw new InvalidArgumentException('Invalid device token.');
        }
        $staff = self::verifyStaffSetupToken($setupToken);
        $other = self::findStaffByDeviceToken($tok);
        if ($other && (int)$other['id'] !== (int)$staff['id']) {
            throw new RuntimeException("This phone is already linked to {$other['name']}. One phone can only be used by one staff member.");
        }
        $pdo = db();
        $pdo->prepare("UPDATE staff SET punch_device_token = ? WHERE id = ?")
            ->execute([$tok, $staff['id']]);
        log_audit('staff', (int)$staff['id'], 'admin_bind_punch_device', null, ['device_prefix' => substr($tok, 0, 12)]);
        $staff['punch_device_token'] = $tok;
        return $staff;
    }

    public static function getSettings(): array
    {
        return [
            'require_kiosk_token' => get_setting('att_require_kiosk_token', '1') === '1',
            'gps_enabled' => get_setting('att_gps_enabled', '1') === '1',
            'allow_punch_out' => get_setting('att_allow_punch_out', '0') === '1',
            'class_lat' => get_setting('att_class_lat', ''),
            'class_lng' => get_setting('att_class_lng', ''),
            'radius_meters' => max(20, (int)get_setting('att_radius_meters', '150')),
        ];
    }

    public static function saveSettings(array $data): void
    {
        $pdo = db();
        $pairs = [
            'att_require_kiosk_token' => !empty($data['require_kiosk_token']) ? '1' : '0',
            'att_gps_enabled' => !empty($data['gps_enabled']) ? '1' : '0',
            'att_allow_punch_out' => !empty($data['allow_punch_out']) ? '1' : '0',
            'att_class_lat' => trim((string)($data['class_lat'] ?? '')),
            'att_class_lng' => trim((string)($data['class_lng'] ?? '')),
            'att_radius_meters' => (string)max(20, min(2000, (int)($data['radius_meters'] ?? 100))),
        ];
        $stmt = $pdo->prepare("
            INSERT INTO settings (setting_key, setting_value, setting_group, description)
            VALUES (?, ?, 'attendance', 'Attendance kiosk setting')
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
        ");
        foreach ($pairs as $k => $v) {
            $stmt->execute([$k, $v]);
        }
    }

    private static function haversineMeters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadius = 6371000.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) * sin($dLat / 2)
           + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) * sin($dLng / 2);
        return $earthRadius * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    public static function verifyGpsIfEnabled(?float $lat, ?float $lng, bool $mandatory = false, ?float $accuracy = null): void
    {
        $cfg = self::getSettings();
        if (!$mandatory && !$cfg['gps_enabled']) {
            return;
        }
        if ($cfg['class_lat'] === '' || $cfg['class_lng'] === '') {
            if ($mandatory) {
                throw new RuntimeException('Class GPS location is not configured yet. Please ask Admin to set Class Location in Attendance Kiosk Settings.');
            }
            return;
        }
        if ($lat === null || $lng === null) {
            throw new InvalidArgumentException('Location permission is required to mark attendance at the class.');
        }
        if ($accuracy !== null && $accuracy > 500) {
            $accRounded = (int)round($accuracy);
            throw new RuntimeException("GPS accuracy is too low ({$accRounded}m). Please turn on High-Accuracy Location/GPS and try again.");
        }
        $dist = self::haversineMeters((float)$cfg['class_lat'], (float)$cfg['class_lng'], $lat, $lng);
        if ($dist > $cfg['radius_meters']) {
            $rounded = (int)round($dist);
            throw new RuntimeException("You are {$rounded}m away from the class (allowed: {$cfg['radius_meters']}m). Attendance can only be marked at the class.");
        }
    }

    public static function resetDeviceToken(int $staffId, int $actorId): void
    {
        StaffService::ensureScheduleColumns();
        $pdo = db();
        $pdo->prepare("UPDATE staff SET punch_device_token = NULL WHERE id = ?")->execute([$staffId]);
        log_audit('staff', $staffId, 'reset_punch_device', null, ['actor_id' => $actorId]);
    }

    /**
     * Perform Punch-In or Punch-Out for a staff member.
     */
    public static function punch(array $params): array
    {
        StaffService::ensureScheduleColumns();
        $pdo = db();

        $rawMode = (string)($params['mode'] ?? 'physical_qr');
        if (!in_array($rawMode, ['kiosk_tap', 'mobile_qr', 'physical_qr'], true)) {
            $rawMode = 'physical_qr';
        }
        $mode = $rawMode;
        $pin = preg_replace('/\D/', '', (string)($params['pin'] ?? ''));
        $token = trim((string)($params['token'] ?? ''));
        $qrSecret = trim((string)($params['qr'] ?? ''));
        $scanChallenge = trim((string)($params['scan_challenge'] ?? ''));
        $deviceToken = substr(trim((string)($params['device_token'] ?? '')), 0, 64);
        $lat = isset($params['lat']) && is_numeric($params['lat']) ? (float)$params['lat'] : null;
        $lng = isset($params['lng']) && is_numeric($params['lng']) ? (float)$params['lng'] : null;
        $accuracy = isset($params['accuracy']) && is_numeric($params['accuracy']) ? (float)$params['accuracy'] : null;

        $cfg = self::getSettings();

        if ($mode === 'kiosk_tap') {
            if ($pin === '') {
                throw new InvalidArgumentException('Please enter your Attendance PIN.');
            }
        } elseif ($mode === 'physical_qr') {
            if (!self::verifyPhysicalQr($qrSecret)) {
                throw new RuntimeException('Invalid or outdated QR code. Please scan the official QR code posted at the class.');
            }
            if (!self::verifyScanChallenge($scanChallenge)) {
                throw new RuntimeException('Daily scan session expired. Please scan the Class Wall QR code again.');
            }
            self::verifyGpsIfEnabled($lat, $lng, true, $accuracy);
            if (strlen($deviceToken) < 16) {
                throw new InvalidArgumentException('Device verification failed. Please reload the page and try again.');
            }
        } else {
            // Legacy mobile_qr (60s rotating kiosk QR)
            if ($qrSecret !== '') {
                if (!self::verifyPhysicalQr($qrSecret)) {
                    throw new RuntimeException('Invalid or outdated QR code. Please scan the official QR code posted at the class.');
                }
                self::verifyGpsIfEnabled($lat, $lng, true, $accuracy);
            } else {
                if ($cfg['require_kiosk_token'] && !self::verifyLiveToken($token)) {
                    throw new RuntimeException('QR code expired. Please scan the live QR code shown on the Class Screen.');
                }
                self::verifyGpsIfEnabled($lat, $lng, false, $accuracy);
            }
            if (strlen($deviceToken) < 16) {
                throw new InvalidArgumentException('Device verification failed. Please reload the page and try again.');
            }
        }

        // Locate active staff
        $staff = null;

        if ($mode === 'kiosk_tap') {
            $staffId = (int)($params['staff_id'] ?? 0);
            if ($staffId <= 0) {
                throw new InvalidArgumentException('Please select your name.');
            }
            $stmt = $pdo->prepare("SELECT * FROM staff WHERE id = ? AND status = 'active' LIMIT 1");
            $stmt->execute([$staffId]);
            $staff = $stmt->fetch();
        } else {
            // Auto-detect staff ONLY from Super Admin registered phone token
            $staff = self::findStaffByDeviceToken($deviceToken);
            if (!$staff) {
                throw new RuntimeException('UNAUTHORIZED_DEVICE');
            }
        }

        if (!$staff) {
            throw new RuntimeException('Active staff member not found.');
        }

        // Verify PIN only for public screen kiosk_tap
        if ($mode === 'kiosk_tap') {
            $phoneDigits = preg_replace('/\D/', '', (string)$staff['phone']);
            $expectedPin = !empty($staff['punch_pin']) ? (string)$staff['punch_pin'] : substr($phoneDigits, -4);
            if ($pin === '' || !hash_equals($expectedPin, $pin)) {
                throw new RuntimeException('Incorrect Attendance PIN.');
            }
        }

        // Check today's attendance record
        $today = date('Y-m-d');
        $nowTime = date('H:i:s');
        $nowDisplay = date('h:i A');

        $attStmt = $pdo->prepare("SELECT * FROM staff_attendance WHERE staff_id = ? AND attendance_date = ? LIMIT 1");
        $attStmt->execute([$staff['id'], $today]);
        $existing = $attStmt->fetch();

        $actorId = !empty($staff['user_id']) ? (int)$staff['user_id'] : 1;

        if (!$existing || empty($existing['check_in_time'])) {
            // PUNCH IN
            $statusNote = 'Self Punch';
            if (!empty($staff['shift_in_time'])) {
                $shiftTs = strtotime("{$today} {$staff['shift_in_time']}");
                $nowTs = strtotime("{$today} {$nowTime}");
                $diffMin = (int)round(($nowTs - $shiftTs) / 60);
                if ($diffMin > 5) {
                    $statusNote = "Late by {$diffMin} min (Self Punch)";
                } else {
                    $statusNote = "On Time (Self Punch)";
                }
            }

            AttendanceService::markSingle(
                (int)$staff['id'],
                $today,
                'present',
                null,
                $nowTime,
                null,
                $statusNote,
                $actorId
            );

            log_audit('staff_attendance', (int)$staff['id'], 'self_punch_in', null, [
                'date' => $today,
                'time' => $nowTime,
                'mode' => $mode,
                'note' => $statusNote,
            ]);

            return [
                'action' => 'punch_in',
                'staff_id' => (int)$staff['id'],
                'staff_name' => $staff['name'],
                'designation' => $staff['designation'],
                'duty_type' => $staff['duty_type'] ?? 'full_day',
                'time' => $nowDisplay,
                'status_note' => $statusNote,
                'date' => date('d M Y'),
            ];
        }

        if ($mode !== 'kiosk_tap' && !$cfg['allow_punch_out']) {
            $inTs = strtotime("{$today} {$existing['check_in_time']}");
            return [
                'action' => 'already_punched_in',
                'staff_id' => (int)$staff['id'],
                'staff_name' => $staff['name'],
                'designation' => $staff['designation'],
                'duty_type' => $staff['duty_type'] ?? 'full_day',
                'time' => date('h:i A', $inTs),
                'status_note' => $existing['notes'] ?: 'Attendance Marked',
                'date' => date('d M Y'),
            ];
        }

        if (empty($existing['check_out_time'])) {
            // PUNCH OUT
            $inTs = strtotime("{$today} {$existing['check_in_time']}");
            $nowTs = strtotime("{$today} {$nowTime}");
            if (($nowTs - $inTs) < 120) {
                $inDisp = date('h:i A', $inTs);
                throw new RuntimeException("Already punched IN at {$inDisp}. Please wait at least 2 minutes before punching OUT.");
            }

            $workingHours = $nowTs > $inTs ? round(($nowTs - $inTs) / 3600, 2) : 0.00;
            $note = trim(($existing['notes'] ?? '') . ' | Out: ' . $nowDisplay);
            if (strlen($note) > 250) {
                $note = substr($note, 0, 250);
            }

            AttendanceService::markSingle(
                (int)$staff['id'],
                $today,
                $existing['status'] === 'absent' ? 'present' : $existing['status'],
                $existing['half_day_session'],
                $existing['check_in_time'],
                $nowTime,
                $note,
                $actorId
            );

            log_audit('staff_attendance', (int)$staff['id'], 'self_punch_out', null, [
                'date' => $today,
                'in_time' => $existing['check_in_time'],
                'out_time' => $nowTime,
                'working_hours' => $workingHours,
                'mode' => $mode,
            ]);

            return [
                'action' => 'punch_out',
                'staff_id' => (int)$staff['id'],
                'staff_name' => $staff['name'],
                'designation' => $staff['designation'],
                'duty_type' => $staff['duty_type'] ?? 'full_day',
                'in_time' => date('h:i A', $inTs),
                'time' => $nowDisplay,
                'working_hours' => $workingHours,
                'date' => date('d M Y'),
            ];
        }

        $inDisp = date('h:i A', strtotime("{$today} {$existing['check_in_time']}"));
        $outDisp = date('h:i A', strtotime("{$today} {$existing['check_out_time']}"));
        throw new RuntimeException("Today's attendance is already completed (In: {$inDisp}, Out: {$outDisp}).");
    }
}
