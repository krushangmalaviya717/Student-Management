<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/PaymentService.php';
require_once __DIR__ . '/../includes/services/ExportService.php';
require_once __DIR__ . '/../includes/services/WhatsAppService.php';
require_permission('payments.history');

$pdo = db();
$user = current_user();
$error = null;

// Handle Delete Payment (Owner WhatsApp OTP required)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'delete_payment') {
            require_permission('payments.delete');
            $deletePaymentId = (int)($_POST['delete_payment_id'] ?? 0);
            $secretPin = trim($_POST['secret_pin'] ?? '');
            $deleteReason = trim($_POST['delete_reason'] ?? '');

            PaymentService::deletePayment($deletePaymentId, (int)$user['id'], $secretPin, $deleteReason);
            flash('success', 'Payment receipt cancelled and deleted successfully.');
            redirect('public/payment_history.php');
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

// Filters & Pagination
$stageFilter = $_GET['stage'] ?? '';
$methodFilter = $_GET['method'] ?? '';
$fromFilter = $_GET['from'] ?? '';
$toFilter = $_GET['to'] ?? '';
$searchFilter = trim($_GET['search'] ?? '');
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 30;

$filterParams = [
    'stage' => $stageFilter,
    'method' => $methodFilter,
    'from' => $fromFilter,
    'to' => $toFilter,
    'search' => $searchFilter,
];

// CSV Export
if (($_GET['export'] ?? '') === 'excel') {
    $exportPayments = PaymentService::getPayments(array_merge($filterParams, ['limit' => 5000, 'offset' => 0]));
    PaymentService::exportToCsv($exportPayments);
    exit;
}

