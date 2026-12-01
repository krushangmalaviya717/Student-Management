<?php
/**
 * WebPushService
 * Pure-PHP Web Push (VAPID RFC 8292 + aes128gcm RFC 8291) implementation
 * using only OpenSSL and cURL. Zero external dependencies.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../functions.php';

class WebPushService
{
    private static bool $tableReady = false;

    public static function ensureTable(PDO $pdo): void
    {
        if (self::$tableReady) {
            return;
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS push_subscriptions (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            student_id INT UNSIGNED DEFAULT NULL,
            endpoint TEXT NOT NULL,
            endpoint_hash CHAR(64) NOT NULL UNIQUE,
            p256dh VARCHAR(255) NOT NULL,
            auth VARCHAR(255) NOT NULL,
            user_agent VARCHAR(255) DEFAULT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_push_student (student_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        self::$tableReady = true;
    }

    public static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $data): string
    {
        $pad = strlen($data) % 4;
        if ($pad) {
            $data .= str_repeat('=', 4 - $pad);
        }
        return (string)base64_decode(strtr($data, '-_', '+/'));
    }

    private static function openSslEcConfig(): array
    {
        $cfg = [
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ];
        foreach (['C:/xampp/php/extras/ssl/openssl.cnf', 'C:/xampp/apache/conf/openssl.cnf'] as $cnf) {
            if (file_exists($cnf)) {
                $cfg['config'] = $cnf;
                break;
            }
        }
        return $cfg;
    }

    private static function pad32(string $bin): string
    {
        return str_pad(substr($bin, -32), 32, "\x00", STR_PAD_LEFT);
    }

    /**
     * Get (or auto-generate once) VAPID P-256 keypair stored in settings.
     */
    public static function getVapidKeys(): array
    {
        $pub = trim((string)get_setting('vapid_public_key', ''));
        $pem = trim((string)get_setting('vapid_private_pem', ''));

        if ($pub !== '' && $pem !== '') {
            return ['public_key' => $pub, 'private_pem' => $pem];
        }

        $res = openssl_pkey_new(self::openSslEcConfig());
        if (!$res) {
            throw new RuntimeException('Unable to generate VAPID EC keypair via OpenSSL.');
        }

        $details = openssl_pkey_get_details($res);
        $x = self::pad32((string)($details['ec']['x'] ?? ''));
        $y = self::pad32((string)($details['ec']['y'] ?? ''));
        $rawPub = "\x04" . $x . $y;
        $pubB64 = self::base64UrlEncode($rawPub);

        $exportedPem = '';
        openssl_pkey_export($res, $exportedPem, null, self::openSslEcConfig());

        set_setting('vapid_public_key', $pubB64, null, 'push');
        set_setting('vapid_private_pem', $exportedPem, null, 'push');

        return ['public_key' => $pubB64, 'private_pem' => $exportedPem];
    }

    public static function getPublicKey(): string
    {
        return self::getVapidKeys()['public_key'];
    }

    /**
     * Save or update a student's browser push subscription.
     */
    public static function saveSubscription(?int $studentId, array $sub, string $userAgent = ''): void
    {
        $endpoint = trim((string)($sub['endpoint'] ?? ''));
        $p256dh = trim((string)($sub['keys']['p256dh'] ?? ''));
        $auth = trim((string)($sub['keys']['auth'] ?? ''));

        if ($endpoint === '' || $p256dh === '' || $auth === '') {
            throw new InvalidArgumentException('Invalid push subscription payload.');
        }

        $pdo = db();
        self::ensureTable($pdo);
        $hash = hash('sha256', $endpoint);

        $stmt = $pdo->prepare("
            INSERT INTO push_subscriptions (student_id, endpoint, endpoint_hash, p256dh, auth, user_agent)
            VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                student_id = VALUES(student_id),
                p256dh = VALUES(p256dh),
                auth = VALUES(auth),
                user_agent = VALUES(user_agent),
                updated_at = CURRENT_TIMESTAMP
        ");
        $stmt->execute([
            $studentId,
            $endpoint,
            $hash,
            $p256dh,
            $auth,
            substr($userAgent, 0, 250),
        ]);
    }

    public static function deleteSubscriptionByEndpoint(string $endpoint): void
    {
        $pdo = db();
        self::ensureTable($pdo);
        $pdo->prepare("DELETE FROM push_subscriptions WHERE endpoint_hash = ?")
            ->execute([hash('sha256', $endpoint)]);
    }

    /**
     * Convert DER-encoded ECDSA signature to raw 64-byte R || S for JWT ES256.
     */
    private static function derToRawSignature(string $der): string
    {
        $pos = 0;
        if (ord($der[$pos++]) !== 0x30) {
            return '';
        }
        $len = ord($der[$pos++]);
        if ($len & 0x80) {
            $pos += ($len & 0x7f);
        }
        if (ord($der[$pos++]) !== 0x02) {
            return '';
        }
        $rLen = ord($der[$pos++]);
        $r = substr($der, $pos, $rLen);
        $pos += $rLen;

        if (ord($der[$pos++]) !== 0x02) {
            return '';
        }
        $sLen = ord($der[$pos++]);
        $s = substr($der, $pos, $sLen);

        return self::pad32(ltrim($r, "\x00")) . self::pad32(ltrim($s, "\x00"));
    }

    private static function buildVapidJwt(string $audience, string $privatePem): string
    {
        $header = self::base64UrlEncode(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = self::base64UrlEncode(json_encode([
            'aud' => $audience,
            'exp' => time() + 43200,
            'sub' => 'mailto:admin@devangistudent.com',
        ]));
        $signingInput = $header . '.' . $claims;

        $privKey = openssl_pkey_get_private($privatePem);
        if (!$privKey) {
            throw new RuntimeException('Invalid VAPID private key.');
        }

        $derSig = '';
        if (!openssl_sign($signingInput, $derSig, $privKey, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('VAPID JWT signing failed.');
        }
        $rawSig = self::derToRawSignature($derSig);
        return $signingInput . '.' . self::base64UrlEncode($rawSig);
    }

    /**
     * Convert 65-byte uncompressed P-256 public key into PEM format for openssl_pkey_derive.
     */
    private static function rawPublicKeyToPem(string $raw65): string
    {
        $spkiHeader = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200');
        $der = $spkiHeader . $raw65;
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    /**
     * Encrypt payload using RFC 8291 (aes128gcm).
     */
    public static function encryptPayload(string $payload, string $clientP256dhB64, string $clientAuthB64): string
    {
        $clientPubRaw = self::base64UrlDecode($clientP256dhB64);
        $clientAuth = self::base64UrlDecode($clientAuthB64);
        if (strlen($clientPubRaw) !== 65 || strlen($clientAuth) < 16) {
            throw new InvalidArgumentException('Invalid client push keys.');
        }

        $localPriv = openssl_pkey_new(self::openSslEcConfig());
        $localDetails = openssl_pkey_get_details($localPriv);
        $localPubRaw = "\x04" . self::pad32((string)$localDetails['ec']['x']) . self::pad32((string)$localDetails['ec']['y']);

        $clientPem = self::rawPublicKeyToPem($clientPubRaw);
        $clientPubKey = openssl_pkey_get_public($clientPem);
        if (!$clientPubKey) {
            throw new RuntimeException('Failed to parse client P-256 public key.');
        }

        $sharedSecret = openssl_pkey_derive($clientPubKey, $localPriv, 32);
        if ($sharedSecret === false) {
            throw new RuntimeException('ECDH key derivation failed.');
        }
        $sharedSecret = self::pad32($sharedSecret);

        $salt = random_bytes(16);
        $prkKey = hash_hmac('sha256', $sharedSecret, $clientAuth, true);
        $keyInfo = "WebPush: info\x00" . $clientPubRaw . $localPubRaw . "\x01";
        $ikm = hash_hmac('sha256', $keyInfo, $prkKey, true);

        $prk = hash_hmac('sha256', $ikm, $salt, true);
        $cek = substr(hash_hmac('sha256', "Content-Encoding: aes128gcm\x00\x01", $prk, true), 0, 16);
        $nonce = substr(hash_hmac('sha256', "Content-Encoding: nonce\x00\x01", $prk, true), 0, 12);

        $tag = '';
        $ciphertext = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($ciphertext === false) {
            throw new RuntimeException('AES-128-GCM encryption failed.');
        }

        return $salt . pack('N', 4096) . chr(strlen($localPubRaw)) . $localPubRaw . $ciphertext . $tag;
    }

    /**
     * Send a push notification to a list of subscription rows.
     */
    public static function sendToSubscriptions(array $subscriptions, string $title, string $body, string $url = '/public/student/notices.php'): array
    {
        if (empty($subscriptions)) {
            return ['sent' => 0, 'failed' => 0, 'expired' => 0];
        }

        $vapid = self::getVapidKeys();
        $jsonPayload = json_encode([
            'title' => $title,
            'body' => $body,
            'url' => $url,
            'icon' => '/public/student/assets/icon-192.png?v=9',
            'badge' => '/public/student/assets/icon-192.png?v=9',
            'tag' => 'devangi-' . time(),
        ], JSON_UNESCAPED_UNICODE);

        $sent = 0;
        $failed = 0;
        $expired = 0;

        foreach ($subscriptions as $sub) {
            try {
                $endpoint = (string)$sub['endpoint'];
                $parts = parse_url($endpoint);
                if (empty($parts['scheme']) || empty($parts['host'])) {
                    $failed++;
                    continue;
                }
                $audience = $parts['scheme'] . '://' . $parts['host'] . (!empty($parts['port']) ? ':' . $parts['port'] : '');
                $jwt = self::buildVapidJwt($audience, $vapid['private_pem']);
                $encryptedBody = self::encryptPayload($jsonPayload, (string)$sub['p256dh'], (string)$sub['auth']);

                $ch = curl_init($endpoint);
                curl_setopt_array($ch, [
                    CURLOPT_POST => true,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => 10,
                    CURLOPT_POSTFIELDS => $encryptedBody,
                    CURLOPT_HTTPHEADER => [
                        'Authorization: vapid t=' . $jwt . ', k=' . $vapid['public_key'],
                        'Content-Encoding: aes128gcm',
                        'Content-Type: application/octet-stream',
                        'TTL: 86400',
                        'Urgency: high',
                    ],
                ]);
                curl_exec($ch);
                $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);

                if ($httpCode >= 200 && $httpCode < 300) {
                    $sent++;
                } elseif ($httpCode === 404 || $httpCode === 410) {
                    $expired++;
                    self::deleteSubscriptionByEndpoint($endpoint);
                } else {
                    $failed++;
                }
            } catch (Throwable $e) {
                $failed++;
            }
        }

        return ['sent' => $sent, 'failed' => $failed, 'expired' => $expired];
    }

    /**
     * Send push notification to a specific student (all their subscribed devices).
     */
    public static function sendToStudent(int $studentId, string $title, string $body, string $url = '/public/student/dashboard.php'): array
    {
        $pdo = db();
        self::ensureTable($pdo);
        $stmt = $pdo->prepare("SELECT * FROM push_subscriptions WHERE student_id = ?");
        $stmt->execute([$studentId]);
        return self::sendToSubscriptions($stmt->fetchAll(PDO::FETCH_ASSOC), $title, $body, $url);
    }

    /**
     * Count total subscribed mobile/browser devices.
     */
    public static function getSubscriptionCount(): int
    {
        $pdo = db();
        self::ensureTable($pdo);
        return (int)$pdo->query("SELECT COUNT(*) FROM push_subscriptions")->fetchColumn();
    }

    /**
     * Send push notification to all active subscribed students (optionally filtered by batch_id).
     */
    public static function broadcastToStudents(string $title, string $body, string $url = '/public/student/notices.php', ?int $batchId = null): array
    {
        $pdo = db();
        self::ensureTable($pdo);

        if ($batchId !== null && $batchId > 0) {
            $stmt = $pdo->prepare("
                SELECT ps.*
                FROM push_subscriptions ps
                INNER JOIN students s ON s.id = ps.student_id
                WHERE (s.joined_batch_id = ? OR s.secondary_batch_id = ?)
            ");
            $stmt->execute([$batchId, $batchId]);
            $subs = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $subs = $pdo->query("SELECT * FROM push_subscriptions")->fetchAll(PDO::FETCH_ASSOC);
        }

        return self::sendToSubscriptions($subs, $title, $body, $url);
    }
}
