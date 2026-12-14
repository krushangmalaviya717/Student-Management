<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/student_auth.php';
require_once __DIR__ . '/../../includes/services/LearningService.php';

if (!is_student_logged_in()) {
    http_response_code(403);
    exit('Forbidden');
}

LearningService::ensureSchema();
$id = (int)($_GET['id'] ?? 0);
$stmt = db()->prepare("SELECT * FROM learning_materials WHERE id = ? AND is_active = 1 LIMIT 1");
$stmt->execute([$id]);
$mat = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$mat) {
    http_response_code(404);
    exit('Not found');
}

$fullPath = __DIR__ . '/../../' . $mat['file_path'];
if (!is_file($fullPath)) {
    http_response_code(404);
    exit('File missing');
}

$ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
$mimeMap = [
    'pdf' => 'application/pdf',
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png' => 'image/png',
    'webp' => 'image/webp',
];
$mime = $mimeMap[$ext] ?? 'application/octet-stream';

header('Content-Type: ' . $mime);
header('Content-Disposition: inline; filename="protected_material.' . $ext . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Content-Length: ' . filesize($fullPath));
readfile($fullPath);
exit;
