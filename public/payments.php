<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/payment_engine.php';
require_once __DIR__ . '/../includes/services/PaymentService.php';
require_once __DIR__ . '/../includes/services/ExportService.php';
require_once __DIR__ . '/../includes/services/WhatsAppService.php';
require_permission('payments.collect');

$pdo = db();
$user = current_user();
$error = null;

// Active tab selection
$activeTab = $_GET['tab'] ?? 'history'; // 'history' or 'dues'

// 1. Handle Record Payment POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'add_payment') {
            $studentId = (int)($_POST['student_id'] ?? 0);
            $stage = trim($_POST['stage'] ?? '');
            $rawAmount = trim((string)($_POST['amount'] ?? ''));
            if (!preg_match('/^\d+$/', $rawAmount) || (int)$rawAmount <= 0) {
                throw new InvalidArgumentException('Payment amount must be a positive whole integer (no decimals).');
            }
            $amount = (int)$rawAmount;
            $method = $_POST['method'] ?? 'cash';
            $refNo = trim($_POST['reference_no'] ?? '') ?: null;
            $secretPin = trim($_POST['secret_pin'] ?? '');

            $paymentId = PaymentService::recordPayment(
                $studentId,
                $stage,
                $amount,
                $method,
                $refNo,
                (int)$user['id'],
                $secretPin
            );

            // Fetch newly generated receipt number
            $rcptNo = $pdo->query("SELECT receipt_no FROM payments WHERE id = {$paymentId}")->fetchColumn();

            flash('success', "Payment recorded successfully! Receipt No: {$rcptNo} (Amount: ₹" . number_format($amount, 2) . ")");
            redirect('public/payments.php?payment_success=' . (int)$paymentId);

        } elseif ($action === 'delete_payment') {
            require_permission('payments.delete');
            $deletePaymentId = (int)($_POST['delete_payment_id'] ?? 0);
            $secretPin = trim($_POST['secret_pin'] ?? '');
            $deleteReason = trim($_POST['delete_reason'] ?? '');

            PaymentService::deletePayment($deletePaymentId, (int)$user['id'], $secretPin, $deleteReason);
            flash('success', 'Payment receipt cancelled and deleted successfully.');
            redirect('public/payments.php?tab=history#paymentsTabsSection');
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

// 2. Fetch Payment Metrics, Dues & Active Batches
$metrics = PaymentService::getPaymentMetrics();
$pendingDues = PaymentService::getAllPendingDues();
$activeBatches = $pdo->query("SELECT id, name FROM batches WHERE is_active = 1 ORDER BY start_time ASC")->fetchAll();

// 3. Fetch all eligible students (active, waiting, confirmed, paused, or with pending dues)
$activeStudents = $pdo->query("
    SELECT s.id, s.name, s.form_no, s.registration_no, s.student_mobile, s.entry_date,
           s.status, s.form_status,
           COALESCE(s.joined_batch_id, s.preferred_batch_id, 0) AS joined_batch_id,
           s.secondary_batch_id,
           b.name AS batch_name
    FROM students s
    LEFT JOIN batches b ON b.id = COALESCE(s.joined_batch_id, s.preferred_batch_id)
    WHERE s.is_temporary = 0
      AND s.status NOT IN ('cancelled', 'dropped')
    ORDER BY s.name ASC
")->fetchAll();

$studentsLedgerMap = [];
foreach ($activeStudents as $st) {
    $stId = (int)$st['id'];
    $ledger = PaymentService::getStudentFeeLedger($stId);
    $studentsLedgerMap[$stId] = [
        'id' => $stId,
        'name' => $st['name'],
        'reg_no' => $st['registration_no'] ?: $st['form_no'],
        'phone' => $st['student_mobile'],
        'total_course_fee' => $ledger['total_course_fee'],
        'total_fee_overall' => $ledger['total_fee_overall'] ?? ($ledger['total_course_fee'] + ($ledger['stages']['extension_fee']['required_amount'] ?? 0)),
        'total_paid' => $ledger['total_paid_overall'],
        'total_due' => $ledger['total_due_overall'],
        'is_fully_paid' => $ledger['is_fully_paid'],
        'stages' => $ledger['stages']
    ];
}
foreach ($pendingDues as $due) {
    $dId = (int)$due['student_id'];
    if ($dId <= 0) {
        continue;
    }
    if (!isset($studentsLedgerMap[$dId])) {
        $ledger = PaymentService::getStudentFeeLedger($dId);
        $studentsLedgerMap[$dId] = [
            'id' => $dId,
            'name' => $due['student_name'],
            'reg_no' => $due['registration_no'] ?: $due['form_no'],
            'phone' => $due['student_mobile'],
            'total_course_fee' => $ledger['total_course_fee'],
            'total_fee_overall' => $ledger['total_fee_overall'] ?? ($ledger['total_course_fee'] + ($ledger['stages']['extension_fee']['required_amount'] ?? 0)),
            'total_paid' => $ledger['total_paid_overall'],
            'total_due' => $ledger['total_due_overall'],
            'is_fully_paid' => $ledger['is_fully_paid'],
            'stages' => $ledger['stages']
        ];
    }
}
$studentsLedgerJson = json_encode($studentsLedgerMap);

$stageNames = [
    'form_fee' => 'Form Fee',
    'joining_fee' => '1st Joining Fee',
    'second_payment' => '2nd Payment',
    'extension_fee' => 'Extension Fee',
    'extension' => 'Extension Fee',
    'other' => 'Other Fee'
];

// Fetch newly recorded payment details for instant feedback
$successPayment = null;
if (!empty($_GET['payment_success'])) {
    $stmtSucc = $pdo->prepare("
        SELECT p.*, s.name as student_name, s.registration_no, s.form_no, s.student_mobile
        FROM payments p
        JOIN students s ON s.id = p.student_id
        WHERE p.id = ?
    ");
    $stmtSucc->execute([(int)$_GET['payment_success']]);
    $successPayment = $stmtSucc->fetch(PDO::FETCH_ASSOC);
}

$pageTitle = 'Payments & Accounts';
require_once __DIR__ . '/../includes/layout_header.php';
?>

<style>
.payment-form-grid {
    display: grid;
    grid-template-columns: 1.15fr 0.85fr;
    gap: 24px;
}
@media (max-width: 960px) {
    .payment-form-grid { grid-template-columns: 1fr; }
}
.input-currency-group {
    position: relative;
    display: flex;
    align-items: center;
}
.input-currency-prefix {
    position: absolute;
    left: 12px;
    font-size: 14px;
    font-weight: 700;
    color: var(--muted);
    pointer-events: none;
}
.input-currency-group input {
    padding-left: 28px !important;
    font-weight: 700;
    font-size: 15px;
    font-variant-numeric: tabular-nums;
}
.student-fee-card {
    background: #F8FAFC;
    border: 1px solid var(--border);
    border-radius: var(--radius-lg, 10px);
    padding: 14px 16px;
    margin-bottom: 14px;
}
.sfc-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
    margin-bottom: 10px;
}
.sfc-title {
    font-size: 13.5px;
    font-weight: 700;
    color: var(--text);
}
.sfc-reg {
    font-size: 12px;
    font-weight: 500;
    color: var(--muted);
    margin-left: 4px;
}
.sfc-metrics {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 8px;
    margin-bottom: 10px;
}
.sfc-metric-box {
    background: #FFFFFF;
    border: 1px solid var(--border-light, #E2E8F0);
    border-radius: 6px;
    padding: 8px 10px;
}
.sfc-metric-lbl {
    font-size: 11px;
    color: var(--muted);
    font-weight: 500;
    margin-bottom: 2px;
}
.sfc-metric-val {
    font-size: 14px;
    font-weight: 700;
    color: var(--text);
    font-variant-numeric: tabular-nums;
}
.sfc-metric-sub {
    font-size: 10.5px;
    color: var(--muted);
    margin-top: 1px;
}
.sfc-stages-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(120px, 1fr));
    gap: 6px;
    margin-top: 10px;
}
.sfc-stage-tile {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 2px;
    padding: 7px 10px;
    border-radius: 6px;
    background: #FFFFFF;
    border: 1px solid var(--border-light, #E2E8F0);
    font-size: 11.5px;
    text-align: left;
}
.sfc-stage-tile.is-due {
    border-color: var(--warning-border);
    background: #FFFBEB;
    cursor: pointer;
    transition: transform 0.12s ease, box-shadow 0.12s ease;
}
.sfc-stage-tile.is-due:hover {
    transform: translateY(-1px);
    box-shadow: 0 2px 6px rgba(15, 23, 42, 0.08);
}
.sfc-stage-name {
    color: var(--muted);
    font-size: 11px;
    font-weight: 500;
}
.sfc-stage-status {
    font-weight: 700;
    font-size: 12px;
    font-variant-numeric: tabular-nums;
}
.sfc-stage-status.paid { color: #166534; }
.sfc-stage-status.due { color: #B45309; }
.payment-methods-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 8px;
}
.method-card-label {
    border: 1px solid var(--border-input);
    border-radius: var(--radius);
    padding: 9px 12px;
    cursor: pointer;
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 13px;
    font-weight: 600;
    color: var(--text-body);
    background: var(--card-bg);
    transition: all 0.15s ease;
    user-select: none;
    margin: 0;
}
.method-card-label:hover {
    border-color: var(--primary);
    background: var(--bg);
}
.method-card-label:has(input:checked) {
    border-color: var(--primary);
    background: var(--primary-light);
    color: var(--primary-hover);
}
.otp-auth-box {
    background: var(--bg);
    border: 1px solid var(--border);
    border-radius: var(--radius-lg);
    padding: 14px 16px;
    margin-top: 16px;
}
.otp-auth-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 6px;
}
.student-avatar {
    width: 32px;
    height: 32px;
    border-radius: 50%;
    background: var(--primary-light);
    color: var(--primary-hover);
    font-weight: 700;
    font-size: 12.5px;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}
.receipt-code {
    font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    font-weight: 700;
    color: var(--primary-hover);
    background: var(--primary-light);
    padding: 2px 7px;
    border-radius: var(--radius-sm);
    border: 1px solid var(--primary-border);
    font-size: 12px;
}
.ledger-summary-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 10px;
    margin-bottom: 16px;
}
@media (max-width: 560px) {
    .ledger-summary-grid { grid-template-columns: 1fr; }
}
.ledger-stat-box {
    background: var(--bg);
    border: 1px solid var(--border);
    border-radius: var(--radius);
    padding: 10px 12px;
    text-align: center;
}
</style>

<!-- Page Toolbar -->
<div class="page-header">
    <p class="page-header-subtitle">Record stage-wise student fees, monitor outstanding dues, and generate official receipts.</p>
    <div class="action-group">
        <a href="<?= url('public/payment_history.php') ?>" class="btn btn-sm btn-secondary">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
            <span>Payment History &amp; Passbook</span>
        </a>
        <a href="<?= url('public/manual_receipt.php') ?>" class="btn btn-sm">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="12" y1="18" x2="12" y2="12"/><line x1="9" y1="15" x2="15" y2="15"/></svg>
            <span>Manual / Temp Receipt</span>
        </a>
    </div>
</div>

<?php if ($error): ?>
    <div class="flash flash-error"><strong>Error:</strong> <?= e($error) ?></div>
<?php endif; ?>

<!-- KPI Summary Cards -->
<div class="grid grid-4" style="margin-bottom: 20px;">
    <?= render_kpi_card(
        "Today's Collection",
        '₹' . number_format($metrics['today_collected']),
        'Collected today via Cash/Digital',
        '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>',
        'success'
    ) ?>
    <?= render_kpi_card(
        'This Month Collection',
        '₹' . number_format($metrics['month_collected']),
        date('F Y') . ' total',
        '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 6 13.5 15.5 8.5 10.5 1 18"/><polyline points="17 6 23 6 23 12"/></svg>',
        'primary'
    ) ?>
    <?= render_kpi_card(
        'Total All-Time Fees',
        '₹' . number_format($metrics['total_collected']),
        (int)$metrics['total_transactions'] . ' receipts generated',
        '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg>'
    ) ?>
    <?= render_kpi_card(
        'Outstanding Dues',
        '₹' . number_format($metrics['total_pending_dues']),
        (int)$metrics['pending_students_count'] . ' students pending',
        '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>',
        $metrics['total_pending_dues'] > 0 ? 'danger' : 'default'
    ) ?>
</div>

<!-- Success Feedback Banner (After Recording Payment) -->
<?php if ($successPayment): ?>
<div class="card" id="paymentSuccessNotice" style="background: var(--success-bg); border-color: var(--success-border);">
    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 14px;">
        <div style="display: flex; gap: 12px; align-items: center;">
            <div style="width: 38px; height: 38px; border-radius: 50%; background: var(--success); color: #fff; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
            </div>
            <div>
                <div style="font-weight: 700; font-size: 14.5px; color: #14532D;">Payment Recorded Successfully</div>
                <div style="font-size: 13px; color: #166534; margin-top: 2px;">
                    Student: <strong><?= e($successPayment['student_name']) ?></strong> &bull;
                    Stage: <strong><?= e($stageNames[$successPayment['stage']] ?? $successPayment['stage']) ?></strong> &bull;
                    Amount: <strong>₹<?= number_format($successPayment['amount'], 2) ?></strong> (<?= strtoupper($successPayment['method']) ?>) &bull;
                    Receipt: <code><?= e($successPayment['receipt_no']) ?></code>
                </div>
            </div>
        </div>
        <div class="action-group">
            <a href="<?= url('public/receipt.php?id=' . (int)$successPayment['id']) ?>" target="_blank" class="btn btn-sm btn-success">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
                <span>Print Receipt</span>
            </a>
            <button type="button" class="btn btn-sm btn-secondary" onclick="dismissSuccessNotice()">Dismiss</button>
        </div>
    </div>
</div>
<?php endif; ?>

<style>
.pay-step-head {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 12.5px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.4px;
    color: var(--primary-hover);
    margin-bottom: 12px;
    padding-bottom: 6px;
    border-bottom: 1px dashed var(--border);
}
.pay-step-num {
    width: 20px;
    height: 20px;
    border-radius: 50%;
    background: var(--primary);
    color: #fff;
    font-size: 11px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
}
.quick-amount-row {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-top: 8px;
}
.quick-amt-chip {
    background: var(--bg);
    border: 1px solid var(--border);
    border-radius: 999px;
    padding: 4px 10px;
    font-size: 11.5px;
    font-weight: 600;
    color: var(--text);
    cursor: pointer;
    transition: all 0.15s ease;
}
.quick-amt-chip:hover:not(:disabled) {
    border-color: var(--primary);
    background: var(--primary-light);
    color: var(--primary-hover);
}
.quick-amt-chip:disabled { opacity: 0.45; cursor: not-allowed; }
.fee-progress-track {
    width: 100%;
    height: 4px;
    background: #e2e8f0;
    border-radius: 4px;
    overflow: hidden;
    margin: 2px 0 0;
}
.fee-progress-fill {
    height: 100%;
    background: #10b981;
    border-radius: 4px;
    transition: width 0.25s ease;
}
.stage-pill-btn {
    cursor: pointer;
    border: 1px solid transparent;
    transition: transform 0.12s ease, box-shadow 0.12s ease;
}
.stage-pill-btn:hover { transform: translateY(-1px); box-shadow: 0 2px 4px rgba(15,23,42,0.08); }
.pay-live-summary {
    display: none;
    background: #f8fafc;
    border: 1px solid var(--border);
    border-radius: 9px;
    padding: 9px 12px;
    margin-top: 12px;
    font-size: 12px;
    color: var(--text);
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px;
}
/* Unified Searchable Student Picker */
.student-picker {
    position: relative;
}
.student-picker-input-wrap {
    position: relative;
    display: flex;
    align-items: center;
}
.student-picker-icon {
    position: absolute;
    left: 11px;
    color: var(--muted);
    pointer-events: none;
    display: flex;
    align-items: center;
}
.student-picker-input {
    width: 100%;
    padding-left: 34px !important;
    padding-right: 64px !important;
    cursor: text;
}
.student-picker-actions {
    position: absolute;
    right: 8px;
    display: flex;
    align-items: center;
    gap: 4px;
}
.student-picker-clear {
    border: none;
    background: var(--surface-subtle);
    color: var(--muted);
    width: 22px;
    height: 22px;
    border-radius: 4px;
    cursor: pointer;
    display: none;
    align-items: center;
    justify-content: center;
    font-size: 14px;
    line-height: 1;
    padding: 0;
}
.student-picker-clear:hover {
    background: var(--border);
    color: var(--text);
}
.student-picker-caret {
    border: none;
    background: transparent;
    color: var(--muted);
    width: 24px;
    height: 24px;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 0;
}
.student-picker-dropdown {
    display: none;
    position: absolute;
    top: calc(100% + 4px);
    left: 0;
    right: 0;
    background: #FFFFFF;
    border: 1px solid var(--border);
    border-radius: var(--radius);
    box-shadow: 0 10px 25px -5px rgba(15, 23, 42, 0.12), 0 4px 10px -2px rgba(15, 23, 42, 0.06);
    max-height: 270px;
    overflow-y: auto;
    z-index: 60;
}
.student-picker-dropdown.open {
    display: block;
}
.student-picker-item {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 9px 12px;
    cursor: pointer;
    border-bottom: 1px solid var(--border-light);
    transition: background 0.12s ease;
}
.student-picker-item:last-child {
    border-bottom: none;
}
.student-picker-item:hover,
.student-picker-item.active-opt {
    background: #F8FAFC;
}
.student-picker-item.selected {
    background: var(--primary-light);
}
.student-picker-left {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
}
.student-picker-avatar {
    width: 30px;
    height: 30px;
    border-radius: 6px;
    background: var(--primary-light);
    color: var(--primary-hover);
    font-weight: 700;
    font-size: 12.5px;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}
.student-picker-name {
    font-weight: 600;
    font-size: 13px;
    color: var(--text);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.student-picker-sub {
    font-size: 11.5px;
    color: var(--muted);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.student-picker-right {
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    gap: 2px;
    flex-shrink: 0;
}
.student-picker-batch {
    font-size: 11px;
    color: var(--muted);
    font-weight: 500;
}
.student-picker-empty {
    padding: 18px 12px;
    text-align: center;
    color: var(--muted);
    font-size: 12.5px;
}
</style>

<!-- Record New Payment Panel -->
<div class="card" id="recordPaymentPanel">
    <div class="card-header-bar">
        <div>
            <h2>Record New Payment</h2>
            <small class="muted">Select a student, choose fee stage &amp; amount, and authorize via Owner's WhatsApp OTP.</small>
        </div>
        <div class="action-group">
            <span class="badge badge-green">Duplicate Guard Active</span>
            <span class="badge badge-purple">Owner WhatsApp OTP Only</span>
        </div>
    </div>

    <form method="post" action="" id="paymentForm" onsubmit="return validatePaymentSubmission();">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="add_payment">

        <div class="payment-form-grid">
            <!-- Left Column: Student, Stage & Amount -->
            <div>
                <div class="pay-step-head">
                    <span class="pay-step-num">1</span>
                    <span>Student &amp; Fee Stage</span>
                </div>

                <div class="form-group">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                        <label for="studentQuickSearch" style="margin-bottom: 0;">Select Active Student *</label>
                        <span id="studentMatchCount" class="muted" style="font-size: 11px;"><?= count($activeStudents) ?> students</span>
                    </div>
                    <div class="batch-tab-bar" id="paymentBatchTabs" style="margin-bottom: 8px; width: 100%;">
                        <button type="button" class="batch-tab-item active" data-batch-id="" onclick="setPaymentBatchFilter('', this)">All</button>
                        <?php foreach ($activeBatches as $ab): ?>
                            <button type="button" class="batch-tab-item" data-batch-id="<?= (int)$ab['id'] ?>" onclick="setPaymentBatchFilter('<?= (int)$ab['id'] ?>', this)"><?= e($ab['name']) ?></button>
                        <?php endforeach; ?>
                    </div>
                    <input type="hidden" name="student_id" id="studentSelect" value="">
                    <div class="student-picker" id="studentPickerWrap">
                        <div class="student-picker-input-wrap">
                            <span class="student-picker-icon">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                            </span>
                            <input type="text" id="studentQuickSearch" class="student-picker-input" autocomplete="off"
                                   placeholder="Search &amp; choose student (name, mobile, reg no)..."
                                   onfocus="openStudentPicker()" oninput="onStudentSearchInput(this.value)">
                            <div class="student-picker-actions">
                                <button type="button" id="clearStudentBtn" class="student-picker-clear" title="Clear selection" onclick="clearSelectedStudent()">&times;</button>
                                <button type="button" class="student-picker-caret" title="Toggle list" onclick="toggleStudentPicker()">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
                                </button>
                            </div>
                        </div>
                        <div class="student-picker-dropdown" id="studentPickerDropdown">
                            <?php foreach ($activeStudents as $st):
                                $stId = (int)$st['id'];
                                $stLedger = $studentsLedgerMap[$stId] ?? null;
                                $stDue = $stLedger ? (float)$stLedger['total_due'] : 0;
                                $stReg = $st['registration_no'] ?: $st['form_no'];
                                $stInit = mb_strtoupper(mb_substr($st['name'], 0, 1, 'UTF-8'), 'UTF-8');
                                $stSearch = strtolower($st['name'] . ' ' . ($st['registration_no'] ?: '') . ' ' . ($st['form_no'] ?: '') . ' ' . ($st['student_mobile'] ?? '') . ' ' . ($st['batch_name'] ?? ''));
                            ?>
                                <div class="student-picker-item"
                                     data-id="<?= $stId ?>"
                                     data-label="<?= e($st['name'] . ' — [' . $stReg . ']') ?>"
                                     data-batch-id="<?= (int)$st['joined_batch_id'] ?>"
                                     data-secondary-batch-id="<?= (int)($st['secondary_batch_id'] ?? 0) ?>"
                                     data-search="<?= e($stSearch) ?>"
                                     onclick="selectStudentFromPicker(<?= $stId ?>)">
                                    <div class="student-picker-left">
                                        <div class="student-picker-avatar"><?= e($stInit) ?></div>
                                        <div style="min-width:0;">
                                            <div class="student-picker-name"><?= e($st['name']) ?></div>
                                            <div class="student-picker-sub"><?= e($stReg) ?> &bull; <?= e($st['student_mobile']) ?></div>
                                        </div>
                                    </div>
                                    <div class="student-picker-right">
                                        <span class="student-picker-batch"><?= e($st['batch_name'] ?: '-') ?></span>
                                        <?php if ($stDue > 0): ?>
                                            <span class="badge badge-amber" style="font-size: 10.5px; padding: 1px 6px;">₹<?= number_format($stDue, 0) ?> Due</span>
                                        <?php else: ?>
                                            <span class="badge badge-green" style="font-size: 10.5px; padding: 1px 6px;">Paid</span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                            <div class="student-picker-empty" id="studentPickerEmpty" style="display: none;">No active students match your filter.</div>
                        </div>
                    </div>
                </div>

                <!-- Live Student Fee Summary Card (Populated by JS) -->
                <div id="studentFeeOverview" style="display: none;"></div>

                <div class="form-group">
                    <label for="stageSelect">Payment Stage *</label>
                    <select name="stage" id="stageSelect" required onchange="onStageChange()">
                        <option value="">-- Select Student First --</option>
                        <option value="joining_fee" id="opt_joining_fee" data-base-label="1st Payment on Joining">1st Payment on Joining</option>
                        <option value="second_payment" id="opt_second_payment" data-base-label="2nd Payment">2nd Payment</option>
                        <option value="form_fee" id="opt_form_fee" data-base-label="Form Fee">Form Fee</option>
                        <option value="extension_fee" id="opt_extension_fee" data-base-label="Extension Fee">Extension Fee</option>
                        <option value="other" id="opt_other" data-base-label="Other / Miscellaneous Fee">Other / Miscellaneous Fee</option>
                    </select>
                </div>

                <div class="form-group" style="margin-bottom: 0;">
                    <label for="amountInput">Amount to Collect (₹) *</label>
                    <div class="input-currency-group">
                        <span class="input-currency-prefix">₹</span>
                        <input type="number" step="1" min="1" max="500000" name="amount" id="amountInput" placeholder="0" required oninput="this.value=this.value.replace(/[^0-9]/g,''); validateAmountLimit(); updatePaymentSummary();">
                    </div>
                    <div class="quick-amount-row" id="quickAmountRow" style="display: none;">
                        <button type="button" class="quick-amt-chip" id="chipFullDue" onclick="applyQuickAmount('full')">Full Due</button>
                        <button type="button" class="quick-amt-chip" id="chipHalfDue" onclick="applyQuickAmount('half')">50% Due</button>
                        <button type="button" class="quick-amt-chip" onclick="applyQuickAmount(1000)">₹1,000</button>
                        <button type="button" class="quick-amt-chip" onclick="applyQuickAmount(2000)">₹2,000</button>
                        <button type="button" class="quick-amt-chip" onclick="applyQuickAmount(5000)">₹5,000</button>
                    </div>
                    <div id="amountLimitNote" style="font-size: 12px; margin-top: 6px; font-weight: 600;"></div>
                </div>

                <div id="overPaymentAlert" class="flash flash-error" style="display: none; margin-top: 12px; margin-bottom: 0;"></div>
            </div>

            <!-- Right Column: Payment Method, Reference & Owner WhatsApp OTP -->
            <div>
                <div class="pay-step-head">
                    <span class="pay-step-num">2</span>
                    <span>Payment Mode &amp; Owner OTP</span>
                </div>

                <div class="form-group">
                    <label>Payment Method *</label>
                    <div class="payment-methods-grid">
                        <label class="method-card-label">
                            <input type="radio" name="method" value="cash" checked onchange="onPaymentMethodChange()">
                            <span>Cash</span>
                        </label>
                        <label class="method-card-label">
                            <input type="radio" name="method" value="upi" onchange="onPaymentMethodChange()">
                            <span>UPI / GPay</span>
                        </label>
                    </div>
                </div>

                <div class="form-group">
                    <label for="refNoInput" id="refNoLabel">Reference / Note (Optional)</label>
                    <input type="text" name="reference_no" id="refNoInput" maxlength="80" placeholder="Optional cash receipt note">
                </div>

                <!-- Owner WhatsApp OTP Authorization Widget -->
                <?php
                $otpSendFn = 'sendPaymentWhatsAppOtp';
                include __DIR__ . '/../includes/partials/otp_auth_widget.php';
                ?>

                <div id="payLiveSummary" class="pay-live-summary"></div>

                <div style="margin-top: 12px;">
                    <button type="submit" class="btn btn-block" id="recordSubmitBtn">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                        <span>Authorize &amp; Record Payment</span>
                    </button>
                </div>
            </div>
        </div>
    </form>
</div>

<!-- Student Outstanding Dues Section -->
<div class="card" id="paymentsTabsSection" style="padding: 20px;">
    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 16px;">
        <div>
            <h3 style="margin: 0; font-size: 17px; font-weight: 700; color: #0f172a;">Student Outstanding Dues</h3>
            <div class="muted" style="font-size: 13px; margin-top: 2px;">
                Students with pending fees: <strong style="color: var(--danger);"><?= count($pendingDues) ?> students pending</strong>
            </div>
        </div>
        <div style="display: flex; align-items: center; gap: 10px;">
            <input type="text" id="duesSearchInput" placeholder="Search name or mobile..." onkeyup="filterDuesTable()" style="width: 220px; height: 34px; padding: 6px 10px; border: 1px solid var(--border-input); border-radius: var(--radius); font-size: 13px;">
            <a href="<?= url('public/payment_history.php') ?>" class="btn btn-sm btn-secondary">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                <span>View All History</span>
            </a>
        </div>
    </div>

    <div class="table-wrap">
        <table id="duesTable">
            <thead>
                <tr>
                    <th>Student</th>
                    <th>Fee Stage</th>
                    <th>Pending Amount</th>
                    <th>Due Date</th>
                    <th class="text-right">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($pendingDues)): ?>
                    <tr>
                        <td colspan="5" style="text-align: center; padding: 36px 20px; color: var(--success); font-weight: 600;">
                            All student fees are up to date. No pending dues.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($pendingDues as $due):
                        $inits = mb_substr($due['student_name'], 0, 1, 'UTF-8');
                    ?>
                        <tr class="due-row">
                            <td>
                                <div style="display: flex; align-items: center; gap: 10px;">
                                    <div class="student-avatar"><?= e(strtoupper($inits)) ?></div>
                                    <div>
                                        <div style="font-weight: 600; color: var(--text);" class="due-student-name">
                                            <?php if ((int)$due['student_id'] > 0): ?>
                                                <a href="<?= url('public/student_profile.php?id=' . (int)$due['student_id']) ?>" style="color: inherit; text-decoration: none;" onmouseover="this.style.color='var(--primary)'" onmouseout="this.style.color='inherit'"><?= e($due['student_name']) ?></a>
                                            <?php else: ?>
                                                <?= e($due['student_name']) ?>
                                            <?php endif; ?>
                                        </div>
                                        <div class="muted due-student-phone" style="font-size: 12px;">
                                            <?= e($due['registration_no']) ?> &bull; <?= e($due['student_mobile']) ?>
                                        </div>
                                    </div>
                                </div>
                            </td>
                            <td>
                                <span class="badge badge-purple"><?= e($due['fee_label']) ?></span>
                            </td>
                            <td style="font-weight: 700; color: var(--warning-hover); font-variant-numeric: tabular-nums;">
                                ₹<?= number_format($due['amount'], 2) ?>
                            </td>
                            <td>
                                <?php if ($due['is_urgent']): ?>
                                    <span class="badge badge-red">Overdue</span>
                                    <div style="font-size: 11.5px; color: var(--danger); margin-top: 2px;"><?= e($due['due_date']) ?></div>
                                <?php else: ?>
                                    <span style="font-variant-numeric: tabular-nums;"><?= e($due['due_date']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="text-right" style="white-space: nowrap;">
                                <div class="action-group" style="justify-content: flex-end;">
                                    <?php if ($due['stage'] === 'alumni_practice'): ?>
                                        <a href="<?= url('public/alumni_practice.php?status=joined&q=' . urlencode((string)$due['student_mobile'])) ?>" class="btn btn-sm btn-success">
                                            Pay Now
                                        </a>
                                    <?php else: ?>
                                        <button type="button" class="btn btn-sm btn-success" onclick="quickPayFromDues(<?= $due['student_id'] ?>, '<?= e($due['stage']) ?>', <?= (float)$due['amount'] ?>)">
                                            Pay Now
                                        </button>
                                    <?php endif; ?>

                                    <?php
                                    $waMsg = "નમસ્તે {$due['student_name']},\nદેવાંગી સીવણ ક્લાસીસ તરફથી જાણ કરવાની કે તમારી " . $due['fee_label'] . " પેટે ₹" . number_format($due['amount']) . " ભરવાના બાકી છે.\nમહેરબાની કરીને વહેલી તકે ક્લાસ પર આવીને જમા કરાવી આપશો.\nઆભાર!\nદેવાંગી સીવણ ક્લાસીસ";
                                    $waUrl = "https://api.whatsapp.com/send?phone=91" . preg_replace('/\D/', '', $due['student_mobile']) . "&text=" . urlencode($waMsg);
                                    ?>
                                    <a href="<?= e($waUrl) ?>" target="_blank" class="btn btn-sm btn-secondary" title="Send WhatsApp Reminder">
                                        Reminder
                                    </a>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- ==================== DELETE PAYMENT MODAL ==================== -->
<div class="custom-modal-overlay" id="deletePaymentModal">
    <div class="custom-modal" style="max-width: 460px;">
        <div class="custom-modal-header" style="background: var(--danger-bg); border-bottom-color: var(--danger-border);">
            <h3 style="color: #991B1B;">Delete Payment Receipt</h3>
            <button type="button" class="custom-modal-close" onclick="closeDeletePaymentModal()" aria-label="Close">&times;</button>
        </div>

        <form method="post" action="?tab=history#paymentsTabsSection">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="delete_payment">
            <input type="hidden" name="delete_payment_id" id="delPaymentId">

            <div class="custom-modal-body">
                <div class="flash flash-danger" style="flex-direction: column; align-items: flex-start; gap: 4px; margin-bottom: 16px;">
                    <div>You are about to permanently cancel this payment receipt:</div>
                    <div style="font-size: 13px;">
                        &bull; Receipt No: <strong id="delReceiptNo"></strong><br>
                        &bull; Student: <strong id="delStudentName"></strong><br>
                        &bull; Amount: <strong id="delAmount"></strong> (<span id="delStage"></span>)
                    </div>
                </div>

                <?php
                $delAuthSendFn = "sendDeletePaymentOtp('payment')";
                $delAuthInputId = 'delSecretPin';
                $delAuthSendBtnId = 'delSendOtpBtn';
                $delAuthStatusId = 'delOtpStatus';
                include __DIR__ . '/../includes/partials/delete_auth_field.php';
                ?>

                <div class="form-group" style="margin-bottom: 0;">
                    <label for="delReason">Reason for Deletion</label>
                    <input type="text" id="delReason" name="delete_reason" placeholder="e.g. Duplicate entry">
                </div>
            </div>

            <div class="custom-modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeDeletePaymentModal()">Cancel</button>
                <button type="submit" class="btn btn-danger">Confirm &amp; Delete Payment</button>
            </div>
        </form>
    </div>
</div>

<!-- ==================== STUDENT LEDGER MODAL ==================== -->
<div class="custom-modal-overlay" id="studentLedgerModal">
    <div class="custom-modal" style="max-width: 600px;">
        <div class="custom-modal-header">
            <h3>Student Fee Statement</h3>
            <button type="button" class="custom-modal-close" onclick="closeStudentLedger()" aria-label="Close">&times;</button>
        </div>
        <div class="custom-modal-body" id="ledgerModalContent"></div>
        <div class="custom-modal-footer">
            <button type="button" class="btn btn-secondary" onclick="closeStudentLedger()">Close</button>
        </div>
    </div>
</div>

<!-- CLIENT JAVASCRIPT LOGIC -->
<script>
var studentsLedger = <?= $studentsLedgerJson ?>;
var currentMaxAllowed = null;

function onStudentChange(studentId) {
    var overviewBox = document.getElementById('studentFeeOverview');
    var stageSelect = document.getElementById('stageSelect');
    var amountInput = document.getElementById('amountInput');
    var limitNote = document.getElementById('amountLimitNote');
    var alertBox = document.getElementById('overPaymentAlert');

    alertBox.style.display = 'none';

    if (!studentId || !studentsLedger[studentId]) {
        overviewBox.style.display = 'none';
        resetStageOptions();
        amountInput.value = '';
        limitNote.innerText = '';
        currentMaxAllowed = null;
        return;
    }

    var data = studentsLedger[studentId];
    var stages = data.stages;

    var formStatusHtml = stages.form_fee.is_paid
        ? '<span class="badge badge-green">Form Fee: Paid</span>'
        : '<span class="badge badge-amber">Form Fee: ₹' + stages.form_fee.due_amount + ' Due</span>';

    var joiningStatusHtml = stages.joining_fee.is_paid
        ? '<span class="badge badge-green">1st Joining: Paid</span>'
        : '<span class="badge badge-amber">1st Joining: ₹' + stages.joining_fee.due_amount + ' Due</span>';

    var secondStatusHtml = stages.second_payment.is_paid
        ? '<span class="badge badge-green">2nd Payment: Paid</span>'
        : '<span class="badge badge-amber">2nd Payment: ₹' + stages.second_payment.due_amount + ' Due</span>';

    var extStatusHtml = '';
    if (stages.extension_fee.due_amount > 0) {
        extStatusHtml = '<span class="badge badge-amber">Extension: ₹' + stages.extension_fee.due_amount + ' Due</span>';
    } else if (stages.extension_fee.paid_amount > 0) {
        extStatusHtml = '<span class="badge badge-green">Extension: Paid (₹' + stages.extension_fee.paid_amount.toLocaleString('en-IN') + ')</span>';
    }

    var totalDueHtml = data.total_due > 0
        ? '<span class="badge badge-red">₹' + data.total_due.toLocaleString('en-IN') + ' Due</span>'
        : '<span class="badge badge-green">All Fees Paid</span>';

    var extReq = stages.extension_fee ? (stages.extension_fee.paid_amount + stages.extension_fee.due_amount) : 0;
    var totalFeeAmount = data.total_fee_overall || (data.total_course_fee + extReq);
    var subFeeBreakdown = '';
    if (extReq > 0) {
        subFeeBreakdown = '<div class="sfc-metric-sub">Course ₹' + data.total_course_fee.toLocaleString('en-IN') + ' + Ext ₹' + extReq.toLocaleString('en-IN') + '</div>';
    }

    var pct = totalFeeAmount > 0 ? Math.min(100, Math.round((data.total_paid / totalFeeAmount) * 100)) : 100;
    var clearBtn = document.getElementById('clearStudentBtn');
    if (clearBtn) clearBtn.style.display = 'flex';

    function makeStageTile(stageKey, label, stObj) {
        if (!stObj) return '';
        if (stObj.is_paid) {
            return '<div class="sfc-stage-tile">' +
                '<span class="sfc-stage-name">' + label + '</span>' +
                '<span class="sfc-stage-status paid">✓ Paid</span>' +
            '</div>';
        }
        return '<button type="button" class="sfc-stage-tile is-due" onclick="selectStageFromPill(\'' + stageKey + '\')" title="Click to collect ' + label + '">' +
            '<span class="sfc-stage-name">' + label + '</span>' +
            '<span class="sfc-stage-status due">₹' + stObj.due_amount.toLocaleString('en-IN') + ' Due</span>' +
        '</button>';
    }

    var formPill = makeStageTile('form_fee', 'Form Fee', stages.form_fee);
    var joinPill = makeStageTile('joining_fee', '1st Joining', stages.joining_fee);
    var secondPill = makeStageTile('second_payment', '2nd Payment', stages.second_payment);
    var extPill = '';
    if (stages.extension_fee.due_amount > 0) {
        extPill = makeStageTile('extension_fee', 'Extension', stages.extension_fee);
    } else if (stages.extension_fee.paid_amount > 0) {
        extPill = '<div class="sfc-stage-tile">' +
            '<span class="sfc-stage-name">Extension</span>' +
            '<span class="sfc-stage-status paid">✓ Paid (₹' + stages.extension_fee.paid_amount.toLocaleString('en-IN') + ')</span>' +
        '</div>';
    }

    overviewBox.innerHTML =
        '<div class="student-fee-card">' +
            '<div class="sfc-head">' +
                '<div><span class="sfc-title">' + escapeHtml(data.name) + '</span><span class="sfc-reg">' + escapeHtml(data.reg_no) + '</span></div>' +
                totalDueHtml +
            '</div>' +
            '<div class="sfc-metrics">' +
                '<div class="sfc-metric-box">' +
                    '<div class="sfc-metric-lbl">Total Fee</div>' +
                    '<div class="sfc-metric-val">₹' + totalFeeAmount.toLocaleString('en-IN') + '</div>' +
                    subFeeBreakdown +
                '</div>' +
                '<div class="sfc-metric-box">' +
                    '<div class="sfc-metric-lbl">Paid (' + pct + '%)</div>' +
                    '<div class="sfc-metric-val" style="color: #166534;">₹' + data.total_paid.toLocaleString('en-IN') + '</div>' +
                '</div>' +
                '<div class="sfc-metric-box">' +
                    '<div class="sfc-metric-lbl">Pending Due</div>' +
                    '<div class="sfc-metric-val" style="color: ' + (data.total_due > 0 ? '#DC2626' : '#64748B') + ';">₹' + data.total_due.toLocaleString('en-IN') + '</div>' +
                '</div>' +
            '</div>' +
            '<div class="fee-progress-track"><div class="fee-progress-fill" style="width:' + pct + '%;"></div></div>' +
            '<div class="sfc-stages-grid">' +
                formPill +
                joinPill +
                secondPill +
                extPill +
            '</div>' +
        '</div>';
    overviewBox.style.display = 'block';

    updateStageOption('opt_form_fee', stages.form_fee);
    updateStageOption('opt_joining_fee', stages.joining_fee);
    updateStageOption('opt_second_payment', stages.second_payment);
    updateStageOption('opt_extension_fee', stages.extension_fee);

    var preferredStage = '';
    if (stages.joining_fee.is_allowed) preferredStage = 'joining_fee';
    else if (stages.second_payment.is_allowed) preferredStage = 'second_payment';
    else if (stages.form_fee.is_allowed) preferredStage = 'form_fee';
    else if (stages.extension_fee.is_allowed) preferredStage = 'extension_fee';
    else preferredStage = 'other';

    stageSelect.value = preferredStage;
    onStageChange();
}

function selectStageFromPill(stageKey) {
    var stageSelect = document.getElementById('stageSelect');
    stageSelect.value = stageKey;
    onStageChange();
}

function clearSelectedStudent() {
    document.getElementById('studentQuickSearch').value = '';
    document.getElementById('studentSelect').value = '';
    document.getElementById('clearStudentBtn').style.display = 'none';
    document.getElementById('quickAmountRow').style.display = 'none';
    document.querySelectorAll('#studentPickerDropdown .student-picker-item').forEach(function(item) {
        item.classList.remove('selected');
    });
    filterStudentOptions('');
    onStudentChange('');
    updatePaymentSummary();
}

function updateStageOption(elementId, stageData) {
    var opt = document.getElementById(elementId);
    if (!opt) return;

    var base = opt.getAttribute('data-base-label') || opt.innerText.replace(/\s*\(₹[0-9,.]+\)/g, '').replace(' [ALREADY PAID]', '').trim();
    opt.setAttribute('data-base-label', base);

    var amtText = '';
    if (stageData && stageData.due_amount !== undefined && stageData.due_amount > 0) {
        amtText = ' (₹' + Number(stageData.due_amount).toLocaleString('en-IN') + ')';
    } else if (stageData && stageData.required_amount !== undefined && stageData.required_amount > 0) {
        amtText = ' (₹' + Number(stageData.required_amount).toLocaleString('en-IN') + ')';
    }

    if (stageData.is_paid || !stageData.is_allowed) {
        opt.disabled = true;
        opt.innerText = base + amtText + ' [ALREADY PAID]';
    } else {
        opt.disabled = false;
        opt.innerText = base + amtText;
    }
}

function resetStageOptions() {
    var opts = ['opt_form_fee', 'opt_joining_fee', 'opt_second_payment', 'opt_extension_fee'];
    opts.forEach(function(id) {
        var opt = document.getElementById(id);
        if (opt) {
            opt.disabled = false;
            opt.innerText = opt.innerText.replace(' [ALREADY PAID]', '');
        }
    });
}

function onStageChange() {
    var studentId = document.getElementById('studentSelect').value;
    var stage = document.getElementById('stageSelect').value;
    var amountInput = document.getElementById('amountInput');
    var limitNote = document.getElementById('amountLimitNote');
    var alertBox = document.getElementById('overPaymentAlert');
    alertBox.style.display = 'none';

    if (!studentId || !studentsLedger[studentId] || !stage) {
        amountInput.value = '';
        limitNote.innerText = '';
        currentMaxAllowed = null;
        return;
    }

    var stageInfo = studentsLedger[studentId].stages[stage];
    if (!stageInfo) {
        currentMaxAllowed = null;
        limitNote.innerText = '';
        return;
    }

    if (!stageInfo.is_allowed && stage !== 'other') {
        alert(stageInfo.blocked_reason || 'This fee stage is already paid and cannot be collected again.');
        amountInput.value = '';
        currentMaxAllowed = 0;
        return;
    }

    var due = parseFloat(stageInfo.due_amount);
    if (stage !== 'other' && due > 0) {
        amountInput.value = due;
        amountInput.max = due;
        currentMaxAllowed = due;
        limitNote.innerText = 'Maximum Due Allowed: ₹' + due.toLocaleString('en-IN');
        limitNote.style.color = 'var(--success)';
    } else if (stage === 'other') {
        amountInput.removeAttribute('max');
        currentMaxAllowed = null;
        limitNote.innerText = 'Enter custom amount for miscellaneous fee.';
        limitNote.style.color = 'var(--muted)';
    } else {
        amountInput.value = '';
        currentMaxAllowed = 0;
    }

    var quickRow = document.getElementById('quickAmountRow');
    var chipFull = document.getElementById('chipFullDue');
    var chipHalf = document.getElementById('chipHalfDue');
    if (quickRow) {
        quickRow.style.display = 'flex';
        if (chipFull) chipFull.style.display = (currentMaxAllowed && currentMaxAllowed > 0) ? 'inline-block' : 'none';
        if (chipHalf) chipHalf.style.display = (currentMaxAllowed && currentMaxAllowed >= 2) ? 'inline-block' : 'none';
    }
    validateAmountLimit();
    updatePaymentSummary();
}

function applyQuickAmount(val) {
    var inp = document.getElementById('amountInput');
    var amt = 0;
    if (val === 'full') {
        amt = Math.round(currentMaxAllowed || 0);
    } else if (val === 'half') {
        amt = currentMaxAllowed ? Math.round(currentMaxAllowed / 2) : 0;
    } else {
        amt = Math.round(parseFloat(val) || 0);
        if (currentMaxAllowed !== null && currentMaxAllowed > 0 && amt > currentMaxAllowed) {
            amt = Math.round(currentMaxAllowed);
        }
    }
    if (amt > 0) {
        inp.value = amt;
        validateAmountLimit();
        updatePaymentSummary();
    }
}

function onPaymentMethodChange() {
    var methodEl = document.querySelector('input[name="method"]:checked');
    var method = methodEl ? methodEl.value : 'cash';
    var refLabel = document.getElementById('refNoLabel');
    var refInput = document.getElementById('refNoInput');
    if (method === 'upi') {
        refLabel.textContent = 'UPI / GPay Transaction / UTR No.';
        refInput.placeholder = 'e.g. 432198765432 (12-digit UTR)';
    } else {
        refLabel.textContent = 'Reference / Note (Optional)';
        refInput.placeholder = 'Optional cash receipt note';
    }
    updatePaymentSummary();
}

function updatePaymentSummary() {
    var box = document.getElementById('payLiveSummary');
    if (!box) return;
    var stId = document.getElementById('studentSelect').value;
    var stageSelect = document.getElementById('stageSelect');
    var amount = parseFloat(document.getElementById('amountInput').value);
    var methodEl = document.querySelector('input[name="method"]:checked');
    var method = methodEl ? methodEl.value.toUpperCase().replace('_', ' ') : 'CASH';

    if (!stId || !studentsLedger[stId] || isNaN(amount) || amount <= 0) {
        box.style.display = 'none';
        return;
    }
    var stName = studentsLedger[stId].name;
    var stageText = stageSelect.options[stageSelect.selectedIndex] ? stageSelect.options[stageSelect.selectedIndex].getAttribute('data-base-label') || stageSelect.options[stageSelect.selectedIndex].text : '';
    box.innerHTML = '<span><strong>Summary:</strong> ' + escapeHtml(stName) + ' &bull; ' + escapeHtml(stageText) + ' &bull; ' + escapeHtml(method) + '</span>' +
                    '<strong style="color:var(--primary-hover);font-size:13.5px;">₹' + amount.toLocaleString('en-IN', {minimumFractionDigits: 2}) + '</strong>';
    box.style.display = 'flex';
}

function validateAmountLimit() {
    var amountInput = document.getElementById('amountInput');
    var alertBox = document.getElementById('overPaymentAlert');
    var submitBtn = document.getElementById('recordSubmitBtn');
    var val = parseFloat(amountInput.value);

    if (currentMaxAllowed !== null && currentMaxAllowed > 0 && val > currentMaxAllowed) {
        alertBox.innerHTML = 'Amount exceeds maximum due balance of <strong>₹' + currentMaxAllowed.toLocaleString('en-IN') + '</strong> for this stage.';
        alertBox.style.display = 'flex';
        amountInput.style.borderColor = 'var(--danger)';
        submitBtn.disabled = true;
    } else {
        alertBox.style.display = 'none';
        amountInput.style.borderColor = 'var(--border-input)';
        submitBtn.disabled = false;
    }
}

function validatePaymentSubmission() {
    var studentId = document.getElementById('studentSelect').value;
    var stage = document.getElementById('stageSelect').value;
    var amount = parseFloat(document.getElementById('amountInput').value);
    var pin = document.getElementById('secretPinInput').value.trim();

    if (!studentId) {
        alert('Please select a student.');
        return false;
    }
    if (!stage) {
        alert('Please select a payment stage.');
        return false;
    }
    if (isNaN(amount) || amount <= 0) {
        alert('Please enter a valid amount greater than zero.');
        return false;
    }
    if (currentMaxAllowed !== null && amount > currentMaxAllowed) {
        alert('Amount cannot exceed maximum due balance (₹' + currentMaxAllowed + ').');
        return false;
    }
    syncAuthSecret();
    var pin = document.getElementById('secretPinInput').value.trim();
    if (window.currentAuthMode === 'password') {
        if (!pin) {
            alert('Please enter your login password.');
            focusAuthInput();
            return false;
        }
    } else if (!pin || pin.length < 6) {
        alert('Please enter the 6-digit Owner WhatsApp OTP.');
        focusAuthInput();
        return false;
    }

    var btn = document.getElementById('recordSubmitBtn');
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<span>Authorizing &amp; Recording...</span>';
    }
    return true;
}

function switchViewTab(tab) {
    if (tab === 'history') {
        window.location.href = '<?= url("public/payment_history.php") ?>';
        return;
    }
    var duesPane = document.getElementById('duesTabPane');
    if (duesPane) duesPane.style.display = 'block';
}

function dismissSuccessNotice() {
    var el = document.getElementById('paymentSuccessNotice');
    if (el) {
        el.style.opacity = '0';
        el.style.transition = 'opacity 0.2s ease';
        setTimeout(function() { el.remove(); }, 200);
    }
    history.replaceState(null, null, 'payments.php?tab=history');
}

function quickPayFromDues(studentId, stage, amount) {
    selectStudentFromPicker(studentId);
    document.getElementById('stageSelect').value = stage;
    onStageChange();
    document.getElementById('amountInput').value = amount;

    var panel = document.getElementById('recordPaymentPanel');
    if (panel) {
        panel.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
    setTimeout(function() {
        focusAuthInput();
    }, 450);
}

function sendPaymentWhatsAppOtp() {
    var stId = document.getElementById('studentSelect').value;
    var stageSelect = document.getElementById('stageSelect');
    var amount = parseFloat(document.getElementById('amountInput').value);
    var refNo = document.getElementById('refNoInput').value.trim();
    var methodEl = document.querySelector('input[name="method"]:checked');
    var method = methodEl ? methodEl.value : 'cash';

    if (!stId || !studentsLedger[stId]) {
        alert('Please select a student first.');
        var searchBox = document.getElementById('studentQuickSearch');
        if (searchBox) {
            searchBox.focus();
            openStudentPicker();
        }
        return;
    }
    if (!stageSelect.value) {
        alert('Please select a payment stage first.');
        stageSelect.focus();
        return;
    }
    if (isNaN(amount) || amount <= 0) {
        alert('Please enter a valid amount (> 0) first.');
        document.getElementById('amountInput').focus();
        return;
    }

    var studentData = studentsLedger[stId];
    var studentName = studentData.name + ' (' + studentData.reg_no + ')';
    var stageLabel = stageSelect.options[stageSelect.selectedIndex].text;

    var btn = document.getElementById('sendWaOtpBtn');
    var lbl = document.getElementById('sendWaOtpLabel');
    var statusBox = document.getElementById('waOtpStatusBox');
    var statusText = document.getElementById('waOtpStatusText');
    var expPill = document.getElementById('waOtpExpiryPill');
    btn.disabled = true;
    lbl.textContent = 'Sending...';
    statusBox.style.display = 'flex';
    statusBox.style.background = 'var(--primary-light)';
    statusBox.style.color = 'var(--primary-hover)';
    statusText.textContent = 'Sending WhatsApp OTP to authorized numbers...';
    if (expPill) expPill.style.display = 'none';

    fetch('<?= url('api/send_payment_otp.php') ?>', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            csrf_token: '<?= e(csrf_token()) ?>',
            context: 'payment',
            student_name: studentName,
            student_mobile: studentData ? (studentData.phone || '') : '',
            batch_name: studentData ? (studentData.batch_name || '') : '',
            amount: amount,
            stage_label: stageLabel,
            method: method,
            reference_no: refNo,
            remaining_amount: (studentData && typeof studentData.total_due !== 'undefined') ? studentData.total_due : null
        })
    })
    .then(function(r) { return r.json(); })
    .then(function(data) {
        if (data.success) {
            statusBox.style.background = 'var(--success-bg)';
            statusBox.style.color = '#166534';
            statusText.textContent = data.message;
            clearOtpBoxes();
            startOtpTimers(60, 300);
        } else {
            statusBox.style.background = 'var(--danger-bg)';
            statusBox.style.color = '#991B1B';
            statusText.textContent = data.error || 'Failed to send OTP.';
            btn.disabled = false;
            lbl.textContent = 'Send WhatsApp OTP';
        }
    })
    .catch(function() {
        statusBox.style.background = 'var(--danger-bg)';
        statusBox.style.color = '#991B1B';
        statusText.textContent = 'Network error: Unable to connect to server.';
        btn.disabled = false;
        lbl.textContent = 'Send WhatsApp OTP';
    });
}

