<?php
/**
 * CoursePlanService
 * Centralized business logic for:
 * 1. Dual Course Plans (30-Day & 45-Day) with independent Settings-driven Fee Plans & Batch Counts
 * 2. Double-Batch Expiry Engine (skipping Sundays & institute holidays; handles odd final single-batch day)
 * 3. Alumni / Completed-Student Extra Days Practice (tiered per-day rates configurable in Settings)
 * 4. Alumni Full-Course Re-Enrollment (archives previous course into student_course_enrollments)
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/../auth.php';

class CoursePlanService
{
    private static bool $migrated = false;
    private static bool $autoCompleted = false;

    /**
     * Automatically mark active/extended students as course_completed once their final_expiry_date has passed.
     * Runs at most once per HTTP request.
     */
    public static function autoCompleteExpiredStudents(): int
    {
        if (self::$autoCompleted) {
            return 0;
        }
        self::$autoCompleted = true;
        try {
            $stmt = db()->prepare("
                UPDATE students
                SET status = 'course_completed',
                    course_status = 'completed',
                    updated_at = NOW()
                WHERE status IN ('active', 'extended')
                  AND is_paused = 0
                  AND is_temporary = 0
                  AND final_expiry_date IS NOT NULL
                  AND final_expiry_date < CURDATE()
            ");
            $stmt->execute();
            return $stmt->rowCount();
        } catch (Throwable $e) {
            return 0;
        }
    }

    /**
     * Idempotent schema safeguard for course plan, double batch, and alumni tables/columns.
     */
    public static function ensureSchema(): void
    {
        if (self::$migrated) {
            return;
        }
        $pdo = db();
        try {
            $cols = $pdo->query("SHOW COLUMNS FROM students")->fetchAll(PDO::FETCH_COLUMN);
            $alterParts = [];
            if (!in_array('course_duration_days', $cols, true)) {
                $alterParts[] = "ADD COLUMN course_duration_days INT UNSIGNED NOT NULL DEFAULT 45";
            }
            if (!in_array('course_total_batches', $cols, true)) {
                $alterParts[] = "ADD COLUMN course_total_batches INT UNSIGNED NOT NULL DEFAULT 39";
            }
            if (!in_array('is_double_batch', $cols, true)) {
                $alterParts[] = "ADD COLUMN is_double_batch TINYINT(1) NOT NULL DEFAULT 0";
            }
            if (!in_array('secondary_batch_id', $cols, true)) {
                $alterParts[] = "ADD COLUMN secondary_batch_id INT UNSIGNED DEFAULT NULL";
            }
            if (!in_array('secondary_any_batch', $cols, true)) {
                $alterParts[] = "ADD COLUMN secondary_any_batch TINYINT(1) NOT NULL DEFAULT 0";
            }
            if (!in_array('course_cycle', $cols, true)) {
                $alterParts[] = "ADD COLUMN course_cycle INT UNSIGNED NOT NULL DEFAULT 1";
            }
            if (!in_array('paused_remaining_batches', $cols, true)) {
                $alterParts[] = "ADD COLUMN paused_remaining_batches INT UNSIGNED NOT NULL DEFAULT 0";
            }
            if ($alterParts) {
                $pdo->exec("ALTER TABLE students " . implode(', ', $alterParts));
            }

            $payCols = $pdo->query("SHOW COLUMNS FROM payments")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('course_cycle', $payCols, true)) {
                $pdo->exec("ALTER TABLE payments ADD COLUMN course_cycle INT UNSIGNED NOT NULL DEFAULT 1 AFTER student_id");
            }

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS student_course_enrollments (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    student_id INT UNSIGNED NOT NULL,
                    cycle_number INT UNSIGNED NOT NULL DEFAULT 1,
                    course_duration_days INT UNSIGNED NOT NULL DEFAULT 45,
                    course_total_batches INT UNSIGNED NOT NULL DEFAULT 39,
                    is_double_batch TINYINT(1) NOT NULL DEFAULT 0,
                    primary_batch_id INT UNSIGNED DEFAULT NULL,
                    secondary_batch_id INT UNSIGNED DEFAULT NULL,
                    entry_date DATE DEFAULT NULL,
                    base_expiry_date DATE DEFAULT NULL,
                    final_expiry_date DATE DEFAULT NULL,
                    form_fee_amount DECIMAL(10,2) DEFAULT NULL,
                    joining_fee_amount DECIMAL(10,2) DEFAULT NULL,
                    second_payment_amount DECIMAL(10,2) DEFAULT NULL,
                    total_course_fee DECIMAL(10,2) DEFAULT NULL,
                    status ENUM('active','completed','cancelled') NOT NULL DEFAULT 'completed',
                    completed_at DATETIME DEFAULT NULL,
                    notes VARCHAR(255) DEFAULT NULL,
                    created_by INT UNSIGNED DEFAULT NULL,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
                    INDEX idx_sce_student (student_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS alumni_practice_bookings (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    student_id INT UNSIGNED DEFAULT NULL,
                    student_name VARCHAR(150) DEFAULT NULL,
                    student_mobile VARCHAR(20) DEFAULT NULL,
                    is_manual_alumni TINYINT(1) NOT NULL DEFAULT 0,
                    batch_id INT UNSIGNED NOT NULL,
                    days_count INT UNSIGNED NOT NULL,
                    rate_per_day DECIMAL(10,2) NOT NULL,
                    total_amount DECIMAL(10,2) NOT NULL,
                    status ENUM('waiting','joined','completed','cancelled') NOT NULL DEFAULT 'waiting',
                    start_date DATE DEFAULT NULL,
                    end_date DATE DEFAULT NULL,
                    payment_status ENUM('pending','paid') NOT NULL DEFAULT 'pending',
                    payment_method ENUM('cash','upi','bank_transfer','card','other') DEFAULT NULL,
                    payment_reference VARCHAR(100) DEFAULT NULL,
                    receipt_no VARCHAR(30) DEFAULT NULL,
                    paid_at DATETIME DEFAULT NULL,
                    payment_id INT UNSIGNED DEFAULT NULL,
                    notes VARCHAR(255) DEFAULT NULL,
                    created_by INT UNSIGNED DEFAULT NULL,
                    joined_by INT UNSIGNED DEFAULT NULL,
                    joined_at DATETIME DEFAULT NULL,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE SET NULL,
                    FOREIGN KEY (batch_id) REFERENCES batches(id),
                    INDEX idx_apb_student (student_id),
                    INDEX idx_apb_batch_status (batch_id, status)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");

            // Idempotent migration for existing alumni_practice_bookings table
            $apbCols = $pdo->query("SHOW COLUMNS FROM alumni_practice_bookings")->fetchAll(PDO::FETCH_ASSOC);
            $apbColNames = array_column($apbCols, 'Field');
            $apbAlter = [];
            foreach ($apbCols as $col) {
                if ($col['Field'] === 'student_id' && strtoupper((string)$col['Null']) === 'NO') {
                    $apbAlter[] = "MODIFY COLUMN student_id INT UNSIGNED DEFAULT NULL";
                }
                if ($col['Field'] === 'start_date' && strtoupper((string)$col['Null']) === 'NO') {
                    $apbAlter[] = "MODIFY COLUMN start_date DATE DEFAULT NULL";
                }
                if ($col['Field'] === 'end_date' && strtoupper((string)$col['Null']) === 'NO') {
                    $apbAlter[] = "MODIFY COLUMN end_date DATE DEFAULT NULL";
                }
            }
            if (!in_array('student_name', $apbColNames, true)) {
                $apbAlter[] = "ADD COLUMN student_name VARCHAR(150) DEFAULT NULL AFTER student_id";
            }
            if (!in_array('student_mobile', $apbColNames, true)) {
                $apbAlter[] = "ADD COLUMN student_mobile VARCHAR(20) DEFAULT NULL AFTER student_name";
            }
            if (!in_array('is_manual_alumni', $apbColNames, true)) {
                $apbAlter[] = "ADD COLUMN is_manual_alumni TINYINT(1) NOT NULL DEFAULT 0 AFTER student_mobile";
            }
            $addedStatus = false;
            if (!in_array('status', $apbColNames, true)) {
                $apbAlter[] = "ADD COLUMN status ENUM('waiting','joined','completed','cancelled') NOT NULL DEFAULT 'waiting' AFTER total_amount";
                $addedStatus = true;
            }
            if (!in_array('payment_status', $apbColNames, true)) {
                $apbAlter[] = "ADD COLUMN payment_status ENUM('pending','paid') NOT NULL DEFAULT 'pending' AFTER end_date";
            }
            if (!in_array('payment_method', $apbColNames, true)) {
                $apbAlter[] = "ADD COLUMN payment_method ENUM('cash','upi','bank_transfer','card','other') DEFAULT NULL AFTER payment_status";
            }
            if (!in_array('payment_reference', $apbColNames, true)) {
                $apbAlter[] = "ADD COLUMN payment_reference VARCHAR(100) DEFAULT NULL AFTER payment_method";
            }
            if (!in_array('receipt_no', $apbColNames, true)) {
                $apbAlter[] = "ADD COLUMN receipt_no VARCHAR(30) DEFAULT NULL AFTER payment_reference";
            }
            if (!in_array('paid_at', $apbColNames, true)) {
                $apbAlter[] = "ADD COLUMN paid_at DATETIME DEFAULT NULL AFTER receipt_no";
            }
            if (!in_array('joined_by', $apbColNames, true)) {
                $apbAlter[] = "ADD COLUMN joined_by INT UNSIGNED DEFAULT NULL AFTER created_by";
            }
            if (!in_array('joined_at', $apbColNames, true)) {
                $apbAlter[] = "ADD COLUMN joined_at DATETIME DEFAULT NULL AFTER joined_by";
            }
            if (!in_array('updated_at', $apbColNames, true)) {
                $apbAlter[] = "ADD COLUMN updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at";
            }
            if ($apbAlter) {
                $pdo->exec("ALTER TABLE alumni_practice_bookings " . implode(', ', $apbAlter));
            }
            if ($addedStatus) {
                // Backfill pre-existing direct bookings as joined/completed & paid
                $pdo->exec("
                    UPDATE alumni_practice_bookings apb
                    LEFT JOIN students s ON s.id = apb.student_id
                    SET apb.status = IF(apb.end_date IS NOT NULL AND apb.end_date < CURDATE(), 'completed', IF(apb.start_date IS NOT NULL, 'joined', 'waiting')),
                        apb.payment_status = IF(apb.payment_id IS NOT NULL, 'paid', 'pending'),
                        apb.student_name = COALESCE(apb.student_name, s.name),
                        apb.student_mobile = COALESCE(apb.student_mobile, s.student_mobile)
                    WHERE apb.start_date IS NOT NULL
                ");
            }

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS student_batch_mode_logs (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    student_id INT UNSIGNED NOT NULL,
                    action_type ENUM('switch_to_double','switch_to_single','extra_batch_day','assign_secondary','missed_batch_credit') NOT NULL,
                    effective_date DATE NOT NULL,
                    batches_remaining INT NOT NULL,
                    old_expiry_date DATE DEFAULT NULL,
                    new_expiry_date DATE DEFAULT NULL,
                    secondary_batch_id INT UNSIGNED DEFAULT NULL,
                    notes VARCHAR(255) DEFAULT NULL,
                    created_by INT UNSIGNED DEFAULT NULL,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
                    INDEX idx_sbml_student (student_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
            $sbmlCol = $pdo->query("SHOW COLUMNS FROM student_batch_mode_logs LIKE 'action_type'")->fetch(PDO::FETCH_ASSOC);
            if ($sbmlCol && isset($sbmlCol['Type']) && strpos((string)$sbmlCol['Type'], 'missed_batch_credit') === false) {
                $pdo->exec("ALTER TABLE student_batch_mode_logs MODIFY COLUMN action_type ENUM('switch_to_double','switch_to_single','extra_batch_day','assign_secondary','missed_batch_credit') NOT NULL");
            }
        } catch (Throwable $e) {
            // Safe fallback if already migrated
        }
        self::$migrated = true;
    }

    /**
     * Get both 30-day and 45-day course plans with their configured fees & batch counts.
     */
    public static function getCoursePlans(): array
    {
        $f30Form = (float)get_setting('course_30_form_fee', 500);
        $f30Join = (float)get_setting('course_30_joining_fee', 2500);
        $f30Sec  = (float)get_setting('course_30_second_payment', 3000);
        $b30     = max(1, (int)get_setting('course_30_batches', 26));

        $d45     = max(1, (int)get_setting('course_duration_days', 45));
        $f45Form = (float)get_setting('form_fee', 500);
        $f45Join = (float)get_setting('joining_fee', 3500);
        $f45Sec  = (float)get_setting('second_payment_amount', 4000);
        $b45     = max(1, (int)get_setting('course_45_batches', 39));

        return [
            30 => [
                'days' => 30,
                'label' => '30 Days Course',
                'total_batches' => $b30,
                'form_fee' => $f30Form,
                'joining_fee' => $f30Join,
                'second_payment' => $f30Sec,
                'total_fee' => $f30Form + $f30Join + $f30Sec,
            ],
            $d45 => [
                'days' => $d45,
                'label' => $d45 . ' Days Course',
                'total_batches' => $b45,
                'form_fee' => $f45Form,
                'joining_fee' => $f45Join,
                'second_payment' => $f45Sec,
                'total_fee' => $f45Form + $f45Join + $f45Sec,
            ],
        ];
    }

    public static function getPlan(int $courseDays): array
    {
        $plans = self::getCoursePlans();
        if (isset($plans[$courseDays])) {
            return $plans[$courseDays];
        }
        // Default to 45-day plan
        $defaultDays = max(1, (int)get_setting('course_duration_days', 45));
        return $plans[$defaultDays] ?? reset($plans);
    }

    /**
     * Calculate Double-Batch schedule summary:
     * e.g., 39 batches -> 19 double-batch working days + 1 single-batch day = 20 working days total.
     */
    public static function getDoubleBatchBreakdown(int $totalBatches): array
    {
        $doubleDays = intdiv($totalBatches, 2);
        $remainderSingleDay = $totalBatches % 2;
        $totalWorkingDays = $doubleDays + $remainderSingleDay;

        return [
            'total_batches' => $totalBatches,
            'double_days' => $doubleDays,
            'single_days' => $remainderSingleDay,
            'total_working_days' => $totalWorkingDays,
        ];
    }

    /**
     * Calculate Base Expiry Date for Single or Double Batch:
     * - Sundays are subtracted upfront: 45-Day plan = 39 batches, 30-Day plan = 26 batches.
     * - Single Batch: counts `totalBatches` (e.g., 39) working days (1 batch/day), skipping Sundays.
     * - Double Batch: counts `totalWorkingDays` (e.g., 20 working days for 39 batches) starting from entryDate,
     *   skipping Sundays (since Sunday is always a holiday).
     */
    public static function calculateBaseExpiry(string $entryDate, int $courseDays = 45, bool $isDoubleBatch = false, ?int $totalBatches = null): string
    {
        $plan = self::getPlan($courseDays);
        $batches = max(1, $totalBatches ?? $plan['total_batches']);

        if (!$isDoubleBatch) {
            return self::addWorkingDays($entryDate, $batches);
        }

        $breakdown = self::getDoubleBatchBreakdown($batches);
        $workingDaysNeeded = max(1, $breakdown['total_working_days']);
        return self::addWorkingDays($entryDate, $workingDaysNeeded);
    }

    /**
     * Get Alumni Extra-Days / Practice rate configuration from Settings.
     */
    public static function getAlumniRateConfig(): array
    {
        return [
            'min_days' => max(1, (int)get_setting('alumni_min_days', 5)),
            'rate_tier1' => max(0, (float)get_setting('alumni_rate_tier1', 300)), // 1 - 5 days (min 5)
            'rate_tier2' => max(0, (float)get_setting('alumni_rate_tier2', 270)), // 6 - 10 days
            'rate_tier3' => max(0, (float)get_setting('alumni_rate_tier3', 250)), // 11+ days
        ];
    }

    /**
     * Calculate tiered per-day rate & total for a completed (alumni) student booking extra days.
     */
    public static function calculateAlumniPracticeQuote(int $days): array
    {
        $cfg = self::getAlumniRateConfig();
        if ($days < $cfg['min_days']) {
            throw new InvalidArgumentException("Minimum {$cfg['min_days']} days required for Alumni Batch Practice.");
        }

        if ($days <= 5) {
            $rate = $cfg['rate_tier1'];
            $tierLabel = "Up to 5 Days (â‚¹" . number_format($rate, 0) . "/day)";
        } elseif ($days <= 10) {
            $rate = $cfg['rate_tier2'];
            $tierLabel = "6â€“10 Days (â‚¹" . number_format($rate, 0) . "/day)";
        } else {
            $rate = $cfg['rate_tier3'];
            $tierLabel = "11+ Days (â‚¹" . number_format($rate, 0) . "/day)";
        }

        return [
            'days' => $days,
            'rate_per_day' => $rate,
            'total_amount' => round($days * $rate, 2),
            'tier_label' => $tierLabel,
        ];
    }

    /**
     * Book extra practice days for a completed (alumni) student ONLY.
     */
    public static function bookAlumniPractice(
        int $studentId,
        int $batchId,
        int $daysCount,
        string $startDate,
        string $method,
        ?string $referenceNo,
        ?string $notes,
        int $actorId
    ): int {
        self::ensureSchema();
        $pdo = db();
        $student = get_student($studentId);
        if (!$student) {
            throw new RuntimeException('Student not found.');
        }
        if ($student['status'] !== 'course_completed' && $student['course_status'] !== 'completed') {
            throw new RuntimeException('Extra practice days are ONLY allowed for students who have completed their course. New or active students must follow the full course.');
        }

        $quote = self::calculateAlumniPracticeQuote($daysCount);
        $endDate = self::addWorkingDays($startDate, $daysCount);

        $pdo->beginTransaction();
        try {
            // Record payment as 'other' with clear note
            $receiptNo = generate_receipt_no();
            $payNote = "Alumni Practice ({$daysCount} days @ â‚¹{$quote['rate_per_day']}/day)" . ($notes ? " - {$notes}" : '');
            $pStmt = $pdo->prepare("
                INSERT INTO payments (student_id, stage, amount, method, reference_no, receipt_no, status, collected_by, payment_date, notes)
                VALUES (?, 'other', ?, ?, ?, ?, 'success', ?, NOW(), ?)
            ");
            $pStmt->execute([
                $studentId,
                $quote['total_amount'],
                $method,
                $referenceNo ?: null,
                $receiptNo,
                $actorId,
                $payNote
            ]);
            $paymentId = (int)$pdo->lastInsertId();

            $bStmt = $pdo->prepare("
                INSERT INTO alumni_practice_bookings
                    (student_id, student_name, student_mobile, is_manual_alumni, batch_id, days_count, rate_per_day, total_amount,
                     status, start_date, end_date, payment_status, payment_method, payment_reference, receipt_no, paid_at,
                     payment_id, notes, created_by, joined_by, joined_at)
                VALUES (?, ?, ?, 0, ?, ?, ?, ?, 'joined', ?, ?, 'paid', ?, ?, ?, NOW(), ?, ?, ?, ?, NOW())
            ");
            $bStmt->execute([
                $studentId,
                $student['name'],
                $student['student_mobile'],
                $batchId,
                $daysCount,
                $quote['rate_per_day'],
                $quote['total_amount'],
                $startDate,
                $endDate,
                $method,
                $referenceNo ?: null,
                $receiptNo,
                $paymentId,
                $notes ?: null,
                $actorId,
                $actorId,
            ]);
            $bookingId = (int)$pdo->lastInsertId();

            log_audit('student', $studentId, 'alumni_practice_booking', null, [
                'booking_id' => $bookingId,
                'batch_id' => $batchId,
                'days' => $daysCount,
                'rate_per_day' => $quote['rate_per_day'],
                'total_amount' => $quote['total_amount'],
                'receipt_no' => $receiptNo,
            ]);

            $pdo->commit();
            return $bookingId;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Get live seat availability across all active batches for offering to alumni students.
     */
    public static function getBatchAvailabilityForAlumni(): array
    {
        self::ensureSchema();
        $pdo = db();
        $batches = $pdo->query("SELECT id, name, start_time, end_time, capacity FROM batches WHERE is_active = 1 ORDER BY start_time")->fetchAll();
        $today = date('Y-m-d');

        // Active regular students per batch
        $regRows = $pdo->query("
            SELECT batch_id, COUNT(*) AS cnt FROM (
                SELECT joined_batch_id AS batch_id FROM students WHERE status IN ('active','extended') AND joined_batch_id IS NOT NULL
                UNION ALL
                SELECT secondary_batch_id AS batch_id FROM students WHERE status IN ('active','extended') AND is_double_batch = 1 AND secondary_batch_id IS NOT NULL
            ) t GROUP BY batch_id
        ")->fetchAll(PDO::FETCH_KEY_PAIR);

        // Active joined alumni per batch
        $aluActStmt = $pdo->prepare("
            SELECT batch_id, COUNT(*) AS cnt
            FROM alumni_practice_bookings
            WHERE status = 'joined' AND (end_date IS NULL OR end_date >= ?)
            GROUP BY batch_id
        ");
        $aluActStmt->execute([$today]);
        $aluActRows = $aluActStmt->fetchAll(PDO::FETCH_KEY_PAIR);

        // Waiting alumni per batch
        $aluWaitRows = $pdo->query("
            SELECT batch_id, COUNT(*) AS cnt
            FROM alumni_practice_bookings
            WHERE status = 'waiting'
            GROUP BY batch_id
        ")->fetchAll(PDO::FETCH_KEY_PAIR);

        foreach ($batches as &$b) {
            $bid = (int)$b['id'];
            $cap = (int)$b['capacity'];
            $reg = (int)($regRows[$bid] ?? 0);
            $aluAct = (int)($aluActRows[$bid] ?? 0);
            $b['active_regular'] = $reg;
            $b['active_alumni'] = $aluAct;
            $b['occupied_seats'] = $reg + $aluAct;
            $b['available_seats'] = max(0, $cap - $reg - $aluAct);
            $b['alumni_waiting_count'] = (int)($aluWaitRows[$bid] ?? 0);
        }
        unset($b);
        return $batches;
    }

    /**
     * Add an old/completed student (either linked from DB or manually entered) into the
     * separate Alumni Practice Waiting List for their selected batch.
     * Note: Does NOT strictly validate against students table because historical (>1 month)
     * student records may not exist in the DB.
     */
    public static function createAlumniWaitingBooking(array $data, int $actorId): int
    {
        self::ensureSchema();
        $pdo = db();

        $studentId = !empty($data['student_id']) ? (int)$data['student_id'] : null;
        $isManual = $studentId ? 0 : 1;
        $studentName = trim((string)($data['student_name'] ?? ''));
        $studentMobile = trim((string)($data['student_mobile'] ?? ''));
        $batchId = (int)($data['batch_id'] ?? 0);
        $daysCount = (int)($data['days_count'] ?? 0);
        $notes = trim((string)($data['notes'] ?? '')) ?: null;

        if ($studentId) {
            $student = get_student($studentId);
            if (!$student) {
                throw new RuntimeException('Selected student record not found.');
            }
            $isCompleted = ($student['status'] ?? '') === 'course_completed'
                || ($student['course_status'] ?? '') === 'completed'
                || (
                    in_array($student['status'] ?? '', ['active', 'extended'], true)
                    && empty($student['is_paused'])
                    && !empty($student['final_expiry_date'])
                    && $student['final_expiry_date'] < date('Y-m-d')
                );
            if (!$isCompleted) {
                throw new RuntimeException('Only students who have completed their course and exited can be added to Alumni Practice.');
            }
            if ($studentName === '') {
                $studentName = (string)$student['name'];
            }
            if ($studentMobile === '') {
                $studentMobile = (string)$student['student_mobile'];
            }
        } else {
            if ($studentName === '') {
                throw new RuntimeException('Student Name is required.');
            }
            if ($studentMobile === '') {
                throw new RuntimeException('Student Mobile Number is required.');
            }

            // Link to existing Course Completed student by mobile, or auto-create in students (Course Completed)
            $cleanMob = preg_replace('/\D/', '', $studentMobile);
            $last10 = strlen($cleanMob) >= 10 ? substr($cleanMob, -10) : $cleanMob;
            if ($last10 !== '') {
                $findStmt = $pdo->prepare("
                    SELECT id, status, course_status
                    FROM students
                    WHERE REPLACE(REPLACE(REPLACE(student_mobile, ' ', ''), '-', ''), '+91', '') = ?
                      AND is_temporary = 0
                    ORDER BY id DESC LIMIT 1
                ");
                $findStmt->execute([$last10]);
                $existing = $findStmt->fetch(PDO::FETCH_ASSOC);
                if ($existing && ($existing['status'] === 'course_completed' || $existing['course_status'] === 'completed')) {
                    $studentId = (int)$existing['id'];
                }
            }

            if (!$studentId) {
                $formNo = generate_form_no();
                $insStudent = $pdo->prepare("
                    INSERT INTO students
                        (form_no, form_submit_date, form_status, confirmed_at,
                         name, student_mobile, address,
                         course_duration_days, course_total_batches,
                         course_status, status, is_imported, created_by, created_at)
                    VALUES
                        (?, NOW(), 'confirmed', NOW(),
                         ?, ?, 'Old Student',
                         45, 39,
                         'completed', 'course_completed', 1, ?, NOW())
                ");
                $insStudent->execute([$formNo, $studentName, $studentMobile, $actorId]);
                $studentId = (int)$pdo->lastInsertId();
                log_audit('student', $studentId, 'create_old_alumni_student', null, [
                    'form_no' => $formNo,
                    'name' => $studentName,
                    'student_mobile' => $studentMobile,
                ]);
            }
        }

        if ($batchId <= 0) {
            throw new RuntimeException('Please select a batch.');
        }

        $quote = self::calculateAlumniPracticeQuote($daysCount);

        $stmt = $pdo->prepare("
            INSERT INTO alumni_practice_bookings
                (student_id, student_name, student_mobile, is_manual_alumni, batch_id, days_count,
                 rate_per_day, total_amount, status, payment_status, notes, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'waiting', 'pending', ?, ?)
        ");
        $stmt->execute([
            $studentId,
            $studentName,
            $studentMobile,
            $isManual,
            $batchId,
            $daysCount,
            $quote['rate_per_day'],
            $quote['total_amount'],
            $notes,
            $actorId,
        ]);
        $bookingId = (int)$pdo->lastInsertId();

        log_audit('alumni_practice', $bookingId, 'create_waiting', null, [
            'student_id' => $studentId,
            'student_name' => $studentName,
            'is_manual' => $isManual,
            'batch_id' => $batchId,
            'days' => $daysCount,
            'total_amount' => $quote['total_amount'],
        ]);

        return $bookingId;
    }

    /**
     * Edit an alumni practice booking (name, mobile, batch, days, start_date, status, notes).
     */
    public static function updateAlumniBooking(int $bookingId, array $data, int $actorId): void
    {
        self::ensureSchema();
        $pdo = db();
        $stmt = $pdo->prepare("SELECT * FROM alumni_practice_bookings WHERE id = ?");
        $stmt->execute([$bookingId]);
        $existing = $stmt->fetch();
        if (!$existing) {
            throw new RuntimeException('Alumni practice booking not found.');
        }

        $studentName = trim((string)($data['student_name'] ?? $existing['student_name'] ?? ''));
        $studentMobile = trim((string)($data['student_mobile'] ?? $existing['student_mobile'] ?? ''));
        $batchId = (int)($data['batch_id'] ?? $existing['batch_id']);
        $daysCount = (int)($data['days_count'] ?? $existing['days_count']);
        $notes = trim((string)($data['notes'] ?? '')) ?: null;
        $status = (string)($data['status'] ?? $existing['status']);
        if (!in_array($status, ['waiting', 'joined', 'completed', 'cancelled'], true)) {
            $status = $existing['status'];
        }

        if ($studentName === '' || $studentMobile === '') {
            throw new RuntimeException('Student name and mobile number are required.');
        }
        if ($batchId <= 0) {
            throw new RuntimeException('Please select a valid batch.');
        }

        $quote = self::calculateAlumniPracticeQuote($daysCount);
        $startDate = !empty($data['start_date']) ? trim((string)$data['start_date']) : $existing['start_date'];
        $endDate = $existing['end_date'];

        if ($status === 'waiting' || $status === 'cancelled') {
            if (empty($data['start_date'])) {
                $startDate = null;
                $endDate = null;
            }
        } elseif ($startDate) {
            $endDate = self::addWorkingDays($startDate, $daysCount);
        }

        $upd = $pdo->prepare("
            UPDATE alumni_practice_bookings
            SET student_name = ?, student_mobile = ?, batch_id = ?, days_count = ?,
                rate_per_day = ?, total_amount = ?, status = ?, start_date = ?, end_date = ?, notes = ?
            WHERE id = ?
        ");
        $upd->execute([
            $studentName,
            $studentMobile,
            $batchId,
            $daysCount,
            $quote['rate_per_day'],
            $quote['total_amount'],
            $status,
            $startDate,
            $endDate,
            $notes,
            $bookingId,
        ]);

        log_audit('alumni_practice', $bookingId, 'update', $existing, [
            'student_name' => $studentName,
            'batch_id' => $batchId,
            'days_count' => $daysCount,
            'status' => $status,
            'start_date' => $startDate,
        ]);
    }

    /**
     * Give joining to a waiting alumni student on a chosen joining date (and optional batch change).
     * Optionally collects payment at the same time.
     */
    public static function giveAlumniJoining(
        int $bookingId,
        string $startDate,
        ?int $batchId,
        bool $collectPayment,
        string $method,
        ?string $referenceNo,
        ?string $notes,
        int $actorId
    ): void {
        self::ensureSchema();
        $pdo = db();
        $stmt = $pdo->prepare("SELECT * FROM alumni_practice_bookings WHERE id = ?");
        $stmt->execute([$bookingId]);
        $booking = $stmt->fetch();
        if (!$booking) {
            throw new RuntimeException('Alumni practice booking not found.');
        }
        if ($startDate === '') {
            throw new RuntimeException('Please select a joining date.');
        }

        $targetBatchId = ($batchId && $batchId > 0) ? $batchId : (int)$booking['batch_id'];
        $daysCount = (int)$booking['days_count'];
        $endDate = self::addWorkingDays($startDate, $daysCount);

        $pdo->beginTransaction();
        try {
            $paymentId = $booking['payment_id'] ? (int)$booking['payment_id'] : null;
            $paymentStatus = $booking['payment_status'] ?? 'pending';
            $receiptNo = $booking['receipt_no'] ?? null;
            $payMethod = $booking['payment_method'] ?? null;
            $payRef = $booking['payment_reference'] ?? null;
            $paidAt = $booking['paid_at'] ?? null;

            if ($collectPayment && $paymentStatus !== 'paid') {
                $payMethod = in_array($method, ['cash', 'upi', 'bank_transfer', 'card', 'other'], true) ? $method : 'cash';
                $payRef = $referenceNo ?: null;
                $paidAt = date('Y-m-d H:i:s');
                $paymentStatus = 'paid';

                if (!empty($booking['student_id'])) {
                    $receiptNo = generate_receipt_no();
                    $payNote = "Alumni Practice ({$daysCount} days @ â‚¹{$booking['rate_per_day']}/day)" . ($notes ? " - {$notes}" : '');
                    $pStmt = $pdo->prepare("
                        INSERT INTO payments (student_id, stage, amount, method, reference_no, receipt_no, status, collected_by, payment_date, notes)
                        VALUES (?, 'other', ?, ?, ?, ?, 'success', ?, NOW(), ?)
                    ");
                    $pStmt->execute([
                        (int)$booking['student_id'],
                        (float)$booking['total_amount'],
                        $payMethod,
                        $payRef,
                        $receiptNo,
                        $actorId,
                        $payNote,
                    ]);
                    $paymentId = (int)$pdo->lastInsertId();
                } else {
                    $receiptNo = 'AP-' . date('Ymd') . '-' . str_pad((string)$bookingId, 4, '0', STR_PAD_LEFT);
                }
            }

            $finalNotes = $notes !== null && $notes !== '' ? $notes : $booking['notes'];

            $upd = $pdo->prepare("
                UPDATE alumni_practice_bookings
                SET batch_id = ?, status = 'joined', start_date = ?, end_date = ?,
                    payment_status = ?, payment_method = ?, payment_reference = ?,
                    receipt_no = ?, paid_at = ?, payment_id = ?, notes = ?,
                    joined_by = ?, joined_at = NOW()
                WHERE id = ?
            ");
            $upd->execute([
                $targetBatchId,
                $startDate,
                $endDate,
                $paymentStatus,
                $payMethod,
                $payRef,
                $receiptNo,
                $paidAt,
                $paymentId,
                $finalNotes,
                $actorId,
                $bookingId,
            ]);

            log_audit('alumni_practice', $bookingId, 'give_joining', null, [
                'batch_id' => $targetBatchId,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'payment_status' => $paymentStatus,
                'receipt_no' => $receiptNo,
            ]);

            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Collect payment for an alumni practice booking that is still pending payment.
     */
    public static function collectAlumniPayment(int $bookingId, string $method, ?string $referenceNo, int $actorId): void
    {
        self::ensureSchema();
        $pdo = db();
        $stmt = $pdo->prepare("SELECT * FROM alumni_practice_bookings WHERE id = ?");
        $stmt->execute([$bookingId]);
        $booking = $stmt->fetch();
        if (!$booking) {
            throw new RuntimeException('Alumni practice booking not found.');
        }
        if (($booking['payment_status'] ?? '') === 'paid') {
            throw new RuntimeException('Payment is already collected for this booking.');
        }

        $payMethod = in_array($method, ['cash', 'upi', 'bank_transfer', 'card', 'other'], true) ? $method : 'cash';
        $payRef = $referenceNo ?: null;

        $pdo->beginTransaction();
        try {
            $paymentId = null;
            if (!empty($booking['student_id'])) {
                $receiptNo = generate_receipt_no();
                $payNote = "Alumni Practice ({$booking['days_count']} days @ â‚¹{$booking['rate_per_day']}/day)";
                $pStmt = $pdo->prepare("
                    INSERT INTO payments (student_id, stage, amount, method, reference_no, receipt_no, status, collected_by, payment_date, notes)
                    VALUES (?, 'other', ?, ?, ?, ?, 'success', ?, NOW(), ?)
                ");
                $pStmt->execute([
                    (int)$booking['student_id'],
                    (float)$booking['total_amount'],
                    $payMethod,
                    $payRef,
                    $receiptNo,
                    $actorId,
                    $payNote,
                ]);
                $paymentId = (int)$pdo->lastInsertId();
            } else {
                $receiptNo = 'AP-' . date('Ymd') . '-' . str_pad((string)$bookingId, 4, '0', STR_PAD_LEFT);
            }

            $pdo->prepare("
                UPDATE alumni_practice_bookings
                SET payment_status = 'paid', payment_method = ?, payment_reference = ?,
                    receipt_no = ?, paid_at = NOW(), payment_id = COALESCE(?, payment_id)
                WHERE id = ?
            ")->execute([$payMethod, $payRef, $receiptNo, $paymentId, $bookingId]);

            log_audit('alumni_practice', $bookingId, 'collect_payment', null, [
                'method' => $payMethod,
                'amount' => $booking['total_amount'],
                'receipt_no' => $receiptNo,
            ]);

            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Mark a joined alumni practice booking as completed.
     */
    public static function markAlumniCompleted(int $bookingId, int $actorId): void
    {
        self::ensureSchema();
        $pdo = db();
        $pdo->prepare("UPDATE alumni_practice_bookings SET status = 'completed' WHERE id = ?")->execute([$bookingId]);
        log_audit('alumni_practice', $bookingId, 'mark_completed', null, ['actor_id' => $actorId]);
    }

    /**
     * Delete an alumni practice booking.
     */
    public static function deleteAlumniBooking(int $bookingId, int $actorId): void
    {
        self::ensureSchema();
        $pdo = db();
        $stmt = $pdo->prepare("SELECT * FROM alumni_practice_bookings WHERE id = ?");
        $stmt->execute([$bookingId]);
        $existing = $stmt->fetch();
        if (!$existing) {
            throw new RuntimeException('Alumni practice booking not found.');
        }
        $pdo->prepare("DELETE FROM alumni_practice_bookings WHERE id = ?")->execute([$bookingId]);
        log_audit('alumni_practice', $bookingId, 'delete', $existing, ['actor_id' => $actorId]);
    }

    /**
     * Re-enroll a completed (alumni) student into a brand new full course (30 or 45 days)
     * following the full new-student flow: Form Fee (₹500 compulsory) -> Waiting List -> Confirm Joining.
     * Archives the completed course into student_course_enrollments and applies Old Student Discount if enabled.
     */
    public static function reEnrollStudentCourse(
        int $studentId,
        int $courseDays,
        ?int $preferredBatchId,
        bool $anyBatch,
        bool $applyDiscount,
        int $actorId,
        ?string $notes = null
    ): int {
        self::ensureSchema();
        $pdo = db();
        $student = get_student($studentId);
        if (!$student) {
            throw new RuntimeException('Student not found.');
        }
        if ($student['status'] !== 'course_completed' && $student['course_status'] !== 'completed') {
            throw new RuntimeException('Course Re-Enrollment is only available after the current course is completed.');
        }
        if (!$anyBatch && !$preferredBatchId) {
            throw new InvalidArgumentException('Please select a Preferred Batch or tick "Any Batch".');
        }

        $plan = self::getPlan($courseDays);
        $snapFormFee = $plan['form_fee'];
        $snapJoiningFee = $plan['joining_fee'];
        $snapSecondPayment = $plan['second_payment'];
        $rejoinDiscount = 0.0;
        if ($applyDiscount) {
            $rejoinDiscount = max(0.0, (float)get_setting('old_student_rejoin_discount', 500));
            $remDisc = min($rejoinDiscount, $snapJoiningFee + $snapSecondPayment);
            $fromJoin = min($remDisc, $snapJoiningFee);
            $snapJoiningFee -= $fromJoin;
            $remDisc -= $fromJoin;
            if ($remDisc > 0) {
                $snapSecondPayment = max(0.0, $snapSecondPayment - $remDisc);
            }
        }
        $snapTotalFee = $snapFormFee + $snapJoiningFee + $snapSecondPayment;

        $oldCycle = max(1, (int)($student['course_cycle'] ?? 1));
        $newCycle = $oldCycle + 1;

        $pdo->beginTransaction();
        try {
            // 1. Archive previous course into student_course_enrollments if not already archived
            $chk = $pdo->prepare("SELECT COUNT(*) FROM student_course_enrollments WHERE student_id = ? AND cycle_number = ?");
            $chk->execute([$studentId, $oldCycle]);
            if ((int)$chk->fetchColumn() === 0) {
                $pdo->prepare("
                    INSERT INTO student_course_enrollments
                        (student_id, cycle_number, course_duration_days, course_total_batches, is_double_batch,
                         primary_batch_id, secondary_batch_id, entry_date, base_expiry_date, final_expiry_date,
                         form_fee_amount, joining_fee_amount, second_payment_amount, total_course_fee,
                         status, completed_at, notes, created_by)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'completed', NOW(), ?, ?)
                ")->execute([
                    $studentId,
                    $oldCycle,
                    (int)($student['course_duration_days'] ?? 45),
                    (int)($student['course_total_batches'] ?? 39),
                    (int)($student['is_double_batch'] ?? 0),
                    $student['joined_batch_id'] ?: null,
                    $student['secondary_batch_id'] ?: null,
                    $student['entry_date'] ?: null,
                    $student['base_expiry_date'] ?: null,
                    $student['final_expiry_date'] ?: null,
                    $student['form_fee_amount'] ?: null,
                    $student['joining_fee_amount'] ?: null,
                    $student['second_payment_amount'] ?: null,
                    $student['total_course_fee'] ?: null,
                    'Completed Cycle #' . $oldCycle,
                    $actorId,
                ]);
            }

            // 2. Reset student into new-student flow (Form Fee -> Waiting List -> Confirm Joining)
            $pdo->prepare("
                UPDATE students SET
                    course_cycle = ?,
                    course_duration_days = ?,
                    course_total_batches = ?,
                    is_double_batch = 0,
                    preferred_batch_id = ?,
                    any_batch = ?,
                    joined_batch_id = NULL,
                    secondary_batch_id = NULL,
                    secondary_any_batch = 0,
                    entry_date = NULL,
                    base_expiry_date = NULL,
                    final_expiry_date = NULL,
                    expected_joining_date = NULL,
                    form_status = 'draft',
                    confirmed_at = NULL,
                    course_status = 'not_started',
                    status = 'draft',
                    is_paused = 0,
                    paused_at = NULL,
                    paused_remaining_days = 0,
                    paused_remaining_batches = 0,
                    form_fee_amount = ?,
                    joining_fee_amount = ?,
                    second_payment_amount = ?,
                    total_course_fee = ?,
                    updated_at = NOW()
                WHERE id = ?
            ")->execute([
                $newCycle,
                $plan['days'],
                $plan['total_batches'],
                $anyBatch ? null : $preferredBatchId,
                $anyBatch ? 1 : 0,
                $snapFormFee,
                $snapJoiningFee,
                $snapSecondPayment,
                $snapTotalFee,
                $studentId,
            ]);

            log_audit('student', $studentId, 'course_re_enroll', null, [
                'cycle' => $newCycle,
                'course_days' => $plan['days'],
                'preferred_batch_id' => $anyBatch ? null : $preferredBatchId,
                'any_batch' => $anyBatch ? 1 : 0,
                'discount_applied' => $rejoinDiscount,
                'total_course_fee' => $snapTotalFee,
                'notes' => $notes,
            ]);

            $pdo->commit();
            return $newCycle;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Count working days (excluding Sundays) between two dates inclusive.
     */
    public static function countWorkingDays(string $startDate, string $endDateInclusive): int
    {
        $start = new DateTime($startDate);
        $end = new DateTime($endDateInclusive);
        if ($end < $start) {
            return 0;
        }
        $count = 0;
        $cursor = clone $start;
        while ($cursor <= $end) {
            if ((int)$cursor->format('w') !== 0) {
                $count++;
            }
            $cursor->modify('+1 day');
        }
        return $count;
    }

    /**
     * Advance from startDate by $workingDaysNeeded working days (skipping Sundays).
     * workingDaysNeeded = 1 returns startDate (or next Monday if startDate is Sunday).
     */
    public static function addWorkingDays(string $startDate, int $workingDaysNeeded): string
    {
        $workingDaysNeeded = max(1, $workingDaysNeeded);
        $cursor = new DateTime($startDate);
        $counted = 0;
        while (true) {
            if ((int)$cursor->format('w') !== 0) {
                $counted++;
                if ($counted >= $workingDaysNeeded) {
                    break;
                }
            }
            $cursor->modify('+1 day');
        }
        return $cursor->format('Y-m-d');
    }

    /**
     * Move a date earlier by $workingDaysBack working days (skipping Sundays).
     */
    public static function subtractWorkingDays(string $dateStr, int $workingDaysBack): string
    {
        $workingDaysBack = max(0, $workingDaysBack);
        $cursor = new DateTime($dateStr);
        $moved = 0;
        while ($moved < $workingDaysBack) {
            $cursor->modify('-1 day');
            if ((int)$cursor->format('w') !== 0) {
                $moved++;
            }
        }
        return $cursor->format('Y-m-d');
    }

    /**
     * Get the latest daily batch end_time ('HH:MM:SS') for a student based on primary (and secondary if double).
     */
    public static function getStudentDailyBatchEndTime(array $student): ?string
    {
        $ids = [];
        if (!empty($student['joined_batch_id'])) {
            $ids[] = (int)$student['joined_batch_id'];
        }
        if (!empty($student['is_double_batch']) && !empty($student['secondary_batch_id'])) {
            $ids[] = (int)$student['secondary_batch_id'];
        }
        $ids = array_values(array_unique(array_filter($ids)));
        if (!$ids) {
            return null;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = db()->prepare("SELECT MAX(end_time) FROM batches WHERE id IN ($placeholders)");
        $stmt->execute($ids);
        $endTime = $stmt->fetchColumn();
        return $endTime ? (string)$endTime : null;
    }

    /**
     * Estimate remaining batches for a student as of $asOfDate (defaults to today, or tomorrow if today's batch has ended).
     * All calculations are batch-wise (Sundays excluded).
     */
    public static function getRemainingBatchesEstimate(array $student, ?string $asOfDate = null): array
    {
        $asOf = $asOfDate ?: date('Y-m-d');
        $totalBatches = max(1, (int)($student['course_total_batches'] ?? 39));
        $isDouble = !empty($student['is_double_batch']);
        $expiry = $student['final_expiry_date'] ?: $student['base_expiry_date'];

        if ($asOfDate === null && $expiry && !empty($student['entry_date'])) {
            $today = date('Y-m-d');
            if ($today >= $student['entry_date'] && $today <= $expiry) {
                $batchEnd = self::getStudentDailyBatchEndTime($student);
                if ($batchEnd !== null && date('H:i:s') >= $batchEnd) {
                    $asOf = date('Y-m-d', strtotime($today . ' +1 day'));
                }
            }
        }

        if (!empty($student['is_paused']) || ($student['status'] ?? '') === 'paused') {
            $banked = (int)($student['paused_remaining_batches'] ?? 0);
            if ($banked <= 0) {
                $banked = (int)($student['paused_remaining_days'] ?? 0);
            }
            $banked = max(0, $banked);
            return [
                'total_batches' => $totalBatches,
                'remaining_working_days' => $isDouble ? (int)ceil($banked / 2) : $banked,
                'remaining_batches' => $banked,
                'batches_used' => max(0, $totalBatches - $banked),
            ];
        }

        if (!$expiry || empty($student['entry_date'])) {
            return [
                'total_batches' => $totalBatches,
                'remaining_working_days' => 0,
                'remaining_batches' => $totalBatches,
                'batches_used' => 0,
            ];
        }

        $remWorkingDays = self::countWorkingDays($asOf, $expiry);
        if ($isDouble && $remWorkingDays > 0) {
            // Check if the current Double Batch schedule ends with an odd single-batch day
            $scheduleBatches = $totalBatches;
            if (!empty($student['id'])) {
                try {
                    $stmt = db()->prepare(
                        "SELECT batches_remaining FROM student_batch_mode_logs
                         WHERE student_id = ? AND action_type IN ('switch_to_double', 'switch_to_single', 'missed_batch_credit')
                         ORDER BY id DESC LIMIT 1"
                    );
                    $stmt->execute([(int)$student['id']]);
                    $logged = $stmt->fetchColumn();
                    if ($logged !== false && (int)$logged > 0) {
                        $scheduleBatches = (int)$logged;
                    }
                } catch (Throwable $e) {
                    // Ignore if table not yet created
                }
            }
            $hasOddFinalDay = ($scheduleBatches % 2) === 1;
            $remBatches = ($remWorkingDays * 2) - ($hasOddFinalDay ? 1 : 0);
        } else {
            $remBatches = $remWorkingDays;
        }

        $isExtended = !empty($student['base_expiry_date']) && $expiry > $student['base_expiry_date'];
        if (!$isExtended) {
            $remBatches = min($totalBatches, $remBatches);
        }
        $remBatches = max(0, $remBatches);
        $used = max(0, $totalBatches - $remBatches);

        return [
            'total_batches' => $totalBatches,
            'remaining_working_days' => $remWorkingDays,
            'remaining_batches' => $remBatches,
            'batches_used' => $used,
        ];
    }

    /**
     * Mid-course switch between Single Batch <-> Double Batch (or assign Any Available Secondary Batch).
     * Automatically recalculates remaining batches into new expiry date and logs the change.
     */
    public static function switchBatchMode(
        int $studentId,
        bool $toDouble,
        ?int $secondaryBatchId,
        bool $secondaryAnyBatch,
        string $effectiveDate,
        int $remainingBatches,
        int $actorId,
        ?string $notes = null,
        bool $allowManualRemaining = false
    ): array {
        self::ensureSchema();
        require_once __DIR__ . '/../course_engine.php';
        require_once __DIR__ . '/../queue_engine.php';

        $pdo = db();
        $student = get_student($studentId);
        if (!$student) {
            throw new RuntimeException('Student not found.');
        }
        if (!in_array($student['status'], ['active', 'extended', 'joining_confirmed'], true) && strpos($student['status'], 'waiting') !== 0) {
            throw new RuntimeException('Batch mode can only be changed for waiting or active students.');
        }

        $effDt = DateTime::createFromFormat('Y-m-d', $effectiveDate);
        if (!$effDt || $effDt->format('Y-m-d') !== $effectiveDate) {
            throw new InvalidArgumentException('Please enter a valid Effective From Date.');
        }
        if ((int)$effDt->format('w') === 0) {
            throw new InvalidArgumentException('Effective From Date cannot be a Sunday (institute holiday). Please select a working day.');
        }
        if (!empty($student['entry_date']) && $effectiveDate < $student['entry_date']) {
            throw new InvalidArgumentException('Effective From Date cannot be earlier than Entry Date (' . $student['entry_date'] . ').');
        }
        $todayStr = date('Y-m-d');
        if (!$allowManualRemaining && $effectiveDate < $todayStr) {
            throw new InvalidArgumentException('Effective From Date cannot be in the past. Select today or a future working day.');
        }

        if (!$allowManualRemaining && $toDouble && $effectiveDate === $todayStr) {
            $nowTime = date('H:i:s');
            if (!$secondaryAnyBatch && $secondaryBatchId) {
                $bStmt = $pdo->prepare("SELECT name, end_time FROM batches WHERE id = ?");
                $bStmt->execute([$secondaryBatchId]);
                $bRow = $bStmt->fetch(PDO::FETCH_ASSOC);
                if ($bRow && !empty($bRow['end_time']) && $nowTime >= $bRow['end_time']) {
                    throw new RuntimeException("Selected 2nd Batch ({$bRow['name']}) has already ended for today. Double Batch cannot start today — please choose tomorrow or the next working day.");
                }
            } elseif ($secondaryAnyBatch) {
                $maxEndStmt = $pdo->prepare("SELECT MAX(end_time) FROM batches WHERE is_active = 1 AND id != ?");
                $maxEndStmt->execute([(int)($student['joined_batch_id'] ?? 0)]);
                $maxEnd = $maxEndStmt->fetchColumn();
                if ($maxEnd && $nowTime >= $maxEnd) {
                    throw new RuntimeException("All batches have already ended for today. Double Batch cannot start today — please choose tomorrow or the next working day.");
                }
            }
        }

        $oldSecondaryId = !empty($student['secondary_batch_id']) ? (int)$student['secondary_batch_id'] : null;
        $oldExpiry = $student['final_expiry_date'];
        $totalBatches = max(1, (int)($student['course_total_batches'] ?? 39));

        if (!empty($student['entry_date']) && $oldExpiry) {
            if (!$allowManualRemaining) {
                $est = self::getRemainingBatchesEstimate($student, $effectiveDate);
                $remainingBatches = (int)$est['remaining_batches'];
                if ($remainingBatches <= 0) {
                    throw new RuntimeException("No remaining batches as of {$effectiveDate} (Current Last Class Day is {$oldExpiry}). Use Extension or Edit if you need to adjust dates.");
                }
            } else {
                $remainingBatches = max(1, min($totalBatches, $remainingBatches));
            }
        } else {
            $remainingBatches = max(1, min($totalBatches, $remainingBatches));
        }

        if ($toDouble && !$secondaryAnyBatch) {
            if (!$secondaryBatchId) {
                throw new InvalidArgumentException('Please select a Secondary Batch OR tick "Any Available Batch".');
            }
            if ((int)$student['joined_batch_id'] === $secondaryBatchId) {
                throw new InvalidArgumentException('Secondary Batch cannot be the same as the Primary Batch.');
            }
            if (!empty($student['joined_batch_id'])) {
                $cap = get_batch_capacity($secondaryBatchId);
                if ((int)$student['secondary_batch_id'] !== $secondaryBatchId && count_active_students_in_batch($secondaryBatchId) >= $cap) {
                    throw new RuntimeException("Selected Secondary Batch is currently full ({$cap}/{$cap}). Choose another batch or select 'Any Available Batch'.");
                }
            }
        }

        $newExpiry = $oldExpiry;

        // Recalculate expiry if student has already started course
        if (!empty($student['entry_date']) && $oldExpiry) {
            if ($toDouble) {
                $breakdown = self::getDoubleBatchBreakdown($remainingBatches);
                $newExpiry = self::addWorkingDays($effectiveDate, $breakdown['total_working_days']);
            } else {
                $newExpiry = self::addWorkingDays($effectiveDate, $remainingBatches);
            }
        }

        $pdo->beginTransaction();
        try {
            $newSecId = $toDouble ? ($secondaryAnyBatch ? null : $secondaryBatchId) : null;
            $newSecAny = ($toDouble && $secondaryAnyBatch) ? 1 : 0;

            $pdo->prepare("
                UPDATE students SET
                    is_double_batch = ?,
                    secondary_batch_id = ?,
                    secondary_any_batch = ?,
                    final_expiry_date = ?,
                    updated_at = NOW()
                WHERE id = ?
            ")->execute([
                $toDouble ? 1 : 0,
                $newSecId,
                $newSecAny,
                $newExpiry,
                $studentId,
            ]);

            $actionType = $toDouble ? 'switch_to_double' : 'switch_to_single';
            $pdo->prepare("
                INSERT INTO student_batch_mode_logs
                    (student_id, action_type, effective_date, batches_remaining, old_expiry_date, new_expiry_date, secondary_batch_id, notes, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([
                $studentId,
                $actionType,
                $effectiveDate,
                $remainingBatches,
                $oldExpiry,
                $newExpiry,
                $newSecId,
                $notes ?: ($newSecAny ? 'Double Batch (Any Available Batch requested)' : null),
                $actorId,
            ]);

            log_audit('student', $studentId, $actionType, [
                'is_double_batch' => $student['is_double_batch'],
                'secondary_batch_id' => $oldSecondaryId,
                'final_expiry_date' => $oldExpiry,
            ], [
                'is_double_batch' => $toDouble ? 1 : 0,
                'secondary_batch_id' => $newSecId,
                'secondary_any_batch' => $newSecAny,
                'remaining_batches' => $remainingBatches,
                'final_expiry_date' => $newExpiry,
            ]);

            $pdo->commit();

            if ($oldSecondaryId && $oldSecondaryId !== $newSecId) {
                recalculate_expected_joining_dates($oldSecondaryId);
            }
            if ($newSecId) {
                recalculate_expected_joining_dates($newSecId);
            }

            return [
                'old_expiry' => $oldExpiry,
                'new_expiry' => $newExpiry,
                'remaining_batches' => $remainingBatches,
                'to_double' => $toDouble,
            ];
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Change only the 2nd Daily Batch slot for a student already in Double Batch mode.
     * Never alters final_expiry_date or remaining batches.
     */
    public static function changeSecondaryBatch(
        int $studentId,
        ?int $secondaryBatchId,
        bool $secondaryAnyBatch,
        int $actorId,
        ?string $notes = null
    ): array {
        self::ensureSchema();
        require_once __DIR__ . '/../course_engine.php';
        require_once __DIR__ . '/../queue_engine.php';

        $pdo = db();
        $student = get_student($studentId);
        if (!$student) {
            throw new RuntimeException('Student not found.');
        }
        if (empty($student['is_double_batch'])) {
            throw new RuntimeException('Student is not in Double Batch mode. Use "Switch to Double Batch" instead.');
        }
        if (!in_array($student['status'], ['active', 'extended', 'joining_confirmed'], true) && strpos($student['status'], 'waiting') !== 0) {
            throw new RuntimeException('2nd Batch can only be changed for waiting or active students.');
        }

        if (!$secondaryAnyBatch) {
            if (!$secondaryBatchId) {
                throw new InvalidArgumentException('Please select a 2nd Batch OR tick "Any Available Batch".');
            }
            if ((int)$student['joined_batch_id'] === $secondaryBatchId) {
                throw new InvalidArgumentException('2nd Batch cannot be the same as the Primary Batch.');
            }
            if (!empty($student['joined_batch_id'])) {
                $cap = get_batch_capacity($secondaryBatchId);
                if ((int)$student['secondary_batch_id'] !== $secondaryBatchId && count_active_students_in_batch($secondaryBatchId) >= $cap) {
                    throw new RuntimeException("Selected 2nd Batch is currently full ({$cap}/{$cap}). Choose another batch or select 'Any Available Batch'.");
                }
            }
        }

        $oldSecondaryId = !empty($student['secondary_batch_id']) ? (int)$student['secondary_batch_id'] : null;
        $newSecId = $secondaryAnyBatch ? null : $secondaryBatchId;
        $newSecAny = $secondaryAnyBatch ? 1 : 0;

        if ($oldSecondaryId === $newSecId && (int)($student['secondary_any_batch'] ?? 0) === $newSecAny) {
            throw new InvalidArgumentException('Selected 2nd Batch is already assigned to this student.');
        }

        $est = self::getRemainingBatchesEstimate($student);
        $remBatches = (int)$est['remaining_batches'];

        $pdo->beginTransaction();
        try {
            $pdo->prepare("
                UPDATE students SET
                    secondary_batch_id = ?,
                    secondary_any_batch = ?,
                    updated_at = NOW()
                WHERE id = ?
            ")->execute([$newSecId, $newSecAny, $studentId]);

            $pdo->prepare("
                INSERT INTO student_batch_mode_logs
                    (student_id, action_type, effective_date, batches_remaining, old_expiry_date, new_expiry_date, secondary_batch_id, notes, created_by)
                VALUES (?, 'assign_secondary', CURDATE(), ?, ?, ?, ?, ?, ?)
            ")->execute([
                $studentId,
                $remBatches,
                $student['final_expiry_date'],
                $student['final_expiry_date'],
                $newSecId,
                $notes ?: ($newSecAny ? 'Changed 2nd Batch to Any Available' : 'Changed 2nd Batch slot (expiry unchanged)'),
                $actorId,
            ]);

            log_audit('student', $studentId, 'change_secondary_batch', [
                'secondary_batch_id' => $oldSecondaryId,
                'secondary_any_batch' => (int)($student['secondary_any_batch'] ?? 0),
            ], [
                'secondary_batch_id' => $newSecId,
                'secondary_any_batch' => $newSecAny,
                'notes' => $notes,
            ]);

            $pdo->commit();

            if ($oldSecondaryId && $oldSecondaryId !== $newSecId) {
                recalculate_expected_joining_dates($oldSecondaryId);
            }
            if ($newSecId) {
                recalculate_expected_joining_dates($newSecId);
            }

            return ['old_secondary_id' => $oldSecondaryId, 'new_secondary_id' => $newSecId];
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Transfer a student's Primary Batch (e.g. temporarily in 10-12, moving to 3-5 when a seat opens).
     * Never alters final_expiry_date or remaining batches.
     */
    public static function changePrimaryBatch(
        int $studentId,
        int $newBatchId,
        int $actorId,
        ?string $notes = null
    ): array {
        self::ensureSchema();
        require_once __DIR__ . '/../course_engine.php';
        require_once __DIR__ . '/../queue_engine.php';

        $pdo = db();
        $student = get_student($studentId);
        if (!$student) {
            throw new RuntimeException('Student not found.');
        }
        if (!in_array($student['status'], ['active', 'extended', 'joining_confirmed'], true)) {
            throw new RuntimeException('Primary batch can only be changed for active or joining-confirmed students.');
        }
        if ($newBatchId <= 0) {
            throw new InvalidArgumentException('Please select a valid Primary Batch.');
        }

        $oldBatchId = !empty($student['joined_batch_id']) ? (int)$student['joined_batch_id'] : null;
        if ($oldBatchId === $newBatchId) {
            throw new InvalidArgumentException('Student is already in the selected Primary Batch.');
        }
        if (!empty($student['is_double_batch']) && !empty($student['secondary_batch_id']) && (int)$student['secondary_batch_id'] === $newBatchId) {
            throw new InvalidArgumentException('Primary Batch cannot be the same as the 2nd Batch.');
        }

        $cap = get_batch_capacity($newBatchId);
        $activeInNew = count_active_students_in_batch($newBatchId);
        if ($activeInNew >= $cap) {
            throw new RuntimeException("Selected batch is currently full ({$activeInNew}/{$cap}). Choose another batch.");
        }

        $pdo->beginTransaction();
        try {
            $pdo->prepare("UPDATE students SET joined_batch_id = ?, updated_at = NOW() WHERE id = ?")
                ->execute([$newBatchId, $studentId]);

            $pdo->prepare("
                INSERT INTO student_batch_history (student_id, old_batch_id, new_batch_id, reason, changed_by)
                VALUES (?, ?, ?, ?, ?)
            ")->execute([
                $studentId,
                $oldBatchId,
                $newBatchId,
                $notes ?: 'Primary batch transferred',
                $actorId,
            ]);

            log_audit('student', $studentId, 'change_primary_batch', [
                'joined_batch_id' => $oldBatchId,
            ], [
                'joined_batch_id' => $newBatchId,
                'notes' => $notes,
            ]);

            $pdo->commit();

            if ($oldBatchId) {
                recalculate_expected_joining_dates($oldBatchId);
            }
            recalculate_expected_joining_dates($newBatchId);

            return ['old_batch_id' => $oldBatchId, 'new_batch_id' => $newBatchId];
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Log ad-hoc extra batch session(s) for a Single-Batch student who occasionally
     * attends an extra batch on a given day without permanently switching to Double Batch.
     */
    public static function logExtraBatchSession(int $studentId, int $extraBatchesCount, int $actorId, ?string $notes = null): array
    {
        self::ensureSchema();
        require_once __DIR__ . '/../course_engine.php';

        $pdo = db();
        $student = get_student($studentId);
        if (!$student) {
            throw new RuntimeException('Student not found.');
        }
        if (empty($student['final_expiry_date'])) {
            throw new RuntimeException('Student has no active course expiry date to adjust.');
        }
        $extraBatchesCount = max(1, min(10, $extraBatchesCount));

        $oldExpiry = $student['final_expiry_date'];
        $newExpiry = self::subtractWorkingDays($oldExpiry, $extraBatchesCount);
        $est = self::getRemainingBatchesEstimate($student);
        $newRem = max(0, $est['remaining_batches'] - $extraBatchesCount);

        $pdo->beginTransaction();
        try {
            $pdo->prepare("UPDATE students SET final_expiry_date = ?, updated_at = NOW() WHERE id = ?")
                ->execute([$newExpiry, $studentId]);

            $pdo->prepare("
                INSERT INTO student_batch_mode_logs
                    (student_id, action_type, effective_date, batches_remaining, old_expiry_date, new_expiry_date, secondary_batch_id, notes, created_by)
                VALUES (?, 'extra_batch_day', CURDATE(), ?, ?, ?, NULL, ?, ?)
            ")->execute([
                $studentId,
                $newRem,
                $oldExpiry,
                $newExpiry,
                $notes ?: "Attended +{$extraBatchesCount} extra batch session(s)",
                $actorId,
            ]);

            log_audit('student', $studentId, 'extra_batch_day', ['final_expiry_date' => $oldExpiry], [
                'extra_batches' => $extraBatchesCount,
                'final_expiry_date' => $newExpiry,
                'notes' => $notes,
            ]);

            $pdo->commit();
            return ['old_expiry' => $oldExpiry, 'new_expiry' => $newExpiry, 'remaining_batches' => $newRem];
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Credit back missed batch(es) for a Double-Batch student who informed beforehand
     * and attended only 1 batch on a day (so +1 batch is added back to remaining).
     */
    public static function creditMissedDoubleBatch(int $studentId, int $missedBatchesCount, int $actorId, ?string $notes = null): array
    {
        self::ensureSchema();
        require_once __DIR__ . '/../course_engine.php';

        $pdo = db();
        $student = get_student($studentId);
        if (!$student) {
            throw new RuntimeException('Student not found.');
        }
        if (empty($student['is_double_batch'])) {
            throw new RuntimeException('This action is only for Double Batch students.');
        }
        if (empty($student['final_expiry_date'])) {
            throw new RuntimeException('Student has no active course expiry date to adjust.');
        }
        $missedBatchesCount = max(1, min(10, $missedBatchesCount));

        $oldExpiry = $student['final_expiry_date'];
        $est = self::getRemainingBatchesEstimate($student);
        $oldRem = max(0, (int)$est['remaining_batches']);
        $newRem = $oldRem + $missedBatchesCount;

        $oldDays = self::getDoubleBatchBreakdown(max(1, $oldRem))['total_working_days'];
        $newDays = self::getDoubleBatchBreakdown(max(1, $newRem))['total_working_days'];
        $extraWorkingDays = max(0, $newDays - ($oldRem > 0 ? $oldDays : 0));

        $newExpiry = $oldExpiry;
        if ($extraWorkingDays > 0) {
            $nextDay = (new DateTime($oldExpiry))->modify('+1 day')->format('Y-m-d');
            $newExpiry = self::addWorkingDays($nextDay, $extraWorkingDays);
        }

        $pdo->beginTransaction();
        try {
            if ($newExpiry !== $oldExpiry) {
                $pdo->prepare("UPDATE students SET final_expiry_date = ?, updated_at = NOW() WHERE id = ?")
                    ->execute([$newExpiry, $studentId]);
            }

            $pdo->prepare("
                INSERT INTO student_batch_mode_logs
                    (student_id, action_type, effective_date, batches_remaining, old_expiry_date, new_expiry_date, secondary_batch_id, notes, created_by)
                VALUES (?, 'missed_batch_credit', CURDATE(), ?, ?, ?, ?, ?, ?)
            ")->execute([
                $studentId,
                $newRem,
                $oldExpiry,
                $newExpiry,
                !empty($student['secondary_batch_id']) ? (int)$student['secondary_batch_id'] : null,
                $notes ?: "Attended Single Batch (credited +{$missedBatchesCount} batch back)",
                $actorId,
            ]);

            log_audit('student', $studentId, 'missed_batch_credit', ['final_expiry_date' => $oldExpiry, 'remaining_batches' => $oldRem], [
                'credited_batches' => $missedBatchesCount,
                'remaining_batches' => $newRem,
                'final_expiry_date' => $newExpiry,
                'notes' => $notes,
            ]);

            $pdo->commit();
            return ['old_expiry' => $oldExpiry, 'new_expiry' => $newExpiry, 'remaining_batches' => $newRem, 'extra_days' => $extraWorkingDays];
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

}
