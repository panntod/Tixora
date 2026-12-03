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
   TIXORA_QR_SECRET=kunci-rahasia-qr-lokal-minimal-32-karakter
   ```
3. Jalankan container lokal:
   ```bash
   docker compose up -d --build
   ```
4. Cek log migrasi:
   ```bash
   docker compose logs -f app
   ```
   Tixora akan otomatis terhubung ke Neon dan mengaplikasikan file migrasi `001` sampai `004`.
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
6. Di bagian **Environment Variables**, tambahkan 3 variabel penting berikut:

   | Key | Value | Keterangan |
   |---|---|---|
   | `DATABASE_URL` | `postgresql://neondb_owner:npg_xxxx@ep-....neon.tech/neondb?sslmode=require` | Connection string Neon Anda |
   | `AUTO_MIGRATE` | `true` | Menjalankan migrasi database otomatis saat pertama start |
   | `TIXORA_QR_SECRET` | `string-acak-rahasia-minimal-32-karakter` | Kunci enkripsi token QR tiket |
   | `TIXORA_PAYMENT_SANDBOX` | `true` | Simulasi pembayaran (tombol "Simulasikan pembayaran berhasil"). Bawaan aktif; ubah ke `false` sebelum memakai gateway sungguhan |
   | `TIXORA_PUBLIC_URL` | `https://tixora-xxxx.b4a.run` | (Opsional) URL publik untuk isi QR e-ticket, tanpa `/` di akhir |

7. Klik **Create App** (Deploy).
8. Tunggu Back4App menarik (*pull*) image dan memulai container.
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

## 👥 Akun Demo Bawaan

| Peran | Email | Kata Sandi |
|---|---|---|
| **Admin Kampus** | `admin@tixora.ac.id` | `password123` |
| **Event Owner** | `hmti@polinema.ac.id` | `password123` |
| **Peserta** | `alyarahma@gmail.com` | `password123` |


---

## 🔐 Catatan Keamanan Sebelum Go-Live

- `api/config/database.local.php` dan `api/config/qr_secret.key` **tidak ikut** ke image/zip dan sudah di `.gitignore`. Di server semua konfigurasi dibaca dari environment variable.
- Jika password database lokal pernah ikut ter-commit/terbagikan, **ganti password-nya**.
- Akun demo (`password123`) berasal dari seed migrasi 001. Setelah demo/presentasi, ubah atau hapus akun tersebut.
- Migrasi tercatat di tabel `schema_migrations`, jadi tidak diulang di setiap restart. `000_reset_dev.sql` tidak pernah dijalankan otomatis.

---

## ✉️ Pengaturan Email Brevo untuk Lupa Kata Sandi

TIXORA mengirim email pemulihan melalui **Brevo Transactional Email API** (`POST https://api.brevo.com/v3/smtp/email`) dengan PHP cURL. Tidak diperlukan konfigurasi SMTP dan aplikasi tidak menggunakan `mail()` sebagai fallback.

1. Buat atau masuk ke akun Brevo.
2. Verifikasi alamat/domain pengirim sesuai prosedur Brevo.
3. Buat API key untuk penggunaan server. Simpan sebagai environment variable di platform deployment; jangan masukkan ke Git, ZIP, atau frontend.
4. Tambahkan environment variable berikut pada konfigurasi service TIXORA:

| Variable | Contoh non-rahasia | Keterangan |
|---|---|---|
| `BREVO_API_KEY` | (isi melalui dashboard rahasia) | API key Brevo; wajib untuk mengirim email |
| `MAIL_FROM_ADDRESS` | `no-reply@example.com` | Alamat sender yang sudah diverifikasi |
| `MAIL_FROM_NAME` | `TIXORA` | Nama pengirim |
| `TIXORA_PUBLIC_URL` | `https://tixora.example.com` | URL kanonis aplikasi; wajib HTTPS di production |
| `APP_ENV` | `production` | Menegaskan kebijakan URL production |

5. Deploy ulang agar image memuat ekstensi PHP cURL. Dockerfile memasang `libcurl` dan mengaktifkan ekstensi `curl`.
6. Kirim satu email uji ke alamat yang Anda kuasai:

```bash
docker compose exec app php bin/test-email.php alamat-tujuan@example.com
```

Jika gagal, periksa log aplikasi dengan prefix `[TIXORA][mail]`, API key, status verifikasi sender, izin pengiriman transactional, konektivitas jaringan, dan ketersediaan ekstensi cURL. Aplikasi hanya menyatakan pengiriman berhasil jika Brevo mengembalikan HTTP 201 dan `messageId`. Response provider mentah dan API key tidak dicatat ke log.

**Catatan:** pengujian email dari lingkungan ini tidak dilakukan karena membutuhkan credential Brevo dan akses jaringan deployment.

