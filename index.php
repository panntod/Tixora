<?php

declare(strict_types=1);

/**
 * TIXORA — Front Controller
 *
 * Centralized routing untuk seluruh halaman aplikasi.
 *
 * Struktur:
 *
 * TIXORA/
 * ├── api/
 * │   └── index.php
 * ├── assets/
 * ├── pages/
 * │   ├── admin/
 * │   ├── event-owner/
 * │   └── user/
 * ├── .htaccess
 * └── index.php
 *
 * Alur:
 * 1. Browser mengakses URL.
 * 2. Apache meneruskan request ke index.php.
 * 3. Router mencocokkan URL dengan daftar route.
 * 4. Router memuat satu file halaman dari pages/.
 *
 * Catatan:
 * - File halaman tidak boleh memanggil front controller ini.
 * - API tetap menggunakan api/index.php.
 * - Konfigurasi database tidak diubah.
 */


/*
|--------------------------------------------------------------------------
| APPLICATION CONFIGURATION
|--------------------------------------------------------------------------
*/

// Prasyarat runtime: dicek sebelum kode lain dimuat supaya masalah lingkungan lokal (versi PHP lama,
// ekstensi belum aktif) tampil jelas, bukan HTTP 500 kosong. Sintaks di blok ini sengaja kompatibel PHP lama.
$tixoraProblems = [];
if (PHP_VERSION_ID < 80200) {
    $tixoraProblems[] = 'PHP yang dipakai Apache adalah ' . PHP_VERSION . '. TIXORA membutuhkan PHP 8.2 atau lebih baru (Laragon: Menu > PHP > pilih versi 8.2+, lalu restart Apache).';
}
foreach (['pdo_pgsql', 'mbstring', 'openssl', 'fileinfo', 'ctype'] as $tixoraExt) {
    if (!extension_loaded($tixoraExt)) {
        $tixoraProblems[] = 'Ekstensi PHP "' . $tixoraExt . '" belum aktif (Laragon: Menu > PHP > Extensions, centang lalu restart Apache).';
    }
}
if ($tixoraProblems) {
    http_response_code(500);
    header('Content-Type: text/html; charset=UTF-8');
    echo '<div style="font:15px/1.6 system-ui,sans-serif;max-width:760px;margin:40px auto;padding:24px;border:2px solid #b91c1c;border-radius:12px">'
        . '<h2 style="margin-top:0;color:#b91c1c">TIXORA belum bisa berjalan di server ini</h2><ul>';
    foreach ($tixoraProblems as $tixoraProblem) {
        echo '<li>' . htmlspecialchars($tixoraProblem, ENT_QUOTES, 'UTF-8') . '</li>';
    }
    echo '</ul><p style="color:#555">php.ini yang dipakai: ' . htmlspecialchars((string) php_ini_loaded_file(), ENT_QUOTES, 'UTF-8') . '</p></div>';
    exit;
}
unset($tixoraProblems, $tixoraExt, $tixoraProblem);

require_once __DIR__ . '/api/helpers/ConfigHelper.php';
ConfigHelper::bootWeb();

define('ROOT_DIR', __DIR__);
define('PAGES_DIR', ROOT_DIR . '/pages/');
define('ASSETS_DIR', ROOT_DIR . '/assets/');


/*
|--------------------------------------------------------------------------
| BASE URL DETECTION
|--------------------------------------------------------------------------
|
| Mendukung:
|
| Laragon:
| http://localhost/tixora/
| BASE_URL = /tixora
|
| Virtual Host:
| http://tixora.test/
| BASE_URL = ""
|
*/

$documentRoot = realpath(
    $_SERVER['DOCUMENT_ROOT'] ?? ROOT_DIR
);

$projectRoot = realpath(ROOT_DIR);

$documentRoot = str_replace(
    '\\',
    '/',
    $documentRoot ?: ROOT_DIR
);

$projectRoot = str_replace(
    '\\',
    '/',
    $projectRoot ?: ROOT_DIR
);

$documentRoot = rtrim($documentRoot, '/');
$projectRoot = rtrim($projectRoot, '/');

$base = '';

if (
    $projectRoot === $documentRoot ||
    str_starts_with(
        $projectRoot,
        $documentRoot . '/'
    )
) {
    $base = substr(
        $projectRoot,
        strlen($documentRoot)
    );
} else {
    $scriptDirectory = dirname(
        $_SERVER['SCRIPT_NAME'] ?? '/'
    );

    $base = $scriptDirectory === '/'
        ? ''
        : $scriptDirectory;
}

