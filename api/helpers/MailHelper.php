<?php
declare(strict_types=1);

/**
 * Pengiriman email transaksional TIXORA melalui Brevo API + rate limiting.
 * Credential hanya dibaca di server dari environment variable.
 */
class MailHelper
{
    private static string $lastError = '';
    /** @var array<string,string>|null */
    private static ?array $dotenv = null;

    public static function env(string $key, string $default = ''): string
    {
        $value = getenv($key);
        if ($value === false || $value === '') {
            $value = $_ENV[$key] ?? $_SERVER[$key] ?? '';
        }
        $value = is_string($value) ? trim($value) : '';
        if ($value === '') {
            $value = self::dotenv()[$key] ?? '';
        }
        return $value === '' ? $default : $value;
    }

    /** @return array<string,string> */
    private static function dotenv(): array
    {
        if (self::$dotenv !== null) {
            return self::$dotenv;
        }
        self::$dotenv = [];
        $file = dirname(__DIR__, 2) . '/.env';
        if (is_readable($file)) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                    continue;
                }
                [$key, $value] = explode('=', $line, 2);
                $value = trim($value);
                if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && substr($value, -1) === $value[0]) {
                    $value = substr($value, 1, -1);
                }
                self::$dotenv[trim($key)] = $value;
            }
        }
        return self::$dotenv;
    }

    public static function isConfigured(): bool
    {
        return self::env('BREVO_API_KEY') !== ''
            && filter_var(self::env('MAIL_FROM_ADDRESS'), FILTER_VALIDATE_EMAIL) !== false
            && function_exists('curl_init');
    }

    public static function lastError(): string
    {
        return self::$lastError;
    }

    /** URL reset harus berasal dari konfigurasi tepercaya, bukan Host header. */
    public static function publicUrl(string $path): string
    {
        $base = rtrim(self::env('TIXORA_PUBLIC_URL'), '/');
        if ($base === '') {
            $env = strtolower(self::env('APP_ENV', self::env('TIXORA_ENV')));
            if (in_array($env, ['production', 'prod'], true)) {
                throw new RuntimeException('TIXORA_PUBLIC_URL wajib dikonfigurasi pada production.');
            }
            // Fallback hanya untuk pengembangan lokal.
            return ViewHelper::absoluteUrl($path);
        }

        $parts = parse_url($base);
        if (!is_array($parts) || empty($parts['host']) || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new RuntimeException('TIXORA_PUBLIC_URL tidak valid.');
        }
        $env = strtolower(self::env('APP_ENV', self::env('TIXORA_ENV')));
        if (in_array($env, ['production', 'prod'], true) && strtolower((string)$parts['scheme']) !== 'https') {
            throw new RuntimeException('TIXORA_PUBLIC_URL harus menggunakan HTTPS pada production.');
        }
        $basePath = rtrim((string)($parts['path'] ?? ''), '/');
        $appBase = defined('BASE_URL') ? BASE_URL : '';
        return $base . $basePath . $appBase . (str_starts_with($path, '/') ? $path : '/' . $path);
    }

    public static function send(string $to, string $toName, string $subject, string $text, string $html = ''): bool
    {
        self::$lastError = '';
        $clean = static fn(string $value): string => trim(str_replace(["\r", "\n"], ' ', $value));
        $to = $clean($to);
        $from = self::env('MAIL_FROM_ADDRESS');
        $fromName = $clean(self::env('MAIL_FROM_NAME', 'TIXORA'));
        $apiKey = self::env('BREVO_API_KEY');

        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            self::$lastError = 'Alamat email tujuan tidak valid.';
            return false;
        }
        if (!filter_var($from, FILTER_VALIDATE_EMAIL) || $apiKey === '') {
            self::$lastError = 'Konfigurasi BREVO_API_KEY atau MAIL_FROM_ADDRESS belum lengkap.';
            error_log('[TIXORA][mail] ' . self::$lastError);
            return false;
        }
        if (!function_exists('curl_init')) {
            self::$lastError = 'Ekstensi PHP cURL tidak tersedia.';
            error_log('[TIXORA][mail] ' . self::$lastError);
            return false;
        }

        $payload = [
            'sender' => ['name' => $fromName !== '' ? $fromName : 'TIXORA', 'email' => $from],
            'to' => [['email' => $to, 'name' => $clean($toName)]],
            'subject' => $clean($subject),
        ];
        // Brevo mengizinkan satu jenis body per request; utamakan HTML, gunakan teks bila HTML kosong.
        if ($html !== '') {
            $payload['htmlContent'] = $html;
        } else {
            $payload['textContent'] = $text;
        }
        try {
            $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $e) {
            self::$lastError = 'Payload email tidak dapat diserialisasi.';
            error_log('[TIXORA][mail] ' . self::$lastError);
            return false;
        }

        $ch = curl_init('https://api.brevo.com/v3/smtp/email');
        if ($ch === false) {
            self::$lastError = 'Tidak dapat memulai koneksi cURL.';
            return false;
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'accept: application/json',
                'api-key: ' . $apiKey,
                'content-type: application/json',
            ],
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $response = curl_exec($ch);
        $curlError = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false) {
            self::$lastError = $curlError !== '' ? 'Koneksi Brevo gagal: ' . substr($curlError, 0, 250) : 'Koneksi Brevo gagal.';
            error_log('[TIXORA][mail] ' . self::$lastError);
            return false;
        }
        $decoded = json_decode((string)$response, true);
        if ($status !== 201 || !is_array($decoded) || empty($decoded['messageId'])) {
            // Jangan log response mentah karena dapat berisi alamat atau detail provider.
            $providerCode = is_array($decoded) && isset($decoded['code']) ? preg_replace('/[^A-Za-z0-9_.-]/', '', (string)$decoded['code']) : 'unknown';
            self::$lastError = 'Brevo menolak email (HTTP ' . $status . ', kode ' . $providerCode . ').';
            error_log('[TIXORA][mail] ' . self::$lastError);
            return false;
        }
        return true;
    }

    /** Email atur ulang kata sandi (teks + HTML). */
    public static function sendPasswordReset(string $to, string $nama, string $link, int $menit, bool $byAdmin = false): bool
    {
        $h = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        $intro = $byAdmin
            ? 'Admin TIXORA telah membuat tautan untuk mengatur ulang kata sandi akun Anda.'
            : 'Kami menerima permintaan untuk mengatur ulang kata sandi akun TIXORA Anda.';
        $subject = $byAdmin ? 'Atur ulang kata sandi TIXORA (diminta admin)' : 'Atur ulang kata sandi akun TIXORA';
        $text = "Halo {$nama},\n\n{$intro}\n\nKlik tautan berikut (berlaku {$menit} menit, hanya bisa dipakai sekali):\n{$link}\n\n"
            . "Jika Anda tidak memintanya, abaikan email ini. Kata sandi Anda tidak akan berubah.\n\nTim TIXORA";
        $html = '<!doctype html><html lang="id"><head><meta charset="utf-8"></head><body style="margin:0;font-family:Arial,Helvetica,sans-serif;background:#f6f6fb;padding:24px">'
            . '<div style="max-width:480px;margin:0 auto;background:#fff;border-radius:12px;padding:28px;color:#0e1128">'
            . '<h2 style="margin:0 0 12px;font-size:20px">Atur ulang kata sandi</h2>'
            . '<p>Halo ' . $h($nama) . ',</p><p>' . $h($intro) . '</p>'
            . '<p style="margin:24px 0"><a href="' . $h($link) . '" style="display:inline-block;background:#4b34db;color:#fff;text-decoration:none;font-weight:700;padding:12px 22px;border-radius:10px">Atur Ulang Kata Sandi</a></p>'
            . '<p style="font-size:12px;line-height:18px;color:#5f6483">Tautan berlaku ' . $menit . ' menit dan hanya dapat digunakan satu kali. Jika tombol tidak berfungsi, salin tautan berikut:<br><span style="word-break:break-all">' . $h($link) . '</span></p>'
            . '<p style="font-size:12px;line-height:18px;color:#5f6483">Jika Anda tidak meminta pengaturan ulang, abaikan email ini. Kata sandi Anda tidak akan berubah.</p>'
            . '<p>Salam,<br>Tim TIXORA</p></div></body></html>';
        return self::send($to, $nama, $subject, $text, $html);
    }

    public static function clientIp(): string
    {
        // REMOTE_ADDR dipakai sampai trusted-proxy CIDR dikonfigurasi; X-Forwarded-For tidak dipercaya mentah.
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        return filter_var($ip, FILTER_VALIDATE_IP) ? substr($ip, 0, 45) : 'unknown';
    }

    public static function throttle(PDO $db, string $identifier, string $type, int $max, int $windowMinutes): bool
    {
        try {
            $db->exec("CREATE TABLE IF NOT EXISTS rate_limits (
                id UUID PRIMARY KEY DEFAULT gen_random_uuid(), identifier VARCHAR(255) NOT NULL,
                attempt_type VARCHAR(50) NOT NULL, success BOOLEAN NOT NULL DEFAULT FALSE,
                ip_address VARCHAR(45), user_agent VARCHAR(255), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )");
            $count = $db->prepare("SELECT COUNT(*) FROM rate_limits WHERE identifier = :id AND attempt_type = :t
                AND created_at > CURRENT_TIMESTAMP - make_interval(mins => CAST(:m AS integer))");
            $count->execute(['id' => $identifier, 't' => $type, 'm' => (string)$windowMinutes]);
            $allowed = (int)$count->fetchColumn() < $max;
            $db->prepare("INSERT INTO rate_limits (identifier, attempt_type, ip_address, user_agent) VALUES (:id, :t, :ip, :ua)")
                ->execute(['id' => $identifier, 't' => $type, 'ip' => self::clientIp(), 'ua' => substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255)]);
            return $allowed;
        } catch (Throwable $e) {
            error_log('[TIXORA][rate_limit] Gagal memproses rate limit: ' . get_class($e));
            return false; // fail closed untuk endpoint pemulihan akun
        }
    }

    public static function redirectThenContinue(string $location): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        ignore_user_abort(true);
        @set_time_limit(60);
        header('Location: ' . $location);
        header('Connection: close');
        header('Content-Length: 0');
        while (ob_get_level() > 0) {
            @ob_end_flush();
        }
        flush();
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
    }
}