# Dokumentasi Teknis — Pemulihan Kata Sandi TIXORA

## Arsitektur dan alur

1. Pengguna mengirim alamat email melalui `POST /lupa-kata-sandi` dengan token CSRF.
2. Aplikasi mencatat batas permintaan berdasarkan email dan alamat IP pada `rate_limits`.
3. Untuk akun aktif yang memenuhi batas, aplikasi menghasilkan token 256-bit dengan `random_bytes(32)`, menyimpan SHA-256 hash-nya pada `password_resets`, dan menonaktifkan token aktif sebelumnya.
4. URL reset dibentuk dari `TIXORA_PUBLIC_URL` (ditambah `BASE_URL` jika aplikasi dipasang pada subpath), bukan dari header `Host`.
5. Email dikirim melalui Brevo Transactional Email API. Kegagalan pengiriman membuat token terkait dinonaktifkan agar tautan yang tidak terkirim tidak tetap aktif.
6. Halaman reset memvalidasi hash, status penggunaan, dan kedaluwarsa. Saat POST, token dibaca ulang dengan `SELECT ... FOR UPDATE`; password dan status penggunaan token diperbarui dalam transaksi yang sama.
7. Pengguna diarahkan ke halaman login. Aplikasi tidak membuat sesi login otomatis.

## Database

- `password_resets`: `id` (UUID PK), `user_id` (FK ke `users.id`), `token_hash` (unik), `expires_at`, `used_at`, `created_at`.
- `rate_limits`: menyimpan hitungan percobaan berdasarkan identifier dan jenis pembatasan.
- Tidak ada migration baru untuk perubahan integrasi Brevo. Skema reset dan rate limit yang sudah ada digunakan kembali.

## Konfigurasi Brevo

Environment variable server:

- `BREVO_API_KEY`: API key privat Brevo.
- `MAIL_FROM_ADDRESS`: alamat sender yang diverifikasi.
- `MAIL_FROM_NAME`: nama pengirim.
- `TIXORA_PUBLIC_URL`: origin kanonis (HTTPS pada staging dan production).
- `APP_ENV`: `production` untuk menerapkan validasi HTTPS.

Endpoint: `POST https://api.brevo.com/v3/smtp/email`. Header autentikasi `api-key` dikirim hanya dari backend. Request berisi `sender`, `to`, `subject`, dan satu jenis body. Implementasi memilih `htmlContent`; `textContent` hanya digunakan oleh helper bila HTML tidak disediakan, karena endpoint Brevo mendokumentasikan satu body type per request. Aplikasi menganggap pengiriman diterima hanya jika status HTTP `201`, response JSON valid, dan `messageId` tersedia. Timeout koneksi 8 detik dan total 20 detik; verifikasi TLS tetap aktif.

## Kontrol keamanan

- Token acak 32 byte, hanya hash SHA-256 disimpan.
- Kedaluwarsa 60 menit dan satu kali pakai.
- Token aktif terdahulu dinonaktifkan saat token baru dibuat.
- Reset menggunakan transaksi dan row-level lock untuk mencegah pemakaian bersamaan.
- Password minimal 8 karakter dan di-hash menggunakan `PASSWORD_BCRYPT`, konsisten dengan autentikasi existing.
- Form POST dilindungi CSRF.
- Respons permintaan reset generik untuk email terdaftar maupun tidak.
- Rate limit awal: 3 permintaan/email/60 menit dan 10 permintaan/IP/60 menit.
- IP diambil dari `REMOTE_ADDR`; `X-Forwarded-For` tidak dipercaya tanpa konfigurasi trusted proxy. Pada platform proxy, ini dapat menggabungkan pengguna di belakang proxy yang sama dan perlu penyesuaian CIDR tepercaya untuk pembatasan IP yang akurat.
- Halaman reset mengirim `Cache-Control: no-store` dan `Referrer-Policy: no-referrer`. Token tetap berada pada URL sehingga server/proxy access log perlu dikonfigurasi agar query string sensitif tidak disimpan.
- API key dan response provider mentah tidak dicatat ke log.

## Admin

Aksi reset oleh Admin tetap memakai helper pengiriman yang sama dan masa berlaku 60 menit. Jika pengiriman gagal, token baru ditandai tidak aktif dan Admin mendapat notifikasi kegagalan. Admin tidak pernah menerima password pengguna.

## Pengujian

Jalankan pemeriksaan sintaks dengan `find . -name '*.php' -print0 | xargs -0 -n1 php -l`. Uji pengiriman satu alamat email terkontrol melalui `php bin/test-email.php alamat@example.com`. Pengujian provider memerlukan API key valid, sender terverifikasi, ekstensi cURL, dan akses jaringan.

## Troubleshooting

- `Konfigurasi ... belum lengkap`: isi API key dan sender email.
- HTTP 401/403: periksa API key, scope, dan izin transactional email.
- HTTP 400: periksa sender dan format penerima.
- HTTP 429: tunggu dan periksa batas provider.
- HTTP 5xx/timeout: periksa status layanan dan jaringan; pengguna dapat meminta tautan baru sesuai rate limit.
- URL reset salah: pastikan `TIXORA_PUBLIC_URL` merupakan origin publik yang benar, tanpa slash akhir, dan HTTPS pada staging dan production.

## Rollback

Perubahan tidak menambah atau mengubah schema database. Rollback aplikasi dilakukan dengan mengembalikan file-file pada delta ZIP ke versi sebelumnya dan membangun ulang image. Tidak ada migration rollback yang diperlukan.