$base = '/' . trim($base, '/');

if ($base === '/') {
    $base = '';
}

define('BASE_URL', $base);


/*
|--------------------------------------------------------------------------
| SESSION INITIALIZATION
|--------------------------------------------------------------------------
*/

require_once ROOT_DIR . '/api/helpers/AuthHelper.php';
AuthHelper::initSession();

require_once ROOT_DIR . '/api/helpers/ViewHelper.php';


/*
|--------------------------------------------------------------------------
| REQUEST PATH NORMALIZATION
|--------------------------------------------------------------------------
*/

$requestUri = $_SERVER['REQUEST_URI'] ?? '/';

$requestPath = parse_url(
    $requestUri,
    PHP_URL_PATH
);

$requestPath = rawurldecode(
    $requestPath ?: '/'
);

// Hilangkan base URL aplikasi.
if (
    BASE_URL !== '' &&
    (
        $requestPath === BASE_URL ||
        str_starts_with(
            $requestPath,
            BASE_URL . '/'
        )
    )
) {
    $requestPath = substr(
        $requestPath,
        strlen(BASE_URL)
    );
}

$path = trim($requestPath, '/');

// Mendukung akses melalui /index.php.
$path = preg_replace(
    '#^index\.php(?:/|$)#',
    '',
    $path
);

$path = trim($path, '/');

// Tolak path yang mengandung null byte atau backslash.
if (
    str_contains($path, "\0") ||
    str_contains($path, '\\')
) {
    http_response_code(400);
    exit('400 - Bad Request');
}

// Normalisasi trailing slash sudah dilakukan oleh trim().
// Query parameter tetap tersedia melalui $_GET.


/*
|--------------------------------------------------------------------------
| STATIC FILE HANDLER
|--------------------------------------------------------------------------
|
| Fallback untuk PHP built-in server.
|
| Pada Apache, file statis sebaiknya dilayani langsung.
|
*/

$staticMimeTypes = [
    'css' => 'text/css; charset=utf-8',
    'js' => 'application/javascript; charset=utf-8',
    'png' => 'image/png',
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'gif' => 'image/gif',
    'svg' => 'image/svg+xml',
    'ico' => 'image/x-icon',
    'webp' => 'image/webp',
    'woff' => 'font/woff',
    'woff2' => 'font/woff2',
    'ttf' => 'font/ttf',
];

$extension = strtolower(
    pathinfo($path, PATHINFO_EXTENSION)
);

if (isset($staticMimeTypes[$extension])) {
    $resolvedFile = false;
    $rootDirReal = realpath(ROOT_DIR);
    $pagesDirReal = realpath(PAGES_DIR);

    // 1. Cek langsung dari ROOT_DIR (misal assets/logo.png atau pages/user/styles.css)
    $candidateRoot = realpath(ROOT_DIR . '/' . $path);
    if (
        $candidateRoot !== false &&
        $rootDirReal !== false &&
        str_starts_with($candidateRoot, rtrim($rootDirReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) &&
        is_file($candidateRoot)
    ) {
        $resolvedFile = $candidateRoot;
    }

    // 2. Cek fallback di PAGES_DIR (misal user/styles.css -> pages/user/styles.css)
    if (!$resolvedFile) {
        $candidatePages = realpath(PAGES_DIR . $path);
        if (
            $candidatePages !== false &&
            $pagesDirReal !== false &&
            str_starts_with($candidatePages, rtrim($pagesDirReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) &&
            is_file($candidatePages)
        ) {
            $resolvedFile = $candidatePages;
        }
    }

    if ($resolvedFile) {
        header(
            'Content-Type: ' .
            $staticMimeTypes[$extension]
        );

        // Jangan simpan CSS/JS di cache browser agar perubahan langsung terlihat
        if (in_array($extension, ['css', 'js'], true)) {
            header('Cache-Control: no-cache, must-revalidate');
        }

        readfile($resolvedFile);
        exit;
    }

    http_response_code(404);
    exit('404 - Asset not found');
}


/*
|--------------------------------------------------------------------------
| LOGOUT ROUTE
|--------------------------------------------------------------------------
|
| Mempertahankan mekanisme logout berbasis PHP session.
|
*/

if ($path === 'logout') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        exit('Metode HTTP tidak diizinkan.');
    }

    if (!AuthHelper::verifyCsrfRequest()) {
        http_response_code(403);
        exit('Permintaan tidak valid. Muat ulang halaman lalu coba lagi.');
    }

    AuthHelper::destroySession();
    header('Location: ' . BASE_URL . '/login', true, 303);
    exit;
}


