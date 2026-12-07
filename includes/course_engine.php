<?php
/**
 * 45-DAY COURSE ENGINE
 * Implements spec section 10 & 11:
 *  - Course duration = configurable calendar days (default 45), from Entry Date.
 *  - Sunday counts normally (no special handling).
 *  - Personal leave never extends the course (we simply never call an "add day"
 *    function for leave — leave is recorded as a note only, see log_audit()).
 *  - Institute holiday for a batch adds +1 day to every active student in that batch.
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/services/CoursePlanService.php';

/** Base expiry = Entry Date + (course_duration_days - 1), or Double-Batch working-days calculation. */
function calculate_base_expiry(string $entryDate, int $courseDays = 45, bool $isDoubleBatch = false, ?int $totalBatches = null): string
{
    return CoursePlanService::calculateBaseExpiry($entryDate, $courseDays, $isDoubleBatch, $totalBatches);
}

/**
 * Confirm actual joining for a waiting student: sets Entry Date, calculates
 * expiry, marks the seat occupied, and removes the student from every other
 * (Any-Batch) waiting queue. This is the "Confirm Joining" button action.
 */
function confirm_joining(int $studentId, int $batchId, string $entryDate, int $userId, bool $allowPastEntry = false): void
{
    if (!$allowPastEntry && $entryDate < date('Y-m-d')) {
        throw new RuntimeException('Past Entry Date is not allowed unless "Manual / Backdated Entry" is ticked.');
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $student = get_student($studentId);
        if (!$student) throw new RuntimeException('Student not found.');
        if ($student['status'] === 'draft' || ($student['form_status'] ?? 'draft') !== 'confirmed') {
            throw new RuntimeException('₹500 Form Fee must be paid before confirming joining.');
        }

        // Capacity check on primary batch
        $batchCapacity = get_batch_capacity($batchId);
        if (count_active_students_in_batch($batchId) >= $batchCapacity) {
            throw new RuntimeException("Selected batch is already at full capacity ({$batchCapacity}/{$batchCapacity}). Cannot confirm joining.");
        }

        // If Double Batch, also check secondary batch capacity
        $isDoubleBatch = !empty($student['is_double_batch']);
        $secondaryBatchId = !empty($student['secondary_batch_id']) ? (int)$student['secondary_batch_id'] : null;
        if ($isDoubleBatch && $secondaryBatchId) {
            if ($secondaryBatchId === $batchId) {
                throw new RuntimeException('Primary and Secondary batch cannot be the same for Double Batch.');
            }
            $secCap = get_batch_capacity($secondaryBatchId);
            if (count_active_students_in_batch($secondaryBatchId) >= $secCap) {
                throw new RuntimeException("Secondary batch is already at full capacity ({$secCap}/{$secCap}). Cannot confirm double-batch joining.");
            }
        }

        $courseDays = (int)($student['course_duration_days'] ?? get_setting('course_duration_days', 45));
        $totalBatches = !empty($student['course_total_batches']) ? (int)$student['course_total_batches'] : null;
        $baseExpiry = calculate_base_expiry($entryDate, $courseDays, $isDoubleBatch, $totalBatches);

        $stmt = $pdo->prepare(
            "UPDATE students SET
                entry_date = ?, base_expiry_date = ?, final_expiry_date = ?,
                joined_batch_id = ?, form_status = 'confirmed',
                confirmed_at = COALESCE(confirmed_at, NOW()),
                course_status = 'active', status = 'active',
                updated_at = NOW()
             WHERE id = ?"
        );
        $stmt->execute([$entryDate, $baseExpiry, $baseExpiry, $batchId, $studentId]);

        // Batch history record
        $pdo->prepare(
            "INSERT INTO student_batch_history (student_id, old_batch_id, new_batch_id, reason, changed_by)
             VALUES (?, NULL, ?, 'Joining confirmed', ?)"
        )->execute([$studentId, $batchId, $userId]);

        // Remove from ALL waiting queue rows (covers Any-Batch multi-queue entries)
        $pdo->prepare("UPDATE waiting_queue SET state = 'joined', updated_at = NOW() WHERE student_id = ? AND batch_id = ?")
            ->execute([$studentId, $batchId]);
        $pdo->prepare("UPDATE waiting_queue SET state = 'removed', updated_at = NOW() WHERE student_id = ? AND batch_id != ?")
            ->execute([$studentId, $batchId]);

        log_audit('student', $studentId, 'confirm_joining', null, [
            'entry_date' => $entryDate, 'batch_id' => $batchId, 'expiry_date' => $baseExpiry,
        ]);

        $pdo->commit();

        // Recalculate expected joining dates for everyone still waiting in this batch (and secondary if double batch)
        recalculate_expected_joining_dates($batchId);
        if ($isDoubleBatch && $secondaryBatchId) {
            recalculate_expected_joining_dates($secondaryBatchId);
        }

        // Send Admission Confirmation via WhatsApp (+ Push if app installed) to the Student
        try {
            require_once __DIR__ . '/services/WhatsAppService.php';
            require_once __DIR__ . '/services/WebPushService.php';

            $batchStmt = $pdo->prepare("SELECT name, start_time, end_time FROM batches WHERE id = ?");
            $batchStmt->execute([$batchId]);
            $batchRow = $batchStmt->fetch(PDO::FETCH_ASSOC);
            $batchLabel = trim((string)($batchRow['name'] ?? 'Regular Batch'));
            if (!empty($batchRow['start_time']) && !empty($batchRow['end_time'])) {
                $batchLabel .= ' (' . date('h:i A', strtotime($batchRow['start_time'])) . ' - ' . date('h:i A', strtotime($batchRow['end_time'])) . ')';
            }

            $stName = trim((string)($student['name'] ?? 'Student'));
            $stMobile = trim((string)($student['student_mobile'] ?? ''));
            $startFormatted = date('d-M-Y', strtotime($entryDate));
            $endFormatted = date('d-M-Y', strtotime($baseExpiry));

            if ($stMobile !== '') {
                require_once __DIR__ . '/services/PaymentService.php';
                $ledger = PaymentService::getStudentFeeLedger($studentId);
                $joiningDue = max(0, (float)($ledger['joining_fee_due'] ?? 0));
                $firstDueText = $joiningDue <= 0.01
                    ? '₹0/- (Paid)'
                    : WhatsAppService::formatRupeesClean($joiningDue);

                WhatsAppService::sendStudentEntryConfirmed($stMobile, [
                    'student_name' => $stName,
                    'registration_no' => trim((string)($student['registration_no'] ?: ($student['form_no'] ?? '-'))),
                    'batch_name' => $batchLabel,
                    'entry_date' => $startFormatted,
                    'first_due_fee' => $firstDueText,
                ]);
            }

            WebPushService::sendToStudent(
                $studentId,
                '🎉 એડમિશન કન્ફર્મ થઈ ગયું!',
                "તમારી બેચ {$batchLabel} તા. {$startFormatted} થી શરૂ થશે.",
                '/public/student/dashboard.php'
            );
        } catch (Throwable $notifyErr) {
            // Keep admission confirmation non-blocking
        }
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * Apply an institute holiday: +1 day to final_expiry_date for every currently
 * ACTIVE student in the given batch. Idempotent per (batch, date) thanks to
 * the unique key on holidays(batch_id, holiday_date).
 */
function apply_institute_holiday(int $batchId, string $holidayDate, ?string $reason, int $userId): void
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            "INSERT INTO holidays (batch_id, holiday_date, reason, created_by) VALUES (?, ?, ?, ?)"
        );
        $stmt->execute([$batchId, $holidayDate, $reason, $userId]);
        $holidayId = (int)$pdo->lastInsertId();

        $students = $pdo->prepare(
            "SELECT id, final_expiry_date FROM students
             WHERE (joined_batch_id = ? OR (is_double_batch = 1 AND secondary_batch_id = ?))
               AND status IN ('active','extended')"
        );
        $students->execute([$batchId, $batchId]);

        $update = $pdo->prepare(
            "UPDATE students SET final_expiry_date = ?, updated_at = NOW() WHERE id = ?"
        );
        $adjustment = $pdo->prepare(
            "INSERT INTO course_adjustments
                (student_id, adjustment_type, holiday_id, days_added, old_expiry_date, new_expiry_date, note, created_by)
             VALUES (?, 'institute_holiday', ?, 1, ?, ?, ?, ?)"
        );

        foreach ($students->fetchAll() as $s) {
            $old = $s['final_expiry_date'];
            $nextDay = (new DateTime($old))->modify('+1 day')->format('Y-m-d');
            $new = CoursePlanService::addWorkingDays($nextDay, 1);
            $update->execute([$new, $s['id']]);
            $adjustment->execute([$s['id'], $holidayId, $old, $new, $reason, $userId]);
        }

        log_audit('holiday', $holidayId, 'create', null, [
            'batch_id' => $batchId, 'date' => $holidayDate, 'reason' => $reason,
            'students_affected' => $students->rowCount(),
        ]);

        $pdo->commit();
    } catch (PDOException $e) {
        $pdo->rollBack();
        if ($e->getCode() === '23000') {
            throw new RuntimeException('This holiday date has already been recorded for this batch.');
        }
        throw $e;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * Delete / Revert an institute holiday.
 * Safely deducts the +1 day adjustment from all affected students who received it.
 */
function delete_institute_holiday(int $holidayId, int $userId): void
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT * FROM holidays WHERE id = ?");
        $stmt->execute([$holidayId]);
        $holiday = $stmt->fetch();
        if (!$holiday) {
            throw new RuntimeException('Holiday not found.');
        }

        // Find all student course_adjustments created for this holiday
        $adjStmt = $pdo->prepare("SELECT student_id, days_added FROM course_adjustments WHERE holiday_id = ?");
        $adjStmt->execute([$holidayId]);
        $adjustments = $adjStmt->fetchAll();

        // Revert working days from each affected student (skipping Sundays)
        $selStmt = $pdo->prepare("SELECT final_expiry_date FROM students WHERE id = ?");
        $revertStmt = $pdo->prepare("UPDATE students SET final_expiry_date = ?, updated_at = NOW() WHERE id = ?");
        foreach ($adjustments as $adj) {
            $days = (int)$adj['days_added'];
            if ($days > 0) {
                $selStmt->execute([$adj['student_id']]);
                $currExp = $selStmt->fetchColumn();
                if ($currExp) {
                    $revertedExp = CoursePlanService::subtractWorkingDays($currExp, $days);
                    $revertStmt->execute([$revertedExp, $adj['student_id']]);
                }
            }
        }

        // Delete course adjustments
        $pdo->prepare("DELETE FROM course_adjustments WHERE holiday_id = ?")->execute([$holidayId]);

        // Delete holiday record
        $pdo->prepare("DELETE FROM holidays WHERE id = ?")->execute([$holidayId]);

        log_audit('holiday', $holidayId, 'delete', $holiday, ['reverted_students' => count($adjustments)]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * Record a student's personal leave/absence as a NOTE ONLY.
 * Per spec section 10/11: personal leave never changes the expiry date.
 */
function record_student_leave_note(int $studentId, string $note, int $userId): void
{
    db()->prepare(
        "INSERT INTO course_adjustments (student_id, adjustment_type, days_added, note, created_by)
         VALUES (?, 'leave_note', 0, ?, ?)"
    )->execute([$studentId, $note, $userId]);
    log_audit('student', $studentId, 'leave_note', null, ['note' => $note]);
}

/** Working days & batches completed / remaining / status, for progress bars and dashboards. */
function get_course_progress(array $student): array
{
    $expiryStr = $student['final_expiry_date'] ?? $student['base_expiry_date'] ?? null;
    if (empty($student['entry_date']) || empty($expiryStr)) {
        return [
            'status' => 'not_started',
            'days_completed' => null,
            'days_remaining' => null,
            'batches_used' => null,
            'batches_remaining' => null,
            'total_batches' => (int)($student['course_total_batches'] ?? 39),
        ];
    }

    $todayStr = date('Y-m-d');
    $entryStr = $student['entry_date'];

    $batchEst = CoursePlanService::getRemainingBatchesEstimate($student);

    if (!empty($student['is_paused']) || ($student['status'] ?? '') === 'paused') {
        $pausedAtStr = !empty($student['paused_at']) ? $student['paused_at'] : $todayStr;
        $daysCompleted = CoursePlanService::countWorkingDays($entryStr, min($pausedAtStr, $expiryStr ?: $pausedAtStr));
        return [
            'status' => 'paused',
            'days_completed' => $daysCompleted,
            'days_remaining' => $batchEst['remaining_working_days'],
            'total_days' => $daysCompleted + $batchEst['remaining_working_days'],
            'batches_used' => $batchEst['batches_used'],
            'batches_remaining' => $batchEst['remaining_batches'],
            'total_batches' => $batchEst['total_batches'],
        ];
    }

    $daysCompleted = ($todayStr >= $entryStr)
        ? CoursePlanService::countWorkingDays($entryStr, min($todayStr, $expiryStr))
        : 0;
    $tomorrowStr = (new DateTime($todayStr))->modify('+1 day')->format('Y-m-d');
    $daysRemaining = ($todayStr < $expiryStr)
        ? CoursePlanService::countWorkingDays(max($entryStr, $tomorrowStr), $expiryStr)
        : 0;

    $todayEnded = false;
    if ($todayStr === $expiryStr) {
        $batchEnd = CoursePlanService::getStudentDailyBatchEndTime($student);
        if ($batchEnd !== null && date('H:i:s') >= $batchEnd) {
            $todayEnded = true;
        }
    }
    $status = ($todayStr > $expiryStr || $todayEnded) ? 'completed' : 'active';

    return [
        'status' => $status,
        'days_completed' => $daysCompleted,
        'days_remaining' => $daysRemaining,
        'total_days' => $daysCompleted + $daysRemaining,
        'batches_used' => $batchEst['batches_used'],
        'batches_remaining' => $batchEst['remaining_batches'],
        'total_batches' => $batchEst['total_batches'],
    ];
}

/** ---------------- Small batch/student lookups used above ---------------- */

function get_student(int $id): ?array
{
    CoursePlanService::autoCompleteExpiredStudents();
    $stmt = db()->prepare("SELECT * FROM students WHERE id = ?");
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

function get_batch_capacity(int $batchId): int
{
    $stmt = db()->prepare("SELECT capacity FROM batches WHERE id = ?");
    $stmt->execute([$batchId]);
    return (int) $stmt->fetchColumn();
}

function count_active_students_in_batch(int $batchId): int
{
    CoursePlanService::autoCompleteExpiredStudents();
    $stmt = db()->prepare(
        "SELECT COUNT(*) FROM students
         WHERE (joined_batch_id = ? OR (is_double_batch = 1 AND secondary_batch_id = ?))
           AND status IN ('active','extended')"
    );
    $stmt->execute([$batchId, $batchId]);
    return (int) $stmt->fetchColumn();
}