function filterDuesTable() {
    var term = document.getElementById('duesSearchInput').value.toLowerCase();
    var rows = document.querySelectorAll('.due-row');
    rows.forEach(function(r) {
        var name = r.querySelector('.due-student-name').innerText.toLowerCase();
        var phone = r.querySelector('.due-student-phone').innerText.toLowerCase();
        r.style.display = (name.includes(term) || phone.includes(term)) ? '' : 'none';
    });
}

var currentPaymentBatchFilter = '';

function openStudentPicker() {
    var dd = document.getElementById('studentPickerDropdown');
    if (dd) dd.classList.add('open');
}

function closeStudentPicker() {
    var dd = document.getElementById('studentPickerDropdown');
    if (dd) dd.classList.remove('open');
}

function toggleStudentPicker() {
    var dd = document.getElementById('studentPickerDropdown');
    if (!dd) return;
    if (dd.classList.contains('open')) {
        dd.classList.remove('open');
    } else {
        dd.classList.add('open');
        var inp = document.getElementById('studentQuickSearch');
        if (inp) inp.focus();
    }
}

function onStudentSearchInput(val) {
    openStudentPicker();
    var clearBtn = document.getElementById('clearStudentBtn');
    if (clearBtn) clearBtn.style.display = (val && val.trim() !== '') ? 'flex' : (document.getElementById('studentSelect').value ? 'flex' : 'none');
    filterStudentOptions(val);
}

