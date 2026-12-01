<?php
/**
 * DailyReportService
 * Manages daily expenses (kharcho), aggregates daily fee collection + staff-wise
 * breakdown + expenses, and sends the 7:10 PM IST closing report to Admin/Owner via WhatsApp.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/WhatsAppService.php';

class DailyReportService
{
    private static bool $expensesTableReady = false;

    /**
     * Idempotently ensure the expenses table exists in the database.
     */
    public static function ensureExpensesTable(PDO $pdo): void
    {
        if (self::$expensesTableReady) {
            return;
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS expenses (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            expense_date DATE NOT NULL,
            title VARCHAR(180) NOT NULL,
            category VARCHAR(80) NOT NULL DEFAULT 'General',
            amount DECIMAL(10,2) NOT NULL,
            payment_method ENUM('cash','upi','bank_transfer','other') NOT NULL DEFAULT 'cash',
            notes VARCHAR(255) DEFAULT NULL,
            paid_by INT UNSIGNED DEFAULT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_expenses_date (expense_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        self::$expensesTableReady = true;
    }

    /**
     * Add a new daily expense entry.
     */
    public static function addExpense(array $data, int $userId): int
    {
        $pdo = db();
        self::ensureExpensesTable($pdo);

        $date = trim((string)($data['expense_date'] ?? date('Y-m-d')));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date = date('Y-m-d');
        }
        $title = trim((string)($data['title'] ?? ''));
        $category = trim((string)($data['category'] ?? 'General')) ?: 'General';
        $amount = round((float)($data['amount'] ?? 0), 2);
        $method = trim((string)($data['payment_method'] ?? 'cash'));
        if (!in_array($method, ['cash', 'upi', 'bank_transfer', 'other'], true)) {
            $method = 'cash';
        }
        $notes = trim((string)($data['notes'] ?? ''));

        if ($title === '') {
            throw new InvalidArgumentException('ખર્ચની વિગત (Title) દાખલ કરવી જરૂરી છે.');
        }
        if ($amount <= 0) {
            throw new InvalidArgumentException('ખર્ચની રકમ ₹0 કરતાં વધુ હોવી જોઈએ.');
        }

        $stmt = $pdo->prepare("
            INSERT INTO expenses (expense_date, title, category, amount, payment_method, notes, paid_by)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$date, $title, $category, $amount, $method, $notes !== '' ? $notes : null, $userId > 0 ? $userId : null]);
        $id = (int)$pdo->lastInsertId();

        log_audit('expenses', $id, 'create', null, [
            'expense_date' => $date,
            'title' => $title,
            'amount' => $amount,
            'method' => $method,
        ]);

        return $id;
    }

    /**
     * Delete an expense entry by ID.
     */
    public static function deleteExpense(int $expenseId): bool
    {
        $pdo = db();
        self::ensureExpensesTable($pdo);

        $stmt = $pdo->prepare("SELECT * FROM expenses WHERE id = ?");
        $stmt->execute([$expenseId]);
        $old = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$old) {
            return false;
        }

        $del = $pdo->prepare("DELETE FROM expenses WHERE id = ?");
        $del->execute([$expenseId]);
        log_audit('expenses', $expenseId, 'delete', $old, null);
        return true;
    }

    /**
     * Get all expenses for a given date (YYYY-MM-DD).
     */
    public static function getExpenses(string $date): array
    {
        $pdo = db();
        self::ensureExpensesTable($pdo);

        $stmt = $pdo->prepare("
            SELECT e.*, COALESCE(u.name, 'Admin') AS paid_by_name
            FROM expenses e
            LEFT JOIN users u ON u.id = e.paid_by
            WHERE e.expense_date = ?
            ORDER BY e.id DESC
        ");
        $stmt->execute([$date]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Build full daily summary of fees collected, staff-wise totals, expenses, and net cash.
     */
    public static function getDailySummary(?string $date = null): array
    {
        $date = $date ?: date('Y-m-d');
        $pdo = db();
        self::ensureExpensesTable($pdo);

        // 1. Fetch all successful payments for the date
        $payStmt = $pdo->prepare("
            SELECT
                p.id,
                p.student_id,
                p.stage,
                p.amount,
                p.method,
                p.receipt_no,
                p.reference_no,
                p.notes,
                p.collected_by,
                p.payment_date,
                COALESCE(NULLIF(TRIM(s.name), ''), CONCAT('Student #', p.student_id)) AS student_name,
                s.student_mobile AS student_mobile,
                COALESCE(u.name, 'System / Online') AS collected_by_name
            FROM payments p
            LEFT JOIN students s ON s.id = p.student_id
            LEFT JOIN users u ON u.id = p.collected_by
            WHERE DATE(p.payment_date) = ? AND p.status = 'success'
            ORDER BY p.payment_date ASC, p.id ASC
        ");
        $payStmt->execute([$date]);
        $payments = $payStmt->fetchAll(PDO::FETCH_ASSOC);

        $totalFees = 0.0;
        $cashFees = 0.0;
        $onlineFees = 0.0;
        $methodTotals = [
            'cash' => 0.0,
            'upi' => 0.0,
            'bank_transfer' => 0.0,
            'card' => 0.0,
            'other' => 0.0,
        ];
        $staffBreakdown = [];

        foreach ($payments as $p) {
            $amt = (float)$p['amount'];
            $method = (string)($p['method'] ?? 'cash');
            if (!isset($methodTotals[$method])) {
                $method = 'other';
            }

            $totalFees += $amt;
            $methodTotals[$method] += $amt;
            if ($method === 'cash') {
                $cashFees += $amt;
            } else {
                $onlineFees += $amt;
            }

            $staffKey = (string)($p['collected_by'] ?? '0');
            if (!isset($staffBreakdown[$staffKey])) {
                $staffBreakdown[$staffKey] = [
                    'name' => $p['collected_by_name'] ?? 'System',
                    'count' => 0,
                    'total' => 0.0,
                    'cash' => 0.0,
                    'online' => 0.0,
                ];
            }
            $staffBreakdown[$staffKey]['count']++;
            $staffBreakdown[$staffKey]['total'] += $amt;
            if ($method === 'cash') {
                $staffBreakdown[$staffKey]['cash'] += $amt;
            } else {
                $staffBreakdown[$staffKey]['online'] += $amt;
            }
        }

        // 2. Fetch all expenses for the date
        $expenses = self::getExpenses($date);
        $totalExpenses = 0.0;
        $cashExpenses = 0.0;
        $onlineExpenses = 0.0;

        foreach ($expenses as $e) {
            $amt = (float)$e['amount'];
            $totalExpenses += $amt;
            if (($e['payment_method'] ?? 'cash') === 'cash') {
                $cashExpenses += $amt;
            } else {
                $onlineExpenses += $amt;
            }
        }

        $netCashInHand = $cashFees - $cashExpenses;
        $netTotal = $totalFees - $totalExpenses;

        return [
            'date' => $date,
            'payments' => $payments,
            'payment_count' => count($payments),
            'total_fees' => round($totalFees, 2),
            'cash_fees' => round($cashFees, 2),
            'online_fees' => round($onlineFees, 2),
            'method_totals' => $methodTotals,
            'staff_breakdown' => array_values($staffBreakdown),
            'expenses' => $expenses,
            'expense_count' => count($expenses),
            'total_expenses' => round($totalExpenses, 2),
            'cash_expenses' => round($cashExpenses, 2),
            'online_expenses' => round($onlineExpenses, 2),
            'net_cash_in_hand' => round($netCashInHand, 2),
            'net_total' => round($netTotal, 2),
        ];
    }

    /**
     * Format the daily closing report as a clean WhatsApp message.
     */
    public static function formatWhatsAppReport(array $s): string
    {
        $dateFormatted = date('d-M-Y (D)', strtotime($s['date']));
        $stageLabels = [
            'form_fee' => 'Form Fee',
            'joining_fee' => 'Joining Fee',
            'second_payment' => '2nd Installment',
            'extension_fee' => 'Extension Fee',
            'other' => 'Other Fee',
        ];

        $lines = [];
        $lines[] = "📊 *DEVANGI SEWING CLASSES*";
        $lines[] = "*Daily Fees & Expense Closing Report*";
        $lines[] = "📅 Date: *{$dateFormatted}*";
        $lines[] = "━━━━━━━━━━━━━━━━━━━━━━";

        $lines[] = "💰 *FEES COLLECTED ({$s['payment_count']} Receipts)*";
        $lines[] = "• Total Fees: *₹" . number_format($s['total_fees'], 2) . "*";
        $lines[] = "• Cash Fees: ₹" . number_format($s['cash_fees'], 2);
        $lines[] = "• Online / UPI / Bank: ₹" . number_format($s['online_fees'], 2);

        if (!empty($s['staff_breakdown'])) {
            $lines[] = "";
            $lines[] = "👤 *STAFF-WISE COLLECTION*";
            foreach ($s['staff_breakdown'] as $st) {
                $lines[] = "• *{$st['name']}* ({$st['count']}): ₹" . number_format($st['total'], 2)
                    . " [Cash: ₹" . number_format($st['cash'], 2)
                    . " | Online: ₹" . number_format($st['online'], 2) . "]";
            }
        }

        if (!empty($s['payments'])) {
            $lines[] = "";
            $lines[] = "🧾 *STUDENT FEE DETAILS*";
            $maxItems = 25;
            foreach (array_slice($s['payments'], 0, $maxItems) as $idx => $p) {
                $num = $idx + 1;
                $stage = $stageLabels[$p['stage']] ?? ucfirst((string)$p['stage']);
                $method = strtoupper((string)$p['method']);
                $amt = number_format((float)$p['amount'], 0);
                $lines[] = "{$num}. {$p['student_name']} - *₹{$amt}* ({$stage}, {$method}) [{$p['collected_by_name']}]";
            }
            if (count($s['payments']) > $maxItems) {
                $extra = count($s['payments']) - $maxItems;
                $lines[] = "... +{$extra} more receipts in Admin Panel.";
            }
        } else {
            $lines[] = "• આજે કોઈ ફી કલેક્ટ થઈ નથી.";
        }

        $lines[] = "";
        $lines[] = "💸 *TODAY'S EXPENSES (ખર્ચ)*";
        if (!empty($s['expenses'])) {
            foreach ($s['expenses'] as $idx => $e) {
                $num = $idx + 1;
                $method = strtoupper((string)$e['payment_method']);
                $amt = number_format((float)$e['amount'], 0);
                $notePart = !empty($e['notes']) ? " - {$e['notes']}" : '';
                $lines[] = "{$num}. {$e['title']}: *₹{$amt}* ({$method}){$notePart} [{$e['paid_by_name']}]";
            }
            $lines[] = "• Total Expense: *₹" . number_format($s['total_expenses'], 2) . "* (Cash: ₹" . number_format($s['cash_expenses'], 2) . ")";
        } else {
            $lines[] = "• આજે કોઈ ખર્ચ નોંધાયો નથી (₹0.00).";
        }

        $lines[] = "";
        $lines[] = "━━━━━━━━━━━━━━━━━━━━━━";
        $lines[] = "💵 *NET CASH TO COLLECT FROM STAFF:*";
        $lines[] = "*₹" . number_format($s['net_cash_in_hand'], 2) . "* (Cash Fees - Cash Expense)";
        $lines[] = "📈 Net Day Balance (All Modes): ₹" . number_format($s['net_total'], 2);
        $lines[] = "⏰ Generated at " . date('h:i A');

        return implode("\n", $lines);
    }

    /**
     * Sanitize a single parameter string for Meta WhatsApp template rules
     * (no newlines, tabs, or >4 consecutive spaces, and non-empty).
     */
    private static function sanitizeTemplateParam(string $val, string $fallback = 'N/A'): string
    {
        $clean = preg_replace('/[\r\n\t]+/', ' ', $val);
        $clean = preg_replace('/\s{2,}/', ' ', (string)$clean);
        $clean = trim((string)$clean);
        if ($clean === '') {
            return $fallback;
        }
        return mb_substr($clean, 0, 900);
    }

    /**
     * Build Meta WhatsApp Cloud API payload for the approved `daily_closing_report` template.
     */
    public static function buildTemplatePayload(array $s, string $templateName = 'daily_closing_report', string $lang = 'en'): array
    {
        $dateFormatted = date('d-M-Y (D)', strtotime($s['date']));

        $staffParts = [];
        foreach ($s['staff_breakdown'] as $st) {
            $staffParts[] = "{$st['name']}: ₹" . number_format($st['total'], 0)
                . " (Cash ₹" . number_format($st['cash'], 0)
                . ", Online ₹" . number_format($st['online'], 0) . ")";
        }
        $staffSummary = !empty($staffParts)
            ? implode(' | ', $staffParts)
            : 'No fees collected today';

        $expenseParts = [];
        foreach ($s['expenses'] as $e) {
            $method = strtoupper((string)$e['payment_method']);
            $expenseParts[] = "{$e['title']}: ₹" . number_format((float)$e['amount'], 0) . " ({$method})";
        }
        $expenseSummary = !empty($expenseParts)
            ? implode(' | ', $expenseParts)
            : 'No expenses recorded today';

        $fmtRs = static function (float $val): string {
            $rounded = round($val, 2);
            $num = (fmod($rounded, 1.0) == 0.0)
                ? number_format($rounded, 0)
                : rtrim(rtrim(number_format($rounded, 2), '0'), '.');
            return '₹' . $num . '/-';
        };

        $params = [
            ['type' => 'text', 'text' => self::sanitizeTemplateParam($dateFormatted)],
            ['type' => 'text', 'text' => self::sanitizeTemplateParam((string)$s['payment_count'], '0')],
            ['type' => 'text', 'text' => self::sanitizeTemplateParam($fmtRs((float)$s['total_fees']))],
            ['type' => 'text', 'text' => self::sanitizeTemplateParam($fmtRs((float)$s['cash_fees']))],
            ['type' => 'text', 'text' => self::sanitizeTemplateParam($fmtRs((float)$s['online_fees']))],
            ['type' => 'text', 'text' => self::sanitizeTemplateParam($staffSummary)],
            ['type' => 'text', 'text' => self::sanitizeTemplateParam($fmtRs((float)$s['total_expenses']))],
            ['type' => 'text', 'text' => self::sanitizeTemplateParam($expenseSummary)],
            ['type' => 'text', 'text' => self::sanitizeTemplateParam($fmtRs((float)$s['net_cash_in_hand']))],
        ];

        return [
            'type' => 'template',
            'template' => [
                'name' => $templateName,
                'language' => ['code' => $lang],
                'components' => [
                    [
                        'type' => 'body',
                        'parameters' => $params,
                    ],
                ],
            ],
        ];
    }

    /**
     * Send the daily closing report to configured Admin WhatsApp numbers.
     */
    public static function sendDailyReportToAdmins(?string $date = null, bool $force = false): array
    {
        $date = $date ?: date('Y-m-d');
        $lastSent = trim((string)get_setting('daily_report_last_sent_date', ''));

        if (!$force && $lastSent === $date) {
            return [
                'success' => true,
                'skipped' => true,
                'message' => "Daily report already sent for {$date}.",
            ];
        }

        $config = WhatsAppService::getConfig();
        $recipients = [];
        if ($config['mobile_1'] !== '') {
            $recipients[] = $config['mobile_1'];
        }
        if ($config['mobile_2'] !== '' && WhatsAppService::normalizePhone($config['mobile_2']) !== WhatsAppService::normalizePhone($config['mobile_1'])) {
            $recipients[] = $config['mobile_2'];
        }

        if (empty($recipients)) {
            return [
                'success' => false,
                'skipped' => false,
                'error' => 'No Admin WhatsApp numbers configured in Settings.',
            ];
        }

        $summary = self::getDailySummary($date);
        $templateName = trim((string)env('WA_DAILY_REPORT_TEMPLATE', 'daily_closing_report')) ?: 'daily_closing_report';
        $templateLang = trim((string)env('WA_DAILY_REPORT_TEMPLATE_LANG', $config['template_lang'] ?? 'en')) ?: 'en';
        $payload = self::buildTemplatePayload($summary, $templateName, $templateLang);

        $sentCount = 0;
        $errors = [];
        foreach ($recipients as $phone) {
            $res = WhatsAppService::sendMetaMessage($phone, $payload, $config);
            if ($res['success']) {
                $sentCount++;
            } else {
                $errors[] = WhatsAppService::maskPhone($phone) . ': ' . ($res['error'] ?? 'Unknown error');
            }
        }

        if ($sentCount > 0) {
            set_setting('daily_report_last_sent_date', $date, null, 'whatsapp');
            set_setting('daily_report_last_sent_at', date('Y-m-d H:i:s'), null, 'whatsapp');
            log_audit('daily_report', null, 'send_whatsapp', null, [
                'date' => $date,
                'sent_count' => $sentCount,
                'total_fees' => $summary['total_fees'],
                'total_expenses' => $summary['total_expenses'],
                'net_cash' => $summary['net_cash_in_hand'],
            ]);
            return [
                'success' => true,
                'skipped' => false,
                'sent_count' => $sentCount,
                'errors' => $errors,
                'summary' => $summary,
            ];
        }

        return [
            'success' => false,
            'skipped' => false,
            'sent_count' => 0,
            'error' => implode(' | ', $errors),
            'summary' => $summary,
        ];
    }
}
