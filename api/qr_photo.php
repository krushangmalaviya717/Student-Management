<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');

$pdo = db();
$pdo->exec("
    CREATE TABLE IF NOT EXISTS qr_photo_sessions (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        token VARCHAR(64) NOT NULL UNIQUE,
        created_by INT UNSIGNED DEFAULT NULL,
        status ENUM('pending','uploaded','consumed') NOT NULL DEFAULT 'pending',
        image_data MEDIUMTEXT DEFAULT NULL,
        expires_at DATETIME NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_qr_expires (expires_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

// Opportunistic cleanup of expired/consumed sessions
try {
    $pdo->exec("DELETE FROM qr_photo_sessions WHERE expires_at < DATE_SUB(NOW(), INTERVAL 1 HOUR)");
} catch (Throwable $e) {
    // Ignore cleanup errors
}

$action = $_REQUEST['action'] ?? '';

try {
    if ($action === 'create') {
        require_login();
        require_permission('students.create');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            throw new RuntimeException('Invalid request method.');
        }

        $token = bin2hex(random_bytes(16));
        $userId = (int)(current_user()['id'] ?? 0);
        $pdo->prepare("
            INSERT INTO qr_photo_sessions (token, created_by, status, expires_at)
            VALUES (?, ?, 'pending', DATE_ADD(NOW(), INTERVAL 10 MINUTE))
        ")->execute([$token, $userId ?: null]);

        $uploadUrl = url('public/qr_photo_upload.php?token=' . urlencode($token));
        echo json_encode([
            'success' => true,
            'token' => $token,
            'upload_url' => $uploadUrl,
            'expires_in' => 600,
        ]);
        exit;
    }

    if ($action === 'poll') {
        require_login();
        require_permission('students.create');
        $token = trim((string)($_GET['token'] ?? ''));
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            throw new InvalidArgumentException('Invalid QR session token.');
        }

        $stmt = $pdo->prepare("
            SELECT id, status, image_data, (expires_at < NOW()) AS is_expired
            FROM qr_photo_sessions
            WHERE token = ?
            LIMIT 1
        ");
        $stmt->execute([$token]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row || !empty($row['is_expired'])) {
            echo json_encode(['success' => true, 'status' => 'expired']);
            exit;
        }

        if ($row['status'] === 'uploaded' && !empty($row['image_data'])) {
            $pdo->prepare("UPDATE qr_photo_sessions SET status = 'consumed' WHERE id = ?")->execute([$row['id']]);
            echo json_encode([
                'success' => true,
                'status' => 'uploaded',
                'image_data' => $row['image_data'],
            ]);
            exit;
        }

        echo json_encode(['success' => true, 'status' => $row['status']]);
        exit;
    }

    if ($action === 'upload') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            throw new RuntimeException('Invalid request method.');
        }
        $token = trim((string)($_POST['token'] ?? ''));
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            throw new InvalidArgumentException('Invalid or expired QR link.');
        }

        $stmt = $pdo->prepare("
            SELECT id, status, (expires_at < NOW()) AS is_expired
            FROM qr_photo_sessions
            WHERE token = ?
            LIMIT 1
        ");
        $stmt->execute([$token]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || !empty($row['is_expired'])) {
            throw new RuntimeException('This QR code has expired. Please generate a new QR on the laptop.');
        }
        if ($row['status'] === 'consumed') {
            throw new RuntimeException('This QR code was already used.');
        }

        $imageData = trim((string)($_POST['image_data'] ?? ''));
        if ($imageData !== '') {
            if (!preg_match('#^data:image/(jpeg|jpg|png|webp);base64,([A-Za-z0-9+/=]+)$#i', $imageData, $m)) {
                throw new InvalidArgumentException('Unsupported image format. Please upload JPG or PNG.');
            }
            $raw = base64_decode($m[2], true);
            if ($raw === false || strlen($raw) > 5 * 1024 * 1024) {
                throw new InvalidArgumentException('Image is too large (max 5 MB).');
            }
            if (@getimagesizefromstring($raw) === false) {
                throw new InvalidArgumentException('Invalid image file.');
            }
        } elseif (!empty($_FILES['photo']['tmp_name']) && $_FILES['photo']['error'] === UPLOAD_ERR_OK) {
            $raw = file_get_contents($_FILES['photo']['tmp_name']);
            if ($raw === false || strlen($raw) > 5 * 1024 * 1024) {
                throw new InvalidArgumentException('Image is too large (max 5 MB).');
            }
            $info = @getimagesizefromstring($raw);
            if ($info === false || empty($info['mime']) || strpos($info['mime'], 'image/') !== 0) {
                throw new InvalidArgumentException('Invalid image file.');
            }
            $imageData = 'data:' . $info['mime'] . ';base64,' . base64_encode($raw);
        } else {
            throw new InvalidArgumentException('Please select or capture a photo first.');
        }

        $pdo->prepare("UPDATE qr_photo_sessions SET status = 'uploaded', image_data = ? WHERE id = ?")
            ->execute([$imageData, $row['id']]);

        echo json_encode(['success' => true, 'message' => 'Photo sent to laptop!']);
        exit;
    }

    throw new InvalidArgumentException('Unknown action.');
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