function selectStudentFromPicker(studentId) {
    var idStr = String(studentId || '');
    document.getElementById('studentSelect').value = idStr;
    var items = document.querySelectorAll('#studentPickerDropdown .student-picker-item');
    var matchedLabel = '';
    items.forEach(function(item) {
        if (item.getAttribute('data-id') === idStr) {
            item.classList.add('selected');
            matchedLabel = item.getAttribute('data-label') || '';
        } else {
            item.classList.remove('selected');
        }
    });
    if (!matchedLabel && studentsLedger[studentId]) {
        matchedLabel = studentsLedger[studentId].name + ' — [' + studentsLedger[studentId].reg_no + ']';
    }
    var inp = document.getElementById('studentQuickSearch');
    if (inp && matchedLabel) inp.value = matchedLabel;
    var clearBtn = document.getElementById('clearStudentBtn');
    if (clearBtn) clearBtn.style.display = idStr ? 'flex' : 'none';
    closeStudentPicker();
    onStudentChange(idStr);
}

function setPaymentBatchFilter(batchId, btn) {
    currentPaymentBatchFilter = batchId ? String(batchId) : '';
    document.querySelectorAll('#paymentBatchTabs .batch-tab-item').forEach(function(el) {
        el.classList.remove('active');
    });
    if (btn) btn.classList.add('active');
    var searchEl = document.getElementById('studentQuickSearch');
    var selectedId = document.getElementById('studentSelect').value;
    filterStudentOptions(selectedId ? '' : (searchEl ? searchEl.value : ''));
    openStudentPicker();
}

