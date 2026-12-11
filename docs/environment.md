# Environment TIXORA — Inventaris final (v21 + Prioritas 1 + Prioritas 2)

Inventaris ini berdasarkan pembaca environment aktual pada source PHP, Docker dan CLI final. Jangan commit `.env`, `api/config/database.local.php`, `api/config/qr_secret.key`, log atau dump. Nilai contoh adalah placeholder, bukan credential. Runtime PHP membaca env proses dahulu, kemudian `$_ENV`/`$_SERVER`, lalu `.env` root untuk key yang belum ada (`EnvHelper`). Nilai eksplisit kosong tidak ditimpa oleh file; getter lama untuk email menggunakan default bila kosong. Docker Compose membaca `.env` melalui `env_file`; override kontainer harus eksplisit. Restart/redeploy seluruh instance setelah perubahan. Jangan menaruh alias lama yang konflik di environment hosting.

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
| `TIXORA_MAP_TILE_URL` | SpatialHelper; default `https://tile.openstreetmap.org/{z}/{x}/{y}.png` | URL template provider yang sah; HTTPS staging/production atau HTTPS request; URL tanpa userinfo, wajib placeholder {z}/{x}/{y}; invalid kembali ke OSM default. Isi sesuai ketentuan provider. Jangan taruh token rahasia server pada URL tile publik. |
| `TIXORA_MAP_ATTRIBUTION` | SpatialHelper; default © OpenStreetMap contributors | Atribusi provider, tampilan publik. |
| `TIXORA_INITIAL_ADMIN_EMAIL`, `TIXORA_INITIAL_ADMIN_NAME`, `TIXORA_INITIAL_ADMIN_PASSWORD` | bin/create-admin.php; tidak ada default | Provisioning CLI saja; email valid, nama 3–255 byte, password SECRET 16–72 byte. `--confirm-first-admin`; hapus env setelah selesai. Tidak untuk DB yang sudah punya admin. |
| `TIXORA_DEMO_PASSWORD` | bin/seed-demo.php; tidak ada default | SECRET 12–72 byte; nonproduction DB kosong saja dengan `--confirm-demo`; hapus setelah seed; tidak untuk data Polinema existing. |
| `TIXORA_LOCATION_TEST_CONFIRM` | bin/test-event-location-db.php; `yes` | Test-only + `--isolated`; fixture committed, buang branch disposable setelah test. Tidak disimpan di runtime. |
| `TIXORA_HARDENING_TEST_CONFIRM` | bin/test-critical-hardening-db.php; `yes` | Test-only; testing + sandbox true + `--isolated`; fixture committed. Jangan jalankan pada DB aktif. |
| `TIXORA_OPTIMIZATION_TEST_CONFIRM` | bin/test-system-optimization-db.php; `yes` | Test-only baru; testing + sandbox true + `--isolated`; fixture committed. Jangan gunakan DB aktif. |
| `TIXORA_TEST_EMPTY` | bin/test-critical-hardening.php; nilai internal | Bukan env deployment; test override empty mengisi dan menghapusnya sendiri. |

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


## Matriks nilai yang direkomendasikan dan kewajiban

