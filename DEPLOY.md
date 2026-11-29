# Panduan Deploy TIXORA ke Back4App (dengan Neon PostgreSQL & Docker Hub)

Panduan lengkap untuk mempublikasikan Docker Image TIXORA ke Docker Hub dan mendeploynya ke **Back4App Containers** dengan database serverless **Neon PostgreSQL**.

---

## 📋 Ringkasan Arsitektur

- **Aplikasi Web**: Kontainer Docker TIXORA (PHP 8.2 + Apache) berjalan di Back4App Containers.
- **Database**: PostgreSQL di [Neon.tech](https://neon.tech) (Serverless, gratis & mendukung SSL).
- **Registry**: Docker Hub (`<username>/tixora:latest`).
- **Migrasi Otomatis**: Skrip `bin/migrate.php` akan otomatis menginisialisasi skema (001–004) saat container pertama kali start.

---

## 🗄️ Langkah 1: Siapkan Database di Neon.tech

1. Buka [neon.tech](https://neon.tech) dan login / register.
2. Klik **New Project**, beri nama misal `tixora-db`.
3. Pilih Region terdekat (misal: `ap-southeast-1` Singapore atau `aws-ap-southeast-1`).
4. Setelah project dibuat, pada Dashboard Neon di bagian **Connection Details**:
   - Pilih tab **Connection string**.
   - Centang opsi **Direct connection** (disarankan, tanpa embel-embel `-pooler` agar eksekusi migrasi DDL dan PDO prepared statement lancar).
   - Salin connection string yang dihasilkan, bentuknya:
     ```
     postgresql://neondb_owner:npg_xxxx@ep-cool-fog-123456.ap-southeast-1.aws.neon.tech/neondb?sslmode=require
     ```

---

## 💻 Langkah 2: Uji Coba Lokal Terlebih Dahulu

1. Salin file contoh `.env`:
   ```bash
   cp .env.example .env
   ```
2. Buka `.env` dan tempelkan connection string Neon Anda ke `DATABASE_URL`:
   ```env
   DATABASE_URL=postgresql://neondb_owner:npg_xxxx@ep-cool-fog-123456.ap-southeast-1.aws.neon.tech/neondb?sslmode=require
   AUTO_MIGRATE=true
   TIXORA_ENV=development
   TIXORA_PAYMENT_SANDBOX=true
   TIXORA_QR_SECRET=isi-dengan-secret-acak-minimal-32-karakter
   TIXORA_PUBLIC_URL=http://localhost:8080
   TIXORA_FORCE_HTTPS=false
   ```
   Simulasi hanya aktif pada environment development/testing dengan `TIXORA_PAYMENT_SANDBOX=true`.
3. Jalankan container lokal:
   ```bash
   docker compose up -d --build
   ```
4. Cek log migrasi:
   ```bash
   docker compose logs -f app
   ```
   Tixora akan otomatis terhubung ke Neon dan mengaplikasikan seluruh file migrasi bernomor (termasuk migrasi integritas terbaru).
5. Buka `http://localhost:8080` untuk memastikan aplikasi berjalan normal.
6. Hentikan container setelah selesai pengujian:
   ```bash
   docker compose down
   ```

---

## 🐳 Langkah 3: Build & Publish Docker Image ke Docker Hub

> [!IMPORTANT]
> Karena sebagian besar server cloud Back4App menggunakan arsitektur **linux/amd64 (x86_64)**, jika Anda melakukan build dari Mac Apple Silicon (M1/M2/M3/M4), **WAJIB** menyertakan flag `--platform linux/amd64` agar tidak terjadi error `exec format error` di server.

1. Login ke Docker Hub melalui terminal:
   ```bash
   docker login
   ```
   *(Masukkan username dan personal access token / password Docker Hub Anda)*

2. Build dan Push image:
   Ganti `USERNAME_DOCKERHUB` dengan username Docker Hub Anda:
   ```bash
   docker buildx build --platform linux/amd64 -t USERNAME_DOCKERHUB/tixora:latest --push .
   ```
   *(Contoh: `docker buildx build --platform linux/amd64 -t pandhuarya/tixora:latest --push .`)*

3. Setelah proses selesai, pastikan repository image Anda sudah muncul di dashboard [hub.docker.com](https://hub.docker.com).

---

## ☁️ Langkah 4: Deploy di Back4App Containers

1. Masuk ke [Back4App Dashboard](https://www.back4app.com/) dan login.
2. Klik tombol **Build new app** (atau **Create new app**).
3. Pilih opsi **Containers as a Service** (Back4App Web App).
4. Di bagian sumber deployment, pilih **Docker Hub** (atau pilih public image jika image publik):
   - Masukkan nama image: `USERNAME_DOCKERHUB/tixora:latest`
   - Jika image bersifat private, hubungkan Docker Hub credentials Anda.
5. Konfigurasi App:
   - **App Name**: `tixora`
   - **Port**: `80` (container Tixora mengekspos port 80 secara internal)
6. Di bagian **Environment Variables**, tambahkan konfigurasi production berikut:

   | Key | Value | Keterangan |
   |---|---|---|
   | `DATABASE_URL` | `postgresql://neondb_owner:npg_xxxx@ep-....neon.tech/neondb?sslmode=require` | Connection string Neon Anda |
   | `AUTO_MIGRATE` | `true` | Menjalankan migrasi database otomatis saat container start |
   | `TIXORA_ENV` | `production` | Memastikan mode produksi dan mematikan simulasi |
   | `APP_TIMEZONE` | `Asia/Jakarta` | Zona waktu aplikasi dan sesi PostgreSQL |
   | `TIXORA_QR_SECRET` | Secret acak unik minimal 32 karakter | Kunci HMAC QR; wajib dan jangan commit ke Git |
   | `TIXORA_PUBLIC_URL` | `https://tixora-xxxx.b4a.run` | URL publik HTTPS kanonis untuk QR e-ticket; wajib |
   | `TIXORA_PAYMENT_SANDBOX` | `false` | Simulasi pembayaran harus nonaktif di production |
   | `TIXORA_FORCE_HTTPS` | `true` | Set true hanya jika platform memaksa semua trafik publik melalui HTTPS |

7. Klik **Create App** (Deploy).
8. Tunggu Back4App menarik (*pull*) image dan memulai container.

> **Catatan pembayaran:** TIXORA belum memiliki integrasi payment gateway sungguhan. Dalam production, pembelian tiket berbayar akan ditahan/ditolak dan tidak ada tombol simulasi. Jangan mengubah `TIXORA_PAYMENT_SANDBOX=true` pada production. Integrasikan provider resmi beserta verifikasi webhook sebelum mengaktifkan pembayaran live.
9. Di tab **Logs**, Anda akan melihat output:
   ```text
   [TIXORA] Menyiapkan Apache untuk mendengarkan port 80...
   [TIXORA] Menjalankan migrasi database...
   === TIXORA Database Migration ===
   [OK] Terhubung ke basis data PostgreSQL.
   ...
   === Semua migrasi berhasil diaplikasikan! ===
   [TIXORA] Menjalankan web server pada port 80...
   ```
10. Setelah status menjadi **Ready / Running**, klik URL domain yang disediakan Back4App (misal `https://tixora-xxxx.b4a.run`)! 🎉

---

## Akun seed untuk development

Migration 001 memuat data seed untuk kebutuhan development/demo. Kredensial seed tidak dicantumkan di dokumentasi. Periksa akun yang dibuat pada database development, ganti password sebelum demo, dan nonaktifkan/hapus akun seed yang tidak diperlukan sebelum production.

---

## 🔐 Catatan Keamanan Sebelum Go-Live

- `api/config/database.local.php` dan `api/config/qr_secret.key` **tidak ikut** ke image/zip dan sudah di `.gitignore`. Di server semua konfigurasi dibaca dari environment variable.
- Jika password database lokal pernah ikut ter-commit/terbagikan, **ganti password-nya**.
- Data akun seed berasal dari migration 001; verifikasi dan rotasi kredensial seed sebelum production. Jangan gunakan akun seed sebagai akun operasional.
- Migrasi tercatat di tabel `schema_migrations`, jadi tidak diulang di setiap restart. `000_reset_dev.sql` tidak pernah dijalankan otomatis.

---

## ✉️ Pengaturan Email (SMTP) untuk Lupa Kata Sandi

Server container (Back4App) tidak memiliki mail server, jadi TIXORA mengirim email lewat **SMTP**. Tambahkan environment variable berikut di dashboard Back4App, Docker Compose `.env`, atau environment proses native PHP:

| Variable | Contoh | Keterangan |
|---|---|---|
| `SMTP_HOST` | `smtp.gmail.com` | **Wajib.** Tanpa ini email tidak terkirim |
| `SMTP_PORT` | `587` | 587 untuk STARTTLS, 465 untuk SSL |
| `SMTP_ENCRYPTION` | `tls` | `tls` (STARTTLS), `ssl`, atau `none` |
| `SMTP_USERNAME` | `emailanda@gmail.com` | Akun SMTP |
| `SMTP_PASSWORD` | `abcd efgh ijkl mnop` | Untuk Gmail gunakan **App Password** (akun harus mengaktifkan verifikasi 2 langkah), bukan kata sandi login |
| `MAIL_FROM_ADDRESS` | `emailanda@gmail.com` | Alamat pengirim |
| `MAIL_FROM_NAME` | `TIXORA` | Nama pengirim |

Alternatif gratis selain Gmail: Brevo (`smtp-relay.brevo.com`, port 587), Mailtrap, atau Resend (SMTP).

Uji koneksi email dari terminal (setelah variable terisi):

```bash
docker compose exec app php bin/test-email.php alamat-tujuan@gmail.com
```

Jika gagal, pesan error SMTP akan tampil di terminal dan tercatat di log server (`[TIXORA][mail]`).

## Konfigurasi waktu dan migrasi P1

- Tetapkan `APP_TIMEZONE=Asia/Jakarta` pada environment aplikasi. PHP dan setiap sesi PostgreSQL memakai zona waktu ini.
- Jadwal acara disimpan sebagai waktu lokal WIB pada kolom `TIMESTAMP` yang sudah ada; jangan menggeser semua data lama tanpa audit sampel dan backup.
- `api/migrations/perbaikan-zona-waktu.sql` adalah skrip manual administratif, bukan bagian dari runner migrasi. Bagian `UPDATE ... + INTERVAL '7 hours'` tetap dikomentari dan **tidak boleh dijalankan** sebelum dipastikan bahwa baris yang dipilih benar-benar tersimpan sebagai UTC dan belum pernah dikoreksi.
- Migrasi bernomor `015_ticket_checkin_audit.sql` dan `016_event_status_audit.sql` dijalankan oleh `php bin/migrate.php`. Runner memakai PostgreSQL advisory lock dan mencatat setiap file pada `schema_migrations`.
- Jika `AUTO_MIGRATE=true`, kegagalan migrasi kini menghentikan container. Untuk prosedur migrasi terpisah, jalankan `php bin/migrate.php` sebagai langkah deployment lalu set `AUTO_MIGRATE=false` pada container aplikasi.


## Backup, recovery, dan rollback

- Sebelum deploy yang membawa migration, buat backup PostgreSQL ke lokasi aman di luar repository dan batasi akses file backup:

  ```bash
  pg_dump --format=custom --no-owner --no-acl "$DATABASE_URL" > tixora-pre-deploy.dump
  ```

- Uji restore ke database recovery/staging terlebih dahulu. Jangan menjalankan `pg_restore --clean` terhadap database production sebagai langkah rutin; restore production hanya melalui prosedur insiden yang disetujui dan setelah memastikan target koneksi.
- Migration bernomor TIXORA bersifat forward-only pada runner. Jangan mengedit migration yang sudah tercatat pada `schema_migrations`; untuk koreksi buat migration baru. Jika migration gagal, container kini berhenti saat `AUTO_MIGRATE=true`; periksa log, kondisi schema, dan `schema_migrations`, lalu pulihkan/rekonsiliasi pada database testing sebelum retry.
- Rollback aplikasi dilakukan dengan mengembalikan deployment ke image/tag Docker sebelumnya yang immutable. Rollback image tidak otomatis membatalkan perubahan schema; migration baru harus kompatibel ke belakang atau memerlukan migration kompensasi yang dirancang terpisah.
- Rotasi `TIXORA_QR_SECRET` akan membuat signature QR lama tidak valid. Koordinasikan rotasi dengan penerbitan ulang tiket atau siapkan mekanisme multi-key sebelum mengganti secret aktif. Jangan menghapus secret lama sampai strategi tiket lama selesai.

---

## P2: Migration, pagination, cache aset, audit dan dokumentasi

Source code P2 menambahkan migration bernomor `017` sampai `019`:

- `017_account_application_audit_and_query_indexes.sql`: histori keputusan akun penyelenggara, unique index email case-insensitive (migration akan berhenti jika ada duplikasi lama), dan composite indexes untuk query queue/participant/payment.
- `018_rundown_committee_snapshot.sql`: snapshot nama PIC pada rundown agar tetap terlihat saat anggota panitia dihapus.
- `019_event_owner_operation_audit.sql`: audit aktivitas create/update/delete panitia, create rundown, dan create RAB.

Migration runner tetap menjalankan file secara berurutan. Sebelum production deploy:

1. Ambil backup database dan verifikasi restore pada environment terpisah.
2. Periksa `schema_migrations` serta data email lama yang duplikat jika dibandingkan tanpa case sensitivity. Jika migration 017 berhenti karena duplicate email, rekonsiliasi akun secara manual; jangan menghapus akun otomatis.
3. Jalankan `php bin/migrate.php` pada staging terlebih dahulu.
4. Uji onboarding akun, pagination, CRUD panitia, rundown, RAB, peserta, scanner, dan notifikasi pada staging.
5. Pastikan `assets/uploads/` writable oleh Apache dan `mod_headers` aktif. File image memakai cache publik karena URL upload dibuat acak.
6. Periksa log aplikasi dan response header `X-Request-ID` ketika investigasi request lambat/error.

Rollback P2 tidak dilakukan dengan menjalankan migration down otomatis. Migration P2 bersifat additive; rollback aplikasi sebaiknya dilakukan dengan mengembalikan source code sambil mempertahankan tabel/kolom/index tambahan sampai dipastikan tidak dipakai. Penghapusan schema P2 hanya boleh dilakukan lewat rencana DBA setelah backup dan pemeriksaan data.

Detail arsitektur, ERD, endpoint, environment, testing, dan panduan tim tersedia di folder [`docs/`](docs/README.md).

### Production checklist tambahan

- Reset password akun demo dan nonaktifkan akun demo yang tidak diperlukan.
- Set `TIXORA_ENV=production`, `TIXORA_QR_SECRET` unik/stabil minimal 32 karakter, `TIXORA_PUBLIC_URL` HTTPS kanonis, `TIXORA_PAYMENT_SANDBOX=false`, dan `APP_TIMEZONE=Asia/Jakarta`.
- SMTP harus diuji terpisah jika fitur email akan digunakan; tanpa SMTP, email tidak terkirim.
- Payment gateway live/webhook belum tersedia; jangan menganggap payment sandbox sebagai pembayaran production.
- Review `EXPLAIN (ANALYZE, BUFFERS)` pada dataset staging sebelum menyatakan indeks/query P2 telah meningkatkan performa.