function filterStudentOptions(term) {
    var q = (term || '').trim().toLowerCase();
    var items = document.querySelectorAll('#studentPickerDropdown .student-picker-item');
    var count = 0;
    items.forEach(function(item) {
        var hay = item.getAttribute('data-search') || '';
        var bId = item.getAttribute('data-batch-id') || '';
        var secBId = item.getAttribute('data-secondary-batch-id') || '';
        var batchOk = (currentPaymentBatchFilter === '' || bId === currentPaymentBatchFilter || secBId === currentPaymentBatchFilter);
        var searchOk = (q === '' || hay.indexOf(q) !== -1);
        var show = batchOk && searchOk;
        item.style.display = show ? 'flex' : 'none';
        if (show) count++;
    });
    var emptyEl = document.getElementById('studentPickerEmpty');
    if (emptyEl) emptyEl.style.display = (count === 0) ? 'block' : 'none';
    var cntEl = document.getElementById('studentMatchCount');
    if (cntEl) cntEl.textContent = count + ' student' + (count === 1 ? '' : 's');
}

document.addEventListener('click', function(e) {
    var wrap = document.getElementById('studentPickerWrap');
    var tabs = document.getElementById('paymentBatchTabs');
    if (wrap && !wrap.contains(e.target) && (!tabs || !tabs.contains(e.target))) {
        closeStudentPicker();
    }
});