| Key | Development lokal | Staging/demo | Production | Kewajiban/secret |
|---|---|---|---|---|
| TIXORA_ENV | development | staging | production | eksplisit dianjurkan; bukan secret |
| APP_ENV | development | staging | production | alias opsional; harus konsisten |
| APP_TIMEZONE | Asia/Jakarta | Asia/Jakarta | Asia/Jakarta | opsional karena default sama |
| DATABASE_URL | direct DB development | direct DB demo | direct DB production, role runtime | wajib URI atau alternatif DB_*; secret |
| DB_HOST | localhost / direct host dev | direct host demo | direct host production | jika tanpa URI; nonsecret |
| DB_PORT | 5432 | port provider (biasanya 5432) | port provider | alternatif; check-config memvalidasi jika diset walau URI ada |
| DB_DATABASE | db_tixora atau nama DB dev | nama DB demo | nama DB resmi | jika tanpa URI; metadata internal |
| DB_USERNAME | role dev | role runtime demo | role runtime least privilege | jika tanpa URI; metadata internal |
| DB_PASSWORD | password dev | password role demo | password role runtime | jika tanpa URI; secret |
| DB_SSLMODE | require untuk Neon; disable hanya DB lokal terisolasi | require/verify-full | require/verify-full | opsional, override URI jika nonkosong |
| AUTO_MIGRATE | false | false | false | opsional, bool; true hanya migrator berizin |
| PORT | 80 (mapping 8080) | sesuai platform | sesuai platform | opsional; integer |
| TIXORA_PUBLIC_URL | http://localhost:8080 | URL HTTPS demo | URL HTTPS resmi | wajib; bukan secret |
| TIXORA_QR_SECRET | key dev stabil | key demo stabil | key production stabil | wajib; secret berbeda per environment |
| TIXORA_PAYMENT_SANDBOX | true saat menguji pembayaran | true untuk demo | false | opsional; production selalu menolak |
| TIXORA_FORCE_HTTPS | false untuk HTTP | true hanya pada edge TLS | true hanya pada edge TLS | opsional; bool |
| TIXORA_TRUSTED_PROXIES | kosong | IP reverse proxy yang sah atau kosong | IP reverse proxy yang sah atau kosong | opsional, bukan daftar IP user |
| BREVO_API_KEY | kosong / key test | key sender demo | key produksi | kondisional email; secret |
| MAIL_FROM_ADDRESS | kosong / sender test | sender terverifikasi | sender resmi terverifikasi | kondisional email |
| MAIL_FROM_NAME | TIXORA | TIXORA | TIXORA | opsional |
| TIXORA_MAP_TILE_URL | default HTTPS OSM | provider HTTPS | provider HTTPS sesuai beban | opsional; publik, bukan secret |
| TIXORA_MAP_ATTRIBUTION | default | atribusi provider | atribusi provider | opsional; tampil publik |
| TIXORA_INITIAL_ADMIN_EMAIL | sementara jika perlu | sementara jika DB baru | sementara jika DB baru | CLI provisioning; identitas, jangan log |
| TIXORA_INITIAL_ADMIN_NAME | sementara | sementara | sementara | CLI provisioning |
| TIXORA_INITIAL_ADMIN_PASSWORD | random 16–72 byte | random 16–72 byte | random 16–72 byte | secret, CLI provisioning |
| TIXORA_DEMO_PASSWORD | random 12–72 byte | random 12–72 byte jika DB kosong | jangan set | secret, CLI nonproduction |
| TIXORA_LOCATION_TEST_CONFIRM | yes hanya disposable | jangan set di runtime | jangan set | test-only |
| TIXORA_HARDENING_TEST_CONFIRM | yes hanya testing disposable | jangan set | jangan set | test-only |
| TIXORA_OPTIMIZATION_TEST_CONFIRM | yes hanya testing disposable | jangan set | jangan set | test-only |
| TIXORA_TEST_EMPTY | diatur test internal | jangan set | jangan set | internal test |

### Cara memperoleh nilai dan memverifikasi secara aman

