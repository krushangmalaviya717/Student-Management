<?php
$pageTitle = 'Daily Expenses & Closing Report';
require_once __DIR__ . '/../includes/auth.php';
require_login();
require_permission('expenses.view');

require_once __DIR__ . '/../includes/services/DailyReportService.php';

$selectedDate = trim((string)($_GET['date'] ?? date('Y-m-d')));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedDate)) {
    $selectedDate = date('Y-m-d');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Session::verifyCsrf()) {
        flash('error', 'Session expired. Please refresh and try again.');
        redirect('public/expenses.php?date=' . urlencode($selectedDate));
    }

    require_permission('expenses.manage');
    $action = $_POST['action'] ?? '';
    $uid = (int)($_SESSION['user_id'] ?? 0);

    try {
        if ($action === 'add_expense') {
            $postDate = trim((string)($_POST['expense_date'] ?? $selectedDate));
            DailyReportService::addExpense([
                'expense_date' => $postDate,
                'title' => $_POST['title'] ?? '',
                'category' => $_POST['category'] ?? 'General',
                'amount' => $_POST['amount'] ?? 0,
                'payment_method' => $_POST['payment_method'] ?? 'cash',
                'notes' => $_POST['notes'] ?? '',
            ], $uid);
            flash('success', 'ખર્ચ સફળતાપૂર્વક ઉમેરાઈ ગયો છે (Expense added).');
            redirect('public/expenses.php?date=' . urlencode($postDate));
        } elseif ($action === 'delete_expense') {
            $expId = (int)($_POST['expense_id'] ?? 0);
            if ($expId > 0 && DailyReportService::deleteExpense($expId)) {
                flash('success', 'Expense entry deleted.');
            } else {
                flash('error', 'Expense entry not found.');
            }
            redirect('public/expenses.php?date=' . urlencode($selectedDate));
        } elseif ($action === 'send_daily_report') {
            $res = DailyReportService::sendDailyReportToAdmins($selectedDate, true);
            if (!empty($res['success'])) {
                flash('success', 'WhatsApp Daily Closing Report Admin ને મોકલી દેવામાં આવ્યો છે (' . ($res['sent_count'] ?? 1) . ' recipient(s)).');
            } else {
                flash('error', 'WhatsApp Report મોકલવામાં ભૂલ: ' . ($res['error'] ?? 'Unknown error'));
            }
            redirect('public/expenses.php?date=' . urlencode($selectedDate));
        }
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
        redirect('public/expenses.php?date=' . urlencode($selectedDate));
    }
}

$summary = DailyReportService::getDailySummary($selectedDate);
$whatsappPreview = DailyReportService::formatWhatsAppReport($summary);
$lastSentDate = (string)get_setting('daily_report_last_sent_date', '');
$lastSentAt = (string)get_setting('daily_report_last_sent_at', '');

require_once __DIR__ . '/../includes/layout_header.php';
?>

<div class="page-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
    <div>
        <h1 class="page-title">Daily Expenses &amp; Closing Report</h1>
        <p class="page-subtitle">દૈનિક ખર્ચ, સ્ટાફ વાઇઝ ફી કલેક્શન અને સાંજે 7:10 વાગ્યે Admin WhatsApp રિપોર્ટ</p>
    </div>
    <form method="GET" style="display:flex; align-items:center; gap:8px;">
        <input type="date" name="date" value="<?= e($selectedDate) ?>" class="form-control" style="width:auto;" onchange="this.form.submit()">
        <a href="<?= url('public/expenses.php?date=' . date('Y-m-d')) ?>" class="btn btn-secondary">Today</a>
    </form>
</div>

<!-- KPI Summary Cards -->
<div class="kpi-grid" style="margin-bottom: 20px;">
    <div class="kpi-card">
        <div class="kpi-label">Total Fees Collected (<?= date('d M', strtotime($selectedDate)) ?>)</div>
        <div class="kpi-value" style="color:#1e3a8a;">₹<?= number_format($summary['total_fees'], 2) ?></div>
        <div class="kpi-meta"><?= (int)$summary['payment_count'] ?> receipts &bull; Online: ₹<?= number_format($summary['online_fees'], 2) ?></div>
    </div>
    <div class="kpi-card">
        <div class="kpi-label">Cash Fees Collected</div>
        <div class="kpi-value" style="color:#059669;">₹<?= number_format($summary['cash_fees'], 2) ?></div>
        <div class="kpi-meta">Direct Cash Received</div>
    </div>
    <div class="kpi-card">
        <div class="kpi-label">Today's Expenses (ખર્ચ)</div>
        <div class="kpi-value" style="color:#dc2626;">₹<?= number_format($summary['total_expenses'], 2) ?></div>
        <div class="kpi-meta"><?= (int)$summary['expense_count'] ?> entries &bull; Cash Exp: ₹<?= number_format($summary['cash_expenses'], 2) ?></div>
    </div>
    <div class="kpi-card" style="border-left: 4px solid #1e3a8a;">
        <div class="kpi-label">Net Cash to Collect from Staff</div>
        <div class="kpi-value" style="color:#0f172a;">₹<?= number_format($summary['net_cash_in_hand'], 2) ?></div>
        <div class="kpi-meta">Cash Fees - Cash Expense</div>
    </div>
</div>

