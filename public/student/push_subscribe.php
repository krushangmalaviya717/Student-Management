<?php
/**
 * Student Web Push Subscription Endpoint
 * GET  -> returns VAPID public key
 * POST -> saves or removes browser PushSubscription for current student
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/student_auth.php';
require_once __DIR__ . '/../../includes/services/WebPushService.php';

header('Content-Type: application/json; charset=utf-8');

$student = current_student();
if (!$student) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

$studentId = (int)$student['id'];

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        echo json_encode([
            'success' => true,
            'publicKey' => WebPushService::getPublicKey(),
        ]);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $raw = file_get_contents('php://input');
        $data = json_decode((string)$raw, true);
        if (!is_array($data)) {
            $data = $_POST;
        }

        $action = $data['action'] ?? 'subscribe';
        $sub = $data['subscription'] ?? $data;

        if ($action === 'unsubscribe' && !empty($sub['endpoint'])) {
            WebPushService::deleteSubscriptionByEndpoint((string)$sub['endpoint']);
            echo json_encode(['success' => true, 'unsubscribed' => true]);
            exit;
        }

        WebPushService::saveSubscription(
            $studentId,
            $sub,
            (string)($_SERVER['HTTP_USER_AGENT'] ?? '')
        );

        echo json_encode(['success' => true, 'subscribed' => true]);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
