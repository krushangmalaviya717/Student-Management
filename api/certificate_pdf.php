<?php
/**
 * Public HMAC-Signed Certificate PDF Endpoint
 * Used by Meta WhatsApp Cloud API (document template header) and direct downloads.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/student_auth.php';
require_once __DIR__ . '/../includes/services/CertificatePdfService.php';

$studentId = (int)($_GET['id'] ?? 0);
$sig = trim((string)($_GET['sig'] ?? ''));

$isAuthorized = false;
if (CertificatePdfService::verifySignature($studentId, $sig)) {
    $isAuthorized = true;
} elseif (function_exists('is_logged_in') && is_logged_in() && $studentId > 0) {
    $isAuthorized = true;
} elseif (function_exists('is_student_logged_in') && is_student_logged_in()) {
    $st = current_student();
    if ($st && (int)$st['id'] === $studentId) {
        $isAuthorized = true;
    }
}

if (!$isAuthorized) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Invalid or unauthorized certificate link.';
    exit;
}

try {
    $pdfBytes = CertificatePdfService::generateForStudent($studentId);
    $filename = 'Certificate_' . str_pad((string)$studentId, 5, '0', STR_PAD_LEFT) . '.pdf';
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($pdfBytes));
    header('Cache-Control: private, max-age=3600');
    echo $pdfBytes;
} catch (Throwable $e) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Certificate not available.';
}
