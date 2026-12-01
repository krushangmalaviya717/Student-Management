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

    public static function getSettings(): array
    {
        return [
            'require_kiosk_token' => get_setting('att_require_kiosk_token', '1') === '1',
            'gps_enabled' => get_setting('att_gps_enabled', '1') === '1',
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

    public static function verifyGpsIfEnabled(?float $lat, ?float $lng): void
    {
        $cfg = self::getSettings();
        if (!$cfg['gps_enabled']) {
            return;
        }
        if ($cfg['class_lat'] === '' || $cfg['class_lng'] === '') {
            return;
        }
        if ($lat === null || $lng === null) {
            throw new InvalidArgumentException('Location permission is required to mark attendance at the class.');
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

        $mode = ($params['mode'] ?? 'mobile_qr') === 'kiosk_tap' ? 'kiosk_tap' : 'mobile_qr';
        $pin = preg_replace('/\D/', '', (string)($params['pin'] ?? ''));
        $token = trim((string)($params['token'] ?? ''));
        $deviceToken = trim((string)($params['device_token'] ?? ''));
        $lat = isset($params['lat']) && is_numeric($params['lat']) ? (float)$params['lat'] : null;
        $lng = isset($params['lng']) && is_numeric($params['lng']) ? (float)$params['lng'] : null;

        $cfg = self::getSettings();

        if ($mode === 'kiosk_tap') {
            if ($pin === '') {
                throw new InvalidArgumentException('Please enter your Attendance PIN.');
            }
        }

        if ($mode === 'mobile_qr') {
            if ($cfg['require_kiosk_token'] && !self::verifyLiveToken($token)) {
                throw new RuntimeException('QR code expired. Please scan the live QR code shown on the Class Screen.');
            }
            self::verifyGpsIfEnabled($lat, $lng);
            if ($deviceToken === '' || strlen($deviceToken) < 16) {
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
            $phoneRaw = trim((string)($params['phone'] ?? ''));
            $phone10 = normalize_login_phone($phoneRaw);
            if (!$phone10) {
                throw new InvalidArgumentException('Please enter a valid 10-digit mobile number.');
            }
            $stmt = $pdo->prepare("
                SELECT * FROM staff
                WHERE status = 'active'
                  AND RIGHT(REPLACE(REPLACE(REPLACE(COALESCE(phone,''), ' ', ''), '-', ''), '+', ''), 10) = ?
                LIMIT 1
            ");
            $stmt->execute([$phone10]);
            $staff = $stmt->fetch();
        }

        if (!$staff) {
            throw new RuntimeException('Active staff member not found.');
        }

        // Verify PIN (only required for public screen kiosk_tap; mobile_qr is authenticated by verified Device Lock)
        if ($mode === 'kiosk_tap') {
            $phoneDigits = preg_replace('/\D/', '', (string)$staff['phone']);
            $expectedPin = !empty($staff['punch_pin']) ? (string)$staff['punch_pin'] : substr($phoneDigits, -4);
            if (!hash_equals($expectedPin, $pin)) {
                throw new RuntimeException('Incorrect Attendance PIN.');
            }
        }

        // Verify / Bind Phone Hardware Device Lock for mobile_qr
        if ($mode === 'mobile_qr') {
            if (empty($staff['punch_device_token'])) {
                // First-time binding: Lock this staff member's account to this exact mobile phone
                $pdo->prepare("UPDATE staff SET punch_device_token = ? WHERE id = ?")
                    ->execute([substr($deviceToken, 0, 64), $staff['id']]);
            } elseif (!hash_equals((string)$staff['punch_device_token'], substr($deviceToken, 0, 64))) {
                throw new RuntimeException('Cannot punch! Your attendance is locked to your registered phone. You cannot mark attendance from another phone.');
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
