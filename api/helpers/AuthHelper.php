<?php
declare(strict_types=1);

require_once __DIR__ . '/AppLogger.php';

require_once __DIR__ . '/../config/Database.php';

/**
 * Authentication, session, CSRF and RBAC helpers.
 */
class AuthHelper
{
    public const ROLE_ADMIN = 'b0000000-0000-4000-8000-000000000001';
    public const ROLE_EVENT_OWNER = 'b0000000-0000-4000-8000-000000000002';
    public const ROLE_USER = 'b0000000-0000-4000-8000-000000000003';
    public const PUBLIC_ROLES = [self::ROLE_USER, self::ROLE_EVENT_OWNER];

    /**
     * Forwarded headers are trusted only when REMOTE_ADDR is explicitly configured
     * as a reverse proxy. Never trust X-Forwarded-Proto from arbitrary clients.
     */
    public static function isHttpsRequest(): bool
    {
        $forceHttps = strtolower(trim((string) (getenv('TIXORA_FORCE_HTTPS') ?: 'false')));
        if (in_array($forceHttps, ['true', '1', 'yes', 'on'], true)) {
            return true;
        }

        if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
            return true;
        }

        $remoteAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $trustedProxies = array_filter(array_map(
            'trim',
            explode(',', (string) (getenv('TIXORA_TRUSTED_PROXIES') ?: ''))
        ));

        if ($remoteAddress === '' || !in_array($remoteAddress, $trustedProxies, true)) {
            return false;
        }

        $forwardedProto = strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
        return $forwardedProto === 'https';
    }

    public static function isDatabaseBooleanTrue(mixed $value): bool
    {
        return in_array(strtolower((string) $value), ['1', 't', 'true'], true);
    }

    public static function initSession(): void
    {
        if (session_status() !== PHP_SESSION_NONE) {
            return;
        }

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.gc_maxlifetime', '1800');

        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => self::isHttpsRequest(),
        ]);

        session_start();
    }

    /**
     * Destroy the current session and expire its cookie using the same attributes.
     */
    public static function destroySession(): void
    {
        self::initSession();
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'] ?: '/',
                'domain' => $params['domain'] ?? '',
                'secure' => (bool) ($params['secure'] ?? false),
                'httponly' => (bool) ($params['httponly'] ?? true),
                'samesite' => $params['samesite'] ?? 'Lax',
            ]);
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    /**
     * Fail closed: if the account cannot be verified, invalidate the local session.
     * The role is checked against the database too, so role changes invalidate old sessions.
     */
    public static function isSessionUserActive(): bool
    {
        self::initSession();
        if (empty($_SESSION['user']['id'])) {
            return false;
        }

        try {
            $db = Database::getInstance()->getConnection();
            $stmt = $db->prepare('SELECT is_active, role_id FROM users WHERE id = :id');
            $stmt->execute(['id' => $_SESSION['user']['id']]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            AppLogger::error('auth', 'verify_account_status', $e);
            self::destroySession();
            return false;
        }

        $isActive = $row && self::isDatabaseBooleanTrue($row['is_active'] ?? false);

        if (!$row || !$isActive || !isset($row['role_id'])
            || !hash_equals((string) $row['role_id'], (string) ($_SESSION['user']['role'] ?? ''))) {
            self::destroySession();
            return false;
        }

        return true;
    }

    public static function generateCsrfToken(): string
    {
        self::initSession();
        if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    public static function verifyCsrfToken(?string $token): bool
    {
        self::initSession();
        return is_string($token)
            && isset($_SESSION['csrf_token'])
            && is_string($_SESSION['csrf_token'])
            && hash_equals($_SESSION['csrf_token'], $token);
    }

    /**
     * Accept the shared token from HTML forms or the X-CSRF-Token header used by AJAX.
     */
    public static function verifyCsrfRequest(): bool
    {
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? null);
        return self::verifyCsrfToken(is_string($token) ? $token : null);
    }

    public static function checkRole(string $requiredRole): void
    {
        self::initSession();
        if (empty($_SESSION['user'])) {
            self::deny(401, 'Unauthorized: Silakan login terlebih dahulu untuk mengakses sumber daya ini.');
        }
        if (!self::isSessionUserActive()) {
            self::deny(403, 'Akun tidak aktif atau sesi tidak dapat diverifikasi. Silakan login kembali.');
        }
        if (!hash_equals($requiredRole, (string) $_SESSION['user']['role'])) {
            self::deny(403, 'Forbidden: Akses ditolak. Anda tidak memiliki hak akses ke modul ini.');
        }
    }

    public static function checkAnyRole(array $allowedRoles): void
    {
        self::initSession();
        if (empty($_SESSION['user'])) {
            self::deny(401, 'Unauthorized: Silakan login terlebih dahulu.');
        }
        if (!self::isSessionUserActive()) {
            self::deny(403, 'Akun tidak aktif atau sesi tidak dapat diverifikasi. Silakan login kembali.');
        }
        if (!in_array($_SESSION['user']['role'], $allowedRoles, true)) {
            self::deny(403, 'Forbidden: Akses ditolak. Role Anda tidak diizinkan mengakses fitur ini.');
        }
    }

    private static function deny(int $status, string $message): never
    {
        http_response_code($status);
        echo json_encode(['success' => false, 'message' => $message]);
        exit;
    }
}
