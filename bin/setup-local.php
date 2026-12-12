<?php
declare(strict_types=1);

/**
 * Setup lokal satu perintah (Laragon/XAMPP/native):
 *
 *   php bin/setup-local.php            # interaktif (tekan Enter untuk nilai bawaan)
 *   php bin/setup-local.php --yes      # tanpa pertanyaan, pakai nilai bawaan/yang sudah ada
 *
 * Opsi: --db-host= --db-port= --db-name= --db-user= --db-pass= --url= --no-migrate
 *
 * Yang dikerjakan: cek PHP & ekstensi, buat/rapikan .env (QR secret acak, URL publik, kredensial DB),
 * buat database jika belum ada, jalankan migrasi, lalu pemeriksaan konfigurasi.
 * Nilai rahasia tidak dicetak ke layar. Hanya untuk pengembangan lokal.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
$envFile = $root . '/.env';
$opts = [];
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--')) {
        $parts = explode('=', substr($arg, 2), 2);
        $opts[$parts[0]] = $parts[1] ?? true;
    }
}
$interactive = !isset($opts['yes']) && function_exists('stream_isatty') && stream_isatty(STDIN);

function say(string $m): void { echo $m . "\n"; }
function ask(string $label, string $default, bool $interactive): string
{
    if (!$interactive) return $default;
    echo $label . ($default !== '' ? " [$default]" : '') . ': ';
    $line = fgets(STDIN);
    $line = $line === false ? '' : trim($line);
    return $line === '' ? $default : $line;
}

// ---------------------------------------------------------------- 1. prasyarat
$problems = [];
if (PHP_VERSION_ID < 80200) $problems[] = 'PHP ' . PHP_VERSION . ' terlalu lama; butuh 8.2+.';
foreach (['pdo_pgsql', 'mbstring', 'openssl', 'fileinfo', 'ctype'] as $ext) {
    if (!extension_loaded($ext)) $problems[] = "Ekstensi PHP \"$ext\" belum aktif.";
}
if ($problems) {
    fwrite(STDERR, "[ERROR] Prasyarat belum terpenuhi:\n - " . implode("\n - ", $problems) . "\n");
    fwrite(STDERR, 'php.ini CLI: ' . (php_ini_loaded_file() ?: '(tidak ada)') . "\n");
    fwrite(STDERR, "Laragon: Menu > PHP > Extensions (centang), lalu buka ulang terminal. Pastikan juga versi PHP Apache = 8.2+.\n");
    exit(1);
}
say('[OK] PHP ' . PHP_VERSION . ' dan ekstensi yang dibutuhkan tersedia.');
if (!extension_loaded('curl')) say('[PERINGATAN] Ekstensi "curl" tidak aktif: pengiriman email dan pencarian lokasi (geocoding) tidak akan berfungsi. Aplikasi tetap bisa dipakai.');

// ---------------------------------------------------------------- 2. baca .env
$existing = is_file($envFile) ? (string) file_get_contents($envFile) : '';
$eol = str_contains($existing, "\r\n") ? "\r\n" : "\n";
$lines = $existing === '' ? [] : preg_split('/\r\n|\n|\r/', rtrim($existing, "\r\n"));
$values = [];
foreach ($lines as $line) {
    $t = trim($line);
    if ($t === '' || $t[0] === '#' || !str_contains($t, '=')) continue;
    [$k, $v] = explode('=', $t, 2);
    $v = trim($v);
    if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && substr($v, -1) === $v[0]) $v = substr($v, 1, -1);
    $values[trim($k)] = $v;
}
$get = static fn(string $k, string $d = ''): string => ($values[$k] ?? '') !== '' ? $values[$k] : $d;

function setEnvLine(array &$lines, string $key, string $value): void
{
    if ($value !== '' && preg_match('/[\s#"\'$]/', $value)) $value = '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
    foreach ($lines as $i => $line) {
        if (preg_match('/^\s*' . preg_quote($key, '/') . '\s*=/', $line)) { $lines[$i] = $key . '=' . $value; return; }
    }
    $lines[] = $key . '=' . $value;
}

// ---------------------------------------------------------------- 3. nilai
$changes = [];
$dbHost = (string) ($opts['db-host'] ?? ask('DB_HOST', $get('DB_HOST', '127.0.0.1'), $interactive));
$dbPort = (string) ($opts['db-port'] ?? ask('DB_PORT', $get('DB_PORT', '5432'), $interactive));
$dbName = (string) ($opts['db-name'] ?? ask('DB_DATABASE', $get('DB_DATABASE', 'db_tixora'), $interactive));
$dbUser = (string) ($opts['db-user'] ?? ask('DB_USERNAME', $get('DB_USERNAME', 'postgres'), $interactive));
$dbPass = isset($opts['db-pass']) ? (string) $opts['db-pass'] : ask('DB_PASSWORD (kosong jika tidak ada)', $get('DB_PASSWORD', ''), $interactive);
if (!preg_match('/^[A-Za-z0-9_]+$/', $dbName)) { fwrite(STDERR, "[ERROR] Nama database hanya boleh huruf/angka/underscore.\n"); exit(1); }
if (!ctype_digit($dbPort) || (int) $dbPort < 1 || (int) $dbPort > 65535) { fwrite(STDERR, "[ERROR] DB_PORT tidak valid.\n"); exit(1); }

// QR secret: pakai yang sudah valid, selain itu buat acak (aturan sama dengan ConfigHelper::qrSecret).
$qr = $get('TIXORA_QR_SECRET');
$qrValid = strlen($qr) >= 32 && trim($qr) === $qr && !preg_match('/[\x00-\x1f\x7f]/', $qr)
    && !preg_match('/ganti_dengan|replace[-_]with|placeholder|tixora-local-dev-secret|<.*>/i', $qr)
    && count(array_unique(str_split($qr))) >= 8;
if (!$qrValid) { $qr = bin2hex(random_bytes(24)); $changes[] = 'TIXORA_QR_SECRET dibuat acak baru'; }

// URL publik: tebakan = http://localhost/<nama folder>. Ganti jika kosong/placeholder.
$url = rtrim($get('TIXORA_PUBLIC_URL'), '/');
$urlHost = (string) parse_url($url, PHP_URL_HOST);
$urlIsPlaceholder = $url === '' || $urlHost === '' || str_contains($urlHost, 'example');
$defaultUrl = 'http://localhost/' . basename($root);
if (isset($opts['url'])) $url = rtrim((string) $opts['url'], '/');
elseif ($urlIsPlaceholder) $url = rtrim(ask('TIXORA_PUBLIC_URL (alamat yang Anda ketik di browser)', $defaultUrl, $interactive), '/');
if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
    fwrite(STDERR, "[ERROR] TIXORA_PUBLIC_URL tidak valid (contoh: http://localhost/Tixora).\n"); exit(1);
}

// ---------------------------------------------------------------- 4. tulis .env
if ($existing === '') {
    $lines = ['# Dibuat oleh bin/setup-local.php (hanya untuk development lokal; jangan di-commit).', ''];
    $changes[] = '.env baru dibuat';
}
$set = [
    'APP_ENV' => 'development', 'APP_TIMEZONE' => 'Asia/Jakarta',
    'DB_HOST' => $dbHost, 'DB_PORT' => $dbPort, 'DB_DATABASE' => $dbName, 'DB_USERNAME' => $dbUser, 'DB_PASSWORD' => $dbPass,
    'TIXORA_QR_SECRET' => $qr, 'TIXORA_PUBLIC_URL' => $url,
];
foreach ($set as $k => $v) { if (($values[$k] ?? null) !== $v) setEnvLine($lines, $k, $v); }
if (isset($values['TIXORA_ENV']) && $values['TIXORA_ENV'] !== 'development') setEnvLine($lines, 'TIXORA_ENV', 'development');
foreach (['TIXORA_PAYMENT_SANDBOX' => 'true', 'AUTO_MIGRATE' => 'false', 'TIXORA_FORCE_HTTPS' => 'false'] as $k => $v) {
    if (!isset($values[$k])) setEnvLine($lines, $k, $v);
}
$new = implode($eol, $lines) . $eol;
if ($new !== $existing) {
    if ($existing !== '') copy($envFile, $envFile . '.bak');
    file_put_contents($envFile, $new);
    say('[OK] .env diperbarui' . ($existing !== '' ? ' (cadangan: .env.bak)' : '') . '.');
} else {
    say('[OK] .env sudah sesuai.');
}
foreach ($changes as $c) say(' - ' . $c);
if (($values['DATABASE_URL'] ?? '') !== '') {
    say('[PERINGATAN] DATABASE_URL terisi dan akan MENGALAHKAN DB_HOST/DB_DATABASE/dst. Kosongkan baris DATABASE_URL di .env untuk database lokal.');
}
foreach (array_keys($set) as $k) {
    $sys = getenv($k);
    if ($sys !== false && $sys !== ($set[$k] ?? null)) {
        say("[PERINGATAN] Variabel environment sistem \"$k\" sudah terdefinisi dan MENGALAHKAN isi .env. Hapus dari environment Windows/terminal lalu restart Apache.");
    }
}

// ---------------------------------------------------------------- 5. database
$dsn = static fn(string $db): string => "pgsql:host=$dbHost;port=$dbPort;dbname=$db";
$pdoOpts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5];
try {
    try {
        $pdo = new PDO($dsn($dbName), $dbUser, $dbPass, $pdoOpts);
    } catch (PDOException $e) {
        if (!str_contains($e->getMessage(), 'does not exist')) throw $e;
        $admin = new PDO($dsn('postgres'), $dbUser, $dbPass, $pdoOpts);
        $admin->exec('CREATE DATABASE "' . $dbName . '"');
        say("[OK] Database \"$dbName\" dibuat.");
        $pdo = new PDO($dsn($dbName), $dbUser, $dbPass, $pdoOpts);
    }
} catch (PDOException $e) {
    $msg = $e->getMessage();
    $hint = match (true) {
        str_contains($msg, 'password authentication') => 'Username/password PostgreSQL salah. Isi ulang DB_USERNAME/DB_PASSWORD di .env.',
        str_contains($msg, 'could not connect') || str_contains($msg, 'Connection refused') || str_contains($msg, 'timeout') => 'PostgreSQL belum berjalan atau host/port salah. Laragon: klik "Start All" dan pastikan modul PostgreSQL aktif.',
        default => 'Periksa kredensial dan host/port PostgreSQL.',
    };
    fwrite(STDERR, "[ERROR] Tidak bisa terhubung ke PostgreSQL. $hint\n");
    fwrite(STDERR, '(detail: ' . trim(preg_replace('/\s+/', ' ', substr($msg, 0, 160))) . ")\n");
    exit(1);
}
say('[OK] Terhubung ke PostgreSQL, database "' . $dbName . '".');
$postgis = (int) $pdo->query("SELECT count(*) FROM pg_available_extensions WHERE name = 'postgis'")->fetchColumn();
if ($postgis === 0) {
    fwrite(STDERR, "[ERROR] Ekstensi PostGIS belum terpasang di server PostgreSQL Anda. Migrasi 020 membutuhkannya. Pasang PostGIS (Laragon: gunakan distribusi PostgreSQL yang menyertakan PostGIS / StackBuilder), lalu jalankan ulang.\n");
    exit(1);
}
$pdo = null;

// ---------------------------------------------------------------- 6. migrasi + cek
if (!isset($opts['no-migrate'])) {
    say('Menjalankan migrasi...');
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/migrate.php'), $code);
    if ($code !== 0) { fwrite(STDERR, "[ERROR] Migrasi gagal; lihat pesan di atas.\n"); exit(1); }
}
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/check-config.php') . ' --database', $code);
if ($code !== 0) exit(1);

say('');
say('Selesai. Langkah berikutnya:');
say(' 1. Restart Apache (Laragon: Stop All lalu Start All).');
say(' 2. Buka ' . $url . '/ di browser (alamat harus sama dengan TIXORA_PUBLIC_URL; localhost dan 127.0.0.1 sama-sama diterima saat development).');
say(' 3. Akun Admin pertama: lihat docs/development.md (bin/create-admin.php) atau bin/seed-demo.php untuk data contoh.');
