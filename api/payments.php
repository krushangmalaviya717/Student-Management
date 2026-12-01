<?php
/**
 * REST API: /api/payments.php
 */
require_once __DIR__ . '/ApiAuth.php';
require_once __DIR__ . '/../includes/services/PaymentService.php';

$user = ApiAuth::requirePermission('payments.history');
$method = $_SERVER['REQUEST_METHOD'];

try {
    if ($method === 'GET') {
        if (isset($_GET['action']) && $_GET['action'] === 'student_ledger') {
            $studentId = (int)($_GET['student_id'] ?? 0);
            if ($studentId <= 0) {
                ApiResponse::error('Valid student_id is required', 400);
            }
            $st = db()->prepare("SELECT id, name, form_no, registration_no, student_mobile FROM students WHERE id = ?");
            $st->execute([$studentId]);
            $student = $st->fetch();
            if (!$student) {
                ApiResponse::error('Student not found', 404);
            }
            $ledger = PaymentService::getStudentFeeLedger($studentId);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success' => true,
                'student_id' => (int)$student['id'],
                'student_name' => $student['name'],
                'registration_no' => $student['registration_no'] ?: $student['form_no'],
                'phone' => $student['student_mobile'],
                'total_course_fee' => $ledger['total_course_fee'],
                'total_fee_overall' => $ledger['total_fee_overall'],
                'total_paid' => $ledger['total_paid_overall'],
                'total_due' => $ledger['total_due_overall'],
                'stages' => $ledger['stages'],
            ]);
            exit;
        } elseif (isset($_GET['metrics'])) {
            $metrics = PaymentService::getPaymentMetrics();
            ApiResponse::json($metrics, 200, 'Payment metrics fetched');
        } else {
            $filters = [
                'stage' => $_GET['stage'] ?? '',
                'method' => $_GET['method'] ?? '',
                'search' => $_GET['search'] ?? '',
                'limit' => (int)($_GET['limit'] ?? 100),
            ];
            $payments = PaymentService::getPayments($filters);
            ApiResponse::json([
                'count' => count($payments),
                'payments' => $payments
            ], 200, 'Payments fetched');
        }
    } elseif ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
        $studentId = (int)($input['student_id'] ?? 0);
        $stage = $input['stage'] ?? '';
        $amount = (float)($input['amount'] ?? 0);
        $paymentMethod = $input['method'] ?? 'cash';
        $refNo = $input['reference_no'] ?? null;
        $extId = !empty($input['extension_id']) ? (int)$input['extension_id'] : null;

        if ($studentId <= 0 || empty($stage) || $amount <= 0) {
            ApiResponse::error('student_id, stage, and valid amount are required', 400);
        }

        $paymentId = PaymentService::recordPayment(
            $studentId,
            $stage,
            $amount,
            $paymentMethod,
            $refNo,
            (int)$user['id'],
            $extId
        );

        ApiResponse::json(['payment_id' => $paymentId], 201, 'Payment recorded successfully');
    } else {
        ApiResponse::error('Method not allowed', 405);
    }
} catch (Throwable $e) {
    ApiResponse::error($e->getMessage(), 400);
}