## 🗺️ Data Spasial Event (PostGIS dan Peta)

Package spasial menambahkan migration additive `020_spatial_event_locations.sql`. Migration mengaktifkan PostGIS, menambah `events.location GEOGRAPHY(POINT,4326)` nullable, membuat GiST index untuk titik yang tersedia, dan membuat cache hasil geocoding. Data event lama tidak di-geocode atau diubah; lokasi tetap `NULL` sampai Event Owner memilih titik.

### 1. Periksa PostGIS sebelum deployment

Jalankan pada branch/database Neon testing terlebih dahulu:

```sql
SHOW server_version;
SELECT name, default_version, installed_version
FROM pg_available_extensions
WHERE name = 'postgis';
```

Jika `postgis` tidak terdaftar sebagai extension yang tersedia, hentikan deployment spasial dan pastikan versi/plan Neon mendukungnya. Setelah migration berhasil:

```sql
SELECT PostGIS_Full_Version();
SELECT COUNT(*) AS events_with_location FROM events WHERE location IS NOT NULL;
```

Jangan mengaktifkan extension atau menjalankan migration pada database produksi sebelum backup dan pemeriksaan kompatibilitas dilakukan. `bin/migrate.php` akan memproses migration 020 secara berurutan saat `AUTO_MIGRATE=true`; jika deployment memakai migrasi manual, jalankan `php bin/migrate.php` setelah preflight.

### 2. Konfigurasi tile provider

Opsional:

| Variable | Contoh | Keterangan |
|---|---|---|
| `TIXORA_MAP_TILE_URL` | `https://tile.openstreetmap.org/{z}/{x}/{y}.png` | URL template tile HTTPS yang memuat `{z}`, `{x}`, `{y}`. |
| `TIXORA_MAP_ATTRIBUTION` | `© OpenStreetMap contributors` | Atribusi yang tampil di peta. |

Default menggunakan tile standar OpenStreetMap. Server tile publik OSM tidak mempunyai SLA; wajib menampilkan atribusi, browser harus mengirim Referer, cache harus dihormati, dan aplikasi tidak boleh melakukan bulk download/prefetch. `docker/apache.conf` menggunakan `strict-origin-when-cross-origin`, sehingga origin tetap dikirim untuk request lintas origin. Untuk produksi atau beban tinggi, konfigurasi provider tile yang memberikan SLA dan batas penggunaan yang sesuai. Jangan menaruh secret server-side pada URL tile yang ditampilkan di browser; gunakan public key yang dibatasi referrer sesuai kebijakan provider.

### 3. Pencarian alamat

Form Event Owner menyediakan pencarian alamat eksplisit (tombol Cari alamat, tidak melakukan autocomplete) melalui public Nominatim. Query dikirim ke provider, hasil disimpan di `spatial_geocode_cache` selama 30 hari, dan permintaan cache miss dibatasi secara global maksimal satu per detik. Pencarian memerlukan ekstensi PHP cURL (telah ditambahkan pada Dockerfile), koneksi HTTPS keluar, dan `TIXORA_PUBLIC_URL` yang benar agar User-Agent dapat mengidentifikasi aplikasi. Jika provider tidak tersedia atau terkena rate limit, Event Owner tetap dapat memilih titik pada peta secara manual atau memasukkan koordinat.

Kebijakan penggunaan Nominatim: https://operations.osmfoundation.org/policies/nominatim/ . Jangan mengubah pencarian tombol menjadi autocomplete atau mengirim banyak request per ketikan.

### 4. Verifikasi setelah deploy

1. Buka halaman pembuatan event sebagai EVENT_OWNER; pilih titik/hasil pencarian dan simpan draf.
2. Periksa `events.location` untuk event tersebut dengan `ST_Y(location::geometry)` dan `ST_X(location::geometry)`.
3. Terbitkan event sesuai workflow normal; buka detail sebagai peserta untuk memeriksa marker dan tautan navigasi.
4. Buka Jelajah Acara; peta hanya memuat event `TERBIT` dengan lokasi non-null.
5. Uji Nearby Events menggunakan izin geolokasi browser. Koordinat perangkat dikirim melalui POST dan tidak disimpan.
6. Buka `/admin/sebaran-spasial` sebagai ADMIN dan periksa ringkasan, tabel kota, cluster, dan heatmap.

### 5. Rollback aplikasi

Migration 020 bersifat additive dan tidak mengubah data event lama. Rollback aplikasi dapat dilakukan dengan mengembalikan file source delta. Jangan otomatis menghapus extension, kolom, index, atau cache table setelah data lokasi mulai digunakan. Penghapusan schema spasial harus diperlakukan sebagai migration terpisah setelah memastikan tidak ada data atau versi aplikasi yang bergantung kepadanya.
