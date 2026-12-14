<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/student_auth.php';

header('Content-Type: application/json; charset=utf-8');

if (!is_student_logged_in()) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'results' => []]);
    exit;
}

$s = current_student();
$studentId = (int)$s['id'];
$batchId = $s['joined_batch_id'] ?? null;
$q = trim($_GET['q'] ?? '');

if (mb_strlen($q, 'UTF-8') < 2) {
    echo json_encode(['ok' => true, 'results' => []]);
    exit;
}

$like = '%' . $q . '%';
$results = [];

try {
    $pdo = db();

    // 1. Search Notices
    $stmtN = $pdo->prepare("
        SELECT id, title, content, created_at
        FROM student_notices
        WHERE (batch_id IS NULL OR batch_id = ?)
          AND (title LIKE ? OR content LIKE ?)
        ORDER BY id DESC
        LIMIT 5
    ");
    $stmtN->execute([$batchId, $like, $like]);
    foreach ($stmtN->fetchAll(PDO::FETCH_ASSOC) as $n) {
        $results[] = [
            'type' => 'સૂચના',
            'icon' => 'bi-bell-fill',
            'title' => $n['title'],
            'sub' => date('d M, Y', strtotime($n['created_at'])) . ' • ' . mb_strimwidth(strip_tags($n['content']), 0, 55, '...', 'UTF-8'),
            'url' => '/public/student/notices.php'
        ];
    }

    // 2. Search Payments
    $stmtP = $pdo->prepare("
        SELECT id, receipt_no, amount, stage, payment_date
        FROM payments
        WHERE student_id = ?
          AND (receipt_no LIKE ? OR stage LIKE ? OR CAST(amount AS CHAR) LIKE ?)
        ORDER BY payment_date DESC
        LIMIT 5
    ");
    $stmtP->execute([$studentId, $like, $like, $like]);
    foreach ($stmtP->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $results[] = [
            'type' => 'ફી / પહોંચ',
            'icon' => 'bi-receipt',
            'title' => '₹' . number_format((float)$p['amount']) . (!empty($p['receipt_no']) ? ' (' . $p['receipt_no'] . ')' : ''),
            'sub' => date('d M, Y', strtotime($p['payment_date'])) . ' • ' . ($p['stage'] ?: 'Payment'),
            'url' => '/public/student/fees.php'
        ];
    }

    // 3. Search Leave / Extension Requests
    $stmtR = $pdo->prepare("
        SELECT id, leave_type, reason, start_date, status
        FROM student_leave_requests
        WHERE student_id = ?
          AND (reason LIKE ? OR leave_type LIKE ? OR status LIKE ?)
        ORDER BY created_at DESC
        LIMIT 5
    ");
    $stmtR->execute([$studentId, $like, $like, $like]);
    foreach ($stmtR->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $results[] = [
            'type' => 'અરજી',
            'icon' => 'bi-calendar2-check',
            'title' => mb_strimwidth($r['reason'], 0, 48, '...', 'UTF-8'),
            'sub' => date('d M, Y', strtotime($r['start_date'])) . ' • ' . ucfirst($r['status']),
            'url' => '/public/student/requests.php'
        ];
    }
} catch (Throwable $e) {
    // Return partial or empty results gracefully
}

echo json_encode(['ok' => true, 'results' => $results], JSON_UNESCAPED_UNICODE);
