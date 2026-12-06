# Konfigurasi environment

Jangan menyimpan nilai credential production di repository. `.env.example` hanya contoh dan harus disalin ke `.env` lokal yang tidak di-commit. Untuk PHP native/CLI, `EnvHelper` otomatis memuat `.env` jika ada (tanpa menimpa environment shell/container yang sudah disetel), dan `Database.php` tetap mendukung fallback `api/config/database.local.php`.

| Variable | Wajib | Default / contoh | Fungsi |
|---|---|---|---|
| `DATABASE_URL` | Ya untuk Neon/Docker | `postgresql://user:password@host/db?sslmode=require` | Connection string PostgreSQL |
| `DB_HOST` | Alternatif `DATABASE_URL` | `127.0.0.1` | Host PostgreSQL |
| `DB_PORT` | Tidak | `5432` | Port PostgreSQL |
| `DB_DATABASE` | Tidak | `db_tixora` | Nama database |
| `DB_USERNAME` | Tidak | `postgres` | Username database |
| `DB_PASSWORD` | Ya bila tidak memakai DATABASE_URL/local config | kosong | Password database |
| `DB_SSLMODE` | Tidak | otomatis `require` untuk host Neon | SSL mode PDO |
| `AUTO_MIGRATE` | Docker | `true` pada entrypoint | Jalankan migration saat container start; gagal migration menghentikan startup |
| `TIXORA_ENV` | Direkomendasikan | `production` | Environment canonical: production/development/testing |
| `APP_ENV` | Alias kompatibilitas Docker | mengikuti `TIXORA_ENV` | Alias legacy; `TIXORA_ENV` lebih utama |
| `APP_TIMEZONE` | Direkomendasikan | `Asia/Jakarta` | PHP timezone dan PostgreSQL session timezone |
| `TIXORA_QR_SECRET` | Wajib production | random secret minimal 32 karakter | HMAC QR ticket; harus stabil antar-restart |
| `TIXORA_PUBLIC_URL` | Wajib production | `https://domain-anda` | URL canonical untuk signed QR link |
| `TIXORA_PAYMENT_SANDBOX` | Tidak | `false` | Sandbox pembayaran; hanya development/testing dengan opt-in eksplisit |
| `TIXORA_TRUSTED_PROXIES` | Jika memakai reverse proxy | daftar IP dipisah koma | Proxy yang dipercaya untuk `X-Forwarded-Proto` |
| `TIXORA_FORCE_HTTPS` | Opsional | `false` | Paksa secure cookie bila platform menjamin HTTPS |
| `PORT` | Platform container | `80` | Port Apache internal yang disetel entrypoint |
| `SMTP_HOST` | Hanya jika email diaktifkan | kosong | SMTP host; tanpa ini email tidak terkirim |
| `SMTP_PORT` | Jika SMTP | `587` | Port SMTP |
| `SMTP_ENCRYPTION` | Jika SMTP | `tls` | `tls`, `ssl`, atau `none` sesuai provider |
| `SMTP_USERNAME` / `SMTP_PASSWORD` | Jika SMTP | kosong | Credential SMTP |
| `MAIL_FROM_ADDRESS` | Opsional | fallback alamat dari SMTP user | Alamat pengirim |
| `MAIL_FROM_NAME` | Opsional | `TIXORA` | Nama pengirim |
| `SMTP_USER` / `SMTP_PASS` | Legacy alias | — | Alias kompatibilitas yang dibaca `MailHelper` |

`Database.php` juga membaca `api/config/database.local.php` sebagai fallback lokal; file tersebut tidak boleh di-commit. Untuk native PHP, export juga `TIXORA_QR_SECRET`, `TIXORA_ENV`, SMTP, dan variable aplikasi lain yang diperlukan ke environment proses. Jangan mengaktifkan sandbox pada production. SMTP belum dikonfigurasi berarti email tidak dikirim; sistem tidak boleh mengklaim pengiriman berhasil.