/*
|--------------------------------------------------------------------------
| API ROUTING
|--------------------------------------------------------------------------
|
| Semua request /api ditangani oleh api/index.php.
|
| Tidak mengubah konfigurasi maupun koneksi database.
|
*/

if (
    $path === 'api' ||
    str_starts_with($path, 'api/')
) {
    require ROOT_DIR . '/api/index.php';
    exit;
}


/*
|--------------------------------------------------------------------------
| ROUTE REGISTRY
|--------------------------------------------------------------------------
|
| Format:
|
| 'public-url' => 'relative-file-path'
|
| Contoh:
|
| /admin/pengguna
| -> pages/admin/pengguna.php
|
| /event-owner/acara-saya
| -> pages/event-owner/acara-saya.php
|
*/

$routes = [

    /*
    |--------------------------------------------------------------------------
    | PUBLIC / USER
    |--------------------------------------------------------------------------
    */

    // Landing Page
    '' => 'user/landing-page.php',

    // Authentication
    'login' => 'user/login.php',
    'register' => 'user/register.php',

    // Pengajuan akun Event Owner: akun langsung dibuat dan otomatis login
    'ajukan-akun' => 'user/ajukan-akun.php',
    'pendaftaran' => 'user/pendaftaran.php',

    // Password Recovery
    'lupa-kata-sandi' =>
        'user/lupa-kata-sandi/index.php',

    'lupa-kata-sandi/terkirim' =>
        'user/lupa-kata-sandi/terkirim/index.php',

    'atur-ulang-kata-sandi' =>
        'user/atur-ulang-kata-sandi.php',

    // Event Exploration
    'jelajah-acara' =>
        'user/jelajah-acara.php',

    'peta-acara' =>
        'user/peta-acara.php',

    // Event Details
    'detail-acara' =>
        'user/detail-acara.php',

    // Account
    'akun' =>
        'user/akun.php',

    // Tickets
    'tiket-saya' =>
        'user/tiket-saya.php',

    'tiket-digital' =>
        'user/tiket-digital.php',

    // E-ticket publik (tujuan QR Code, tanpa login, wajib tanda tangan valid)
    'e-ticket' =>
        'user/e-ticket.php',

    // Transactions
    'pembayaran' =>
        'user/pembayaran.php',

    'konfirmasi' =>
        'user/konfirmasi.php',

    'riwayat-pendaftaran' =>
        'user/riwayat-pendaftaran.php',


    /*
    |--------------------------------------------------------------------------
    | EVENT OWNER
    |--------------------------------------------------------------------------
    */

    // Dashboard
    'event-owner' =>
        'event-owner/index.php',

    // Event Management
    'event-owner/acara-saya' =>
        'event-owner/acara-saya.php',

    'event-owner/edit-informasi' =>
        'event-owner/edit-informasi.php',

    // Create Event
    'event-owner/buat-acara' =>
        'event-owner/buat-acara/index.php',

    // Wizard buat acara: langkah 2-4 (langkah 1 = route di atas)
    'event-owner/buat-acara/tiket' =>
        'event-owner/buat-acara/buat-acara-tiket.php',

    'event-owner/buat-acara/rundown' =>
        'event-owner/buat-acara/buat-acara-rundown.php',

    'event-owner/buat-acara/tinjau' =>
        'event-owner/buat-acara/buat-acara-tinjau.php',

    // Event Operations
    'event-owner/rundown' =>
        'event-owner/rundown.php',

    'event-owner/tiket' =>
        'event-owner/tiket.php',

    'event-owner/peserta' =>
        'event-owner/peserta.php',

    // Scan tiket: EO memvalidasi kehadiran peserta (scan QR e-ticket)
    'event-owner/scan-tiket' =>
        'event-owner/scan-tiket.php',

    'event-owner/panitia' =>
        'event-owner/panitia.php',

    'event-owner/rab' =>
        'event-owner/rab.php',

    // Submission & Publication
    'event-owner/pengajuan' =>
        'event-owner/pengajuan.php',

    // Pengaturan acara (publikasi, batalkan, hapus draf) & pengaturan akun Event Owner
    'event-owner/pengaturan-acara' =>
        'event-owner/pengaturan-acara.php',

    'event-owner/pengaturan' =>
        'event-owner/pengaturan.php',

    // Analytics
    'event-owner/analitik' =>
        'event-owner/analitik.php',

    'event-owner/ringkasan' =>
        'event-owner/ringkasan.php',


    /*
    |--------------------------------------------------------------------------
    | ADMIN
    |--------------------------------------------------------------------------
    */

    // Dashboard
    'admin' =>
        'admin/index.php',

    // Event Moderation
    'admin/pengajuan-lokasi' =>
        'admin/pengajuan-lokasi.php',

    'admin/antrean-acara' =>
        'admin/antrean-acara.php',

    'admin/tinjauan-acara' =>
        'admin/tinjauan-acara.php',

    // Moderation Results
    // -

    // User Management
    'admin/pengguna' =>
        'admin/pengguna.php',

    'admin/detail-pengguna' =>
        'admin/detail-pengguna.php',

    'admin/penyelenggara' =>
        'admin/penyelenggara.php',

    // Communication
    'admin/notifikasi' =>
        'admin/notifikasi.php',
    'admin/permohonan-akun' =>
        'admin/permohonan-akun.php',

    // Reports
    'admin/laporan' =>
        'admin/laporan.php',

    'admin/sebaran-spasial' =>
        'admin/sebaran-spasial.php',

];


