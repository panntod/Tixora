# Deployment TIXORA — v21 + Prioritas 1 dan 2

Gunakan PHP 8.2 Apache/Docker, PostgreSQL Neon direct dan PostGIS. Panduan ini menggantikan instruksi lama yang otomatis menjalankan migrasi 001–004 atau memasang akun demo bawaan. UI hosting dapat berubah; pastikan branch/image yang dipantau benar.

## 1. Persiapan database dan konfigurasi

Backup DB Neon, buat branch pengujian terisolasi, simpan backup media dan Git. Salin `.env.example` ke `.env` lokal, isi sesuai `docs/environment.md` (jangan commit). Staging demo HTTPS memakai sandbox=true dan DB demo terisolasi; production sandbox=false, gateway live belum ada. QR secret stabil wajib. Gunakan direct connection; AUTO_MIGRATE=false default. Jangan mereset atau mengisi ulang DB existing.

```bash
php bin/check-config.php
php bin/migrate.php # hanya jika ledger belum lengkap, dengan role migrator direct; backup dahulu
php bin/check-config.php --database
```

Migration terakhir 022. Pilih satu metode: CLI atau wrapper DBeaver yang mencatat ledger atomik. Jangan jalankan ulang 001–022 pada schema yang sudah lengkap. Fresh install: runner melewati seed historis, lalu gunakan `php bin/create-admin.php --confirm-first-admin` bila belum ada Admin. `bin/seed-demo.php --confirm-demo` hanya DB nonproduction kosong. Gunakan env provisioning sementara.

## 2. Storage media (wajib sebelum rebuild)

Poster dan foto profil disimpan di `/var/www/html/assets/uploads`, bukan `/var/www/html/api/public/uploads`. Compose final menambahkan volume `event_media` dan mempertahankan volume lama. **Volume baru tidak menyalin isi kontainer lama secara otomatis.** Saat aplikasi dalam maintenance mode atau penulisan dihentikan, backup direktori dari kontainer lama ke luar repo, verifikasi isi dan hash; simpan backup volume lama juga bila berisi berkas. Contoh:

```bash
mkdir -p ../tixora-media-backup
# Sebelum mengganti/menghapus kontainer lama:
docker cp tixora_app:/var/www/html/assets/uploads/. ../tixora-media-backup/
# Setelah backup diverifikasi:
docker compose build app
docker compose up -d --force-recreate app
docker cp ../tixora-media-backup/. tixora_app:/var/www/html/assets/uploads/
docker compose exec -u root app chown -R www-data:www-data /var/www/html/assets/uploads
docker compose exec app php bin/storage-audit.php
```

Jika hosting GitHub/Docker Hub managed, atur persistent disk pada path aktual sebelum deploy, ekspor dan impor media melalui metode resmi hosting (shell/backup/volume); bila tidak tersedia jangan asumsikan upload persisten. Jangan menimpa media dengan backup lama tanpa rekonsiliasi; jangan gunakan `docker compose down -v`. Dua media baseline yang terlacak tetap dalam build, berkas runtime baru tidak ikut image. Volume lama bukan sumber resmi foto/poster. Pastikan backup di luar Git, akses terbatas. `storage-audit.php` menunjukkan missing dan kandidat orphan (tidak menghapus, tidak memeriksa semua referensi audit JSON). Apache mengizinkan hanya raster dengan nama aman, tanpa eksekusi script. Periksa HTTP akses JPEG/PNG/WebP dan penolakan PHP/SVG/HTML pada staging.

## 3. Deploy

Jika hosting auto-deploy GitHub, push branch, review, merge branch yang dipantau setelah testing berhasil. Jika Docker Hub, build image immutable tag (mis. commit SHA), push ke registry dan pilih tag tersebut di hosting; `latest` bukan pin versi. Contoh `docker buildx build --platform linux/amd64 -t USER/tixora:TAG --push .` jika target amd64. Atur env melalui dashboard hosting sesuai `docs/environment.md`, port internal dari hosting, HTTPS di edge, database direct. Jangan build secret ke image. Rebuild diperlukan karena konfigurasi Apache/Docker berubah. Cek startup log, endpoint, login, upload, QR, sandbox, edit lokasi dan workflow. GitHub workflow baru hanya lint/unit, bukan deployment.

## 4. Scheduler dan health

Setelah pengujian DB disposable, gunakan runtime env, bukan migrator. Jalankan dry-run:

```bash
php bin/maintenance.php --dry-run --limit=100
php bin/maintenance-cleanup.php --dry-run --limit=1000
php bin/health.php
php bin/storage-audit.php
```

Jadwalkan maintenance P1 tiap menit dan cleanup P2 tiap hari, misalnya cron pada host Compose (path absolut):

```cron
* * * * * cd /path/to/tixora && docker compose exec -T app php bin/maintenance.php --limit=100
15 3 * * * cd /path/to/tixora && docker compose exec -T app php bin/maintenance-cleanup.php --apply --limit=1000
```

Managed hosting: scheduled job dengan image/source sama dan env runtime, tanpa mempublikasikan CLI via web. Aktifkan dan pantau exit/log secara nyata. Cleanup hanya tabel rate_limits (>24h) dan spatial_geocode_cache (expired), batch masing-masing; perlu DELETE hanya pada dua tabel tersebut bila role runtime dibatasi (lihat laporan). Tidak menghapus audit/media. Health status ok berarti query selesai, bukan backlog kosong; periksa angka dan writable. Tidak ada scheduler otomatis dari GitHub push.

## 5. Verifikasi dan rollback

Jalankan `bin/sql/check_integrity.sql` read-only pada DBeaver, tes PHP murni, tes integrasi hanya disposable dengan guard, lakukan uji browser per role. Belum ada hasil DB/HTTP/Docker aktual dari lingkungan pembuat patch. Jangan deploy aktif sebelum pengujian berhasil. Jika gagal: hentikan scheduler, stop penulisan, backup DB/media terkini, revert commit P2 dan redeploy P1; pertahankan volume event_media dengan mount eksplisit ke path aktual walau Compose lama tidak memuatnya, jangan restore DB lama di tempat atau membatalkan histori committed. P1 tetap berlaku. Tidak ada migration 023.

## Email dan environment

Brevo Transactional Email API, bukan SMTP. Lihat [environment final](docs/environment.md), [laporan Prioritas 2](docs/priority-2-system-optimization.md) dan [pengujian](docs/development.md).
