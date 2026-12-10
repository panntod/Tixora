<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers/ConfigHelper.php';
ConfigHelper::boot();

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
        if (ConfigHelper::environment()==='development' && is_file($file)) {
            $loaded = require $file;
            if (is_array($loaded)) {
                $local = $loaded;
            }
        }

        $databaseUrl = ConfigHelper::raw('DATABASE_URL');
        $sslMode = ConfigHelper::raw('DB_SSLMODE');
        if ($sslMode==='') $sslMode=null;

        if (!empty($databaseUrl)) {
            $parts = parse_url($databaseUrl);
            if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['postgres','postgresql'], true) || empty($parts['host']) || empty($parts['path']) || empty($parts['user'])) {
                throw new RuntimeException('DATABASE_URL tidak valid.');
            }
            $host     = $parts['host'] ?? '127.0.0.1';
            $port     = (string)($parts['port'] ?? '5432');
            $dbName   = rawurldecode(ltrim($parts['path'], '/'));
            $username = isset($parts['user']) ? rawurldecode((string)$parts['user']) : 'postgres';
            $password = isset($parts['pass']) ? rawurldecode((string)$parts['pass']) : '';
            if (!$sslMode && isset($parts['query'])) {
                parse_str($parts['query'], $query);
                if (!empty($query['sslmode'])) {
                    $sslMode = $query['sslmode'];
                }
            }
        } else {
            if (in_array(ConfigHelper::environment(),['production','staging'],true) && (!ConfigHelper::raw('DB_HOST') || !ConfigHelper::raw('DB_DATABASE') || !ConfigHelper::raw('DB_USERNAME') || !ConfigHelper::raw('DB_PASSWORD'))) throw new RuntimeException('Konfigurasi DB publik belum lengkap.');
            $sslMode  = $sslMode ?: ($local['sslmode'] ?? null);
            $host     = ConfigHelper::raw('DB_HOST') ?? ($local['host'] ?? '127.0.0.1');
            $port = (string)(ConfigHelper::raw('DB_PORT') ?? ($local['port'] ?? '5432'));
            $dbName = ConfigHelper::raw('DB_DATABASE') ?? ($local['database'] ?? 'db_tixora');
            $username = ConfigHelper::raw('DB_USERNAME') ?? ($local['username'] ?? 'postgres');
            $password = ConfigHelper::raw('DB_PASSWORD');
            if ($password === null) {
                $password = (string)($local['password'] ?? '');
            }
        }

        // Neon harus memakai TLS; jangan izinkan downgrade lewat DB_SSLMODE.
        $isNeon = str_ends_with(strtolower(rtrim($host, '.')), '.neon.tech');
        $requiresTls=$isNeon || in_array(ConfigHelper::environment(),['production','staging'],true);
        if (empty($sslMode) && $requiresTls) {
            $sslMode = 'require';
        }

        try {
            if ($sslMode !== null && !in_array($sslMode, ['disable','allow','prefer','require','verify-ca','verify-full'], true)) {
                throw new PDOException('Mode SSL database tidak valid.');
            }
            if ($requiresTls && !in_array($sslMode, ['require','verify-ca','verify-full'], true)) {
                throw new PDOException('Koneksi Neon harus menggunakan TLS.');
            }
            if (str_contains(strtolower($host),'-pooler.')) throw new PDOException('Endpoint direct wajib untuk timezone sesi.');
            if ($host==='' || $dbName==='' || $username==='' || str_contains($host, ';') || str_contains($dbName, ';') || !ctype_digit((string)$port) || (int)$port < 1 || (int)$port > 65535 || preg_match('/[\x00-\x20\x7f\\\\]/', $host.$dbName)) {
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
            $tz = ConfigHelper::timezone();
            if (preg_match('/^[A-Za-z_\/+\-0-9]+$/', $tz)) {
                $this->connection->exec("SET TIME ZONE '{$tz}'");
                $this->connection->exec('SET search_path TO public, pg_catalog');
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