- Neon: pada dashboard database pilih branch yang benar, database dan role; gunakan **direct** connection (host tanpa `-pooler`), bukan pooled. Salin URI secara privat dari Connect; migrator memakai role pemilik objek/berizin DDL, web/maintenance memakai role runtime. Bila memecah URI, `DB_HOST` bukan URL, `DB_PORT` numerik, `DB_DATABASE` nama database, `DB_USERNAME` nama role, `DB_PASSWORD` password role; jangan menyimpan kedua konfigurasi dengan nilai saling berbeda. `DATABASE_URL` menang, `DB_SSLMODE` eksplisit nonkosong mengoverride query URI. Password URI yang mengandung karakter khusus harus di-percent-encode. `DB_SSLMODE` kosong dianggap tidak diatur; URI kosong beralih ke DB_*; pada staging/production DB_HOST, DB_DATABASE, DB_USERNAME, DB_PASSWORD harus eksplisit bila URI kosong. Database.local.php hanya development; nilai fallback masing-masing field berlaku jika env tidak ada. PDO menggunakan WIB dan search_path public. Koneksi pooled belum didukung oleh kode sekarang.
- Domain: salin domain HTTPS publik dari deployment; URL tidak boleh memuat query, fragment, userinfo, spasi atau backslash. Subfolder harus cocok dengan routing aktual. `PORT` adalah port Apache internal, tidak harus sama dengan port HTTPS publik. Bila TLS diterminasi proxy, hanya percayai alamat peer proxy yang diketahui; jangan menerima X-Forwarded-Proto dari internet. FORCE_HTTPS hanya deklarasi edge yang sudah menegakkan TLS.
- QR: jalankan `php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'` sekali di terminal privat; simpan hasil pada secret store. Panjang minimal 32, tidak boleh placeholder, kontrol, spasi tepi, atau kurang dari 8 karakter berbeda; ini validasi bentuk, bukan jaminan entropi. Pertahankan key lama yang tidak terekspos. Jika bocor, hentikan pemindaian sementara, rotasi semua instance sekaligus, restart, minta peserta membuka/mengunduh QR baru, uji verifikasi dan check-in; QR lama tidak lagi valid. Jangan menyimpan fallback key. Jangan mengirim secret dalam chat atau commit.
- Brevo: buat akun, verifikasi sender/domain, buat API key untuk Transactional Email API, atur API key dan sender di secret store; SMTP_HOST/SMTP_PORT/SMTP_USERNAME/SMTP_PASSWORD/SMTP_USER/SMTP_PASS dan konfigurasi SMTP lain tidak dibaca. MailHelper menggunakan EnvHelper::get (nilai kosong menjadi default). `php bin/health.php` hanya memeriksa keberadaan/format dan ekstensi, bukan delivery. `php bin/test-email.php alamat-yang-anda-kuasai` benar-benar mengirim satu email; jalankan dengan izin setelah konfigurasi benar.
- GIS: tile URL dan atribusi dikirim ke browser. Provider tile dapat memerlukan perjanjian penggunaan; jangan memasukkan secret server pada URL. Geocoding Nominatim dilakukan melalui server pada pencarian eksplisit; endpoint provider tetap di kode, tidak ada variable untuk mengubahnya. Cache positif 30 hari dan kosong 10 menit; pembersihan dijalankan terpisah.
- CLI provisioning: set key sementara pada proses privat, jalankan `php bin/create-admin.php --confirm-first-admin` hanya DB tanpa admin, atau `php bin/seed-demo.php --confirm-demo` hanya DB nonproduction kosong. Setelah selesai unset dari shell/secret store. Jangan pakai pada data demo Polinema yang telah ada.
- Scheduler: tidak membutuhkan env baru. Gunakan environment runtime yang sama, direct DB dengan grant SELECT/UPDATE/INSERT yang sudah diperlukan oleh P1; pembersihan tambahan membutuhkan DELETE pada rate_limits dan spatial_geocode_cache saja. Gunakan `php bin/maintenance.php --dry-run --limit=100` dan `php bin/maintenance-cleanup.php --dry-run --limit=1000` terlebih dahulu. Storage audit/health read-only. Tidak ada cron yang otomatis diaktifkan.
- Verifikasi tanpa secret: `php bin/check-config.php`; `php bin/check-config.php --database`; `php bin/health.php`; `php bin/storage-audit.php`. Jangan printenv atau screenshot env lengkap. Setelah perubahan runtime restart/redeploy semua instance; perubahan CLI export hanya memengaruhi proses baru. Gunakan credential berbeda di development, staging dan production.

### Test disposable (bukan konfigurasi hosting aktif)

Siapkan database terpisah, ledger 001–022, `TIXORA_ENV=testing`, `APP_ENV=testing`, `TIXORA_PAYMENT_SANDBOX=true`, URL dan key test yang sah. Jalankan dari proses yang memiliki database URL disposable:

```bash
TIXORA_LOCATION_TEST_CONFIRM=yes php bin/test-event-location-db.php --isolated
TIXORA_HARDENING_TEST_CONFIRM=yes php bin/test-critical-hardening-db.php --isolated
TIXORA_OPTIMIZATION_TEST_CONFIRM=yes php bin/test-system-optimization-db.php --isolated
```

Ketiganya dapat menyimpan fixture committed. Hapus branch disposable setelah pemeriksaan; jangan mengarahkan perintah ke DB aktif. Test PHP murni tidak memerlukan database dan tidak mengirim email.

### Variabel yang bukan konfigurasi TIXORA

`$_SERVER` seperti REMOTE_ADDR, HTTPS, HTTP_X_FORWARDED_PROTO, SCRIPT_NAME, REQUEST_METHOD, REQUEST_URI, dan header HTTP lain adalah metadata request/server, bukan pengaturan .env. Proxy/header disaring oleh ConfigHelper. PHP/Apache/Docker internal serta credential registry bukan env bisnis TIXORA; jangan menambah env yang tidak dibaca source. Tidak ada env scheduler, check-in, payment gateway, Redis, atau storage provider baru pada Prioritas 2. Variabel baru P2 hanya guard pengujian disposable `TIXORA_OPTIMIZATION_TEST_CONFIRM`. Prioritas 1 dan 2 tidak membutuhkan migrasi 023.
