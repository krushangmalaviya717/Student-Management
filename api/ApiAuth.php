<?php
/**
 * ApiAuth
 * API Authentication & Authorization Guard.
 * Supports Session authentication (for browser AJAX) and Bearer Token (for external clients).
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/ApiResponse.php';

class ApiAuth
{
    /**
     * Ensure request is authenticated. Returns user data or aborts with 401.
     */
    public static function requireAuth(): array
    {
        // Option 1: Active Session (validated fresh against DB)
        $sessionUser = current_user();
        if ($sessionUser !== null) {
            return $sessionUser;
        }

        // Option 2: Bearer Token or X-API-Key Header only (never URL query string)
        $token = self::getBearerToken();
        $apiKey = $token ?? ($_SERVER['HTTP_X_API_KEY'] ?? null);
        $configuredKey = defined('API_SECRET_KEY') ? API_SECRET_KEY : '';

        if (!empty($configuredKey) && !empty($apiKey) && hash_equals($configuredKey, (string)$apiKey)) {
            return [
                'id' => 1,
                'name' => 'API Client',
                'role_name' => 'super_admin',
                'permissions' => all_permission_keys(),
            ];
        }

        ApiResponse::error('Unauthorized. Valid session or API key required.', 401);
    }

    /**
     * Ensure authenticated user has a specific RBAC permission.
     */
    public static function requirePermission(string $permission): array
    {
        $user = self::requireAuth();
        if (($user['role_name'] ?? '') === ROLE_SUPER_ADMIN) {
            return $user;
        }
        if (!in_array($permission, $user['permissions'] ?? [], true)) {
            ApiResponse::error('Forbidden. Missing permission: ' . $permission, 403);
        }
        return $user;
    }

    private static function getBearerToken(): ?string
    {
        $headers = function_exists('getallheaders') ? getallheaders() : [];
        $authHeader = $headers['Authorization'] ?? $headers['authorization'] ?? $_SERVER['HTTP_AUTHORIZATION'] ?? null;

        if ($authHeader && preg_match('/Bearer\s(\S+)/i', $authHeader, $matches)) {
            return $matches[1];
        }
        return null;
    }
}
