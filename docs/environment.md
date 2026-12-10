# Environment TIXORA — Prioritas Utama (baseline v21)

Dokumen sementara tahap 1; inventaris final seluruh konfigurasi, alias dan dokumentasi operasi diselesaikan setelah persetujuan tahap 2. Jangan commit `.env`, `api/config/database.local.php`, `api/config/qr_secret.key`, log atau dump. Nilai contoh adalah placeholder, bukan credential. Runtime PHP membaca env proses dahulu, kemudian `$_ENV`/`$_SERVER`, lalu `.env` root untuk key yang belum ada (`EnvHelper`). Nilai eksplisit kosong tidak ditimpa oleh file; getter lama untuk email menggunakan default bila kosong. Docker Compose membaca `.env` melalui `env_file`; override kontainer harus eksplisit. Restart/redeploy seluruh instance setelah perubahan. Jangan menaruh alias lama yang konflik di environment hosting.

| Variabel | Pembaca / tipe dan default | Fungsi, sumber, konsekuensi |
|---|---|---|
| `TIXORA_ENV`, `APP_ENV` | ConfigHelper; enum development/local/dev, testing/test, staging, production/prod; default production jika keduanya tidak ada | Alias setara setelah normalisasi; konflik, nilai kosong atau tidak dikenal menghentikan boot; tentukan keduanya sama. Development lokal; staging demo HTTPS; production resmi. |
| `APP_TIMEZONE` | ConfigHelper, Database; default dan satu-satunya nilai `Asia/Jakarta` | PHP dan PostgreSQL memakai waktu WIB karena timestamp historis tanpa timezone. Jangan ubah zona waktu tanpa migrasi data terencana. |
| `TIXORA_PAYMENT_SANDBOX` | ConfigHelper/PaymentHelper; bool default false | true/1/yes/on atau false/0/no/off; nilai lain termasuk kosong ditolak. Hanya nonproduction + true; production tetap tidak bisa simulasi. Gateway live belum ada. |
| `TIXORA_PUBLIC_URL` | ConfigHelper, TicketLinkHelper, MailHelper, API CORS; wajib eksplisit | URL kanonis lengkap, HTTPS pada staging/production/HTTPS request, HTTP lokal boleh; tanpa userinfo/query/fragment; subfolder diperbolehkan bila routing mendukung. Ambil dari domain publik hosting; salah menyebabkan QR/reset gagal dan startup Docker ditolak. |
| `TIXORA_QR_SECRET` | ConfigHelper/TicketLinkHelper; wajib semua mode; min 32 karakter, stabil | SECRET; buat 64 hex dengan `php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'`. Jangan gunakan contoh atau password dummy; validasi bukan bukti entropi. Simpan secret manager hosting, sama untuk semua instance. Rotasi menginvalidasi signature lama; reissue tiket. |
| `TIXORA_FORCE_HTTPS` | ConfigHelper/AuthHelper; bool default false | true hanya jika TLS dijamin oleh platform dan HTTP dialihkan di edge; tidak membuat sertifikat atau redirect sendiri. Cookie Secure; salah pada localhost HTTP bisa menghalangi login. |
| `TIXORA_TRUSTED_PROXIES` | ConfigHelper; daftar IP literal IPv4/IPv6 dipisah koma, default kosong | IP peer reverse proxy yang benar-benar dipercaya untuk X-Forwarded-Proto, bukan IP publik sembarang/CIDR. Ambil dari konfigurasi jaringan provider; kosong bila tidak dibutuhkan atau FORCE_HTTPS sesuai edge. |
| `DATABASE_URL` | Database, migrate, check-config; koneksi PostgreSQL URI postgres/postgresql | SECRET. Neon Dashboard Connect → pilih branch, database, role, direct connection (non-pooler); salin URI; encode karakter khusus password. Prioritas di atas DB_* kecuali DB_SSLMODE eksplisit. Patch menolak endpoint `-pooler.` karena timezone sesi dan advisory lock. Salah/absen tanpa alternatif menghalangi startup. |
| `DB_HOST` | Database; default 127.0.0.1 di lokal | Alternatif URI, host direct tanpa port. Wajib eksplisit staging/production jika URI kosong. |
| `DB_PORT` | Database/check-config; 5432, 1–65535 | Port PostgreSQL; dari provider; diabaikan oleh koneksi URI jika ada. |
| `DB_DATABASE` | Database; db_tixora lokal | Nama database, bukan nama project; wajib eksplisit jika URI tidak ada pada deployment publik. |
| `DB_USERNAME`, `DB_PASSWORD` | Database; postgres/kosong lokal | Role/password; password SECRET. Dari Neon role; deployment publik tanpa URI wajib keduanya. Role runtime least privilege, migrator owner terpisah bila memungkinkan. |
| `DB_SSLMODE` | Database; default require untuk Neon/staging/production, libpq default untuk lokal | enum disable/allow/prefer/require/verify-ca/verify-full; publik/Neon hanya require/verify-ca/verify-full. Override URI sslmode; gunakan verify-full jika trust store mendukung. Jangan menurunkan TLS. |
| `AUTO_MIGRATE` | check-config/Docker entrypoint; bool default false | false disarankan: migrasi manual via direct migrator; true hanya jika runtime memiliki kewenangan DDL dan strategi deploy mengizinkan. Ledger harus lengkap sebelum web start. |
| `PORT` | Docker entrypoint/check-config; default 80; 1–65535 | Port internal Apache, hosting dapat menginjeksi. Compose lokal memetakan 8080:80; ubah mapping jika internal berbeda. |
| `BREVO_API_KEY` | MailHelper; kosong | SECRET; API key dari dashboard Brevo, bukan SMTP password. Wajib untuk reset email; tidak tersedia berarti pengiriman tidak diklaim sukses. Batasi akses/rotasi. |
| `MAIL_FROM_ADDRESS` | MailHelper; kosong | Sender email yang telah diverifikasi di Brevo; format email. Bersama API key diperlukan. |
| `MAIL_FROM_NAME` | MailHelper; default TIXORA | Nama sender tampilan, bukan alamat/kredensial. |
| `TIXORA_MAP_TILE_URL` | SpatialHelper; default `https://tile.openstreetmap.org/{z}/{x}/{y}.png` | URL template provider yang sah; HTTPS staging/production; isi sesuai ketentuan provider. Jangan taruh token rahasia server pada URL tile publik. |
| `TIXORA_MAP_ATTRIBUTION` | SpatialHelper; default OpenStreetMap attribution existing | Atribusi provider, tampilan publik. |
| `TIXORA_INITIAL_ADMIN_EMAIL`, `TIXORA_INITIAL_ADMIN_NAME`, `TIXORA_INITIAL_ADMIN_PASSWORD` | bin/create-admin.php; tidak ada default | Provisioning CLI saja; email valid, nama 3–255 byte, password SECRET 16–72 byte. `--confirm-first-admin`; hapus env setelah selesai. Tidak untuk DB yang sudah punya admin. |
| `TIXORA_DEMO_PASSWORD` | bin/seed-demo.php; tidak ada default | SECRET 12–72 byte; nonproduction DB kosong saja dengan `--confirm-demo`; hapus setelah seed; tidak untuk data Polinema existing. |
| `TIXORA_LOCATION_TEST_CONFIRM` | bin/test-event-location-db.php; `yes` | Test-only + `--isolated`; fixture committed, buang branch disposable setelah test. Tidak disimpan di runtime. |
| `TIXORA_HARDENING_TEST_CONFIRM` | bin/test-critical-hardening-db.php; `yes` | Test-only baru; testing + sandbox true + `--isolated`; fixture committed. Jangan jalankan pada DB aktif. |