function openDeletePaymentModal(data) {
    document.getElementById('delPaymentId').value = data.id;
    document.getElementById('delReceiptNo').innerText = data.receipt_no;
    document.getElementById('delStudentName').innerText = data.student_name;
    document.getElementById('delAmount').innerText = '₹' + parseFloat(data.amount).toLocaleString('en-IN', { minimumFractionDigits: 2 });
    document.getElementById('delStage').innerText = data.stage;
    document.getElementById('deletePaymentModal').classList.add('active');
}

function closeDeletePaymentModal() {
    document.getElementById('deletePaymentModal').classList.remove('active');
}

function openPinModal() {
    document.getElementById('pinModal').classList.add('active');
}
function closePinModal() {
    document.getElementById('pinModal').classList.remove('active');
}

function openStudentLedger(studentId) {
    if (!studentsLedger[studentId]) return;
    var data = studentsLedger[studentId];
    var stages = data.stages;
    var extReq = stages.extension_fee ? (stages.extension_fee.paid_amount + stages.extension_fee.due_amount) : 0;
    var totalFeeAmount = data.total_fee_overall || (data.total_course_fee + extReq);

    var subFeeText = '';
    if (extReq > 0) {
        subFeeText = '<div class="muted" style="font-size: 10.5px; margin-top: 2px;">(Course: ₹' + data.total_course_fee.toLocaleString('en-IN') + ' + Ext: ₹' + extReq.toLocaleString('en-IN') + ')</div>';
    }

    var content =
        '<div style="border-bottom: 1px solid var(--border); padding-bottom: 12px; margin-bottom: 14px;">' +
            '<h2 style="margin: 0; font-size: 16px; color: var(--text);">' + escapeHtml(data.name) + '</h2>' +
            '<div class="muted" style="font-size: 12.5px; margin-top: 2px;">Reg/Form: ' + escapeHtml(data.reg_no) + ' &bull; ' + escapeHtml(data.phone) + '</div>' +
        '</div>' +
        '<div class="ledger-summary-grid">' +
            '<div class="ledger-stat-box">' +
                '<div class="muted" style="font-size: 11px; font-weight: 700; text-transform: uppercase;">Total Fee</div>' +
                '<div style="font-size: 17px; font-weight: 700; color: var(--text); margin-top: 2px;">₹' + totalFeeAmount.toLocaleString('en-IN') + '</div>' +
                subFeeText +
            '</div>' +
            '<div class="ledger-stat-box" style="background: var(--success-bg); border-color: var(--success-border);">' +
                '<div style="font-size: 11px; color: #166534; font-weight: 700; text-transform: uppercase;">Total Paid</div>' +
                '<div style="font-size: 17px; font-weight: 700; color: var(--success); margin-top: 2px;">₹' + data.total_paid.toLocaleString('en-IN') + '</div>' +
            '</div>' +
            '<div class="ledger-stat-box" style="background: var(--danger-bg); border-color: var(--danger-border);">' +
                '<div style="font-size: 11px; color: #991B1B; font-weight: 700; text-transform: uppercase;">Total Due</div>' +
                '<div style="font-size: 17px; font-weight: 700; color: var(--danger); margin-top: 2px;">₹' + data.total_due.toLocaleString('en-IN') + '</div>' +
            '</div>' +
        '</div>' +
        '<div class="table-wrap">' +
        '<table>' +
            '<thead>' +
                '<tr><th>Fee Stage</th><th>Total</th><th>Paid</th><th>Due</th><th>Status</th></tr>' +
            '</thead>' +
            '<tbody>' +
                '<tr>' +
                    '<td><strong>Form Fee</strong></td>' +
                    '<td>₹' + stages.form_fee.required_amount + '</td>' +
                    '<td>₹' + stages.form_fee.paid_amount + '</td>' +
                    '<td>₹' + stages.form_fee.due_amount + '</td>' +
                    '<td>' + (stages.form_fee.is_paid ? '<span class="badge badge-green">Paid</span>' : '<span class="badge badge-red">Due</span>') + '</td>' +
                '</tr>' +
                '<tr>' +
                    '<td><strong>1st Joining Fee</strong></td>' +
                    '<td>₹' + stages.joining_fee.required_amount + '</td>' +
                    '<td>₹' + stages.joining_fee.paid_amount + '</td>' +
                    '<td>₹' + stages.joining_fee.due_amount + '</td>' +
                    '<td>' + (stages.joining_fee.is_paid ? '<span class="badge badge-green">Paid</span>' : '<span class="badge badge-red">Due</span>') + '</td>' +
                '</tr>' +
                '<tr>' +
                    '<td><strong>2nd Payment</strong></td>' +
                    '<td>₹' + stages.second_payment.required_amount + '</td>' +
                    '<td>₹' + stages.second_payment.paid_amount + '</td>' +
                    '<td>₹' + stages.second_payment.due_amount + '</td>' +
                    '<td>' + (stages.second_payment.is_paid ? '<span class="badge badge-green">Paid</span>' : '<span class="badge badge-red">Due</span>') + '</td>' +
                '</tr>' +
                (stages.extension_fee && (stages.extension_fee.paid_amount > 0 || stages.extension_fee.due_amount > 0) ?
                '<tr>' +
                    '<td><strong>Extension Fee</strong></td>' +
                    '<td>₹' + (stages.extension_fee.required_amount || (stages.extension_fee.paid_amount + stages.extension_fee.due_amount)) + '</td>' +
                    '<td>₹' + stages.extension_fee.paid_amount + '</td>' +
                    '<td>₹' + stages.extension_fee.due_amount + '</td>' +
                    '<td>' + (stages.extension_fee.due_amount <= 0 ? '<span class="badge badge-green">Paid</span>' : (stages.extension_fee.paid_amount > 0 ? '<span class="badge badge-amber">Partial</span>' : '<span class="badge badge-red">Due</span>')) + '</td>' +
                '</tr>' : '') +
                (stages.other && stages.other.paid_amount > 0 ?
                '<tr>' +
                    '<td><strong>Other Fee</strong></td>' +
                    '<td>₹' + stages.other.paid_amount + '</td>' +
                    '<td>₹' + stages.other.paid_amount + '</td>' +
                    '<td>₹0</td>' +
                    '<td><span class="badge badge-green">Paid</span></td>' +
                '</tr>' : '') +
            '</tbody>' +
        '</table>' +
        '</div>';

    document.getElementById('ledgerModalContent').innerHTML = content;
    document.getElementById('studentLedgerModal').classList.add('active');
}