$metrics = PaymentService::getPaymentMetrics();
$paymentSummary = PaymentService::getPaymentsSummary($filterParams);
$totalPayments = $paymentSummary['count'];
$totalFilteredAmount = $paymentSummary['total_amount'];
$totalPages = max(1, (int)ceil($totalPayments / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}

$payments = PaymentService::getPayments(array_merge($filterParams, [
    'limit' => $perPage,
    'offset' => ($page - 1) * $perPage,
]));

$stageNames = [
    'form_fee' => 'Form Fee',
    'joining_fee' => '1st Joining Fee',
    'second_payment' => '2nd Payment',
    'extension_fee' => 'Extension Fee',
    'extension' => 'Extension Fee',
    'other' => 'Other Fee'
];

$pageTitle = 'Payment History';
require_once __DIR__ . '/../includes/layout_header.php';
?>

<style>
/* Modern Bank App Passbook Styling */
.bank-tx-card {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 12px;
    padding: 14px 18px;
    margin-bottom: 12px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 16px;
    transition: all 0.15s ease;
}
.bank-tx-card:hover {
    border-color: #cbd5e1;
    box-shadow: 0 4px 12px rgba(15,23,42,0.06);
    background: #fcfcfc;
}
.bank-tx-icon {
    width: 44px;
    height: 44px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    font-weight: 800;
    font-size: 15px;
    flex-shrink: 0;
}
.tx-icon-credit {
    background: #ecfdf5;
    color: #059669;
    border: 1px solid #a7f3d0;
}
.bank-tx-info {
    flex: 1;
    min-width: 0;
}
.bank-tx-title {
    font-size: 15px;
    font-weight: 700;
    color: #0f172a;
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}
.bank-tx-sub {
    font-size: 12.5px;
    color: #64748b;
    margin-top: 4px;
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}
.bank-tx-amount-col {
    text-align: right;
    flex-shrink: 0;
}
.bank-tx-amt {
    font-size: 18px;
    font-weight: 800;
    color: #059669;
    font-variant-numeric: tabular-nums;
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 2px;
}
.bank-tx-badge {
    display: inline-block;
    padding: 2px 8px;
    border-radius: 6px;
    font-size: 10.5px;
    font-weight: 700;
    text-transform: uppercase;
}
.method-cash { background: #fef3c7; color: #92400e; }
.method-upi { background: #e0e7ff; color: #4338ca; }
.method-bank { background: #f1f5f9; color: #475569; }

@media (max-width: 640px) {
    .bank-tx-card {
        flex-direction: column;
        align-items: flex-start;
        gap: 12px;
    }
    .bank-tx-amount-col {
        width: 100%;
        display: flex;
        justify-content: space-between;
        align-items: center;
        border-top: 1px dashed #e2e8f0;
        padding-top: 10px;
        margin-top: 4px;
        text-align: left;
    }
    .bank-tx-amt {
        justify-content: flex-start;
    }
}
</style>

<!-- Page Toolbar -->
<div class="page-header">
    <div>
        <h1 style="font-size: 22px; font-weight: 700; color: #0f172a; margin: 0;">Payment History &amp; Passbook</h1>
        <p class="page-header-subtitle" style="margin-top: 4px;">Track all incoming student fee transactions, print receipts, and monitor passbook inflows.</p>
    </div>
    <div class="action-group">
        <a href="<?= url('public/payments.php') ?>" class="btn btn-sm btn-primary">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 5v14M5 12h14"/></svg>
            <span>Record Payment</span>
        </a>
        <a href="<?= url('public/manual_receipt.php') ?>" class="btn btn-sm btn-secondary">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
            <span>Manual Receipt</span>
        </a>
    </div>
</div>

<?php if ($error): ?>
    <div class="flash flash-error"><strong>Error:</strong> <?= e($error) ?></div>
<?php endif; ?>

<!-- Metrics Row -->
<div class="grid grid-4" style="margin-bottom: 20px;">
    <?= render_kpi_card(
        "Today's Collection",
        '₹' . number_format($metrics['today_collected'], 2),
        'Collected today',
        '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>',
        'success'
    ) ?>
    <?= render_kpi_card(
        'This Month',
        '₹' . number_format($metrics['month_collected'], 2),
        'Current month collection',
        '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>',
        'primary'
    ) ?>
    <?= render_kpi_card(
        'Total Filtered Amount',
        '₹' . number_format($totalFilteredAmount, 2),
        $totalPayments . ' receipts found',
        '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><polyline points="10 9 9 9 8 9"/></svg>',
        'default'
    ) ?>
    <?= render_kpi_card(
        'Outstanding Dues',
        '₹' . number_format($metrics['total_pending_dues'], 2),
        $metrics['pending_students_count'] . ' students pending',
        '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>',
        'danger'
    ) ?>
</div>

<!-- Main History Container Card -->
<div class="card" style="padding: 20px;">
    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 16px;">
        <div>
            <h3 style="margin: 0; font-size: 17px; font-weight: 700; color: #0f172a;">All Transactions</h3>
            <div class="muted" id="liveSearchTotal" style="font-size: 13px; margin-top: 2px;">
                Filtered Total: <strong style="color: #059669;">₹<?= number_format($totalFilteredAmount, 2) ?></strong> (<?= (int)$totalPayments ?> receipts)
            </div>
        </div>
        <div class="action-group">
            <?= render_export_button('?export=excel&stage=' . urlencode($stageFilter) . '&method=' . urlencode($methodFilter) . '&from=' . urlencode($fromFilter) . '&to=' . urlencode($toFilter) . '&search=' . urlencode($searchFilter), 'Export CSV') ?>
        </div>
    </div>

    <!-- Filter Bar -->
    <form method="get" action="?" class="filter-form" style="background: #f8fafc; padding: 14px; border-radius: var(--radius-lg); border: 1px solid var(--border); margin-bottom: 20px;">
        <div style="flex: 2 1 200px;">
            <label for="paySearchFilter">Search</label>
            <input type="text" id="paySearchFilter" name="search" data-live-search autocomplete="off" value="<?= e($searchFilter) ?>" placeholder="Receipt no, student name, mobile, reg no...">
        </div>
        <div style="flex: 1 1 150px;">
            <label for="payStageFilter">Stage</label>
            <select id="payStageFilter" name="stage" onchange="this.form.submit()">
                <option value="">All Stages</option>
                <option value="joining_fee" <?= $stageFilter === 'joining_fee' ? 'selected' : '' ?>>1st Joining Fee</option>
                <option value="second_payment" <?= $stageFilter === 'second_payment' ? 'selected' : '' ?>>2nd Payment</option>
                <option value="form_fee" <?= $stageFilter === 'form_fee' ? 'selected' : '' ?>>Form Fee</option>
                <option value="extension_fee" <?= $stageFilter === 'extension_fee' ? 'selected' : '' ?>>Extension Fee</option>
                <option value="other" <?= $stageFilter === 'other' ? 'selected' : '' ?>>Other Fee</option>
            </select>
        </div>
        <div style="flex: 1 1 130px;">
            <label for="payMethodFilter">Method</label>
            <select id="payMethodFilter" name="method" onchange="this.form.submit()">
                <option value="">All Methods</option>
                <option value="cash" <?= $methodFilter === 'cash' ? 'selected' : '' ?>>Cash</option>
                <option value="upi" <?= $methodFilter === 'upi' ? 'selected' : '' ?>>UPI / GPay</option>
            </select>
        </div>
        <div style="flex: 1 1 130px;">
            <label for="payFromFilter">From</label>
            <input type="date" id="payFromFilter" name="from" value="<?= e($fromFilter) ?>">
        </div>
        <div style="flex: 1 1 130px;">
            <label for="payToFilter">To</label>
            <input type="date" id="payToFilter" name="to" value="<?= e($toFilter) ?>">
        </div>
        <div class="form-actions">
            <button type="submit" class="btn btn-secondary">Filter</button>
            <?php if ($stageFilter !== '' || $methodFilter !== '' || $fromFilter !== '' || $toFilter !== '' || $searchFilter !== ''): ?>
                <a href="<?= url('public/payment_history.php') ?>" class="btn btn-secondary">Reset</a>
            <?php endif; ?>
        </div>
    </form>

    <!-- Bank App Transaction Cards -->
    <div id="liveSearchResults">
    <div class="bank-tx-list">
        <?php if (empty($payments)): ?>
            <div class="card" style="text-align: center; padding: 48px 20px; color: var(--muted); border: 1px dashed var(--border);">
                <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="margin: 0 auto 10px; color: #94a3b8;"><circle cx="12" cy="12" r="10"/><path d="M8 12h8"/><path d="M12 8v8"/></svg>
                <div style="font-weight: 600; font-size: 15px; color: #475569;">No payment records found</div>
                <div style="font-size: 13px; margin-top: 4px;">Try modifying your search keywords or date filter.</div>
            </div>
        <?php else: ?>
            <?php foreach ($payments as $p): ?>
                <?php
                $mLower = strtolower($p['method']);
                $badgeCls = ($mLower === 'cash') ? 'method-cash' : (($mLower === 'upi') ? 'method-upi' : 'method-bank');
                $stageClean = $stageNames[$p['stage']] ?? ucwords(str_replace('_', ' ', $p['stage']));
                ?>
                <div class="bank-tx-card">
                    <!-- Left Icon: Credit / Inflow Arrow -->
                    <div class="bank-tx-icon tx-icon-credit" title="Fee Credited">
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                            <line x1="12" y1="5" x2="12" y2="19"></line>
                            <polyline points="19 12 12 19 5 12"></polyline>
                        </svg>
                    </div>

                    <!-- Center Info: Student, Stage, Receipt No, Timestamp -->
                    <div class="bank-tx-info">
                        <div class="bank-tx-title">
                            <a href="<?= url('public/student_profile.php?id=' . (int)$p['student_id']) ?>" style="color: inherit; text-decoration: none;" onmouseover="this.style.color='var(--primary)'" onmouseout="this.style.color='inherit'">
                                <?= e($p['student_name']) ?>
                            </a>
                            <span class="bank-tx-badge <?= $badgeCls ?>"><?= strtoupper(e($p['method'])) ?></span>
                            <span class="badge badge-purple" style="font-size: 11px;"><?= e($stageClean) ?></span>
                            <?php if (!empty($p['is_manual'])): ?>
                                <span class="badge badge-amber" style="font-size: 10px;">Manual</span>
                            <?php endif; ?>
                        </div>
                        <div class="bank-tx-sub">
                            <span style="font-weight: 600; color: #475569;"><?= e($p['receipt_no']) ?></span>
                            <span>&bull;</span>
                            <span><?= date('d M Y, h:i A', strtotime($p['payment_date'])) ?></span>
                            <?php if (!empty($p['registration_no']) || !empty($p['form_no'])): ?>
                                <span>&bull;</span>
                                <span>Reg: <?= e($p['registration_no'] ?: $p['form_no']) ?></span>
                            <?php endif; ?>
                            <?php if (!empty($p['reference_no'])): ?>
                                <span>&bull;</span>
                                <span>Ref / UTR: <strong style="color: #0f172a;"><?= e($p['reference_no']) ?></strong></span>
                            <?php endif; ?>
                        </div>
                        <?php if (!empty($p['notes'])): ?>
                            <div style="font-size: 12px; color: var(--primary); margin-top: 4px;">
                                📝 <?= e($p['notes']) ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- Right Column: Bank App Credited Amount + Actions -->
                    <div class="bank-tx-amount-col">
                        <div class="bank-tx-amt">
                            +₹<?= number_format($p['amount'], 2) ?>
                        </div>
                        <div style="font-size: 11px; color: #059669; font-weight: 600; margin-top: 2px;">
                            Completed
                        </div>
                        <div class="action-group" style="justify-content: flex-end; margin-top: 6px; gap: 4px;">
                            <a href="<?= url('public/receipt.php?id=' . $p['id']) ?>" target="_blank" class="btn btn-sm btn-secondary" style="padding: 3px 8px; font-size: 11.5px;" title="Print Receipt">
                                Receipt
                            </a>
                            <?php
                            $rcptMsg = "*દેવાંગી સીવણ ક્લાસીસ - ફી રસીદ*\n---------------------------\nરસીદ નં: {$p['receipt_no']}\nવિદ્યાર્થી: {$p['student_name']}\nતારીખ: " . date('d-M-Y', strtotime($p['payment_date'])) . "\nતબક્કો: {$stageClean}\nરકમ: ₹" . number_format($p['amount'], 2) . "\nપદ્ધતિ: " . strtoupper($p['method']) . "\n---------------------------\nફી જમા થઈ ગયેલ છે. આભાર!\nદેવાંગી સીવણ ક્લાસીસ";
                            $waRcptUrl = "https://api.whatsapp.com/send?phone=91" . preg_replace('/\D/', '', $p['student_mobile'] ?? '') . "&text=" . urlencode($rcptMsg);
                            ?>
                            <a href="<?= e($waRcptUrl) ?>" target="_blank" class="btn btn-sm btn-secondary" style="padding: 3px 8px; font-size: 11.5px;" title="Share Receipt on WhatsApp">
                                Share
                            </a>
                            <button type="button" class="btn btn-sm btn-icon btn-secondary" style="padding: 3px 6px;" onclick="openStudentLedger(<?= $p['student_id'] ?>)" title="View Student Fee Statement">
                                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                            </button>
                            <button type="button" class="btn btn-sm btn-icon btn-danger-ghost" style="padding: 3px 6px;" onclick='openDeletePaymentModal(<?= json_encode([
                                "id" => (int)$p["id"],
                                "receipt_no" => $p["receipt_no"],
                                "student_name" => $p["student_name"],
                                "amount" => (float)$p["amount"],
                                "stage" => $stageClean,
                                "date" => date("d-M-Y", strtotime($p["payment_date"]))
                            ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)' title="Delete Payment Receipt">
                                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                            </button>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <?= render_pagination($totalPayments, $page, $perPage, $_GET) ?>
    </div>
</div>

<!-- ==================== DELETE PAYMENT MODAL ==================== -->
<div class="custom-modal-overlay" id="deletePaymentModal">
    <div class="custom-modal" style="max-width: 460px;">
        <div class="custom-modal-header" style="background: var(--danger-bg); border-bottom-color: var(--danger-border);">
            <h3 style="color: #991B1B;">Delete Payment Receipt</h3>
            <button type="button" class="custom-modal-close" onclick="closeDeletePaymentModal()" aria-label="Close">&times;</button>
        </div>

        <form method="post" action="?">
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
                $delAuthSendFn = "sendDeletePaymentOtp('delete_payment')";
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
                <button type="submit" class="btn btn-danger">Confirm Delete</button>
            </div>
        </form>
    </div>
</div>

<!-- ==================== STUDENT FEE LEDGER MODAL ==================== -->
<div class="custom-modal-overlay" id="studentLedgerModal">
    <div class="custom-modal" style="max-width: 650px;">
        <div class="custom-modal-header">
            <h3>Student Fee Statement</h3>
            <button type="button" class="custom-modal-close" onclick="closeStudentLedger()" aria-label="Close">&times;</button>
        </div>
        <div class="custom-modal-body" id="ledgerModalContent">
            <div style="text-align: center; padding: 24px; color: var(--muted);">Loading student statement...</div>
        </div>
        <div class="custom-modal-footer">
            <button type="button" class="btn btn-secondary" onclick="closeStudentLedger()">Close</button>
        </div>
    </div>
</div>

<script>
// --- DELETE PAYMENT MODAL ---
function openDeletePaymentModal(info) {
    document.getElementById('delPaymentId').value = info.id;
    document.getElementById('delReceiptNo').textContent = info.receipt_no;
    document.getElementById('delStudentName').textContent = info.student_name;
    document.getElementById('delAmount').textContent = '₹' + parseFloat(info.amount).toFixed(2);
    document.getElementById('delStage').textContent = info.stage;
    document.getElementById('delSecretPin').value = '';
    document.getElementById('delReason').value = '';
    var statusDiv = document.getElementById('delOtpStatus');
    statusDiv.style.display = 'none';
    statusDiv.textContent = '';
    document.getElementById('deletePaymentModal').classList.add('active');
}

function closeDeletePaymentModal() {
    document.getElementById('deletePaymentModal').classList.remove('active');
}

function sendDeletePaymentOtp(ctx) {
    var btn = document.getElementById('delSendOtpBtn');
    var statusDiv = document.getElementById('delOtpStatus');
    var stName = document.getElementById('delStudentName').textContent || 'Student';
    var amtStr = (document.getElementById('delAmount').textContent || '0').replace(/[^\d.]/g, '');
    var amt = parseFloat(amtStr) || 1;
    var rcpt = document.getElementById('delReceiptNo').textContent || '';
    var stage = document.getElementById('delStage').textContent || '';

    btn.disabled = true;
    btn.textContent = 'Sending...';
    statusDiv.style.display = 'block';
    statusDiv.style.background = 'var(--bg)';
    statusDiv.style.color = 'var(--muted)';
    statusDiv.textContent = 'Sending WhatsApp OTP to owner...';

    fetch('<?= url("api/send_payment_otp.php") ?>', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            csrf_token: '<?= e(csrf_token()) ?>',
            context: ctx || 'delete_payment',
            student_name: stName + (rcpt ? ' (Delete ' + rcpt + ')' : ''),
            amount: amt,
            stage_label: 'Cancel / Delete Receipt' + (stage ? ' (' + stage + ')' : ''),
            method: 'CANCEL'
        })
    })
    .then(function(r) { return r.json(); })
    .then(function(res) {
        if (res.success) {
            statusDiv.style.background = '#dcfce7';
            statusDiv.style.color = '#15803d';
            statusDiv.textContent = '✓ ' + (res.message || 'OTP sent to Owner WhatsApp!');
            var sec = 60;
            var timer = setInterval(function() {
                sec--;
                if (sec > 0) {
                    btn.textContent = 'Resend (' + sec + 's)';
                } else {
                    clearInterval(timer);
                    btn.disabled = false;
                    btn.textContent = 'Resend OTP';
                }
            }, 1000);
        } else {
            statusDiv.style.background = '#fee2e2';
            statusDiv.style.color = '#b91c1c';
            statusDiv.textContent = '✗ ' + (res.error || 'Failed to send WhatsApp OTP.');
            btn.disabled = false;
            btn.textContent = 'Retry OTP';
        }
    })
    .catch(function(err) {
        statusDiv.style.background = '#fee2e2';
        statusDiv.style.color = '#b91c1c';
        statusDiv.textContent = '✗ Network error: ' + err.message;
        btn.disabled = false;
        btn.textContent = 'Retry OTP';
    });
}

