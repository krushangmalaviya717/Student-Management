<?php
/**
 * WhatsAppService
 * Sends automated WhatsApp OTP & fee approval notifications via Meta WhatsApp Cloud API
 * to 2 configured admin/owner numbers, and verifies submitted OTPs.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../functions.php';

class WhatsAppService
{
    private static bool $rateTableReady = false;

    /**
     * Ensure otp_rate_limits table exists (idempotent, once per request)
     */
    private static function ensureRateLimitTable(PDO $pdo): void
    {
        if (self::$rateTableReady) {
            return;
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS otp_rate_limits (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            rate_key VARCHAR(128) NOT NULL,
            attempts INT UNSIGNED NOT NULL DEFAULT 1,
            window_start DATETIME NOT NULL,
            locked_until DATETIME DEFAULT NULL,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_rate_key (rate_key),
            INDEX idx_locked_until (locked_until)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        self::$rateTableReady = true;
    }

    /**
     * Get client IP address safely
     */
    public static function getClientIp(): string
    {
        return substr(trim((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0')), 0, 45);
    }

    /**
     * Check if a rate limit key is currently locked out; returns remaining seconds (0 if not locked).
     */
    public static function getLockoutRemaining(string $rateKey): int
    {
        $pdo = db();
        self::ensureRateLimitTable($pdo);
        $stmt = $pdo->prepare("
            SELECT GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), locked_until)) AS rem
            FROM otp_rate_limits
            WHERE rate_key = ? AND locked_until IS NOT NULL AND locked_until > NOW()
            LIMIT 1
        ");
        $stmt->execute([$rateKey]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * Enforce a sliding-window send quota (throws RuntimeException if exceeded).
     */
    public static function consumeSendQuota(string $rateKey, int $maxRequests, int $windowSeconds, int $lockoutSeconds, string $errorMessage): void
    {
        $rem = self::getLockoutRemaining($rateKey);
        if ($rem > 0) {
            throw new RuntimeException(str_replace('{wait}', (string)$rem, $errorMessage));
        }

        $pdo = db();
        self::ensureRateLimitTable($pdo);

        $stmt = $pdo->prepare("
            SELECT attempts, TIMESTAMPDIFF(SECOND, window_start, NOW()) AS elapsed
            FROM otp_rate_limits
            WHERE rate_key = ?
            LIMIT 1
        ");
        $stmt->execute([$rateKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row || (int)$row['elapsed'] >= $windowSeconds) {
            $pdo->prepare("
                INSERT INTO otp_rate_limits (rate_key, attempts, window_start, locked_until)
                VALUES (?, 1, NOW(), NULL)
                ON DUPLICATE KEY UPDATE attempts = 1, window_start = NOW(), locked_until = NULL
            ")->execute([$rateKey]);
            return;
        }

        $newAttempts = (int)$row['attempts'] + 1;
        if ($newAttempts > $maxRequests) {
            $pdo->prepare("
                UPDATE otp_rate_limits
                SET attempts = ?, locked_until = DATE_ADD(NOW(), INTERVAL ? SECOND)
                WHERE rate_key = ?
            ")->execute([$newAttempts, $lockoutSeconds, $rateKey]);
            throw new RuntimeException(str_replace('{wait}', (string)$lockoutSeconds, $errorMessage));
        }

        $pdo->prepare("UPDATE otp_rate_limits SET attempts = ? WHERE rate_key = ?")
            ->execute([$newAttempts, $rateKey]);
    }

    /**
     * Record a failed verification attempt; locks out after $maxFailures for $lockoutSeconds.
     * Returns true if the key just got locked out.
     */
    public static function recordVerifyFailure(string $rateKey, int $maxFailures = 5, int $windowSeconds = 300, int $lockoutSeconds = 300): bool
    {
        $pdo = db();
        self::ensureRateLimitTable($pdo);

        $stmt = $pdo->prepare("
            SELECT attempts, TIMESTAMPDIFF(SECOND, window_start, NOW()) AS elapsed
            FROM otp_rate_limits
            WHERE rate_key = ?
            LIMIT 1
        ");
        $stmt->execute([$rateKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row || (int)$row['elapsed'] >= $windowSeconds) {
            $pdo->prepare("
                INSERT INTO otp_rate_limits (rate_key, attempts, window_start, locked_until)
                VALUES (?, 1, NOW(), NULL)
                ON DUPLICATE KEY UPDATE attempts = 1, window_start = NOW(), locked_until = NULL
            ")->execute([$rateKey]);
            return false;
        }

        $newAttempts = (int)$row['attempts'] + 1;
        if ($newAttempts >= $maxFailures) {
            $pdo->prepare("
                UPDATE otp_rate_limits
                SET attempts = 0, locked_until = DATE_ADD(NOW(), INTERVAL ? SECOND)
                WHERE rate_key = ?
            ")->execute([$lockoutSeconds, $rateKey]);
            return true;
        }

        $pdo->prepare("UPDATE otp_rate_limits SET attempts = ? WHERE rate_key = ?")
            ->execute([$newAttempts, $rateKey]);
        return false;
    }

    /**
     * Clear rate limit state after successful verification.
     */
    public static function clearRateLimit(string $rateKey): void
    {
        $pdo = db();
        self::ensureRateLimitTable($pdo);
        $pdo->prepare("DELETE FROM otp_rate_limits WHERE rate_key = ?")->execute([$rateKey]);
    }

    /**
     * Normalize a phone number for Meta WhatsApp API (digits only, prepend 91 if 10 digits)
     */
    public static function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);
        if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = '91' . substr($digits, 1);
        } elseif (strlen($digits) === 10) {
            $digits = '91' . $digits;
        }
        return $digits;
    }

    /**
     * Mask phone number for safe UI display (e.g. ******4321)
     */
    public static function maskPhone(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);
        if (strlen($digits) <= 4) {
            return $digits;
        }
        return str_repeat('*', max(4, strlen($digits) - 4)) . substr($digits, -4);
    }

    /**
     * Get configured WhatsApp API settings & admin numbers.
     * API credentials (Phone Number ID, Access Token, Templates) are read from .env.
     * Admin notification numbers & enable toggle are read from Settings UI (DB).
     */
    public static function getConfig(): array
    {
        $dbEnabled = get_setting('wa_otp_enabled', null);
        $dbMobile1 = trim((string)get_setting('wa_otp_mobile_1', ''));
        $dbMobile2 = trim((string)get_setting('wa_otp_mobile_2', ''));

        $envToken = trim((string)env('WA_ACCESS_TOKEN', ''));
        if ($envToken === '') {
            $envToken = trim((string)env('WHATSAPP_OTP', ''));
        }

        $templateName = trim((string)env('WA_TEMPLATE_NAME', ''));
        $feeTemplateName = trim((string)env('WA_FEE_TEMPLATE_NAME', ''));
        $studentTemplateName = trim((string)env('WA_STUDENT_TEMPLATE_NAME', ''));
        $studentTemplateIsAuth = (string)env('WA_STUDENT_TEMPLATE_IS_AUTH', '0') === '1';
        $templateIsAuthEnv = env('WA_TEMPLATE_IS_AUTH', null);
        $templateIsAuth = $templateIsAuthEnv !== null
            ? (string)$templateIsAuthEnv === '1'
            : ($templateName !== '' && $templateName === $studentTemplateName && $studentTemplateIsAuth);

        return [
            'enabled' => $dbEnabled !== null ? $dbEnabled === '1' : (env('WA_OTP_ENABLED', '1') === '1'),
            'phone_number_id' => trim((string)env('WA_PHONE_NUMBER_ID', '')),
            'access_token' => $envToken,
            'api_version' => trim((string)env('WA_API_VERSION', 'v21.0')) ?: 'v21.0',
            'template_name' => $templateName,
            'fee_template_name' => $feeTemplateName,
            'template_lang' => trim((string)env('WA_TEMPLATE_LANG', 'en')) ?: 'en',
            'template_is_auth' => $templateIsAuth,
            'student_template_name' => $studentTemplateName,
            'student_template_lang' => trim((string)env('WA_STUDENT_TEMPLATE_LANG', 'en')) ?: 'en',
            'student_template_is_auth' => $studentTemplateIsAuth,
            'mobile_1' => $dbMobile1 !== '' ? $dbMobile1 : trim((string)env('WA_OTP_MOBILE_1', '')),
            'mobile_2' => $dbMobile2 !== '' ? $dbMobile2 : trim((string)env('WA_OTP_MOBILE_2', '')),
        ];
    }

    /**
     * Send a single message via Meta WhatsApp Cloud API
     */
    public static function sendMetaMessage(string $toPhone, array $payload, array $config): array
    {
        $normalized = self::normalizePhone($toPhone);
        if (strlen($normalized) < 11) {
            return ['success' => false, 'error' => "Invalid mobile number: {$toPhone}"];
        }

        if ($config['phone_number_id'] === '' || $config['access_token'] === '') {
            return ['success' => false, 'error' => 'WA_PHONE_NUMBER_ID or WA_ACCESS_TOKEN is not configured in .env file.'];
        }

        $url = "https://graph.facebook.com/{$config['api_version']}/{$config['phone_number_id']}/messages";
        $body = array_merge([
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $normalized,
        ], $payload);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $config['access_token'],
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
        ]);

        $responseRaw = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($curlErr) {
            return ['success' => false, 'error' => "Network error: {$curlErr}"];
        }

        $decoded = json_decode((string)$responseRaw, true);
        if ($httpCode >= 200 && $httpCode < 300 && !empty($decoded['messages'][0]['id'])) {
            return [
                'success' => true,
                'message_id' => $decoded['messages'][0]['id'],
                'error' => null,
            ];
        }

        $apiError = $decoded['error']['message'] ?? "HTTP {$httpCode}: Unknown Meta API error";
        return ['success' => false, 'error' => $apiError];
    }

    /**
     * Generate a 6-digit OTP, store it in DB, and send with full fee details to both admin numbers
     */
    public static function sendOtpToAdmins(array $details, int $requestedBy): array
    {
        $config = self::getConfig();

        $recipients = [];
        if ($config['mobile_1'] !== '') {
            $recipients[] = $config['mobile_1'];
        }
        if ($config['mobile_2'] !== '' && self::normalizePhone($config['mobile_2']) !== self::normalizePhone($config['mobile_1'])) {
            $recipients[] = $config['mobile_2'];
        }

        if (empty($recipients)) {
            throw new RuntimeException('Please configure at least one Admin WhatsApp number in Settings.');
        }

        $otpCode = (string)random_int(100000, 999999);
        $context = $details['context'] ?? 'payment';
        if (!in_array($context, ['payment', 'manual_receipt', 'delete_payment'], true)) {
            $context = 'payment';
        }

        $studentName = trim((string)($details['student_name'] ?? 'Student'));
        $studentMobile = trim((string)($details['student_mobile'] ?? ''));
        $amount = (float)($details['amount'] ?? 0);
        $amountFormatted = '₹' . number_format($amount, 2);
        $stageLabel = trim((string)($details['stage_label'] ?? 'Course Fee'));
        $method = strtoupper(trim((string)($details['method'] ?? 'CASH')));
        $refNo = trim((string)($details['reference_no'] ?? ''));
        $collectorName = trim((string)($details['collector_name'] ?? 'Admin'));
        $extraNote = trim((string)($details['notes'] ?? ''));
        $batchName = trim((string)($details['batch_name'] ?? ''));
        $dueAmount = isset($details['remaining_amount']) && is_numeric($details['remaining_amount']) ? '₹' . number_format((float)$details['remaining_amount'], 2) : '';

        $pdo = db();

        // Rate limiting: 60-second resend cooldown per user + max 20 requests per 15 minutes (5-min lockout)
        $cdStmt = $pdo->prepare("
            SELECT TIMESTAMPDIFF(SECOND, created_at, NOW()) AS elapsed
            FROM payment_otps
            WHERE requested_by = ?
            ORDER BY id DESC LIMIT 1
        ");
        $cdStmt->execute([$requestedBy]);
        $lastElapsed = $cdStmt->fetchColumn();
        if ($lastElapsed !== false && (int)$lastElapsed >= 0 && (int)$lastElapsed < 60) {
            $wait = 60 - (int)$lastElapsed;
            throw new RuntimeException("Please wait {$wait} second(s) before requesting another WhatsApp OTP.");
        }

        self::consumeSendQuota(
            'pay_otp_send_user_' . $requestedBy,
            20,
            900,
            300,
            'Too many OTP requests (20 in 15 minutes). Please wait 5 minutes before requesting another OTP.'
        );

        // Expire previous pending OTPs requested by this user to keep table clean
        $pdo->prepare("UPDATE payment_otps SET status = 'expired' WHERE requested_by = ? AND status = 'pending'")
            ->execute([$requestedBy]);

        // Save new OTP (valid for 5 minutes)
        $stmt = $pdo->prepare("
            INSERT INTO payment_otps (
                otp_code, context, student_name, amount, stage_label, method,
                details_json, sent_to_1, sent_to_2, status, requested_by, expires_at
            ) VALUES (
                ?, ?, ?, ?, ?, ?,
                ?, ?, ?, 'pending', ?, DATE_ADD(NOW(), INTERVAL 5 MINUTE)
            )
        ");
        $stmt->execute([
            $otpCode,
            $context,
            $studentName,
            $amount,
            $stageLabel,
            $method,
            json_encode($details, JSON_UNESCAPED_UNICODE),
            $recipients[0] ?? null,
            $recipients[1] ?? null,
            $requestedBy
        ]);
        $otpId = (int)$pdo->lastInsertId();

        // Build full readable English details string for Owner WhatsApp notification
        $summaryLine = "{$stageLabel} | {$method}" . ($refNo !== '' ? " (Ref: {$refNo})" : '') . " | By: {$collectorName}";
        if ($extraNote !== '') {
            $summaryLine .= " | {$extraNote}";
        }

        // -------------------------------------------------------------
        // MESSAGE 1: Full Fee Details Notification
        // -------------------------------------------------------------
        $detailsTextBody = "📋 *FEE PAYMENT APPROVAL REQUEST*\n"
            . "----------------------------------------\n"
            . "• Student Name: {$studentName}\n"
            . ($studentMobile !== '' ? "• Student Mobile: {$studentMobile}\n" : '')
            . "• Amount to Register: *{$amountFormatted}*\n"
            . "• Fee Type: {$stageLabel}\n"
            . "• Payment Mode: {$method}" . ($refNo !== '' ? " (Ref: {$refNo})" : "") . "\n"
            . ($dueAmount !== '' ? "• Remaining Balance: {$dueAmount}\n" : '')
            . ($batchName !== '' ? "• Batch Time: {$batchName}\n" : '')
            . ($extraNote !== '' ? "• Note / Particulars: {$extraNote}\n" : '')
            . "• Entered By Staff: {$collectorName}\n"
            . "• Time: " . date('d-M-Y, h:i A') . "\n"
            . "----------------------------------------\n"
            . "⚠️ Please review the fee details above. Your approval OTP is arriving in the next message.";

        $detailsPayload = [
            'type' => 'text',
            'text' => [
                'preview_url' => false,
                'body' => $detailsTextBody,
            ],
        ];

        // If user configured a custom Utility template for fee details, support it optionally
        if (!empty($config['fee_template_name'])) {
            $detailsPayload = [
                'type' => 'template',
                'template' => [
                    'name' => $config['fee_template_name'],
                    'language' => ['code' => $config['template_lang']],
                    'components' => [
                        [
                            'type' => 'body',
                            'parameters' => [
                                ['type' => 'text', 'text' => $studentName],
                                ['type' => 'text', 'text' => $studentMobile ?: 'N/A'],
                                ['type' => 'text', 'text' => $amountFormatted],
                                ['type' => 'text', 'text' => $stageLabel],
                                ['type' => 'text', 'text' => $method],
                                ['type' => 'text', 'text' => $dueAmount ?: 'N/A'],
                                ['type' => 'text', 'text' => $collectorName],
                            ],
                        ],
                    ],
                ],
            ];
        }

        $authTemplateName = trim((string)env('WA_STUDENT_TEMPLATE_NAME', 'otp_verificatio'));

        // -------------------------------------------------------------
        // MESSAGE 1: Official Meta Fee Details Template (fee_approval_otp)
        // -------------------------------------------------------------
        $feeDetailsPayload = [
            'type' => 'template',
            'template' => [
                'name' => 'fee_approval_otp',
                'language' => ['code' => $config['template_lang']],
                'components' => [
                    [
                        'type' => 'body',
                        'parameters' => [
                            ['type' => 'text', 'text' => $studentName],
                            ['type' => 'text', 'text' => $studentMobile ?: 'N/A'],
                            ['type' => 'text', 'text' => $amountFormatted],
                            ['type' => 'text', 'text' => $stageLabel],
                            ['type' => 'text', 'text' => $method . ($refNo !== '' ? " (Ref: {$refNo})" : '')],
                            ['type' => 'text', 'text' => $dueAmount ?: 'N/A'],
                            ['type' => 'text', 'text' => $batchName ?: 'Regular'],
                            ['type' => 'text', 'text' => $collectorName],
                            ['type' => 'text', 'text' => date('d-M-Y, h:i A')],
                        ],
                    ],
                ],
            ],
        ];

        // -------------------------------------------------------------
        // MESSAGE 2: Official Meta Authentication OTP Template (otp_verificatio)
        // -------------------------------------------------------------
        $otpPayload = [
            'type' => 'template',
            'template' => [
                'name' => $authTemplateName,
                'language' => ['code' => 'en'],
                'components' => [
                    [
                        'type' => 'body',
                        'parameters' => [
                            ['type' => 'text', 'text' => $otpCode],
                        ],
                    ],
                    [
                        'type' => 'button',
                        'sub_type' => 'url',
                        'index' => '0',
                        'parameters' => [
                            ['type' => 'text', 'text' => $otpCode],
                        ],
                    ],
                ],
            ],
        ];

        $sentCount = 0;
        $errors = [];
        $maskedNumbers = [];

        foreach ($recipients as $phone) {
            $maskedNumbers[] = self::maskPhone($phone);

            // Step 1: Send the Newly Approved Official Fee Details Template (fee_approval_otp)
            $resFee = self::sendMetaMessage($phone, $feeDetailsPayload, $config);

            // Step 2: Send the Official Meta OTP Template (otp_verificatio) with Copy-Code button
            $resOtp = self::sendMetaMessage($phone, $otpPayload, $config);
            if ($resOtp['success'] || $resFee['success']) {
                $sentCount++;
            } else {
                $errors[] = self::maskPhone($phone) . ': ' . ($resOtp['error'] ?: $resFee['error']);
            }
        }

        if ($sentCount === 0) {
            $pdo->prepare("UPDATE payment_otps SET status = 'expired' WHERE id = ?")->execute([$otpId]);
            throw new RuntimeException('Failed to send WhatsApp OTP: ' . implode(' | ', $errors));
        }

        return [
            'success' => true,
            'otp_id' => $otpId,
            'sent_count' => $sentCount,
            'masked_numbers' => $maskedNumbers,
            'warnings' => $errors,
        ];
    }

    /**
     * Verify a 6-digit WhatsApp OTP (marks it verified if valid & unexpired)
     */
    public static function verifyOtp(string $code): bool
    {
        $code = trim($code);
        if ($code === '' || !preg_match('/^\d{6}$/', $code)) {
            return false;
        }

        $pdo = db();
        $stmt = $pdo->prepare("
            SELECT id FROM payment_otps
            WHERE otp_code = ? AND status = 'pending' AND expires_at >= NOW()
            ORDER BY id DESC LIMIT 1
        ");
        $stmt->execute([$code]);
        $otpId = $stmt->fetchColumn();

        if (!$otpId) {
            return false;
        }

        $pdo->prepare("UPDATE payment_otps SET status = 'verified', verified_at = NOW() WHERE id = ?")
            ->execute([$otpId]);

        return true;
    }

    /**
     * Send student login OTP directly via Meta WhatsApp Cloud API
     */
    public static function sendStudentLoginOtp(string $toPhone, string $otpCode, string $studentName = ''): array
    {
        $config = self::getConfig();
        if (!$config['enabled']) {
            return ['success' => false, 'error' => 'disabled', 'message' => 'WhatsApp OTP is disabled in Settings.'];
        }
        if ($config['phone_number_id'] === '' || $config['access_token'] === '') {
            return ['success' => false, 'error' => 'not_configured', 'message' => 'WhatsApp Meta API credentials are not configured in .env yet.'];
        }

        if ($config['student_template_name'] !== '') {
            $payload = self::buildOtpTemplatePayload($config, $otpCode);
        } else {
            $greeting = $studentName !== '' ? "નમસ્તે {$studentName}," : "નમસ્તે,";

            $textBody = "🔐 *Devangi Classes - Student Login*\n"
                . "----------------------------------------\n"
                . "{$greeting}\n"
                . "તમારો સ્ટુડન્ટ પોર્ટલ લોગિન OTP છે: *{$otpCode}*\n\n"
                . "⏱️ આ OTP 5 મિનિટ માટે માન્ય છે.\n"
                . "સુરક્ષા માટે આ OTP કોઈની પણ સાથે શેર કરશો નહીં.\n"
                . "----------------------------------------\n"
                . "Devangi Sewing Classes Surat";

            $payload = [
                'type' => 'text',
                'text' => [
                    'preview_url' => false,
                    'body' => $textBody,
                ],
            ];
        }

        return self::dispatchLoginOtpPayload($toPhone, $payload, $config, 'student_login_otp');
    }

    /**
     * Send Super Admin login OTP directly via Meta WhatsApp Cloud API
     */
    public static function sendSuperAdminLoginOtp(string $toPhone, string $otpCode, string $adminName = 'Super Admin'): array
    {
        $config = self::getConfig();
        if (!$config['enabled']) {
            return ['success' => false, 'error' => 'disabled', 'message' => 'WhatsApp OTP is disabled in Settings.'];
        }
        if ($config['phone_number_id'] === '' || $config['access_token'] === '') {
            return ['success' => false, 'error' => 'not_configured', 'message' => 'WhatsApp Meta API credentials are not configured in .env yet.'];
        }

        if ($config['student_template_name'] !== '') {
            $payload = self::buildOtpTemplatePayload($config, $otpCode);
        } else {
            $textBody = "🔐 *Devangi Classes - Super Admin Login*\n"
                . "----------------------------------------\n"
                . "Hello {$adminName},\n"
                . "Your Super Admin login OTP is: *{$otpCode}*\n\n"
                . "⏱️ Valid for 5 minutes.\n"
                . "Do NOT share this OTP with anyone.\n"
                . "----------------------------------------\n"
                . "Devangi Sewing Classes Surat";

            $payload = [
                'type' => 'text',
                'text' => [
                    'preview_url' => false,
                    'body' => $textBody,
                ],
            ];
        }

        return self::dispatchLoginOtpPayload($toPhone, $payload, $config, 'super_admin_login_otp');
    }

    private static function buildOtpTemplatePayload(array $config, string $otpCode): array
    {
        $components = [
            [
                'type' => 'body',
                'parameters' => [
                    ['type' => 'text', 'text' => $otpCode],
                ],
            ],
        ];
        if ($config['student_template_is_auth']) {
            $components[] = [
                'type' => 'button',
                'sub_type' => 'url',
                'index' => '0',
                'parameters' => [
                    ['type' => 'text', 'text' => $otpCode],
                ],
            ];
        }

        return [
            'type' => 'template',
            'template' => [
                'name' => $config['student_template_name'],
                'language' => ['code' => $config['student_template_lang']],
                'components' => $components,
            ],
        ];
    }

    private static function dispatchLoginOtpPayload(string $toPhone, array $payload, array $config, string $auditAction): array
    {
        $templateName = $payload['type'] === 'template' ? ($config['student_template_name'] ?: 'template') : 'text';
        $lang = (string)($config['student_template_lang'] ?? '');

        $res = self::sendMetaMessage($toPhone, $payload, $config);
        if (empty($res['success']) && $payload['type'] === 'template' && $lang === 'en' && stripos((string)($res['error'] ?? ''), 'translation') !== false) {
            $payload['template']['language']['code'] = 'en_US';
            $res = self::sendMetaMessage($toPhone, $payload, $config);
        }
        try {
            log_audit('whatsapp', null, $auditAction, null, [
                'to' => self::maskPhone($toPhone),
                'template' => $templateName,
                'success' => $res['success'] ?? false,
                'error' => $res['error'] ?? null,
            ]);
        } catch (Throwable $e) {}
        return $res;
    }

    /**
     * Send Password Reset / Change OTP ONLY to Owner/Admin WhatsApp numbers (NEVER to staff mobile).
     * Rate-limited (60s cooldown, 5 per 15 min) with 5-minute expiry and hashed OTP storage.
     */
    public static function sendPasswordResetOtpToAdmins(array $targetUser, string $requestedIdentifier, string $purpose = 'Password Reset'): array
    {
        $config = self::getConfig();
        if (!$config['enabled']) {
            throw new RuntimeException('WhatsApp OTP is disabled in Settings. Contact Owner.');
        }

        $recipients = [];
        if ($config['mobile_1'] !== '') {
            $recipients[] = $config['mobile_1'];
        }
        if ($config['mobile_2'] !== '' && self::normalizePhone($config['mobile_2']) !== self::normalizePhone($config['mobile_1'])) {
            $recipients[] = $config['mobile_2'];
        }
        if (empty($recipients)) {
            throw new RuntimeException('No Owner/Admin WhatsApp numbers configured in Settings.');
        }

        $targetUserId = (int)$targetUser['id'];
        $pdo = db();
        $ip = self::getClientIp();

        // 60-second cooldown per target user
        $cdStmt = $pdo->prepare("
            SELECT TIMESTAMPDIFF(SECOND, created_at, NOW()) AS elapsed
            FROM password_reset_otps
            WHERE target_user_id = ?
            ORDER BY id DESC LIMIT 1
        ");
        $cdStmt->execute([$targetUserId]);
        $lastElapsed = $cdStmt->fetchColumn();
        if ($lastElapsed !== false && (int)$lastElapsed >= 0 && (int)$lastElapsed < 60) {
            $wait = 60 - (int)$lastElapsed;
            throw new RuntimeException("Please wait {$wait} second(s) before requesting another OTP.");
        }

        self::consumeSendQuota(
            'pwd_otp_user_' . $targetUserId,
            5,
            900,
            900,
            'Too many password OTP requests for this account. Please wait 15 minutes.'
        );
        self::consumeSendQuota(
            'pwd_otp_ip_' . $ip,
            10,
            900,
            900,
            'Too many password OTP requests from this network. Please wait 15 minutes.'
        );

        $otpCode = (string)random_int(100000, 999999);
        $otpHash = hash('sha256', $otpCode . '|' . $targetUserId);

        // Expire previous pending OTPs for this user
        $pdo->prepare("UPDATE password_reset_otps SET status = 'expired' WHERE target_user_id = ? AND status = 'pending'")
            ->execute([$targetUserId]);

        $pdo->prepare("
            INSERT INTO password_reset_otps (
                target_user_id, otp_hash, requested_identifier, sent_to_1, sent_to_2, status, expires_at
            ) VALUES (?, ?, ?, ?, ?, 'pending', DATE_ADD(NOW(), INTERVAL 5 MINUTE))
        ")->execute([
            $targetUserId,
            $otpHash,
            substr($requestedIdentifier, 0, 150),
            $recipients[0] ?? null,
            $recipients[1] ?? null,
        ]);

        // Build Meta WhatsApp payload using the proven Authentication OTP template (otp_verificatio)
        $authTemplateName = $config['student_template_name'] !== '' ? $config['student_template_name'] : 'otp_verificatio';
        $payload = [
            'type' => 'template',
            'template' => [
                'name' => $authTemplateName,
                'language' => ['code' => 'en'],
                'components' => [
                    [
                        'type' => 'body',
                        'parameters' => [
                            ['type' => 'text', 'text' => $otpCode],
                        ],
                    ],
                    [
                        'type' => 'button',
                        'sub_type' => 'url',
                        'index' => '0',
                        'parameters' => [
                            ['type' => 'text', 'text' => $otpCode],
                        ],
                    ],
                ],
            ],
        ];

        $sentMasks = [];
        $errors = [];
        foreach ($recipients as $phone) {
            $res = self::sendMetaMessage($phone, $payload, $config);
            if ($res['success']) {
                $sentMasks[] = self::maskPhone($phone);
            } else {
                $errors[] = self::maskPhone($phone) . ': ' . ($res['error'] ?? 'Failed');
            }
        }

        if (empty($sentMasks)) {
            $pdo->prepare("UPDATE password_reset_otps SET status = 'expired' WHERE target_user_id = ? AND status = 'pending'")
                ->execute([$targetUserId]);
            throw new RuntimeException('Failed to send Owner WhatsApp OTP: ' . implode(' | ', $errors));
        }

        return [
            'success' => true,
            'sent_to' => $sentMasks,
            'message' => 'Approval OTP sent to Owner WhatsApp (' . implode(', ', $sentMasks) . '). Valid for 5 minutes.',
        ];
    }

    /**
     * Verify a password reset/change OTP (5-min expiry, max 5 attempts, timing-safe).
     */
    public static function verifyPasswordResetOtp(int $targetUserId, string $otpCode): bool
    {
        $otpCode = trim($otpCode);
        if (!preg_match('/^\d{6}$/', $otpCode)) {
            throw new InvalidArgumentException('Please enter a valid 6-digit Owner WhatsApp OTP.');
        }

        $ip = self::getClientIp();
        $verifyRateKey = 'pwd_otp_verify_' . $targetUserId . '_' . $ip;
        $rem = self::getLockoutRemaining($verifyRateKey);
        if ($rem > 0) {
            throw new RuntimeException("Too many wrong OTP attempts. Try again in {$rem} second(s).");
        }

        $pdo = db();
        $stmt = $pdo->prepare("
            SELECT id, otp_hash, attempts
            FROM password_reset_otps
            WHERE target_user_id = ? AND status = 'pending' AND expires_at >= NOW()
            ORDER BY id DESC LIMIT 1
        ");
        $stmt->execute([$targetUserId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            self::recordVerifyFailure($verifyRateKey, 5, 300, 300);
            throw new RuntimeException('OTP has expired or was not requested. Please request a new Owner OTP.');
        }

        $expectedHash = hash('sha256', $otpCode . '|' . $targetUserId);
        if (!hash_equals($row['otp_hash'], $expectedHash)) {
            $newAttempts = (int)$row['attempts'] + 1;
            if ($newAttempts >= 5) {
                $pdo->prepare("UPDATE password_reset_otps SET attempts = ?, status = 'expired' WHERE id = ?")
                    ->execute([$newAttempts, $row['id']]);
            } else {
                $pdo->prepare("UPDATE password_reset_otps SET attempts = ? WHERE id = ?")
                    ->execute([$newAttempts, $row['id']]);
            }
            $locked = self::recordVerifyFailure($verifyRateKey, 5, 300, 300);
            if ($locked || $newAttempts >= 5) {
                throw new RuntimeException('Too many wrong OTP attempts. This OTP is now expired; please request a new one.');
            }
            throw new RuntimeException('Invalid Owner WhatsApp OTP.');
        }

        $pdo->prepare("UPDATE password_reset_otps SET status = 'verified', verified_at = NOW() WHERE id = ?")
            ->execute([$row['id']]);
        self::clearRateLimit($verifyRateKey);
        self::clearRateLimit('login_ip_' . $ip);

        return true;
    }

    /**
     * Sanitize a Meta template parameter string (no newlines, tabs, or >4 consecutive spaces).
     */
    private static function sanitizeTemplateText(string $val, string $fallback = 'N/A'): string
    {
        $clean = preg_replace('/[\r\n\t]+/', ' ', $val);
        $clean = preg_replace('/\s{2,}/', ' ', (string)$clean);
        $clean = trim((string)$clean);
        return $clean !== '' ? mb_substr($clean, 0, 500) : $fallback;
    }

    /**
     * Format currency cleanly as ₹2,500/- (or ₹2,500.50/- if decimals exist).
     */
    public static function formatRupeesClean(float $amount): string
    {
        $rounded = round($amount, 2);
        $num = (fmod($rounded, 1.0) == 0.0)
            ? number_format($rounded, 0)
            : rtrim(rtrim(number_format($rounded, 2), '0'), '.');
        return '₹' . $num . '/-';
    }

    /**
     * Send Fee Payment Confirmation to the Student via WhatsApp Utility Template (`student_fee_receipt`).
     */
    public static function sendStudentFeeConfirmation(string $toPhone, array $details): array
    {
        $config = self::getConfig();
        if (empty($config['enabled']) || trim($toPhone) === '') {
            return ['success' => false, 'error' => 'WhatsApp disabled or empty student mobile.'];
        }

        $tpl = self::getStudentTemplateSetting('fee_receipt', 'WA_STUDENT_FEE_TEMPLATE', 'student_fee_receipt');
        if (!$tpl['enabled']) {
            return ['success' => false, 'skipped' => true, 'error' => 'Template disabled in settings.'];
        }
        $templateName = $tpl['name'];
        $lang = $tpl['lang'];

        $studentName = self::sanitizeTemplateText((string)($details['student_name'] ?? 'Student'));
        $amountStr = self::sanitizeTemplateText(self::formatRupeesClean((float)($details['amount'] ?? 0)));
        $receiptNo = self::sanitizeTemplateText((string)($details['receipt_no'] ?? '-'));
        $batchName = self::sanitizeTemplateText((string)($details['batch_name'] ?? 'Regular Batch'));
        $stageMode = self::sanitizeTemplateText((string)($details['stage_mode'] ?? 'Course Fee'));
        $totalFeeStr = self::sanitizeTemplateText(self::formatRupeesClean((float)($details['total_fee'] ?? 0)));
        $totalPaidStr = self::sanitizeTemplateText(self::formatRupeesClean((float)($details['total_paid'] ?? 0)));
        $balanceStr = self::sanitizeTemplateText((string)($details['remaining_balance'] ?? '₹0/-'));
        $receivedTime = self::sanitizeTemplateText((string)($details['received_and_time'] ?? date('d-M-Y, h:i A')));
        $appUrl = self::sanitizeTemplateText((string)($details['app_url'] ?? 'https://devangistudent.com/public/student/fees.php'));

        $payload = [
            'type' => 'template',
            'template' => [
                'name' => $templateName,
                'language' => ['code' => $lang],
                'components' => [
                    [
                        'type' => 'body',
                        'parameters' => [
                            ['type' => 'text', 'text' => $studentName],
                            ['type' => 'text', 'text' => $amountStr],
                            ['type' => 'text', 'text' => $receiptNo],
                            ['type' => 'text', 'text' => $batchName],
                            ['type' => 'text', 'text' => $stageMode],
                            ['type' => 'text', 'text' => $totalFeeStr],
                            ['type' => 'text', 'text' => $totalPaidStr],
                            ['type' => 'text', 'text' => $balanceStr],
                            ['type' => 'text', 'text' => $receivedTime],
                            ['type' => 'text', 'text' => $appUrl],
                        ],
                    ],
                ],
            ],
        ];

        $res = self::sendMetaMessage($toPhone, $payload, $config);
        if (empty($res['success']) && $lang === 'en' && stripos((string)($res['error'] ?? ''), 'translation') !== false) {
            $payload['template']['language']['code'] = 'en_US';
            $res = self::sendMetaMessage($toPhone, $payload, $config);
        }
        try {
            log_audit('whatsapp', null, 'student_fee_receipt', null, [
                'to' => self::maskPhone($toPhone),
                'template' => $templateName,
                'success' => $res['success'] ?? false,
                'error' => $res['error'] ?? null,
            ]);
        } catch (Throwable $e) {}
        return $res;
    }

    /**
     * Send Admission / Joining Confirmation to the Student via WhatsApp Utility Template (`student_admission_confirm`).
     */
    public static function sendStudentAdmissionConfirmation(string $toPhone, array $details): array
    {
        $config = self::getConfig();
        if (empty($config['enabled']) || trim($toPhone) === '') {
            return ['success' => false, 'error' => 'WhatsApp disabled or empty student mobile.'];
        }

        $templateName = trim((string)env('WA_STUDENT_ADMISSION_TEMPLATE', 'student_admission_confirm')) ?: 'student_admission_confirm';
        $lang = trim((string)env('WA_STUDENT_ADMISSION_TEMPLATE_LANG', $config['template_lang'] ?? 'en')) ?: 'en';

        $studentName = self::sanitizeTemplateText((string)($details['student_name'] ?? 'Student'));
        $regNo = self::sanitizeTemplateText((string)($details['registration_no'] ?? '-'));
        $batchName = self::sanitizeTemplateText((string)($details['batch_name'] ?? 'Any Available Batch'));
        $admStatus = self::sanitizeTemplateText((string)($details['admission_status'] ?? 'Confirmed (Waiting List)'));
        $totalFeeStr = self::sanitizeTemplateText(self::formatRupeesClean((float)($details['total_fee'] ?? 0)));
        $paidFeeStr = self::sanitizeTemplateText(self::formatRupeesClean((float)($details['paid_fee'] ?? 0)));
        $pendingFeeStr = self::sanitizeTemplateText(self::formatRupeesClean((float)($details['pending_fee'] ?? 0)));
        $appUrl = self::sanitizeTemplateText((string)($details['app_url'] ?? 'https://devangistudent.com/public/student/login.php'));

        $payload = [
            'type' => 'template',
            'template' => [
                'name' => $templateName,
                'language' => ['code' => $lang],
                'components' => [
                    [
                        'type' => 'body',
                        'parameters' => [
                            ['type' => 'text', 'text' => $studentName],
                            ['type' => 'text', 'text' => $regNo],
                            ['type' => 'text', 'text' => $batchName],
                            ['type' => 'text', 'text' => $admStatus],
                            ['type' => 'text', 'text' => $totalFeeStr],
                            ['type' => 'text', 'text' => $paidFeeStr],
                            ['type' => 'text', 'text' => $pendingFeeStr],
                            ['type' => 'text', 'text' => $appUrl],
                        ],
                    ],
                ],
            ],
        ];

        $res = self::sendMetaMessage($toPhone, $payload, $config);
        if (empty($res['success']) && $lang === 'en' && stripos((string)($res['error'] ?? ''), 'translation') !== false) {
            $payload['template']['language']['code'] = 'en_US';
            $res = self::sendMetaMessage($toPhone, $payload, $config);
        }
        try {
            log_audit('whatsapp', null, 'student_admission_confirm', null, [
                'to' => self::maskPhone($toPhone),
                'template' => $templateName,
                'success' => $res['success'] ?? false,
                'error' => $res['error'] ?? null,
            ]);
        } catch (Throwable $e) {}
        return $res;
    }

    /**
     * Shared helper to send any Meta WhatsApp Utility Template to a student with optional PDF document header.
     */
    private static function sendStudentTemplate(
        string $toPhone,
        string $templateName,
        string $lang,
        array $bodyTexts,
        ?array $documentHeader,
        string $auditAction
    ): array {
        $config = self::getConfig();
        if (empty($config['enabled']) || trim($toPhone) === '') {
            return ['success' => false, 'error' => 'WhatsApp disabled or empty student mobile.'];
        }

        $components = [];
        if ($documentHeader !== null) {
            $components[] = [
                'type' => 'header',
                'parameters' => [
                    [
                        'type' => 'document',
                        'document' => $documentHeader,
                    ],
                ],
            ];
        }

        $params = [];
        foreach ($bodyTexts as $txt) {
            $params[] = [
                'type' => 'text',
                'text' => self::sanitizeTemplateText((string)$txt),
            ];
        }
        $components[] = [
            'type' => 'body',
            'parameters' => $params,
        ];

        $payload = [
            'type' => 'template',
            'template' => [
                'name' => $templateName,
                'language' => ['code' => $lang],
                'components' => $components,
            ],
        ];

        $res = self::sendMetaMessage($toPhone, $payload, $config);
        if (empty($res['success']) && $lang === 'en' && stripos((string)($res['error'] ?? ''), 'translation') !== false) {
            $payload['template']['language']['code'] = 'en_US';
            $res = self::sendMetaMessage($toPhone, $payload, $config);
        }

        try {
            log_audit('whatsapp', null, $auditAction, null, [
                'to' => self::maskPhone($toPhone),
                'template' => $templateName,
                'success' => $res['success'] ?? false,
                'error' => $res['error'] ?? null,
            ]);
        } catch (Throwable $e) {}

        return $res;
    }

    /**
     * Resolve template name from DB setting -> env -> default, and check if enabled.
     */
    public static function getStudentTemplateSetting(string $key, string $envKey, string $defaultName): array
    {
        $enabled = get_setting("wa_tpl_{$key}_enabled", '1') === '1';
        $dbName = trim((string)get_setting("wa_tpl_{$key}_name", ''));
        $envName = trim((string)env($envKey, ''));
        $name = $dbName !== '' ? $dbName : ($envName !== '' ? $envName : $defaultName);
        $lang = trim((string)get_setting("wa_tpl_{$key}_lang", '')) ?: (trim((string)env('WA_TEMPLATE_LANG', 'en')) ?: 'en');
        return ['enabled' => $enabled, 'name' => $name, 'lang' => $lang];
    }

    /**
     * 1. Send Full Course Payment Complete notification (`student_payment_complete`).
     */
    public static function sendStudentPaymentComplete(string $toPhone, array $details): array
    {
        $tpl = self::getStudentTemplateSetting('payment_complete', 'WA_PAYMENT_COMPLETE_TEMPLATE', 'student_payment_complete');
        if (!$tpl['enabled']) {
            return ['success' => false, 'skipped' => true, 'error' => 'Template disabled in settings.'];
        }
        return self::sendStudentTemplate($toPhone, $tpl['name'], $tpl['lang'], [
            $details['student_name'] ?? 'Student',
            self::formatRupeesClean((float)($details['total_paid'] ?? 0)),
            $details['receipt_no'] ?? '-',
            $details['batch_name'] ?? 'Regular Batch',
            $details['app_url'] ?? 'https://devangistudent.com/public/student/fees.php',
        ], null, 'student_payment_complete');
    }

    /**
     * 2. Send Final Entry Date Confirmed + Day-1 Items & 1st Due Fee (`student_entry_confirmed`).
     */
    public static function sendStudentEntryConfirmed(string $toPhone, array $details): array
    {
        $tpl = self::getStudentTemplateSetting('entry_confirmed', 'WA_ENTRY_CONFIRMED_TEMPLATE', 'student_entry_confirmed');
        if (!$tpl['enabled']) {
            return ['success' => false, 'skipped' => true, 'error' => 'Template disabled in settings.'];
        }
        $defaultItems = trim((string)get_setting('wa_first_day_items', 'Pen, Pencil, Notebook, Measuring Tape, Scissors'));
        return self::sendStudentTemplate($toPhone, $tpl['name'], $tpl['lang'], [
            $details['student_name'] ?? 'Student',
            $details['registration_no'] ?? '-',
            $details['batch_name'] ?? 'Regular Batch',
            $details['entry_date'] ?? '-',
            $details['first_day_items'] ?? ($defaultItems !== '' ? $defaultItems : 'Pen, Pencil, Notebook'),
            $details['first_due_fee'] ?? self::formatRupeesClean((float)($details['joining_fee_due'] ?? 0)),
        ], null, 'student_entry_confirmed');
    }

    /**
     * 3. Send 2nd Due Course Fee Reminder (`student_second_due_reminder`).
     */
    public static function sendStudentSecondDueReminder(string $toPhone, array $details): array
    {
        $tpl = self::getStudentTemplateSetting('second_due', 'WA_SECOND_DUE_TEMPLATE', 'student_second_due_reminder');
        if (!$tpl['enabled']) {
            return ['success' => false, 'skipped' => true, 'error' => 'Template disabled in settings.'];
        }
        return self::sendStudentTemplate($toPhone, $tpl['name'], $tpl['lang'], [
            $details['student_name'] ?? 'Student',
            $details['registration_no'] ?? '-',
            self::formatRupeesClean((float)($details['due_amount'] ?? 0)),
            $details['due_date'] ?? '-',
            $details['batch_name'] ?? 'Regular Batch',
        ], null, 'student_second_due_reminder');
    }

    /**
     * 4. Send Course Completion + Certificate PDF (`student_course_completed`).
     */
    public static function sendStudentCourseCompleted(string $toPhone, array $details): array
    {
        $tpl = self::getStudentTemplateSetting('course_completed', 'WA_COURSE_COMPLETED_TEMPLATE', 'student_course_completed');
        if (!$tpl['enabled']) {
            return ['success' => false, 'skipped' => true, 'error' => 'Template disabled in settings.'];
        }
        $docHeader = null;
        if (!empty($details['certificate_pdf_url'])) {
            $docHeader = [
                'link' => (string)$details['certificate_pdf_url'],
                'filename' => (string)($details['certificate_filename'] ?? 'Course_Certificate.pdf'),
            ];
        }
        return self::sendStudentTemplate($toPhone, $tpl['name'], $tpl['lang'], [
            $details['student_name'] ?? 'Student',
            $details['batch_name'] ?? 'Sewing & Tailoring Course',
            $details['certificate_no'] ?? '-',
            $details['duration_text'] ?? '-',
            $details['app_url'] ?? 'https://devangistudent.com/public/student/login.php',
        ], $docHeader, 'student_course_completed');
    }

    /**
     * 5. Send 3-Days-Left Course Extension Reminder (`student_extension_reminder`).
     */
    public static function sendStudentExtensionReminder(string $toPhone, array $details): array
    {
        $tpl = self::getStudentTemplateSetting('extension_reminder', 'WA_EXTENSION_REMINDER_TEMPLATE', 'student_extension_reminder');
        if (!$tpl['enabled']) {
            return ['success' => false, 'skipped' => true, 'error' => 'Template disabled in settings.'];
        }
        return self::sendStudentTemplate($toPhone, $tpl['name'], $tpl['lang'], [
            $details['student_name'] ?? 'Student',
            $details['batch_name'] ?? 'Regular Batch',
            $details['end_date'] ?? '-',
            $details['days_left'] ?? '3 Days',
        ], null, 'student_extension_reminder');
    }

    /**
     * Metadata & exact Meta Business Manager copy-paste definitions for all 5 student templates.
     */
    public static function getStudentTemplateDefinitions(): array
    {
        return [
            [
                'key' => 'fee_receipt',
                'title' => '0. Fee Payment Receipt (Every Payment)',
                'trigger' => 'Automatic on every fee payment (Form Fee, Joining Fee, 2nd Due, Extension)',
                'default_name' => 'student_fee_receipt',
                'env_key' => 'WA_STUDENT_FEE_TEMPLATE',
                'category' => 'UTILITY',
                'header' => 'NONE',
                'body' => "Hello {{1}},\n\nYour fee payment of {{2}} has been received.\n\nReceipt No: {{3}}\nBatch: {{4}}\nPayment For: {{5}}\nTotal Fee: {{6}}\nTotal Paid: {{7}}\nRemaining Balance: {{8}}\nReceived By: {{9}}\n\nView receipt & ledger: {{10}}\n\nThank you,\nDevangi Sewing Classes",
                'variables' => ['{{1}} Student Name', '{{2}} Amount Paid', '{{3}} Receipt No', '{{4}} Batch Name', '{{5}} Stage & Mode', '{{6}} Total Fee', '{{7}} Total Paid', '{{8}} Remaining Balance', '{{9}} Received By & Time', '{{10}} Student Fees URL'],
            ],
            [
                'key' => 'payment_complete',
                'title' => '1. Payment Complete (Full Course Fee Paid)',
                'trigger' => 'Automatic when remaining balance becomes ₹0 on fee payment',
                'default_name' => 'student_payment_complete',
                'env_key' => 'WA_PAYMENT_COMPLETE_TEMPLATE',
                'category' => 'UTILITY',
                'header' => 'NONE',
                'body' => "Hello {{1}},\n\nCongratulations! Your full course fee payment of {{2}} has been completed.\n\nLatest Receipt: {{3}}\nBatch: {{4}}\nStatus: Paid in Full (No Pending Dues)\n\nView your fee statement anytime: {{5}}\n\nThank you,\nDevangi Sewing Classes",
                'variables' => ['{{1}} Student Name', '{{2}} Total Paid (₹8,000/-)', '{{3}} Receipt No', '{{4}} Batch Name', '{{5}} Student Fees URL'],
            ],
            [
                'key' => 'entry_confirmed',
                'title' => '2. Entry Date Confirmed (Waiting List -> Batch Joined)',
                'trigger' => 'Automatic when Confirm Joining sets the final Entry Date',
                'default_name' => 'student_entry_confirmed',
                'env_key' => 'WA_ENTRY_CONFIRMED_TEMPLATE',
                'category' => 'UTILITY',
                'header' => 'NONE',
                'body' => "Hello {{1}},\n\nYour seat is confirmed! Your final joining details are:\n\nReg. No: {{2}}\nBatch: {{3}}\nFinal Entry Date: {{4}}\n\nPlease bring these items on Day 1: {{5}}\n1st Due (Joining Fee): {{6}}\n\nSee you in class!\nDevangi Sewing Classes",
                'variables' => ['{{1}} Student Name', '{{2}} Reg No', '{{3}} Batch Name & Time', '{{4}} Final Entry Date', '{{5}} Day-1 Items', '{{6}} 1st Due Fee'],
            ],
            [
                'key' => 'second_due',
                'title' => '3. Course Fee Reminder (2nd Due Installment)',
                'trigger' => 'Automatic daily cron when 2nd installment is due',
                'default_name' => 'student_second_due_reminder',
                'env_key' => 'WA_SECOND_DUE_TEMPLATE',
                'category' => 'UTILITY',
                'header' => 'NONE',
                'body' => "Hello {{1}},\n\nThis is a friendly reminder for your 2nd Course Fee installment.\n\nReg. No: {{2}}\nPending 2nd Due: {{3}}\nDue Date: {{4}}\nBatch: {{5}}\n\nPlease submit your fee at the class counter on time.\n\nThank you,\nDevangi Sewing Classes",
                'variables' => ['{{1}} Student Name', '{{2}} Reg No', '{{3}} Pending Amount', '{{4}} Due Date', '{{5}} Batch Name'],
            ],
            [
                'key' => 'course_completed',
                'title' => '4. Course Completion + Certificate PDF',
                'trigger' => 'Automatic when student is marked Course Completed',
                'default_name' => 'student_course_completed',
                'env_key' => 'WA_COURSE_COMPLETED_TEMPLATE',
                'category' => 'UTILITY',
                'header' => 'DOCUMENT (PDF)',
                'body' => "Congratulations {{1}}!\n\nYou have successfully completed your {{2}} course at Devangi Sewing Classes.\n\nCertificate No: {{3}}\nDuration: {{4}}\n\nYour official Course Completion Certificate PDF is attached with this message.\nStudent Portal: {{5}}\n\nWishing you great success!",
                'variables' => ['Header: Certificate PDF', '{{1}} Student Name', '{{2}} Batch/Course Name', '{{3}} Certificate No', '{{4}} Start - End Date', '{{5}} Portal URL'],
            ],
            [
                'key' => 'extension_reminder',
                'title' => '5. 3 Days Left - Course Extension Reminder',
                'trigger' => 'Automatic daily cron when 3 days remain before course end date',
                'default_name' => 'student_extension_reminder',
                'env_key' => 'WA_EXTENSION_REMINDER_TEMPLATE',
                'category' => 'UTILITY',
                'header' => 'NONE',
                'body' => "Hello {{1}},\n\nReminder: Only {{4}} are remaining in your {{2}} course (ending on {{3}}).\n\nIf you wish to extend your course, please speak with our class staff before your last day.\n\nThank you,\nDevangi Sewing Classes",
                'variables' => ['{{1}} Student Name', '{{2}} Batch Name', '{{3}} Course End Date', '{{4}} Days Left (3 Days)'],
            ],
        ];
    }
}