function closeStudentLedger() {
    document.getElementById('studentLedgerModal').classList.remove('active');
}

function escapeHtml(text) {
    if (!text) return '';
    return String(text).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

function sendDeletePaymentOtp(ctx) {
    var btn = document.getElementById('delSendOtpBtn');
    var status = document.getElementById('delOtpStatus');
    var stName = document.getElementById('delStudentName').innerText || 'Student';
    var amtStr = (document.getElementById('delAmount').innerText || '0').replace(/[^\d.]/g, '');
    var amt = parseFloat(amtStr) || 1;
    var rcpt = document.getElementById('delReceiptNo').innerText || '';

    btn.disabled = true;
    btn.innerText = 'Sending...';
    status.style.display = 'block';
    status.style.background = 'var(--primary-light)';
    status.style.color = 'var(--primary-hover)';
    status.innerText = 'Sending delete authorization OTP to Owner WhatsApp...';

    fetch('<?= url('api/send_payment_otp.php') ?>', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            csrf_token: '<?= e(csrf_token()) ?>',
            context: ctx || 'delete_payment',
            student_name: stName + (rcpt ? ' (Delete ' + rcpt + ')' : ''),
            amount: amt,
            stage_label: 'Cancel / Delete Receipt',
            method: 'CANCEL'
        })
    })
    .then(function(r) { return r.json(); })
    .then(function(data) {
        if (data.success) {
            status.style.background = 'var(--success-bg)';
            status.style.color = '#166534';
            status.innerText = data.message;
            document.getElementById('delSecretPin').focus();
            var sec = 60;
            var t = setInterval(function() {
                sec--;
                if (sec <= 0) { clearInterval(t); btn.disabled = false; btn.innerText = 'Resend OTP'; }
                else { btn.innerText = 'Resend (' + sec + 's)'; }
            }, 1000);
        } else {
            status.style.background = 'var(--danger-bg)';
            status.style.color = '#991B1B';
            status.innerText = data.error || 'Failed to send OTP.';
            btn.disabled = false;
            btn.innerText = 'Send OTP';
        }
    })
    .catch(function() {
        status.style.background = 'var(--danger-bg)';
        status.style.color = '#991B1B';
        status.innerText = 'Network error.';
        btn.disabled = false;
        btn.innerText = 'Send OTP';
    });
}