<div class="grid-2" style="display:grid; grid-template-columns: repeat(auto-fit, minmax(340px, 1fr)); gap:20px; align-items:start;">
    <!-- Left Column: Add Expense + Expense List -->
    <div>
        <?php if (has_permission('expenses.manage')): ?>
        <div class="card" style="margin-bottom:20px;">
            <div class="card-header">
                <h2 class="card-title">Add Daily Expense (ખર્ચ ઉમેરો)</h2>
            </div>
            <div class="card-body">
                <form method="POST" class="form-grid">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="add_expense">
                    <div class="form-group">
                        <label for="expense_date">Date</label>
                        <input type="date" id="expense_date" name="expense_date" class="form-control" value="<?= e($selectedDate) ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="exp_category">Category</label>
                        <select id="exp_category" name="category" class="form-control">
                            <option value="Tea & Snacks">ચા-નાસ્તો (Tea &amp; Snacks)</option>
                            <option value="Machine Repair">મશીન રિપેર (Machine Repair)</option>
                            <option value="Stationery & Supplies">સ્ટેશનરી / સામાન</option>
                            <option value="Electricity & Bills">લાઈટ બિલ / ભાડું</option>
                            <option value="Staff / Advance">સ્ટાફ ખર્ચ</option>
                            <option value="General" selected>અન્ય (General)</option>
                        </select>
                    </div>
                    <div class="form-group col-full">
                        <label for="exp_title">Expense Title / વિગત *</label>
                        <input type="text" id="exp_title" name="title" class="form-control" placeholder="e.g. ચા-નાસ્તો, મશીન ઓઈલ, પેન..." required maxlength="180">
                    </div>
                    <div class="form-group">
                        <label for="exp_amount">Amount (₹) *</label>
                        <input type="number" id="exp_amount" name="amount" class="form-control" step="0.01" min="1" placeholder="e.g. 150" required>
                    </div>
                    <div class="form-group">
                        <label for="exp_method">Payment Mode</label>
                        <select id="exp_method" name="payment_method" class="form-control">
                            <option value="cash" selected>Cash (રોકડ)</option>
                            <option value="upi">UPI / GPay</option>
                            <option value="bank_transfer">Bank Transfer</option>
                            <option value="other">Other</option>
                        </select>
                    </div>
                    <div class="form-group col-full">
                        <label for="exp_notes">Notes (Optional)</label>
                        <input type="text" id="exp_notes" name="notes" class="form-control" placeholder="વધારાની નોંધ..." maxlength="255">
                    </div>
                    <div class="form-actions col-full">
                        <button type="submit" class="btn btn-primary">+ Save Expense</button>
                    </div>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <div class="card">
            <div class="card-header">
                <h2 class="card-title">Expenses List (<?= date('d-M-Y', strtotime($selectedDate)) ?>)</h2>
            </div>
            <div class="card-body" style="padding:0;">
                <?php if (empty($summary['expenses'])): ?>
                    <div style="padding:24px; text-align:center; color:#64748b;">આ તારીખે કોઈ ખર્ચ નોંધાયો નથી.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Title</th>
                                    <th>Mode</th>
                                    <th>Amount</th>
                                    <th>By</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($summary['expenses'] as $exp): ?>
                                <tr>
                                    <td>
                                        <strong><?= e($exp['title']) ?></strong>
                                        <div style="font-size:12px; color:#64748b;"><?= e($exp['category']) ?><?= !empty($exp['notes']) ? ' &bull; ' . e($exp['notes']) : '' ?></div>
                                    </td>
                                    <td><span class="badge"><?= strtoupper(e($exp['payment_method'])) ?></span></td>
                                    <td style="font-weight:700; color:#dc2626;">₹<?= number_format((float)$exp['amount'], 2) ?></td>
                                    <td><?= e($exp['paid_by_name']) ?></td>
                                    <td>
                                        <?php if (has_permission('expenses.manage')): ?>
                                        <form method="POST" onsubmit="return confirm('Delete this expense?');" style="display:inline;">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="delete_expense">
                                            <input type="hidden" name="expense_id" value="<?= (int)$exp['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                                        </form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Right Column: Staff Breakdown + Live WhatsApp Closing Report Preview -->
    <div>
        <div class="card" style="margin-bottom:20px;">
            <div class="card-header">
                <h2 class="card-title">Staff-wise Fee Collection</h2>
            </div>
            <div class="card-body" style="padding:0;">
                <?php if (empty($summary['staff_breakdown'])): ?>
                    <div style="padding:20px; text-align:center; color:#64748b;">આ તારીખે કોઈ ફી કલેક્ટ થઈ નથી.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Staff Name</th>
                                    <th>Receipts</th>
                                    <th>Cash</th>
                                    <th>Online</th>
                                    <th>Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($summary['staff_breakdown'] as $st): ?>
                                <tr>
                                    <td><strong><?= e($st['name']) ?></strong></td>
                                    <td><?= (int)$st['count'] ?></td>
                                    <td style="color:#059669; font-weight:600;">₹<?= number_format($st['cash'], 2) ?></td>
                                    <td>₹<?= number_format($st['online'], 2) ?></td>
                                    <td style="font-weight:700;">₹<?= number_format($st['total'], 2) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="card">
            <div class="card-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
                <div>
                    <h2 class="card-title">7:10 PM WhatsApp Closing Report</h2>
                    <div style="font-size:12px; color:#64748b;">
                        Auto-schedule: Daily 7:10 PM IST
                        <?php if ($lastSentDate !== ''): ?>
                            &bull; Last Sent: <?= e($lastSentDate) ?> (<?= e($lastSentAt) ?>)
                        <?php endif; ?>
                    </div>
                </div>
                <?php if (has_permission('expenses.manage')): ?>
                <form method="POST" onsubmit="return confirm('Send Daily Closing Report to Admin WhatsApp numbers now?');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="send_daily_report">
                    <button type="submit" class="btn btn-primary">Send to Admin Now</button>
                </form>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <pre style="white-space:pre-wrap; font-family:inherit; background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px; padding:14px; font-size:13px; line-height:1.55; margin:0;"><?= e($whatsappPreview) ?></pre>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/layout_footer.php'; ?>
