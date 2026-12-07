<?php
/**
 * Daily Student WhatsApp Reminders Cron Endpoint
 * Runs 2nd Due Fee Reminders and 3-Days-Left Course Extension Reminders.
 * Supports CLI (`php api/student_reminders_cron.php`) and HTTP (`?key=<API_SECRET_KEY>`).
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/services/StudentReminderService.php';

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

$date = $isCli
    ? date('Y-m-d')
    : trim((string)($_GET['date'] ?? $_POST['date'] ?? date('Y-m-d')));

try {
    $result = StudentReminderService::runDailyReminders($date);
    echo json_encode($result, JSON_UNESCAPED_UNICODE) . ($isCli ? PHP_EOL : '');
} catch (Throwable $e) {
    if (!$isCli) {
        http_response_code(500);
    }
    echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE) . ($isCli ? PHP_EOL : '');
}