/*
|--------------------------------------------------------------------------
| 404 NOT FOUND HANDLER
|--------------------------------------------------------------------------
*/

// Redirect legacy /masuk → /login
if ($path === 'masuk') {
    header('Location: ' . BASE_URL . '/login', true, 301);
    exit;
}

if (!array_key_exists($path, $routes)) {

    http_response_code(404);

    header('Content-Type: text/html; charset=utf-8');

    $homeUrl = htmlspecialchars(
        BASE_URL . '/',
        ENT_QUOTES,
        'UTF-8'
    );

    echo <<<HTML
    <!DOCTYPE html>
    <html lang="id">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport"
              content="width=device-width, initial-scale=1.0">

        <title>404 — TIXORA</title>

        <style>
            * {
                box-sizing: border-box;
            }

            body {
                margin: 0;
                min-height: 100vh;
                display: flex;
                align-items: center;
                justify-content: center;
                font-family: Arial, sans-serif;
                background: #f8fafc;
                color: #0f172a;
            }

            .container {
                max-width: 480px;
                padding: 32px;
                text-align: center;
            }

            h1 {
                font-size: 96px;
                margin: 0;
                color: #2563eb;
            }

            p {
                color: #64748b;
                line-height: 1.7;
            }

            a {
                display: inline-block;
                margin-top: 24px;
                padding: 12px 24px;
                background: #2563eb;
                color: white;
                text-decoration: none;
                border-radius: 8px;
            }

            a:hover {
                background: #1d4ed8;
            }
        </style>
    </head>

    <body>
        <main class="container">
            <h1>404</h1>

            <h2>Halaman Tidak Ditemukan</h2>

            <p>
                Halaman yang kamu cari tidak tersedia
                atau telah dipindahkan.
            </p>

            <a href="{$homeUrl}">
                Kembali ke Beranda
            </a>
        </main>
    </body>
    </html>
    HTML;

    exit;
}


/*
|--------------------------------------------------------------------------
| PAGE RESOLUTION
|--------------------------------------------------------------------------
*/

$pageFile = PAGES_DIR . $routes[$path];


/*
|--------------------------------------------------------------------------
| PAGE FILE VALIDATION
|--------------------------------------------------------------------------
*/

if (!is_file($pageFile)) {

    error_log(
        sprintf(
            '[TIXORA ROUTER] Missing page: %s | Route: %s',
            $pageFile,
            $path
        )
    );

    http_response_code(500);

    header('Content-Type: text/html; charset=utf-8');

    echo <<<HTML
    <!DOCTYPE html>
    <html lang="id">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport"
              content="width=device-width, initial-scale=1.0">

        <title>500 — TIXORA</title>
    </head>

    <body style="
        font-family: Arial, sans-serif;
        text-align: center;
        padding: 100px 20px;
    ">
        <h1>500</h1>

        <h2>Terjadi Kesalahan Server</h2>

        <p>
            Halaman tidak dapat dimuat saat ini.
        </p>
    </body>
    </html>
    HTML;

    exit;
}


/*
|--------------------------------------------------------------------------
| PAGE RENDERING
|--------------------------------------------------------------------------
|
| Hanya satu halaman yang dimuat.
|
| Jangan require front controller dari dalam pages/.
|
*/

require $pageFile;

exit;