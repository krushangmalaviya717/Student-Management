<?php
/**
 * Daily 7:10 PM IST Closing Report Cron Endpoint
 * Supports both CLI (`php api/daily_report_cron.php`) and HTTP (`?key=<API_SECRET_KEY>`).
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/services/DailyReportService.php';

$isCli = (PHP_SAPI === 'cli');

if (!$isCli) {
    header('Content-Type: application/json; charset=utf-8');
    $providedKey = trim((string)($_GET['key'] ?? $_POST['key'] ?? $_SERVER['HTTP_X_API_KEY'] ?? ''));
    $hasValidKey = ($providedKey !== '' && hash_equals(API_SECRET_KEY, $providedKey));
    $hasSession = function_exists('is_logged_in') && is_logged_in();
    if (!$hasValidKey && !$hasSession) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Unauthorized cron key']);
        exit;
    }
}

$force = $isCli
    ? in_array('--force', $argv ?? [], true)
    : (($_GET['force'] ?? $_POST['force'] ?? '0') === '1');

$date = $isCli
    ? date('Y-m-d')
    : trim((string)($_GET['date'] ?? $_POST['date'] ?? date('Y-m-d')));

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    $date = date('Y-m-d');
}

// In automatic (non-forced) mode, only send at or after 19:10 IST (7:10 PM)
$currentHm = date('H:i');
if (!$force && $currentHm < '19:10') {
    $out = [
        'success' => true,
        'skipped' => true,
        'message' => "Current IST time is {$currentHm}; waiting until 19:10 IST.",
    ];
    echo json_encode($out, JSON_UNESCAPED_UNICODE) . ($isCli ? PHP_EOL : '');
    exit;
}

try {
    $result = DailyReportService::sendDailyReportToAdmins($date, $force);
    $output = [
        'success' => (bool)($result['success'] ?? false),
        'skipped' => (bool)($result['skipped'] ?? false),
        'date' => $date,
        'time_ist' => date('Y-m-d H:i:s'),
        'sent_count' => $result['sent_count'] ?? 0,
        'message' => $result['message'] ?? null,
        'error' => $result['error'] ?? null,
    ];
    if (!$output['success'] && !$isCli) {
        http_response_code(500);
    }
    echo json_encode($output, JSON_UNESCAPED_UNICODE) . ($isCli ? PHP_EOL : '');
} catch (Throwable $e) {
    if (!$isCli) {
        http_response_code(500);
    }
    echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE) . ($isCli ? PHP_EOL : '');
}
