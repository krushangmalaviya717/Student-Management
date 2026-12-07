<?php
/**
 * StudentReminderService
 * Runs daily automatic student WhatsApp reminders:
 *  1. 2nd Due Course Fee Reminder (when entry_date + second_payment_due_days <= today & 2nd payment is still pending)
 *  2. 3-Days-Left Course Extension Reminder (when final_expiry_date is 3 days away)
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/WhatsAppService.php';
require_once __DIR__ . '/WebPushService.php';

class StudentReminderService
{
    private static bool $logTableReady = false;

    private static function ensureLogTable(PDO $pdo): void
    {
        if (self::$logTableReady) {
            return;
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS whatsapp_reminder_logs (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            student_id INT UNSIGNED NOT NULL,
            reminder_type VARCHAR(40) NOT NULL,
            ref_date DATE NOT NULL,
            success TINYINT(1) NOT NULL DEFAULT 0,
            error_message VARCHAR(255) DEFAULT NULL,
            sent_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_student_type_ref (student_id, reminder_type, ref_date),
            INDEX idx_type_date (reminder_type, ref_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        self::$logTableReady = true;
    }

    private static function alreadySent(PDO $pdo, int $studentId, string $type, string $refDate): bool
    {
        $stmt = $pdo->prepare("SELECT success FROM whatsapp_reminder_logs WHERE student_id = ? AND reminder_type = ? AND ref_date = ? LIMIT 1");
        $stmt->execute([$studentId, $type, $refDate]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row && (int)$row['success'] === 1;
    }

    private static function recordLog(PDO $pdo, int $studentId, string $type, string $refDate, bool $success, ?string $error): void
    {
        $stmt = $pdo->prepare("
            INSERT INTO whatsapp_reminder_logs (student_id, reminder_type, ref_date, success, error_message, sent_at)
            VALUES (?, ?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE success = VALUES(success), error_message = VALUES(error_message), sent_at = NOW()
        ");
        $stmt->execute([$studentId, $type, $refDate, $success ? 1 : 0, $error ? substr($error, 0, 250) : null]);
    }

    /**
     * Run all daily student reminders for the given date (defaults to today IST).
     */
    public static function runDailyReminders(string $today = ''): array
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $today)) {
            $today = date('Y-m-d');
        }

        $pdo = db();
        self::ensureLogTable($pdo);

        $secondDueStats = self::processSecondDueReminders($pdo, $today);
        $extensionStats = self::processExtensionReminders($pdo, $today);

        return [
            'success' => true,
            'date' => $today,
            'second_due' => $secondDueStats,
            'extension_3d' => $extensionStats,
        ];
    }

    private static function processSecondDueReminders(PDO $pdo, string $today): array
    {
        $defaultSecondAmt = (float)get_setting('second_payment_amount', 4000);
        $dueDays = max(1, (int)get_setting('second_payment_due_days', 10));

        $rows = $pdo->query("
            SELECT s.id, s.name, s.registration_no, s.form_no, s.student_mobile,
                   s.entry_date, s.second_payment_amount, b.name AS batch_name
            FROM students s
            LEFT JOIN batches b ON s.joined_batch_id = b.id
            WHERE s.status IN ('active', 'extended')
              AND s.is_temporary = 0
              AND s.entry_date IS NOT NULL
              AND s.student_mobile IS NOT NULL
              AND TRIM(s.student_mobile) != ''
        ")->fetchAll(PDO::FETCH_ASSOC);

        $paidStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE student_id = ? AND stage = 'second_payment' AND status = 'success'");
        $sent = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($rows as $st) {
            $stId = (int)$st['id'];
            $dueDate = date('Y-m-d', strtotime($st['entry_date'] . " + {$dueDays} days"));
            $daysLeftToDue = (int)((strtotime($dueDate) - strtotime($today)) / 86400);
            if ($daysLeftToDue !== 2) {
                continue;
            }

            $targetAmt = !empty($st['second_payment_amount']) ? (float)$st['second_payment_amount'] : $defaultSecondAmt;
            $paidStmt->execute([$stId]);
            $paidAmt = (float)$paidStmt->fetchColumn();
            $remAmt = round($targetAmt - $paidAmt, 2);

            if ($remAmt <= 0.01) {
                continue;
            }
            if (self::alreadySent($pdo, $stId, 'second_due', $dueDate)) {
                $skipped++;
                continue;
            }

            $res = WhatsAppService::sendStudentSecondDueReminder((string)$st['student_mobile'], [
                'student_name' => $st['name'],
                'registration_no' => $st['registration_no'] ?: ($st['form_no'] ?: '-'),
                'due_amount' => $remAmt,
                'due_date' => date('d-M-Y', strtotime($dueDate)),
                'batch_name' => $st['batch_name'] ?: 'Regular Batch',
            ]);

            $ok = !empty($res['success']);
            self::recordLog($pdo, $stId, 'second_due', $dueDate, $ok, $res['error'] ?? null);
            if ($ok) {
                $sent++;
                try {
                    WebPushService::sendToStudent(
                        $stId,
                        '💳 ૨જા હપ્તાની ફી રિમાઇન્ડર',
                        "તમારી 2nd Due ફી ₹" . number_format($remAmt, 0) . "/- બાકી છે (Due: " . date('d-M-Y', strtotime($dueDate)) . ").",
                        '/public/student/fees.php'
                    );
                } catch (Throwable $e) {}
            } else {
                $failed++;
            }
        }

        return ['sent' => $sent, 'skipped' => $skipped, 'failed' => $failed];
    }

    private static function processExtensionReminders(PDO $pdo, string $today): array
    {
        $stmt = $pdo->prepare("
            SELECT s.id, s.name, s.student_mobile, s.final_expiry_date, b.name AS batch_name
            FROM students s
            LEFT JOIN batches b ON s.joined_batch_id = b.id
            WHERE s.status IN ('active', 'extended')
              AND s.is_temporary = 0
              AND s.final_expiry_date IS NOT NULL
              AND DATEDIFF(s.final_expiry_date, ?) = 3
              AND s.student_mobile IS NOT NULL
              AND TRIM(s.student_mobile) != ''
        ");
        $stmt->execute([$today]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $sent = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($rows as $st) {
            $stId = (int)$st['id'];
            $endDate = (string)$st['final_expiry_date'];
            if (self::alreadySent($pdo, $stId, 'extension_3d', $endDate)) {
                $skipped++;
                continue;
            }

            $endFmt = date('d-M-Y', strtotime($endDate));
            $res = WhatsAppService::sendStudentExtensionReminder((string)$st['student_mobile'], [
                'student_name' => $st['name'],
                'batch_name' => $st['batch_name'] ?: 'Regular Batch',
                'end_date' => $endFmt,
                'days_left' => '3 Days',
            ]);

            $ok = !empty($res['success']);
            self::recordLog($pdo, $stId, 'extension_3d', $endDate, $ok, $res['error'] ?? null);
            if ($ok) {
                $sent++;
                try {
                    WebPushService::sendToStudent(
                        $stId,
                        '⏳ કોર્સ પૂરો થવામાં ૩ દિવસ બાકી છે',
                        "તમારો કોર્સ તા. {$endFmt} ના રોજ પૂરો થાય છે. જો કોર્સ એક્સટેન્ડ કરવો હોય તો ક્લાસમાં સ્ટાફ સાથે વાત કરી લેજો.",
                        '/public/student/dashboard.php'
                    );
                } catch (Throwable $e) {}
            } else {
                $failed++;
            }
        }

        return ['sent' => $sent, 'skipped' => $skipped, 'failed' => $failed];
    }
}
