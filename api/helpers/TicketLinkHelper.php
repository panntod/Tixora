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
 * Semua environment menggunakan secret eksplisit dan URL kanonis.
 */
require_once __DIR__ . "/ConfigHelper.php";

class TicketLinkHelper
{
    private const SIG_LENGTH = 24;
    private static function secret(): string
    {
        return ConfigHelper::qrSecret();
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
        return ConfigHelper::publicUrl();
    }

    public static function url(string $kodeTiket): string
    {
        return self::publicBaseUrl() . '/e-ticket?code=' . rawurlencode($kodeTiket) . '&s=' . self::sign($kodeTiket);
    }
}