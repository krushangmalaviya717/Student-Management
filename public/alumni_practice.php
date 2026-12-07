<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/course_engine.php';
require_once __DIR__ . '/../includes/services/CoursePlanService.php';
require_login();
if (!has_any_permission(['students.view', 'students.waiting_list'])) {
    require_permission('students.view');
}

CoursePlanService::ensureSchema();
CoursePlanService::autoCompleteExpiredStudents();
$pdo = db();
$uid = (int)current_user()['id'];
$rateCfg = CoursePlanService::getAlumniRateConfig();

$filterBatch = (int)($_GET['batch'] ?? 0);
$filterStatus = trim((string)($_GET['status'] ?? 'all'));
if (!in_array($filterStatus, ['all', 'waiting', 'joined', 'completed', 'cancelled'], true)) {
    $filterStatus = 'all';
}
$searchQ = trim((string)($_GET['q'] ?? ''));

$redirectUrl = 'alumni_practice.php?' . http_build_query(array_filter([
    'batch' => $filterBatch ?: null,
    'status' => $filterStatus !== 'all' ? $filterStatus : null,
    'q' => $searchQ !== '' ? $searchQ : null,
]));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'create_waiting') {
            $mode = ($_POST['entry_mode'] ?? 'manual') === 'existing' ? 'existing' : 'manual';
            $studentId = $mode === 'existing' ? (int)($_POST['student_id'] ?? 0) : null;
            CoursePlanService::createAlumniWaitingBooking([
                'student_id' => $studentId ?: null,
                'student_name' => $_POST['student_name'] ?? '',
                'student_mobile' => $_POST['student_mobile'] ?? '',
                'batch_id' => (int)($_POST['batch_id'] ?? 0),
                'days_count' => (int)($_POST['days_count'] ?? 0),
                'notes' => $_POST['notes'] ?? '',
            ], $uid);
            flash('success', 'Old student added to the separate Alumni Practice Waiting List.');
        } elseif ($action === 'edit_booking') {
            $bookingId = (int)($_POST['booking_id'] ?? 0);
            CoursePlanService::updateAlumniBooking($bookingId, [
                'student_name' => $_POST['student_name'] ?? '',
                'student_mobile' => $_POST['student_mobile'] ?? '',
                'batch_id' => (int)($_POST['batch_id'] ?? 0),
                'days_count' => (int)($_POST['days_count'] ?? 0),
                'status' => $_POST['status'] ?? 'waiting',
                'start_date' => $_POST['start_date'] ?? '',
                'notes' => $_POST['notes'] ?? '',
            ], $uid);
            flash('success', 'Alumni practice record updated.');
        } elseif ($action === 'give_joining') {
            $bookingId = (int)($_POST['booking_id'] ?? 0);
            $startDate = trim((string)($_POST['start_date'] ?? ''));
            $batchId = (int)($_POST['batch_id'] ?? 0);
            $collectPay = !empty($_POST['collect_payment']);
            $method = trim((string)($_POST['method'] ?? 'cash'));
            $refNo = trim((string)($_POST['reference_no'] ?? '')) ?: null;
            $notes = trim((string)($_POST['notes'] ?? '')) ?: null;
            CoursePlanService::giveAlumniJoining($bookingId, $startDate, $batchId ?: null, $collectPay, $method, $refNo, $notes, $uid);
            flash('success', 'Joining confirmed and dates calculated.');
        } elseif ($action === 'collect_payment') {
            $bookingId = (int)($_POST['booking_id'] ?? 0);
            $method = trim((string)($_POST['method'] ?? 'cash'));
            $refNo = trim((string)($_POST['reference_no'] ?? '')) ?: null;
            CoursePlanService::collectAlumniPayment($bookingId, $method, $refNo, $uid);
            flash('success', 'Alumni practice fee collected and receipt generated.');
        } elseif ($action === 'mark_completed') {
            $bookingId = (int)($_POST['booking_id'] ?? 0);
            CoursePlanService::markAlumniCompleted($bookingId, $uid);
            flash('success', 'Alumni practice marked as completed.');
        } elseif ($action === 'delete_booking') {
            $bookingId = (int)($_POST['booking_id'] ?? 0);
            CoursePlanService::deleteAlumniBooking($bookingId, $uid);
            flash('success', 'Alumni practice record deleted.');
        }
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
    }
    header('Location: ' . $redirectUrl);
    exit;
}

$batchAvailability = CoursePlanService::getBatchAvailabilityForAlumni();