`SMTP_*`, `SMTP_USER`, `SMTP_PASS` bukan konfigurasi mail aktif pada source ini. Fallback `api/config/database.local.php` hanya development (Docker check-config tetap memerlukan URI/DB_HOST eksplisit). Tidak ada env scheduler khusus; CLI maintenance memakai koneksi runtime direct. Variabel lingkungan internal PHP/Apache bukan konfigurasi bisnis TIXORA. `TIXORA_FORCE_HTTPS` bukan pengganti TLS.

## Template development lokal
```env
TIXORA_ENV=development
APP_ENV=development
APP_TIMEZONE=Asia/Jakarta
DATABASE_URL=postgresql://USER:PASSWORD@DIRECT_HOST:5432/DB?sslmode=require
AUTO_MIGRATE=false
PORT=80
TIXORA_PUBLIC_URL=http://localhost:8080
TIXORA_QR_SECRET=<SECRET_DEVELOPMENT_STABIL>
TIXORA_PAYMENT_SANDBOX=true
TIXORA_FORCE_HTTPS=false
TIXORA_TRUSTED_PROXIES=
```
## Template staging/demo PBL
```env
TIXORA_ENV=staging
APP_ENV=staging
APP_TIMEZONE=Asia/Jakarta
DATABASE_URL=postgresql://DEMO_ROLE:PASSWORD@DIRECT_HOST:5432/DEMO_DB?sslmode=require
AUTO_MIGRATE=false
PORT=80
TIXORA_PUBLIC_URL=https://demo.example.test
TIXORA_QR_SECRET=<SECRET_DEMO_STABIL>
TIXORA_PAYMENT_SANDBOX=true
TIXORA_FORCE_HTTPS=true
TIXORA_TRUSTED_PROXIES=
BREVO_API_KEY=<API_KEY_TEST_JIKA_DIPERLUKAN>
MAIL_FROM_ADDRESS=sender@example.test
MAIL_FROM_NAME=TIXORA
```
Staging harus memakai DB terisolasi, akses penguji, HTTPS nyata, secret stabil. URL localhost QR tidak bisa dibuka perangkat lain. Isi `PORT` sesuai injeksi hosting, `FORCE_HTTPS=true` hanya jika edge menjamin TLS.

