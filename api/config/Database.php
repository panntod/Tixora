<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers/EnvHelper.php';
EnvHelper::load();

// Keep PHP date()/DateTime behavior aligned with PostgreSQL session timezone.
$appTimezone = getenv('APP_TIMEZONE') ?: 'Asia/Jakarta';
try {
    new DateTimeZone($appTimezone);
    date_default_timezone_set($appTimezone);
} catch (Throwable $e) {
    error_log('[TIXORA] APP_TIMEZONE tidak valid; menggunakan Asia/Jakarta.');
    date_default_timezone_set('Asia/Jakarta');
}

/**
 * Kelas Database menggunakan pola Singleton dan PDO
 * untuk koneksi aman ke PostgreSQL (PHP 8.2+)
 *
 * Urutan sumber konfigurasi (yang pertama ada yang dipakai):
 *   1. Environment variable: DATABASE_URL (format standar cloud/Render: postgres://user:pass@host:port/dbname)
 *   2. Environment variable: DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD, DB_SSLMODE
 *   3. File api/config/database.local.php (TIDAK di-commit, lihat .gitignore;
 *      contoh format ada di database.local.example.php)
 *   4. Nilai bawaan tanpa password (hanya cocok untuk server lokal yang memakai trust auth)
 */
class Database {
    private static ?Database $instance = null;
    private ?PDO $connection = null;

    private function __construct() {
        $local = [];
        $file = __DIR__ . '/database.local.php';
        if (is_file($file)) {
            $loaded = require $file;
            if (is_array($loaded)) {
                $local = $loaded;
            }
        }

        $databaseUrl = getenv('DATABASE_URL');
        $sslMode = getenv('DB_SSLMODE') ?: null;

        if (!empty($databaseUrl)) {
            $parts = parse_url($databaseUrl);
            $host     = $parts['host'] ?? '127.0.0.1';
            $port     = (string)($parts['port'] ?? '5432');
            $dbName   = ltrim($parts['path'] ?? 'db_tixora', '/');
            $username = isset($parts['user']) ? rawurldecode((string)$parts['user']) : 'postgres';
            $password = isset($parts['pass']) ? rawurldecode((string)$parts['pass']) : '';
            if (!$sslMode && isset($parts['query'])) {
                parse_str($parts['query'], $query);
                if (!empty($query['sslmode'])) {
                    $sslMode = $query['sslmode'];
                }
            }
        } else {
            $sslMode  = $sslMode ?: ($local['sslmode'] ?? null);
            $host     = getenv('DB_HOST')     ?: ($local['host']     ?? '127.0.0.1');
            $port     = getenv('DB_PORT')     ?: ($local['port']     ?? '5432');
            $dbName   = getenv('DB_DATABASE') ?: ($local['database'] ?? 'db_tixora');
            $username = getenv('DB_USERNAME') ?: ($local['username'] ?? 'postgres');
            $password = getenv('DB_PASSWORD');
            if ($password === false || $password === '') {
                $password = (string)($local['password'] ?? '');
            }
        }

        // Neon harus memakai TLS; jangan izinkan downgrade lewat DB_SSLMODE.
        $isNeon = str_ends_with(strtolower(rtrim($host, '.')), '.neon.tech');
        if (empty($sslMode) && $isNeon) {
            $sslMode = 'require';
        }

        try {
            if ($sslMode !== null && !in_array($sslMode, ['disable','allow','prefer','require','verify-ca','verify-full'], true)) {
                throw new PDOException('Mode SSL database tidak valid.');
            }
            if ($isNeon && !in_array($sslMode, ['require','verify-ca','verify-full'], true)) {
                throw new PDOException('Koneksi Neon harus menggunakan TLS.');
            }
            if (str_contains($host, ';') || str_contains($dbName, ';') || !ctype_digit($port)) {
                throw new PDOException('Konfigurasi koneksi database tidak valid.');
            }
            $dsn = "pgsql:host={$host};port={$port};dbname={$dbName}";
            if (!empty($sslMode)) {
                $dsn .= ";sslmode={$sslMode}";
            }

            $this->connection = new PDO($dsn, $username, $password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false, // Prepared statement asli di sisi server
            ]);
            // Samakan zona waktu sesi database dengan aplikasi (WIB). Tanpa ini, server database
            // cloud (mis. Neon) berzona UTC sehingga NOW()/CURRENT_TIMESTAMP tersimpan 7 jam lebih awal.
            $tz = getenv('APP_TIMEZONE') ?: 'Asia/Jakarta';
            if (preg_match('/^[A-Za-z_\/+\-0-9]+$/', $tz)) {
                $this->connection->exec("SET TIME ZONE '{$tz}'");
            }
        } catch (PDOException $e) {
            // Detail (host, user, nama DB) hanya ke log server, tidak ke klien.
            error_log('[TIXORA] Koneksi basis data gagal: ' . get_class($e) . ' code=' . (string) $e->getCode());
            http_response_code(500);
            if (!headers_sent()) {
                header('Content-Type: application/json; charset=UTF-8');
            }
            echo json_encode([
                'success' => false,
                'message' => 'Layanan basis data sedang tidak tersedia. Silakan coba lagi nanti.'
            ]);
            exit(PHP_SAPI === 'cli' ? 1 : 0);
        }
    }

    public static function getInstance(): Database {
        if (self::$instance === null) {
            self::$instance = new Database();
        }
        return self::$instance;
    }

    public function getConnection(): PDO {
        return $this->connection;
    }

    // Mencegah kloning instance (Pola Singleton)
    private function __clone() {}

    // Mencegah unserialize instance
    public function __wakeup() {
        throw new Exception("Cannot unserialize singleton");
    }
}