// --- STUDENT LEDGER STATEMENT MODAL ---
function escHtml(str) {
    if (!str) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

function openStudentLedger(studentId) {
    var modal = document.getElementById('studentLedgerModal');
    var content = document.getElementById('ledgerModalContent');
    content.innerHTML = '<div style="text-align: center; padding: 24px; color: var(--muted);">Loading student statement...</div>';
    modal.classList.add('active');

    fetch('<?= url("api/payments.php") ?>?action=student_ledger&student_id=' + studentId)
    .then(function(r) { return r.json(); })
    .then(function(data) {
        if (!data || data.error || !data.student_name) {
            content.innerHTML = '<div class="flash flash-error">' + escHtml((data && (data.error || data.message)) || 'Failed to load student statement.') + '</div>';
            return;
        }
        var stages = data.stages || {};
        var totalFee = Number(data.total_fee_overall || data.total_course_fee || 0);
        var totalPaid = Number(data.total_paid || 0);
        var totalDue = Number(data.total_due || 0);

        var html = '<div style="margin-bottom: 16px; border-bottom: 1px solid var(--border); padding-bottom: 12px;">' +
            '<h4 style="margin: 0 0 4px 0; font-size: 17px;">' + escHtml(data.student_name) + '</h4>' +
            '<div class="muted" style="font-size: 13px;">Reg No: ' + escHtml(data.registration_no || 'N/A') + ' &bull; Phone: ' + escHtml(data.phone || 'N/A') + '</div>' +
            '</div>';

        html += '<div class="grid grid-3" style="margin-bottom: 16px;">' +
            '<div class="card" style="padding: 10px; text-align: center; background: var(--bg);">' +
                '<small class="muted">Total Fee</small>' +
                '<div style="font-size: 16px; font-weight: 700;">₹' + totalFee.toLocaleString('en-IN') + '</div>' +
            '</div>' +
            '<div class="card" style="padding: 10px; text-align: center; background: #ecfdf5;">' +
                '<small style="color: #059669; font-weight: 600;">Total Paid</small>' +
                '<div style="font-size: 16px; font-weight: 700; color: #059669;">₹' + totalPaid.toLocaleString('en-IN') + '</div>' +
            '</div>' +
            '<div class="card" style="padding: 10px; text-align: center; background: #fef2f2;">' +
                '<small style="color: #dc2626; font-weight: 600;">Remaining Due</small>' +
                '<div style="font-size: 16px; font-weight: 700; color: #dc2626;">₹' + totalDue.toLocaleString('en-IN') + '</div>' +
            '</div>' +
        '</div>';

        html += '<h5 style="margin: 12px 0 8px 0;">Payment Stage Breakdown</h5>';
        html += '<div class="table-wrap"><table><thead><tr><th>Stage</th><th>Total</th><th>Paid</th><th>Due</th><th>Status</th></tr></thead><tbody>';

        var stageKeys = ['form_fee', 'joining_fee', 'second_payment'];
        stageKeys.forEach(function(k) {
            var st = stages[k];
            if (!st) return;
            var req = Number(st.required_amount || 0);
            var paid = Number(st.paid_amount || 0);
            var due = Number(st.due_amount || 0);
            var stBadge = st.is_paid ? '<span class="badge badge-green">Paid</span>' : (due > 0 ? '<span class="badge badge-red">Due</span>' : '<span class="badge badge-gray">-</span>');
            html += '<tr>' +
                '<td><strong>' + escHtml(st.label) + '</strong></td>' +
                '<td>₹' + req.toLocaleString('en-IN') + '</td>' +
                '<td style="color:#059669;font-weight:600;">₹' + paid.toLocaleString('en-IN') + '</td>' +
                '<td style="color:#dc2626;font-weight:600;">₹' + due.toLocaleString('en-IN') + '</td>' +
                '<td>' + stBadge + '</td>' +
            '</tr>';
        });

        if (stages.extension_fee && (Number(stages.extension_fee.paid_amount) > 0 || Number(stages.extension_fee.due_amount) > 0)) {
            var ext = stages.extension_fee;
            var eReq = Number(ext.required_amount || (Number(ext.paid_amount) + Number(ext.due_amount)));
            var ePaid = Number(ext.paid_amount || 0);
            var eDue = Number(ext.due_amount || 0);
            var eBadge = eDue <= 0 ? '<span class="badge badge-green">Paid</span>' : (ePaid > 0 ? '<span class="badge badge-amber">Partial</span>' : '<span class="badge badge-red">Due</span>');
            html += '<tr>' +
                '<td><strong>Extension Fee</strong></td>' +
                '<td>₹' + eReq.toLocaleString('en-IN') + '</td>' +
                '<td style="color:#059669;font-weight:600;">₹' + ePaid.toLocaleString('en-IN') + '</td>' +
                '<td style="color:#dc2626;font-weight:600;">₹' + eDue.toLocaleString('en-IN') + '</td>' +
                '<td>' + eBadge + '</td>' +
            '</tr>';
        }

        if (stages.other && Number(stages.other.paid_amount) > 0) {
            var othPaid = Number(stages.other.paid_amount || 0);
            html += '<tr>' +
                '<td><strong>Other Fee</strong></td>' +
                '<td>₹' + othPaid.toLocaleString('en-IN') + '</td>' +
                '<td style="color:#059669;font-weight:600;">₹' + othPaid.toLocaleString('en-IN') + '</td>' +
                '<td style="color:#dc2626;font-weight:600;">₹0</td>' +
                '<td><span class="badge badge-green">Paid</span></td>' +
            '</tr>';
        }

        html += '</tbody></table></div>';
        content.innerHTML = html;
    })
    .catch(function(err) {
        content.innerHTML = '<div class="flash flash-error">Error: ' + escHtml(err.message) + '</div>';
    });
}

function closeStudentLedger() {
    document.getElementById('studentLedgerModal').classList.remove('active');
}
</script>

<?php require_once __DIR__ . '/../includes/layout_footer.php'; ?>
