<?php
declare(strict_types=1);

/**
 * TicketLinkHelper — membuat & memverifikasi tautan e-ticket yang dimuat di dalam QR.
 *
 * Isi QR = URL lengkap, mis.:
 *   https://tixora.example.id/e-ticket?code=TXR-20261026-7E4E&s=3f9a...
 * Parameter "s" adalah tanda tangan HMAC dari kode tiket.
 *
 * Di production (TIXORA_ENV/APP_ENV selain development/testing):
 *   - TIXORA_QR_SECRET WAJIB diset (min 32 karakter acak). Tidak ada fallback.
 *   - TIXORA_PUBLIC_URL HTTPS WAJIB diset. Tidak ada fallback ke header request.
 * Di development lokal, secret boleh dari file, public URL boleh dari HTTP_HOST.
 */
class TicketLinkHelper
{
    private const SIG_LENGTH = 24;
    private static ?string $cachedSecret = null;

    private static function isProduction(): bool
    {
        $developmentEnvironments = ['local', 'development', 'dev', 'testing', 'test'];
        $configuredEnvironments = [];

        foreach ([getenv('TIXORA_ENV'), getenv('APP_ENV')] as $value) {
            if ($value === false || trim($value) === '') {
                continue;
            }
            $environment = strtolower(trim($value));
            $configuredEnvironments[] = $environment;
            if (!in_array($environment, $developmentEnvironments, true)) {
                return true;
            }
        }

        $publicUrl = (string) (getenv('TIXORA_PUBLIC_URL') ?: '');
        if (strtolower((string) parse_url($publicUrl, PHP_URL_SCHEME)) === 'https') {
            return true;
        }

        $forceHttps = strtolower(trim((string) (getenv('TIXORA_FORCE_HTTPS') ?: 'false')));
        if (in_array($forceHttps, ['true', '1', 'yes', 'on'], true)) {
            return true;
        }

        if (class_exists('AuthHelper') && AuthHelper::isHttpsRequest()) {
            return true;
        }

        // A missing environment is never assumed to be development.
        return $configuredEnvironments === [];
    }
    private static function secret(): string
    {
        if (self::$cachedSecret !== null) {
            return self::$cachedSecret;
        }

        // 1. Environment (wajib untuk production)
        $env = getenv('TIXORA_QR_SECRET');
        if ($env !== false && strlen($env) >= 32
            && !str_contains(strtolower($env), 'ganti_dengan')
            && !str_contains(strtolower($env), 'replace-with')) {
            return self::$cachedSecret = $env;
        }

        // Production never falls back to a repository/local file secret.
        if (self::isProduction()) {
            error_log('[TIXORA] FATAL: TIXORA_QR_SECRET wajib diset di production (min 32 karakter).');
            http_response_code(500);
            throw new RuntimeException('Konfigurasi keamanan QR belum siap. Hubungi administrator.');
        }

        // Development only: local secret file or generated ephemeral secret.
        $file = __DIR__ . '/../config/qr_secret.key';
        if (is_file($file)) {
            $val = trim((string) file_get_contents($file));
            if ($val !== '' && strlen($val) >= 32) {
                return self::$cachedSecret = $val;
            }
        }

        // Generate a development-only secret
        $val = bin2hex(random_bytes(32));
        if (@file_put_contents($file, $val, LOCK_EX) !== false) {
            return self::$cachedSecret = $val;
        }
        // Folder tidak writable — pakai ephemeral per-process (dev only)
        return self::$cachedSecret = $val;
    }

    public static function sign(string $kodeTiket): string
    {
        return substr(hash_hmac('sha256', $kodeTiket, self::secret()), 0, self::SIG_LENGTH);
    }

    public static function verify(string $kodeTiket, string $sig): bool
    {
        return $kodeTiket !== '' && $sig !== '' && hash_equals(self::sign($kodeTiket), $sig);
    }

    public static function publicBaseUrl(): string
    {
        $env = getenv('TIXORA_PUBLIC_URL');
        if ($env !== false && trim($env) !== '') {
            $url = rtrim(trim($env), '/');
            $parts = parse_url($url);
            if (!$parts || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['https', 'http'], true)
                || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
                throw new RuntimeException('TIXORA_PUBLIC_URL harus berupa URL publik yang valid.');
            }
            if (self::isProduction() && strtolower((string) $parts['scheme']) !== 'https') {
                throw new RuntimeException('TIXORA_PUBLIC_URL production wajib menggunakan HTTPS.');
            }
            return $url;
        }

        if (self::isProduction()) {
            error_log('[TIXORA] FATAL: TIXORA_PUBLIC_URL wajib diset di production.');
            http_response_code(500);
            throw new RuntimeException('URL publik TIXORA belum dikonfigurasi. Hubungi administrator.');
        }

        // Development only: use the direct request host, never X-Forwarded-Host.
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        if (!preg_match('/^[A-Za-z0-9.\\-]+(:[0-9]{1,5})?$/', $host)) {
            $host = 'localhost';
        }
        $scheme = class_exists('AuthHelper') && AuthHelper::isHttpsRequest() ? 'https' : 'http';
        return $scheme . '://' . $host . (defined('BASE_URL') ? BASE_URL : '');
    }

    public static function url(string $kodeTiket): string
    {
        return self::publicBaseUrl() . '/e-ticket?code=' . rawurlencode($kodeTiket) . '&s=' . self::sign($kodeTiket);
    }
}