## Template production HTTPS
```env
TIXORA_ENV=production
APP_ENV=production
APP_TIMEZONE=Asia/Jakarta
DATABASE_URL=postgresql://RUNTIME_ROLE:PASSWORD@DIRECT_HOST:5432/DB?sslmode=require
AUTO_MIGRATE=false
PORT=80
TIXORA_PUBLIC_URL=https://tixora.example.test
TIXORA_QR_SECRET=<SECRET_PRODUCTION_STABIL>
TIXORA_PAYMENT_SANDBOX=false
TIXORA_FORCE_HTTPS=true
TIXORA_TRUSTED_PROXIES=
BREVO_API_KEY=<API_KEY_PRODUCTION>
MAIL_FROM_ADDRESS=sender@example.test
MAIL_FROM_NAME=TIXORA
```
Production tidak menerima pembayaran simulasi. Belum ada provider live, jadi jangan mengumumkan dukungan transaksi sungguhan. Semua placeholder wajib diganti; jangan copy literal.

## Migrator / maintenance
Gunakan secret store proses untuk `DATABASE_URL` direct role migrator saat `php bin/migrate.php`; jangan menyalin kredensial migrator ke kontainer web. Environment/timezone tetap sama dengan target. `php bin/check-config.php --database` memeriksa ledger setelah migrasi. `php bin/maintenance.php --dry-run --limit=100` baca-saja; `php bin/maintenance.php --limit=100` melakukan perubahan. Jalankan dari cron/service terpisah dengan role runtime yang memiliki hak SELECT/UPDATE tickets/payments/events dan INSERT log workflow; tidak perlu DDL. Lihat laporan.
