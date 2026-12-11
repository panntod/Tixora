<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}

// Uji pengiriman Brevo Transactional Email API.
//   php bin/test-email.php alamat-tujuan@example.com
//   docker compose exec app php bin/test-email.php alamat-tujuan@example.com
require_once __DIR__ . '/../api/helpers/MailHelper.php';

$to = $argv[1] ?? '';
if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Pemakaian: php bin/test-email.php alamat-tujuan@example.com\n");
    exit(1);
}

echo 'BREVO_API_KEY   : ' . (MailHelper::env('BREVO_API_KEY') !== '' ? '(terisi)' : '(kosong)') . "\n";
echo 'MAIL_FROM_ADDRESS: ' . (MailHelper::env('MAIL_FROM_ADDRESS') !== '' ? '(terisi)' : '(kosong)') . "\n";
echo 'PHP cURL        : ' . (function_exists('curl_init') ? 'tersedia' : 'tidak tersedia') . "\n\n";
if (!MailHelper::isConfigured()) {
    fwrite(STDERR, "GAGAL: konfigurasi Brevo belum lengkap atau ekstensi cURL tidak tersedia.\n");
    exit(1);
}

$ok = MailHelper::sendPasswordReset($to, 'Penguji', 'https://example.com/atur-ulang-kata-sandi?token=contoh-token-uji', 60);
if ($ok) {
    echo "BERHASIL: Brevo menerima email pengujian. Periksa kotak masuk dan folder spam.\n";
    exit(0);
}
fwrite(STDERR, 'GAGAL: ' . MailHelper::lastError() . "\n");
exit(1);