window.onclick = function(event) {
    var ledM = document.getElementById('studentLedgerModal');
    var delM = document.getElementById('deletePaymentModal');
    if (event.target === ledM) closeStudentLedger();
    if (event.target === delM) closeDeletePaymentModal();
};

<?php if (!empty($successPayment)): ?>
document.addEventListener('DOMContentLoaded', function() {
    var notice = document.getElementById('paymentSuccessNotice');
    if (notice) {
        notice.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
});
<?php endif; ?>

<?php if (!empty($_GET['student_id'])): ?>
document.addEventListener('DOMContentLoaded', function() {
    var preStudentId = <?= (int)$_GET['student_id'] ?>;
    var preStage = '<?= e($_GET['stage'] ?? '') ?>';
    var stSelect = document.getElementById('studentSelect');
    if (stSelect) {
        selectStudentFromPicker(preStudentId);
        if (preStage) {
            var stg = document.getElementById('stageSelect');
            if (stg) {
                var opt = stg.querySelector('option[value="' + preStage + '"]');
                if (opt && !opt.disabled) {
                    stg.value = preStage;
                    onStageChange();
                }
            }
        }
        var formPanel = document.getElementById('recordPaymentPanel');
        if (formPanel) formPanel.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
});
<?php endif; ?>
</script>

<?php require_once __DIR__ . '/../includes/layout_footer.php'; ?>