// Status counts
$countRows = $pdo->query("SELECT status, COUNT(*) AS cnt FROM alumni_practice_bookings GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
$counts = [
    'waiting' => (int)($countRows['waiting'] ?? 0),
    'joined' => (int)($countRows['joined'] ?? 0),
    'completed' => (int)($countRows['completed'] ?? 0),
    'cancelled' => (int)($countRows['cancelled'] ?? 0),
];
$counts['all'] = array_sum($counts);

// Build filtered query
$where = [];
$params = [];
if ($filterBatch > 0) {
    $where[] = "apb.batch_id = ?";
    $params[] = $filterBatch;
}
if ($filterStatus !== 'all') {
    $where[] = "apb.status = ?";
    $params[] = $filterStatus;
}
if ($searchQ !== '') {
    $where[] = "(COALESCE(apb.student_name, s.name) LIKE ? OR COALESCE(apb.student_mobile, s.student_mobile) LIKE ? OR apb.receipt_no LIKE ?)";
    $like = '%' . $searchQ . '%';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}

$sql = "
    SELECT apb.*,
           b.name AS batch_name, b.start_time AS batch_start_time, b.end_time AS batch_end_time,
           s.registration_no, s.form_no, s.status AS db_student_status,
           COALESCE(apb.student_name, s.name) AS display_name,
           COALESCE(apb.student_mobile, s.student_mobile) AS display_mobile
    FROM alumni_practice_bookings apb
    LEFT JOIN batches b ON b.id = apb.batch_id
    LEFT JOIN students s ON s.id = apb.student_id
    " . ($where ? "WHERE " . implode(' AND ', $where) : "") . "
    ORDER BY FIELD(apb.status, 'waiting', 'joined', 'completed', 'cancelled'), apb.created_at DESC
";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$bookings = $stmt->fetchAll();

// Existing students list for optional linking (completed students first)
$dbStudents = $pdo->query("
    SELECT s.id, s.name, s.student_mobile, s.registration_no, s.status, s.course_status, s.final_expiry_date,
           b.name AS last_batch_name
    FROM students s
    LEFT JOIN batches b ON b.id = s.joined_batch_id
    WHERE (
        s.status = 'course_completed'
        OR s.course_status = 'completed'
        OR (
            s.status IN ('active', 'extended')
            AND s.is_paused = 0
            AND s.final_expiry_date IS NOT NULL
            AND s.final_expiry_date < CURDATE()
        )
    )
    ORDER BY s.final_expiry_date DESC, s.name ASC
")->fetchAll();

$statusBadgeMap = [
    'waiting' => 'amber',
    'joined' => 'green',
    'completed' => 'blue',
    'cancelled' => 'gray',
];

$pageTitle = 'Alumni Practice (Extra Days)';
require_once __DIR__ . '/../includes/layout_header.php';
?>

<style>
.ap-batch-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(210px, 1fr));
    gap: 12px;
    margin-bottom: 20px;
}
.ap-batch-card {
    display: block;
    background: var(--surface, #fff);
    border: 1px solid var(--border, #e2e8f0);
    border-radius: var(--radius-lg, 10px);
    padding: 12px 14px;
    text-decoration: none;
    color: inherit;
    transition: border-color 0.15s, box-shadow 0.15s;
}
.ap-batch-card:hover {
    border-color: var(--primary, #4f46e5);
    box-shadow: 0 2px 8px rgba(0,0,0,0.05);
}
.ap-batch-card.active {
    border-color: var(--primary, #4f46e5);
    background: #eef2ff;
}
.ap-batch-name {
    font-weight: 700;
    font-size: 13.5px;
    margin-bottom: 4px;
}
.ap-batch-meta {
    display: flex;
    justify-content: space-between;
    align-items: center;
    font-size: 12px;
    margin-top: 6px;
}
.ap-mode-toggle {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 8px;
    margin-bottom: 14px;
}
.ap-mode-btn {
    padding: 9px 12px;
    border: 1px solid var(--border, #cbd5e1);
    border-radius: 8px;
    background: #f8fafc;
    cursor: pointer;
    font-size: 12.5px;
    font-weight: 600;
    text-align: center;
}
.ap-mode-btn.active {
    border-color: var(--primary, #4f46e5);
    background: #eef2ff;
    color: var(--primary, #4f46e5);
}
.ap-quote-box {
    background: #f0fdf4;
    border: 1px solid #bbf7d0;
    border-radius: 8px;
    padding: 10px 12px;
    font-size: 13px;
    margin-bottom: 14px;
    display: flex;
    justify-content: space-between;
    align-items: center;
}
/* Unified Searchable Student Picker */
.student-picker { position: relative; }
.student-picker-input-wrap { position: relative; display: flex; align-items: center; }
.student-picker-icon {
    position: absolute; left: 11px; color: var(--muted); pointer-events: none;
    display: flex; align-items: center;
}
.student-picker-input { width: 100%; padding-left: 34px !important; padding-right: 64px !important; cursor: text; }
.student-picker-actions { position: absolute; right: 8px; display: flex; align-items: center; gap: 4px; }
.student-picker-clear {
    border: none; background: var(--surface-subtle, #f1f5f9); color: var(--muted);
    width: 22px; height: 22px; border-radius: 4px; cursor: pointer;
    display: none; align-items: center; justify-content: center; font-size: 14px; line-height: 1; padding: 0;
}
.student-picker-clear:hover { background: var(--border); color: var(--text); }
.student-picker-caret {
    border: none; background: transparent; color: var(--muted);
    width: 24px; height: 24px; cursor: pointer; display: flex; align-items: center; justify-content: center; padding: 0;
}
.student-picker-dropdown {
    display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0;
    background: #FFFFFF; border: 1px solid var(--border); border-radius: var(--radius, 8px);
    box-shadow: 0 10px 25px -5px rgba(15, 23, 42, 0.12), 0 4px 10px -2px rgba(15, 23, 42, 0.06);
    max-height: 230px; overflow-y: auto; z-index: 60;
}
.student-picker-dropdown.open { display: block; }
.student-picker-item {
    display: flex; align-items: center; justify-content: space-between; gap: 10px;
    padding: 8px 12px; cursor: pointer; border-bottom: 1px solid var(--border-light, #f1f5f9);
    transition: background 0.12s ease;
}
.student-picker-item:last-child { border-bottom: none; }
.student-picker-item:hover, .student-picker-item.selected { background: var(--primary-light, #eef2ff); }
.student-picker-left { display: flex; align-items: center; gap: 10px; min-width: 0; }
.student-picker-avatar {
    width: 28px; height: 28px; border-radius: 6px; background: var(--primary-light, #eef2ff);
    color: var(--primary-hover, #4338ca); font-weight: 700; font-size: 12px;
    display: flex; align-items: center; justify-content: center; flex-shrink: 0;
}
</style>

<div class="card-header-bar" style="margin-bottom: 16px;">
    <div>
        <h2 style="margin: 0;">Alumni Practice &amp; Extra Days</h2>
        <small class="muted">Manage old/completed students requesting extra practice days (separate from regular student waiting queue).</small>
    </div>
    <div class="action-group">
        <?php if (has_permission('settings.manage')): ?>
            <a href="<?= url('public/settings.php?tab=fees') ?>" class="btn btn-secondary btn-sm">Configure Rates</a>
        <?php endif; ?>
        <?php if (has_permission('students.create')): ?>
            <a href="<?= url('public/student_register.php?old_rejoin=1') ?>" class="btn btn-secondary btn-sm">Re-Join 45-Day Course (₹500 Off)</a>
        <?php endif; ?>
        <button type="button" class="btn" onclick="openAddAlumniModal()">+ Add Old Student (Extra Days)</button>
    </div>
</div>

<!-- KPI Summary -->
<div class="grid grid-4" style="margin-bottom: 20px;">
    <?= render_kpi_card(
        'Alumni Waiting',
        $counts['waiting'],
        'In separate alumni queue',
        '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>',
        $counts['waiting'] > 0 ? 'warning' : 'default'
    ) ?>
    <?= render_kpi_card(
        'Currently Joined',
        $counts['joined'],
        'Active alumni practice',
        '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><polyline points="20 6 9 17 4 12"/></svg>',
        $counts['joined'] > 0 ? 'success' : 'default'
    ) ?>
    <?= render_kpi_card(
        'Completed',
        $counts['completed'],
        'Finished extra days',
        '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>',
        'primary'
    ) ?>
    <?= render_kpi_card(
        'Min ' . $rateCfg['min_days'] . ' Days',
        '₹' . number_format($rateCfg['rate_tier1'], 0) . ' / ₹' . number_format($rateCfg['rate_tier2'], 0) . ' / ₹' . number_format($rateCfg['rate_tier3'], 0),
        '1-5d / 6-10d / 11+d per day',
        '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M12 1v22"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>',
        'default'
    ) ?>
</div>

<!-- Batch Seat Availability Strip -->
<div style="margin-bottom: 8px; display: flex; justify-content: space-between; align-items: center;">
    <strong style="font-size: 13px;">Batch Seat Availability (Click to filter)</strong>
    <?php if ($filterBatch > 0): ?>
        <a href="?<?= http_build_query(array_filter(['status' => $filterStatus !== 'all' ? $filterStatus : null, 'q' => $searchQ ?: null])) ?>" class="btn btn-sm btn-secondary">Show All Batches</a>
    <?php endif; ?>
</div>
<div class="ap-batch-grid">
    <?php foreach ($batchAvailability as $ba): ?>
        <?php
            $isSel = ($filterBatch === (int)$ba['id']);
            $qLink = http_build_query(array_filter([
                'batch' => $isSel ? null : (int)$ba['id'],
                'status' => $filterStatus !== 'all' ? $filterStatus : null,
                'q' => $searchQ !== '' ? $searchQ : null,
            ]));
        ?>
        <a href="?<?= $qLink ?>" class="ap-batch-card <?= $isSel ? 'active' : '' ?>">
            <div class="ap-batch-name"><?= e($ba['name']) ?></div>
            <div class="muted" style="font-size: 11.5px;">
                <?= date('h:i A', strtotime($ba['start_time'])) ?> – <?= date('h:i A', strtotime($ba['end_time'])) ?>
            </div>
            <div class="ap-batch-meta">
                <?php if ($ba['available_seats'] > 0): ?>
                    <span class="badge badge-green"><?= (int)$ba['available_seats'] ?> / <?= (int)$ba['capacity'] ?> Free</span>
                <?php else: ?>
                    <span class="badge badge-red">Full (0 Free)</span>
                <?php endif; ?>
                <span class="muted"><?= (int)$ba['alumni_waiting_count'] ?> waiting</span>
            </div>
        </a>
    <?php endforeach; ?>
</div>

<!-- Main Table Card -->
<div class="card">
    <div class="card-header-bar" style="flex-wrap: wrap; gap: 12px;">
        <div class="batch-tab-bar" style="margin-bottom: 0;">
            <?php
            $tabs = [
                'all' => 'All (' . $counts['all'] . ')',
                'waiting' => 'Waiting (' . $counts['waiting'] . ')',
                'joined' => 'Joined (' . $counts['joined'] . ')',
                'completed' => 'Completed (' . $counts['completed'] . ')',
                'cancelled' => 'Cancelled (' . $counts['cancelled'] . ')',
            ];
            foreach ($tabs as $tKey => $tLabel):
                $tUrl = '?' . http_build_query(array_filter([
                    'batch' => $filterBatch ?: null,
                    'status' => $tKey !== 'all' ? $tKey : null,
                    'q' => $searchQ !== '' ? $searchQ : null,
                ]));
            ?>
                <a href="<?= $tUrl ?>" class="batch-tab-item <?= $filterStatus === $tKey ? 'active' : '' ?>"><?= $tLabel ?></a>
            <?php endforeach; ?>
        </div>

        <form method="get" style="display: flex; gap: 8px; align-items: center;">
            <?php if ($filterBatch): ?><input type="hidden" name="batch" value="<?= $filterBatch ?>"><?php endif; ?>
            <?php if ($filterStatus !== 'all'): ?><input type="hidden" name="status" value="<?= e($filterStatus) ?>"><?php endif; ?>
            <input type="text" name="q" value="<?= e($searchQ) ?>" placeholder="Search name, mobile, receipt..." style="width: 220px; height: 36px; margin: 0;">
            <button type="submit" class="btn btn-sm btn-secondary" style="height: 36px; margin: 0;">Search</button>
            <?php if ($searchQ !== ''): ?>
                <a href="?<?= http_build_query(array_filter(['batch' => $filterBatch ?: null, 'status' => $filterStatus !== 'all' ? $filterStatus : null])) ?>" class="btn btn-sm btn-secondary" style="height: 36px; margin: 0; display: inline-flex; align-items: center;">Clear</a>
            <?php endif; ?>
        </form>
    </div>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>#</th>
                    <th>Student</th>
                    <th>Batch</th>
                    <th>Days &amp; Fee</th>
                    <th>Status</th>
                    <th>Joining / Dates</th>
                    <th>Payment</th>
                    <th class="text-right">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($bookings as $idx => $row): ?>
                <?php
                    $rowJson = htmlspecialchars(json_encode([
                        'id' => (int)$row['id'],
                        'student_id' => $row['student_id'] ? (int)$row['student_id'] : null,
                        'display_name' => $row['display_name'],
                        'display_mobile' => $row['display_mobile'],
                        'is_manual_alumni' => (int)$row['is_manual_alumni'],
                        'registration_no' => $row['registration_no'] ?: $row['form_no'],
                        'batch_id' => (int)$row['batch_id'],
                        'batch_name' => $row['batch_name'],
                        'days_count' => (int)$row['days_count'],
                        'rate_per_day' => (float)$row['rate_per_day'],
                        'total_amount' => (float)$row['total_amount'],
                        'status' => $row['status'],
                        'start_date' => $row['start_date'],
                        'end_date' => $row['end_date'],
                        'payment_status' => $row['payment_status'],
                        'payment_method' => $row['payment_method'],
                        'payment_reference' => $row['payment_reference'],
                        'receipt_no' => $row['receipt_no'],
                        'notes' => $row['notes'],
                        'created_at' => $row['created_at'],
                    ]), ENT_QUOTES, 'UTF-8');
                ?>
                <tr>
                    <td class="muted"><?= $idx + 1 ?></td>
                    <td>
                        <strong><?= e($row['display_name'] ?: 'Unknown') ?></strong>
                        <?php if (!empty($row['is_manual_alumni'])): ?>
                            <span class="badge badge-purple" style="font-size: 10px; margin-left: 4px;">Manual Old Student</span>
                        <?php elseif (!empty($row['registration_no'])): ?>
                            <code style="font-size: 11px; margin-left: 4px;"><?= e($row['registration_no']) ?></code>
                        <?php endif; ?>
                        <div class="muted" style="font-size: 12px; margin-top: 2px;">
                            <a href="tel:<?= e($row['display_mobile']) ?>" style="color: inherit; text-decoration: none;"><?= e($row['display_mobile']) ?></a>
                            <?php if ($row['student_id']): ?>
                                &bull; <a href="<?= url('public/student_profile.php?id=' . (int)$row['student_id']) ?>">Profile</a>
                            <?php endif; ?>
                        </div>
                    </td>
                    <td><?= e($row['batch_name'] ?: '-') ?></td>
                    <td>
                        <strong><?= (int)$row['days_count'] ?> Days</strong>
                        <div class="muted" style="font-size: 12px;">
                            ₹<?= number_format((float)$row['total_amount'], 0) ?> (₹<?= number_format((float)$row['rate_per_day'], 0) ?>/day)
                        </div>
                    </td>
                    <td>
                        <span class="badge badge-<?= $statusBadgeMap[$row['status']] ?? 'gray' ?>">
                            <?= ucfirst($row['status']) ?>
                        </span>
                    </td>
                    <td style="font-variant-numeric: tabular-nums; font-size: 12.5px;">
                        <?php if ($row['status'] === 'waiting'): ?>
                            <span class="muted">Awaiting Joining</span>
                            <div class="muted" style="font-size: 11px;">Added <?= format_date($row['created_at']) ?></div>
                        <?php elseif (!empty($row['start_date'])): ?>
                            <div><?= format_date($row['start_date']) ?> &rarr; <?= format_date($row['end_date']) ?></div>
                        <?php else: ?>
                            <span class="muted">-</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if (($row['payment_status'] ?? 'pending') === 'paid'): ?>
                            <span class="badge badge-green">Paid</span>
                            <?php if (!empty($row['receipt_no'])): ?>
                                <div class="muted" style="font-size: 11px; margin-top: 2px;"><code><?= e($row['receipt_no']) ?></code></div>
                            <?php endif; ?>
                        <?php else: ?>
                            <span class="badge badge-amber">Pending</span>
                        <?php endif; ?>
                    </td>
                    <td class="text-right" style="white-space: nowrap;">
                        <button type="button" class="btn btn-sm btn-secondary" onclick='openViewModal(<?= $rowJson ?>)'>View</button>
                        <?php if ($row['status'] === 'waiting'): ?>
                            <button type="button" class="btn btn-sm btn-success" onclick='openJoiningModal(<?= $rowJson ?>)'>Give Joining</button>
                        <?php elseif ($row['status'] === 'joined'): ?>
                            <?php if (($row['payment_status'] ?? 'pending') !== 'paid'): ?>
                                <button type="button" class="btn btn-sm" onclick='openCollectModal(<?= $rowJson ?>)'>Collect Fee</button>
                            <?php endif; ?>
                            <form method="post" style="display: inline;" onsubmit="return confirm('Mark this alumni practice as completed?');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="mark_completed">
                                <input type="hidden" name="booking_id" value="<?= (int)$row['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-secondary">Complete</button>
                            </form>
                        <?php endif; ?>
                        <button type="button" class="btn btn-sm btn-secondary" onclick='openEditModal(<?= $rowJson ?>)'>Edit</button>
                        <form method="post" style="display: inline;" onsubmit="return confirm('Delete this alumni practice record?');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="delete_booking">
                            <input type="hidden" name="booking_id" value="<?= (int)$row['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (!$bookings): ?>
                <tr>
                    <td colspan="8" class="muted" style="text-align: center; padding: 32px 20px;">
                        No alumni extra-days records found for this filter.
                    </td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- COURSE COMPLETED STUDENTS DIRECTORY -->
<div class="card" style="margin-top: 20px;">
    <div class="card-header-bar">
        <div>
            <h2>Course Completed Students (<?= count($dbStudents) ?>)</h2>
            <small class="muted">Students who have completed their course. Open Profile to Re-Join Full Course or click + Book Extra Days for Alumni Practice.</small>
        </div>
    </div>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Reg. No</th>
                    <th>Student Name</th>
                    <th>Mobile</th>
                    <th>Last Batch</th>
                    <th>Completion Date</th>
                    <th class="text-right">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($dbStudents as $ds): ?>
                <tr>
                    <td><code><?= e($ds['registration_no'] ?: '-') ?></code></td>
                    <td><strong><?= e($ds['name']) ?></strong></td>
                    <td><?= e($ds['student_mobile'] ?: '-') ?></td>
                    <td><?= e($ds['last_batch_name'] ?: '-') ?></td>
                    <td style="font-variant-numeric: tabular-nums;"><?= format_date($ds['final_expiry_date']) ?></td>
                    <td class="text-right" style="white-space: nowrap;">
                        <a href="<?= url('public/student_profile.php?id=' . (int)$ds['id']) ?>" class="btn btn-sm btn-secondary">Profile</a>
                        <button type="button" class="btn btn-sm btn-primary" onclick="openAddAlumniModalForStudent(<?= (int)$ds['id'] ?>, <?= htmlspecialchars(json_encode($ds['name']), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($ds['student_mobile'] ?? ''), ENT_QUOTES, 'UTF-8') ?>)">+ Book Extra Days</button>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (!$dbStudents): ?>
                <tr>
                    <td colspan="6" class="muted" style="text-align: center; padding: 24px 20px;">
                        No course completed students yet.
                    </td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- ADD OLD STUDENT MODAL -->
<div class="custom-modal-overlay" id="addAlumniModal">
    <div class="custom-modal" style="max-width: 520px;">
        <div class="custom-modal-header">
            <h3>Add Old Student (Extra Days &rarr; Waiting)</h3>
            <button type="button" class="custom-modal-close" onclick="closeModal('addAlumniModal')">&times;</button>
        </div>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create_waiting">
            <input type="hidden" name="entry_mode" id="add_entry_mode" value="manual">
            <div class="custom-modal-body">
                <div class="ap-mode-toggle">
                    <button type="button" class="ap-mode-btn active" id="modeBtnManual" onclick="setEntryMode('manual')">
                        Manual Old Student<br><small class="muted" style="font-weight: 400;">Not in 2026 DB</small>
                    </button>
                    <button type="button" class="ap-mode-btn" id="modeBtnExisting" onclick="setEntryMode('existing')">
                        Existing DB Student<br><small class="muted" style="font-weight: 400;">From 2026 records</small>
                    </button>
                </div>

                <div class="form-group" id="existingStudentWrap" style="display: none;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                        <label for="alumniStudentSearch" style="margin-bottom: 0;">Search Student from Database</label>
                        <span id="alumniStudentMatchCount" class="muted" style="font-size: 11px;"><?= count($dbStudents) ?> students</span>
                    </div>
                    <input type="hidden" name="student_id" id="add_student_id" value="">
                    <div class="student-picker" id="alumniStudentPicker">
                        <div class="student-picker-input-wrap">
                            <span class="student-picker-icon">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                            </span>
                            <input type="text" id="alumniStudentSearch" class="student-picker-input" autocomplete="off"
                                   placeholder="Search &amp; choose student (name, mobile, reg no)..."
                                   onfocus="openAlumniPicker()" oninput="onAlumniSearchInput(this.value)">
                            <div class="student-picker-actions">
                                <button type="button" id="clearAlumniStudentBtn" class="student-picker-clear" title="Clear selection" onclick="clearAlumniStudent()">&times;</button>
                                <button type="button" class="student-picker-caret" title="Toggle list" onclick="toggleAlumniPicker()">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"/></svg>
                                </button>
                            </div>
                        </div>
                        <div class="student-picker-dropdown" id="alumniStudentDropdown">
                            <?php foreach ($dbStudents as $ds): ?>
                                <?php
                                    $isComp = ($ds['status'] === 'course_completed' || $ds['course_status'] === 'completed');
                                    $dsInit = mb_strtoupper(mb_substr($ds['name'], 0, 1, 'UTF-8'), 'UTF-8');
                                    $dsSearch = strtolower($ds['name'] . ' ' . ($ds['registration_no'] ?: '') . ' ' . ($ds['student_mobile'] ?? ''));
                                ?>
                                <div class="student-picker-item"
                                     data-id="<?= (int)$ds['id'] ?>"
                                     data-name="<?= e($ds['name']) ?>"
                                     data-mobile="<?= e($ds['student_mobile']) ?>"
                                     data-search="<?= e($dsSearch) ?>"
                                     onclick="selectAlumniDbStudent(this)">
                                    <div class="student-picker-left">
                                        <div class="student-picker-avatar"><?= e($dsInit) ?></div>
                                        <div style="min-width: 0;">
                                            <div style="font-weight: 600; font-size: 13px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;"><?= e($ds['name']) ?></div>
                                            <div class="muted" style="font-size: 11.5px;"><?= e($ds['student_mobile']) ?><?= $ds['registration_no'] ? ' &bull; ' . e($ds['registration_no']) : '' ?></div>
                                        </div>
                                    </div>
                                    <span class="badge badge-<?= $isComp ? 'green' : 'gray' ?>" style="font-size: 10.5px; flex-shrink: 0;">
                                        <?= $isComp ? 'Completed' : ucwords(str_replace('_', ' ', $ds['status'])) ?>
                                    </span>
                                </div>
                            <?php endforeach; ?>
                            <div id="alumniPickerEmpty" class="muted" style="display: none; padding: 14px; text-align: center; font-size: 12.5px;">
                                No matching student found. Switch to "Manual Old Student" to add manually.
                            </div>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="form-group">
                        <label>Student Name *</label>
                        <input type="text" name="student_name" id="add_student_name" required placeholder="Full name">
                    </div>
                    <div class="form-group">
                        <label>Mobile Number *</label>
                        <input type="text" name="student_mobile" id="add_student_mobile" required placeholder="10-digit mobile">
                    </div>
                </div>

                <div class="form-group">
                    <label>Preferred Batch *</label>
                    <select name="batch_id" id="add_batch_id" required>
                        <?php foreach ($batchAvailability as $ba): ?>
                            <option value="<?= (int)$ba['id'] ?>" <?= $filterBatch === (int)$ba['id'] ? 'selected' : '' ?>>
                                <?= e($ba['name']) ?> — <?= $ba['available_seats'] > 0 ? $ba['available_seats'] . ' seats free' : 'FULL (' . $ba['alumni_waiting_count'] . ' alumni waiting)' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <small class="muted">Student will be placed in the separate Alumni Waiting List for this batch.</small>
                </div>

                <div class="form-group">
                    <label>Extra Days Requested * (Minimum <?= (int)$rateCfg['min_days'] ?> days)</label>
                    <input type="number" name="days_count" id="add_days_count" min="<?= (int)$rateCfg['min_days'] ?>" value="<?= (int)$rateCfg['min_days'] ?>" required oninput="updateQuotePreview('add_days_count', 'add_quote_box')">
                </div>

                <div class="ap-quote-box" id="add_quote_box">
                    <span>Rate: <strong id="add_quote_box_rate">₹<?= number_format($rateCfg['rate_tier1'], 0) ?>/day</strong></span>
                    <span>Total Fee: <strong style="font-size: 15px; color: #166534;" id="add_quote_box_total">₹<?= number_format($rateCfg['min_days'] * $rateCfg['rate_tier1'], 0) ?></strong></span>
                </div>

                <div class="form-group" style="margin-bottom: 0;">
                    <label>Notes (Optional)</label>
                    <input type="text" name="notes" placeholder="e.g. 2024 batch student, wants blouse practice">
                </div>
            </div>
            <div class="custom-modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('addAlumniModal')">Cancel</button>
                <button type="submit" class="btn">Add to Alumni Waiting</button>
            </div>
        </form>
    </div>
</div>

<!-- GIVE JOINING MODAL -->
<div class="custom-modal-overlay" id="joiningModal">
    <div class="custom-modal" style="max-width: 480px;">
        <div class="custom-modal-header" style="background: #ecfdf5;">
            <h3 style="color: #065f46;">Give Joining — Alumni Practice</h3>
            <button type="button" class="custom-modal-close" onclick="closeModal('joiningModal')">&times;</button>
        </div>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="give_joining">
            <input type="hidden" name="booking_id" id="join_booking_id">
            <div class="custom-modal-body">
                <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 10px 12px; margin-bottom: 14px; font-size: 13px;">
                    <div><strong id="join_student_name"></strong> (<span id="join_student_mobile"></span>)</div>
                    <div class="muted" style="margin-top: 2px;">Requested: <strong id="join_days_info"></strong> &bull; Fee: <strong id="join_fee_info"></strong></div>
                </div>

                <div class="row">
                    <div class="form-group">
                        <label>Joining Date *</label>
                        <input type="date" name="start_date" id="join_start_date" value="<?= date('Y-m-d') ?>" required>
                        <small id="join_date_hint" class="muted" style="display: none; color: #b45309; margin-top: 4px;"></small>
                    </div>
                    <div class="form-group">
                        <label>Allot Batch *</label>
                        <select name="batch_id" id="join_batch_id" required onchange="applyBatchDefaultJoinDate(this.value)">
                            <?php foreach ($batchAvailability as $ba): ?>
                                <option value="<?= (int)$ba['id'] ?>">
                                    <?= e($ba['name']) ?> (<?= $ba['available_seats'] > 0 ? $ba['available_seats'] . ' free' : 'Full' ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="form-group" id="join_payment_section">
                    <label style="display: flex; align-items: center; gap: 8px; cursor: pointer;">
                        <input type="checkbox" name="collect_payment" id="join_collect_chk" value="1" checked onchange="toggleJoinPayFields(this.checked)">
                        <span>Collect Fee Now</span>
                    </label>
                    <div id="join_pay_fields" class="row" style="margin-top: 10px;">
                        <div class="form-group" style="margin-bottom: 0;">
                            <label>Payment Method</label>
                            <select name="method">
                                <option value="cash">Cash</option>
                                <option value="upi">UPI</option>
                                <option value="bank_transfer">Bank Transfer</option>
                                <option value="card">Card</option>
                            </select>
                        </div>
                        <div class="form-group" style="margin-bottom: 0;">
                            <label>Reference No (Optional)</label>
                            <input type="text" name="reference_no" placeholder="UPI / Txn ID">
                        </div>
                    </div>
                </div>

                <div class="form-group" style="margin-bottom: 0;">
                    <label>Notes (Optional)</label>
                    <input type="text" name="notes" id="join_notes" placeholder="Optional joining note">
                </div>
            </div>
            <div class="custom-modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('joiningModal')">Cancel</button>
                <button type="submit" class="btn btn-success">Confirm Joining</button>
            </div>
        </form>
    </div>
</div>

<!-- EDIT MODAL -->
<div class="custom-modal-overlay" id="editAlumniModal">
    <div class="custom-modal" style="max-width: 500px;">
        <div class="custom-modal-header">
            <h3>Edit Alumni Practice Record</h3>
            <button type="button" class="custom-modal-close" onclick="closeModal('editAlumniModal')">&times;</button>
        </div>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="edit_booking">
            <input type="hidden" name="booking_id" id="edit_booking_id">
            <div class="custom-modal-body">
                <div class="row">
                    <div class="form-group">
                        <label>Student Name *</label>
                        <input type="text" name="student_name" id="edit_student_name" required>
                    </div>
                    <div class="form-group">
                        <label>Mobile Number *</label>
                        <input type="text" name="student_mobile" id="edit_student_mobile" required>
                    </div>
                </div>
                <div class="row">
                    <div class="form-group">
                        <label>Batch *</label>
                        <select name="batch_id" id="edit_batch_id" required>
                            <?php foreach ($batchAvailability as $ba): ?>
                                <option value="<?= (int)$ba['id'] ?>"><?= e($ba['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Extra Days * (Min <?= (int)$rateCfg['min_days'] ?>)</label>
                        <input type="number" name="days_count" id="edit_days_count" min="<?= (int)$rateCfg['min_days'] ?>" required oninput="updateQuotePreview('edit_days_count', 'edit_quote_box')">
                    </div>
                </div>
                <div class="ap-quote-box" id="edit_quote_box">
                    <span>Rate: <strong id="edit_quote_box_rate">₹0/day</strong></span>
                    <span>Total Fee: <strong style="font-size: 15px; color: #166534;" id="edit_quote_box_total">₹0</strong></span>
                </div>
                <div class="row">
                    <div class="form-group">
                        <label>Status</label>
                        <select name="status" id="edit_status">
                            <option value="waiting">Waiting</option>
                            <option value="joined">Joined</option>
                            <option value="completed">Completed</option>
                            <option value="cancelled">Cancelled</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Joining Date (if Joined)</label>
                        <input type="date" name="start_date" id="edit_start_date">
                    </div>
                </div>
                <div class="form-group" style="margin-bottom: 0;">
                    <label>Notes</label>
                    <input type="text" name="notes" id="edit_notes">
                </div>
            </div>
            <div class="custom-modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('editAlumniModal')">Cancel</button>
                <button type="submit" class="btn">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<!-- COLLECT FEE MODAL -->
<div class="custom-modal-overlay" id="collectAlumniModal">
    <div class="custom-modal" style="max-width: 420px;">
        <div class="custom-modal-header">
            <h3>Collect Alumni Practice Fee</h3>
            <button type="button" class="custom-modal-close" onclick="closeModal('collectAlumniModal')">&times;</button>
        </div>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="collect_payment">
            <input type="hidden" name="booking_id" id="col_booking_id">
            <div class="custom-modal-body">
                <p style="margin-top: 0;">Collect <strong id="col_amount"></strong> from <strong id="col_name"></strong>.</p>
                <div class="form-group">
                    <label>Payment Method *</label>
                    <select name="method" required>
                        <option value="cash">Cash</option>
                        <option value="upi">UPI</option>
                        <option value="bank_transfer">Bank Transfer</option>
                        <option value="card">Card</option>
                    </select>
                </div>
                <div class="form-group" style="margin-bottom: 0;">
                    <label>Reference No (Optional)</label>
                    <input type="text" name="reference_no" placeholder="UPI / Txn ID">
                </div>
            </div>
            <div class="custom-modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('collectAlumniModal')">Cancel</button>
                <button type="submit" class="btn btn-success">Mark Paid &amp; Generate Receipt</button>
            </div>
        </form>
    </div>
</div>

<!-- VIEW DETAILS MODAL -->
<div class="custom-modal-overlay" id="viewAlumniModal">
    <div class="custom-modal" style="max-width: 480px;">
        <div class="custom-modal-header">
            <h3>Alumni Practice Details</h3>
            <button type="button" class="custom-modal-close" onclick="closeModal('viewAlumniModal')">&times;</button>
        </div>
        <div class="custom-modal-body" id="view_modal_body" style="font-size: 13.5px; line-height: 1.7;"></div>
        <div class="custom-modal-footer">
            <button type="button" class="btn btn-secondary" onclick="closeModal('viewAlumniModal')">Close</button>
        </div>
    </div>
</div>

<?php
$nowTimeStr = date('H:i:s');
$todayDateStr = date('Y-m-d');
$tomorrowDateStr = (new DateTime($todayDateStr))->modify('+1 day')->format('Y-m-d');
$isTodaySunday = ((int)date('w') === 0);
$batchJoinDefaults = [];
foreach ($batchAvailability as $ba) {
    $bStart = $ba['start_time'] ?? '00:00:00';
    $passedToday = ($isTodaySunday || $nowTimeStr >= $bStart);
    $defDate = $passedToday ? CoursePlanService::addWorkingDays($tomorrowDateStr, 1) : $todayDateStr;
    $batchJoinDefaults[(int)$ba['id']] = [
        'default_date' => $defDate,
        'passed_today' => $passedToday,
        'is_sunday' => $isTodaySunday,
        'batch_name' => $ba['name'],
    ];
}
?>
<script>
const RATE_CFG = <?= json_encode($rateCfg) ?>;
const BATCH_JOIN_DEFAULTS = <?= json_encode($batchJoinDefaults) ?>;

function closeModal(id) {
    document.getElementById(id).classList.remove('active');
}

function openAddAlumniModal() {
    setEntryMode('manual');
    updateQuotePreview('add_days_count', 'add_quote_box');
    document.getElementById('addAlumniModal').classList.add('active');
}

function openAddAlumniModalForStudent(id, name, mobile) {
    setEntryMode('existing');
    document.getElementById('add_student_id').value = id;
    document.getElementById('alumniStudentSearch').value = name + (mobile ? ' (' + mobile + ')' : '');
    document.getElementById('add_student_name').value = name;
    document.getElementById('add_student_mobile').value = mobile || '';
    document.getElementById('clearAlumniStudentBtn').style.display = 'flex';
    updateQuotePreview('add_days_count', 'add_quote_box');
    document.getElementById('addAlumniModal').classList.add('active');
}

function setEntryMode(mode) {
    document.getElementById('add_entry_mode').value = mode;
    document.getElementById('modeBtnManual').classList.toggle('active', mode === 'manual');
    document.getElementById('modeBtnExisting').classList.toggle('active', mode === 'existing');
    document.getElementById('existingStudentWrap').style.display = mode === 'existing' ? 'block' : 'none';
    if (mode === 'manual') {
        clearAlumniStudent();
    }
}

function openAlumniPicker() {
    document.getElementById('alumniStudentDropdown').classList.add('open');
}

function toggleAlumniPicker() {
    document.getElementById('alumniStudentDropdown').classList.toggle('open');
}

function onAlumniSearchInput(term) {
    openAlumniPicker();
    const q = (term || '').trim().toLowerCase();
    const items = document.querySelectorAll('#alumniStudentDropdown .student-picker-item');
    let count = 0;
    items.forEach(item => {
        const hay = item.getAttribute('data-search') || '';
        const show = (q === '' || hay.indexOf(q) !== -1);
        item.style.display = show ? 'flex' : 'none';
        if (show) count++;
    });
    document.getElementById('alumniStudentMatchCount').textContent = count + ' student' + (count === 1 ? '' : 's');
    document.getElementById('alumniPickerEmpty').style.display = count === 0 ? 'block' : 'none';
    document.getElementById('clearAlumniStudentBtn').style.display = (q !== '' || document.getElementById('add_student_id').value) ? 'flex' : 'none';
}

function selectAlumniDbStudent(el) {
    const id = el.getAttribute('data-id') || '';
    const name = el.getAttribute('data-name') || '';
    const mobile = el.getAttribute('data-mobile') || '';
    document.getElementById('add_student_id').value = id;
    document.getElementById('alumniStudentSearch').value = name + (mobile ? ' (' + mobile + ')' : '');
    document.getElementById('add_student_name').value = name;
    document.getElementById('add_student_mobile').value = mobile;
    document.querySelectorAll('#alumniStudentDropdown .student-picker-item').forEach(i => i.classList.remove('selected'));
    el.classList.add('selected');
    document.getElementById('clearAlumniStudentBtn').style.display = 'flex';
    document.getElementById('alumniStudentDropdown').classList.remove('open');
}

function clearAlumniStudent() {
    const idEl = document.getElementById('add_student_id');
    if (idEl) idEl.value = '';
    const searchEl = document.getElementById('alumniStudentSearch');
    if (searchEl) searchEl.value = '';
    const clearBtn = document.getElementById('clearAlumniStudentBtn');
    if (clearBtn) clearBtn.style.display = 'none';
    document.querySelectorAll('#alumniStudentDropdown .student-picker-item').forEach(i => i.classList.remove('selected'));
    onAlumniSearchInput('');
    const dd = document.getElementById('alumniStudentDropdown');
    if (dd) dd.classList.remove('open');
}

document.addEventListener('click', function(e) {
    const picker = document.getElementById('alumniStudentPicker');
    if (picker && !picker.contains(e.target)) {
        document.getElementById('alumniStudentDropdown').classList.remove('open');
    }
});

function updateQuotePreview(inputId, boxPrefix) {
    const days = parseInt(document.getElementById(inputId).value || '0', 10);
    let rate = RATE_CFG.rate_tier1;
    if (days > 10) rate = RATE_CFG.rate_tier3;
    else if (days > 5) rate = RATE_CFG.rate_tier2;
    const total = days > 0 ? days * rate : 0;
    document.getElementById(boxPrefix + '_rate').textContent = '₹' + rate.toLocaleString('en-IN') + '/day';
    document.getElementById(boxPrefix + '_total').textContent = '₹' + total.toLocaleString('en-IN');
}

function applyBatchDefaultJoinDate(batchId) {
    const info = BATCH_JOIN_DEFAULTS[String(batchId)];
    const dateInput = document.getElementById('join_start_date');
    const hintEl = document.getElementById('join_date_hint');
    if (info && dateInput) {
        dateInput.value = info.default_date;
        dateInput.min = info.default_date;
        if (info.passed_today) {
            hintEl.textContent = info.is_sunday
                ? 'Today is Sunday — defaulted to next working day.'
                : 'Today\'s batch time has passed — defaulted to next working day.';
            hintEl.style.display = 'block';
        } else {
            hintEl.style.display = 'none';
        }
    }
}

function openJoiningModal(row) {
    document.getElementById('join_booking_id').value = row.id;
    document.getElementById('join_student_name').textContent = row.display_name || '';
    document.getElementById('join_student_mobile').textContent = row.display_mobile || '';
    document.getElementById('join_days_info').textContent = row.days_count + ' Days';
    document.getElementById('join_fee_info').textContent = '₹' + Number(row.total_amount).toLocaleString('en-IN');
    document.getElementById('join_batch_id').value = row.batch_id;
    applyBatchDefaultJoinDate(row.batch_id);
    document.getElementById('join_notes').value = row.notes || '';
    const isPaid = row.payment_status === 'paid';
    document.getElementById('join_payment_section').style.display = isPaid ? 'none' : 'block';
    document.getElementById('join_collect_chk').checked = !isPaid;
    toggleJoinPayFields(!isPaid);
    document.getElementById('joiningModal').classList.add('active');
}

function toggleJoinPayFields(show) {
    document.getElementById('join_pay_fields').style.display = show ? 'grid' : 'none';
}

function openEditModal(row) {
    document.getElementById('edit_booking_id').value = row.id;
    document.getElementById('edit_student_name').value = row.display_name || '';
    document.getElementById('edit_student_mobile').value = row.display_mobile || '';
    document.getElementById('edit_batch_id').value = row.batch_id;
    document.getElementById('edit_days_count').value = row.days_count;
    document.getElementById('edit_status').value = row.status;
    document.getElementById('edit_start_date').value = row.start_date || '';
    document.getElementById('edit_notes').value = row.notes || '';
    updateQuotePreview('edit_days_count', 'edit_quote_box');
    document.getElementById('editAlumniModal').classList.add('active');
}

function openCollectModal(row) {
    document.getElementById('col_booking_id').value = row.id;
    document.getElementById('col_name').textContent = row.display_name || '';
    document.getElementById('col_amount').textContent = '₹' + Number(row.total_amount).toLocaleString('en-IN');
    document.getElementById('collectAlumniModal').classList.add('active');
}

function escHtml(str) {
    return String(str ?? '').replace(/[&<>"']/g, s => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[s]));
}

function openViewModal(row) {
    const typeLabel = row.is_manual_alumni ? 'Manual Old Student (Not in 2026 DB)' : ('DB Student (' + escHtml(row.registration_no || 'Linked') + ')');
    const dateInfo = row.start_date ? (escHtml(row.start_date) + ' → ' + escHtml(row.end_date || '-')) : 'Awaiting Joining';
    const payInfo = row.payment_status === 'paid'
        ? ('Paid via ' + escHtml((row.payment_method || '').toUpperCase()) + (row.receipt_no ? ' (Receipt: ' + escHtml(row.receipt_no) + ')' : ''))
        : 'Pending';
    document.getElementById('view_modal_body').innerHTML = `
        <div><strong>Name:</strong> ${escHtml(row.display_name)}</div>
        <div><strong>Mobile:</strong> ${escHtml(row.display_mobile)}</div>
        <div><strong>Record Type:</strong> ${typeLabel}</div>
        <div><strong>Batch:</strong> ${escHtml(row.batch_name || '-')}</div>
        <div><strong>Extra Days:</strong> ${row.days_count} Days @ ₹${Number(row.rate_per_day).toLocaleString('en-IN')}/day</div>
        <div><strong>Total Fee:</strong> ₹${Number(row.total_amount).toLocaleString('en-IN')}</div>
        <div><strong>Status:</strong> ${escHtml(row.status.toUpperCase())}</div>
        <div><strong>Dates:</strong> ${dateInfo}</div>
        <div><strong>Payment:</strong> ${payInfo}</div>
        <div><strong>Notes:</strong> ${escHtml(row.notes || '-')}</div>
        <div class="muted" style="font-size: 12px; margin-top: 6px;">Added on: ${escHtml(row.created_at)}</div>
    `;
    document.getElementById('viewAlumniModal').classList.add('active');
}
</script>

<?php require_once __DIR__ . '/../includes/layout_footer.php'; ?>
