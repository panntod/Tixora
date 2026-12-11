# TIXORA — Prioritas Kedua: System Optimization & Maintainability

## A. Ringkasan eksekutif dan baseline

Baseline satu-satunya: `Tixora-main (21).zip` + `TIXORA_Priority_1_Critical_Hardening.zip`, direkonstruksi dengan mengekstrak patch ke root v21 dan mengikuti manifest P1 untuk mengeluarkan `api/config/qr_secret.key` dari working tree. Hash SHA-256 input v21 `7b3fdb1720f5f0e5a4712102beff19e3117958f46bcc860524436f423008d681`; hash P1 `e539ecc3c0a4f09c6d501e06c19264c7cf74616211fa720fe6d6304e8394402e`. Manifest P1: 54 hash file tercatat diverifikasi cocok (manifest sendiri dikecualikan); CRC patch valid. Tidak menampilkan isi secret. P2 hanya diff terhadap baseline tersebut, bukan terhadap v21 mentah. Total **73 file: 11 baru dan 62 modifikasi, 0 penghapusan P2**. Migration 001–022 tetap identik, tanpa migration 023 atau reset database. Tidak ada pengubahan role UUID, aturan satu akun satu tiket, harga snapshot, HMAC QR, settlement production, lifecycle resmi, atau lokasi proposal pending menjadi lokasi publik. Desain/CSS tidak diubah. Perubahan teks UI dan JavaScript peta terbatas pada reliabilitas dan aksesibilitas.

Patch selesai dibuat secara source code dan pengujian lokal yang tersedia; **belum layak dipasang langsung ke DB aktif sebelum pengujian runtime**. PHP CLI 8.4.24, Node 22.16.0. Target PHP 8.2 diuji sintaks/aturan kompatibel secara statis; belum ada Docker/PostgreSQL/PostGIS, pdo_pgsql, curl, mbstring atau browser runtime. Tidak menggunakan DB aktif, email, gateway uang nyata, atau provider geocode nyata. Tidak ada benchmark fiktif.

## B. Matriks temuan dan status

| ID | Bukti baseline P1 (path/fungsi) | Risiko dan skenario | Solusi aktual / acceptance | Status |
|---|---|---|---|---|
| H15 | SpatialController::searchVenue/enforceIpRateLimit; SpatialHelper::hasLocationColumn/tileUrl; assets/spatial-maps.js loadViewport/searchAround | Sedang–tinggi: cache kosong lama, respons provider tak dibatasi, lock memakai waktu awal transaksi, viewport moveend menimpa radius | clock aktual setelah lock, global try-lock di seluruh provider call (maks 8s), cooldown setelah completion, cap 1 MiB, sanitasi cache/provider, TTL kosong 10 menit/positif 30 hari, WeakMap per PDO, abort stale viewport, radius mode bertahan sampai drag, status ARIA | Implementasi; 7 skenario geocode/tile baru dan 10 spatial lama lulus; provider/browser/DB belum diuji |
| H16 | OwnerController::getDashboardSummary/getEventAnalytics/getMyEvents, pages/event-owner/event-layout.php, pages/admin/index.php/laporan.php | Sedang: pending kedaluwarsa masih dihitung, status/dashboards berbeda, agregasi tanpa scope | shared EventMetricsHelper, OCCUPIED_SQL untuk kursi berlaku, gross settlement tidak menghapus histori, bounded queue, query range half-open, pagination existing, laporan kategori scoped | Implementasi; uji PHP predicate dan kuota lulus; query dan EXPLAIN belum diuji |
| H17 | Owner/API dan UI statistik duplikat; account retire dan CSV helper terpisah | Sedang: perubahan satu jalur tidak tercermin pada jalur lain | EventMetricsHelper, AccountLifecycleHelper, CsvHelper, gunakan kembali PaymentHelper/Workflow/Location | Implementasi inkremental; tidak refactor semua controller |
| H18 | UploadHelper::uploadFile, EventHelper::deletePoster, Docker volume dan JS status | Tinggi: media hilang setelah rebuild, berkas lama yang masih direferensikan terhapus, input gambar terlalu besar | validasi transport/MIME/ukuran/dimensi, nama acak, raster allowlist, event_media volume, tidak menghapus poster lama, storage audit dan backup, status peta aksesibel | Implementasi; unit validasi file lulus; Apache/Docker/browser belum diuji |
| H19 | bin/maintenance.php, docs/environment.md, DEPLOY.md, cache/rate-limit cleanup request | Sedang: tidak ada health/backlog terpusat, cache cleanup unbounded, dokumentasi lama | health CLI, cleanup terpisah dry-run default batch, storage audit, docs final, scheduler manual | Implementasi; guard CLI lulus; runtime scheduler belum diuji |
| H20 | P1 tests 39/53/10 | Sedang: coverage helper baru dan CI belum ada | 32 unit test baru, DB integration guard, workflow Actions PHP 8.2 image + lint, checklist concurrency | Implementasi test; 134 PHP unit lulus; CI/DB belum dijalankan |
| H21 | Account retirement (pages/user/akun.php, pages/event-owner/pengaturan.php) vs create draft, register, payment, workflow, location, scan | Tinggi: akun ditutup setelah request memeriksa session tetapi sebelum write; owner dapat memiliki acara nonfinal baru | AccountLifecycleHelper lockRole/lockActor/retire; akun eksklusif untuk retirement, event lalu actor untuk operasi existing, create lock actor sebelum insert; recheck fingerprint dan state; suspend owner recheck state; direct cancel ticket lock | Implementasi jalur utama; uji guard tanpa DB lulus; perlombaan dua sesi belum diuji; operasi profil/admin lain yang tidak menggunakan helper masih perlu uji |
| N01 | CSV Admin/Owner melalui fputcsv langsung | Tinggi: formula dari nama/kolom bebas dieksekusi spreadsheet | CsvHelper::cell/write, prefix apostrof untuk formula (termasuk whitespace/control), quote/escape eksplisit, ekspor existing | Implementasi; 14 skenario CSV lulus; pembukaan spreadsheet belum diuji |
| N02 | volume `api/public/uploads` sedangkan storePoster ke `assets/uploads` | Tinggi: kontainer ephemeral/rebuild kehilangan foto/poster | backup media wajib, mount `event_media`, pertahankan volume lama, Apache raster allowlist + no exec, startup writable check | Implementasi; perlu verifikasi hosting persistent disk dan restore |
| N03 | Admin UI/API count dan suspend belum seragam soft delete | Tinggi: akun/entitas yang dinonaktifkan dapat tampil sebagai daftar aktif; suspend stale state | filter soft-delete pada daftar/count/queue aktif, history audit tetap ada; lock organizer dan recheck stale status; API menolak suspend Admin (sesuai pembatasan UI) | Implementasi; DB/HTTP belum diuji |

Temuan P1 H01–H14 dipertahankan: ConfigHelper, QR secret eksplisit, staging sandbox, rate limiting login, session fingerprint/30 menit, lifecycle maintenance, deadline efektif, check-in, ledger, soft delete, bootstrap dan Docker mbstring. H14 gateway live **belum tersedia**, tidak dibuat pada P2; tidak mengklaim seluruh risiko P1 atau P2 selesai runtime.

## C. Detail teknis dan perbandingan

| Aspek | Sebelum (P1) | Sesudah (P2) |
|---|---|---|
| Kuota tampilan | Query status selain BATAL pada sebagian dashboard | predicate kursi berlaku dipakai bersama API/UI; pending lewat deadline tidak menahan angka kursi meski scheduler belum berjalan |
| Pendapatan | Statistik tersebar | gross payment BERHASIL; histori canceled paid tidak dihapus; pending value hanya reservasi masih hidup |
| Daftar & laporan | Beberapa agregasi global, daftar soft-deleted belum konsisten | scope event terpilih, batas antrean, current list excludes soft delete; laporan cohort/audit historis tetap memakai histori |
| Race akun | retirement dan operasi bisnis tidak selalu berkoordinasi | create account lock; event→actor→payment/ticket/children; retirement account lock lalu count event (tanpa mengambil event lock untuk menghindari cycle) |
| CSV | sanitasi sebagian ekspor | helper satu, quoting dan formula prefix |
| GIS | cache TTL seragam, request stale, cleanup global di request | validasi, cap provider, serialisasi request, TTL negatif singkat, abort viewport, cleanup CLI |
| Upload | MIME/transport, direktori aktual tidak dimount, penghapusan file lama | cap 2 MiB / dimensi 6000 tiap sisi & 20 MP, raster allowlist, persist media, tidak unlink di request |
| Operasi | maintenance P1 saja | health/backlog, storage audit, cleanup terbatas, CI dan env final |

### C.1 Definisi statistik dan query

`PaymentHelper::OCCUPIED_SQL` membaca tiket aktif/dipakai atau MENUNGGU_PEMBAYARAN dengan payment MENUNGGU dan LEAST(batas_waktu,tanggal_mulai) > statement_timestamp()::timestamp. Soft-deleted ticket dikecualikan. Waktu statement hanya untuk read metrics; mutation P1 tetap memakai clock_timestamp setelah lock. Existing constraint 1 payment/ticket mencegah fan-out. `EventMetricsHelper::ownerSummary` CTE status dan kursi, `eventSummary` FILTER aggregate, `categories` scoped aggregate. API response keys tetap, nilai hitungan sengaja berubah mengikuti definisi. Statistik kehadiran memakai status SUDAH_PAKAI dan status_kehadiran. Laporan historis user creation/audit/paid gross bukan current users. Tiket lama tanpa FK kategori tetap dicocokkan menurut nama seperti sebelumnya; jika kategori nama ganda dapat membuat atribusi kategori ambigu, total event tetap canonical. Tidak mengubah schema tanpa bukti EXPLAIN. Query daftar correlated scoped bukan jaminan lebih cepat; benchmark belum tersedia. Gunakan EXPLAIN (ANALYZE, BUFFERS) pada SELECT saja di branch disposable, dataset sama, median beberapa run, tidak menjalankan EXPLAIN ANALYZE mutation pada database aktif.

### C.2 Koordinasi transaksi akun

AccountLifecycleHelper memeriksa role, is_active, deleted_at, status_pengajuan, dan fingerprint password di dalam transaksi. Operasi event existing mengunci event lalu row actor FOR SHARE; registrasi mengambil FOR UPDATE karena profil dapat ikut diperbarui. Pembuatan draf mengunci actor sebelum insert. Retirement memegang exclusive account lock, memeriksa event belum final, tidak mengunci event row untuk menghindari siklus lock; menonaktifkan akun dan token reset, tidak menghapus histori. Admin tidak dapat menangguhkan Admin melalui endpoint tersebut. Akun yang dihapus tetap memegang email; pengguna tidak bisa mengakses tiket dari akun yang sudah ditutup. Status pembayaran lama tidak dimodifikasi saat penutupan akun; maintenance menangani pending saat deadline. Perubahan profil, operasi yang sudah committed, atau jalur admin lain bukan jaminan atomic lintas semua request; perlu uji dua sesi nyata. Soft-delete tetap kebijakan sebelumnya, perbaikan UI menghapus klaim keliru bahwa histori hilang permanen.

### C.3 GIS, upload dan CSV

Provider request global dibatasi dengan pg_try_advisory_xact_lock pada database yang sama, maksimal 8 detik timeout cURL, rate timestamp dicatat saat selesai bahkan HTTP provider gagal; worker lain ditolak 429 saat lock aktif. Tidak mengirim otomatis autocomplete. Jika proses crash sebelum commit, reservation dapat tidak tercatat; tidak menjamin rate global antar database/branch yang berbeda. Cache positif 30 hari, kosong 10 menit. Validate response dan cache sebelum render, fallback HTTPS OSM bila tile config salah. Browser abort stale viewport, radius tetap sampai drag; zoom dalam mode radius tidak mengubah filter radius. Initial fit tidak menimpa pencarian radius. No-store tetap pada endpoint spatial. Tidak ada penggantian PostGIS/provider atau perubahan schema. Uji Leaflet sebenarnya masih diperlukan (bounds internasional / edge cases belum seluruhnya diperbaiki).

Upload: `inspectImage` memeriksa MIME finfo + getimagesize, bytes, dimensi, symlink; uploadFile memeriksa is_uploaded_file. Bukan antivirus atau full image transcoding. Apache allowlist file jpg/jpeg/png/webp nama aman; URL lama yang sesuai masih berlaku. File lama sengaja tidak dihapus pada replacement, sehingga storage perlu dipantau. `storage-audit` read-only membandingkan path events.banner_url dan users.foto_profil termasuk histori; audit JSON/backup tidak seluruhnya ditelusuri. Jangan menghapus kandidat orphan secara otomatis. CSV prefix apostrof sengaja mengubah representasi cell berisiko, bukan data DB; delimiters/response download existing dipertahankan.

## D. Perubahan skema, API, frontend dan environment

Migration 001–022 identik; tidak ada migration 023. `bin/sql/check_integrity.sql` P1 tetap digunakan. Cleanup menghapus hanya data sementara rate_limits lebih lama 24 jam dan cache geocode expired (dry-run default, limit masing-masing tabel 1..10000, SKIP LOCKED). Jika role aplikasi terpisah dan belum punya akses, berikan `GRANT SELECT, DELETE ON public.rate_limits, public.spatial_geocode_cache TO tixora_app;` **hanya jika role benar-benar ada dan digunakan**, melalui DB owner. Runtime sudah membutuhkan INSERT/UPDATE sesuai fungsi existing; jangan beri DDL atau DELETE tabel bisnis. DBeaver read-only untuk audit; tidak ada migration P2. API URL/method/keys tetap; suspension Admin ditolak eksplisit; statistik efektif diperbaiki. JS peta dan copy soft-delete berubah secara terbatas, tidak ada CSS/redesign. Env runtime tidak bertambah. `TIXORA_OPTIMIZATION_TEST_CONFIRM` hanya test. Daftar final lengkap dan contoh: `docs/environment.md`, `.env.example`. Endpoint direct Neon untuk runtime/migrator tetap sesuai P1.

## E. Daftar file

Manifest JSON berisi hash before/after dan daftar seluruh path. Tidak ada penghapusan P2; manual removal qr_secret.key adalah prasyarat P1, bukan perubahan baru. ZIP tidak membawa file secret, upload actual, data dummy atau file migration unchanged.

| Path | Status | Tujuan |
|---|---|---|
| `.dockerignore` | Diubah | Persistensi media dan pembatasan akses/deployment |
| `.env.example` | Diubah | Sinkronisasi dokumentasi/konfigurasi final |
| `.github/workflows/tixora-verification.yml` | Baru | CI lint/unit PHP 8.2 image |
| `.gitignore` | Diubah | Persistensi media dan pembatasan akses/deployment |
| `.htaccess` | Diubah | Persistensi media dan pembatasan akses/deployment |
| `DEPLOY.md` | Diubah | Sinkronisasi dokumentasi/konfigurasi final |
| `Dockerfile` | Diubah | Persistensi media dan pembatasan akses/deployment |
| `README.md` | Diubah | Sinkronisasi dokumentasi/konfigurasi final |
| `api/controllers/AdminController.php` | Diubah | Integrasi helper, aturan status/aktor, filter soft-delete |
| `api/controllers/OwnerController.php` | Diubah | Integrasi helper, aturan status/aktor, filter soft-delete |
| `api/controllers/ScannerController.php` | Diubah | Integrasi helper, aturan status/aktor, filter soft-delete |
| `api/controllers/SpatialController.php` | Diubah | Geocode/cache/viewport yang lebih reliabel |
| `api/controllers/UserController.php` | Diubah | Integrasi helper, aturan status/aktor, filter soft-delete |
| `api/helpers/AccountApplicationHelper.php` | Diubah | Integrasi helper, aturan status/aktor, filter soft-delete |
| `api/helpers/AccountLifecycleHelper.php` | Baru | Koordinasi row lock akun/retirement |
| `api/helpers/AdminNotificationHelper.php` | Diubah | Integrasi helper, aturan status/aktor, filter soft-delete |
| `api/helpers/CsvHelper.php` | Baru | Sanitasi formula CSV bersama |
| `api/helpers/EventHelper.php` | Diubah | Validasi dan retensi file media |
| `api/helpers/EventLocationHelper.php` | Diubah | Integrasi helper, aturan status/aktor, filter soft-delete |
| `api/helpers/EventMetricsHelper.php` | Baru | Agregasi statistik kursi berlaku dan pendapatan |
| `api/helpers/EventWorkflowHelper.php` | Diubah | Integrasi helper, aturan status/aktor, filter soft-delete |
| `api/helpers/PaymentHelper.php` | Diubah | Integrasi helper, aturan status/aktor, filter soft-delete |
| `api/helpers/SpatialHelper.php` | Diubah | Geocode/cache/viewport yang lebih reliabel |
| `api/helpers/UploadHelper.php` | Diubah | Validasi dan retensi file media |
| `assets/spatial-maps.js` | Diubah | Geocode/cache/viewport yang lebih reliabel |
| `assets/uploads/.htaccess` | Diubah | Persistensi media dan pembatasan akses/deployment |
| `bin/health.php` | Baru | Operasi health, audit media, cleanup |
| `bin/maintenance-cleanup.php` | Baru | Operasi health, audit media, cleanup |
| `bin/storage-audit.php` | Baru | Operasi health, audit media, cleanup |
| `bin/test-email.php` | Diubah | Automated test dan guard CLI |
| `bin/test-spatial.php` | Diubah | Automated test dan guard CLI |
| `bin/test-system-optimization-db.php` | Baru | Automated test dan guard CLI |
| `bin/test-system-optimization.php` | Baru | Automated test dan guard CLI |
| `docker-compose.yml` | Diubah | Persistensi media dan pembatasan akses/deployment |
| `docker/apache.conf` | Diubah | Persistensi media dan pembatasan akses/deployment |
| `docker/docker-entrypoint.sh` | Diubah | Persistensi media dan pembatasan akses/deployment |
| `docs/PASSWORD_RESET.md` | Diubah | Sinkronisasi dokumentasi/konfigurasi final |
| `docs/README.md` | Diubah | Sinkronisasi dokumentasi/konfigurasi final |
| `docs/SPATIAL_FEATURES.md` | Diubah | Sinkronisasi dokumentasi/konfigurasi final |
| `docs/api.md` | Diubah | Sinkronisasi dokumentasi/konfigurasi final |
| `docs/architecture.md` | Diubah | Sinkronisasi dokumentasi/konfigurasi final |
| `docs/business-process.md` | Diubah | Sinkronisasi dokumentasi/konfigurasi final |
| `docs/database.md` | Diubah | Sinkronisasi dokumentasi/konfigurasi final |
| `docs/development.md` | Diubah | Sinkronisasi dokumentasi/konfigurasi final |
| `docs/environment.md` | Diubah | Sinkronisasi dokumentasi/konfigurasi final |
| `docs/performance-operations.md` | Diubah | Sinkronisasi dokumentasi/konfigurasi final |
| `docs/priority-2-manifest.json` | Baru | Hash baseline dan diff; manifest tidak menghitung hash sendiri |
| `docs/priority-2-system-optimization.md` | Baru | Laporan lengkap, penerapan, test, Git dan rollback |
| `docs/team-guide.md` | Diubah | Sinkronisasi dokumentasi/konfigurasi final |
| `pages/admin/antrean-acara.php` | Diubah | Sinkronisasi logika UI/backend, ekspor atau status/soft-delete |
| `pages/admin/detail-pengguna.php` | Diubah | Sinkronisasi logika UI/backend, ekspor atau status/soft-delete |
| `pages/admin/index.php` | Diubah | Sinkronisasi logika UI/backend, ekspor atau status/soft-delete |
| `pages/admin/laporan.php` | Diubah | Sinkronisasi logika UI/backend, ekspor atau status/soft-delete |
| `pages/admin/notifikasi.php` | Diubah | Sinkronisasi logika UI/backend, ekspor atau status/soft-delete |
| `pages/admin/pengguna.php` | Diubah | Sinkronisasi logika UI/backend, ekspor atau status/soft-delete |
| `pages/admin/penyelenggara.php` | Diubah | Sinkronisasi logika UI/backend, ekspor atau status/soft-delete |
| `pages/admin/permohonan-akun.php` | Diubah | Sinkronisasi logika UI/backend, ekspor atau status/soft-delete |
| `pages/admin/sebaran-spasial.php` | Diubah | Sinkronisasi logika UI/backend, ekspor atau status/soft-delete |
| `pages/admin/tinjauan-acara.php` | Diubah | Sinkronisasi logika UI/backend, ekspor atau status/soft-delete |
| `pages/event-owner/acara-saya.php` | Diubah | Sinkronisasi logika UI/backend, ekspor atau status/soft-delete |
| `pages/event-owner/analitik.php` | Diubah | Sinkronisasi logika UI/backend, ekspor atau status/soft-delete |
| `pages/event-owner/buat-acara/buat-acara-rundown.php` | Diubah | Sinkronisasi logika UI/backend, ekspor atau status/soft-delete |
| `pages/event-owner/buat-acara/buat-acara-tiket.php` | Diubah | Sinkronisasi logika UI/backend, ekspor atau status/soft-delete |
| `pages/event-owner/buat-acara/index.php` | Diubah | Sinkronisasi logika UI/backend, ekspor atau status/soft-delete |
| `pages/event-owner/event-layout.php` | Diubah | Sinkronisasi logika UI/backend, ekspor atau status/soft-delete |
| `pages/event-owner/index.php` | Diubah | Sinkronisasi logika UI/backend, ekspor atau status/soft-delete |
| `pages/event-owner/pengaturan-acara.php` | Diubah | Sinkronisasi logika UI/backend, ekspor atau status/soft-delete |
| `pages/event-owner/pengaturan.php` | Diubah | Sinkronisasi logika UI/backend, ekspor atau status/soft-delete |
| `pages/event-owner/peserta.php` | Diubah | Sinkronisasi logika UI/backend, ekspor atau status/soft-delete |
| `pages/event-owner/rab.php` | Diubah | Sinkronisasi logika UI/backend, ekspor atau status/soft-delete |
| `pages/user/akun.php` | Diubah | Sinkronisasi logika UI/backend, ekspor atau status/soft-delete |
| `pages/user/pendaftaran.php` | Diubah | Sinkronisasi logika UI/backend, ekspor atau status/soft-delete |
| `pages/user/tiket-saya.php` | Diubah | Sinkronisasi logika UI/backend, ekspor atau status/soft-delete |

## F. Hasil pengujian aktual dan batas bukti

| Pengujian | Baseline P1 | Setelah P2 | Metode |
|---|---:|---:|---|
| PHP syntax | 107/107 | 115/115 | `find . -name '*.php' -print0 \| xargs -0 -n1 php -l` |
| Critical hardening | 39/39 | 39/39 | `php bin/test-critical-hardening.php` |
| Event location | 53/53 | 53/53 | `php bin/test-event-location.php` |
| Spatial | 10/10 | 10/10 | `php bin/test-spatial.php` |
| System optimization | tidak ada | 32/32 | `php bin/test-system-optimization.php` |
| JavaScript syntax | 12/12 | 12/12 | `find . -name '*.js' -print0 \| xargs -0 -n1 node --check` |
| Shell syntax | 1/1 | 1/1 | `bash -n docker/docker-entrypoint.sh` |
| Guard integration DB | — | exit 2 tanpa konfirmasi | `php bin/test-system-optimization-db.php` (tidak tersambung DB) |
| Guard cleanup limit | — | exit 2 untuk limit=0 | `php bin/maintenance-cleanup.php --limit=0` |
| Diff whitespace | — | tanpa temuan baru | `git diff --no-index --check baseline working` |
| ZIP | — | CRC, path, hash, ekstraksi ulang dan diff set diverifikasi saat packaging | manifest |

Total 134 unit test PHP lulus. PHP lint bukan test query/PLpgSQL. Tidak tersedia pdo_pgsql, PostgreSQL/PostGIS, Docker, cURL, mbstring atau browser, sehingga HTTP/CSRF, query, EXPLAIN, SQL migration/rollback, concurrency, check-in runtime, email, media restore, Apache config, CI GitHub, PHP 8.2 actual image dan GIS provider belum diuji. Tidak ada benchmark kecepatan atau klaim regression runtime. `bin/test-system-optimization-db.php` fixture committed hanya disposable, mencakup expiry pending tidak menahan kursi, pembacaan tanpa mutasi, settlement gross, owner retirement blocked, user retirement retains history. Belum dijalankan. `bin/test-event-location-db.php` dan `bin/test-critical-hardening-db.php` juga tetap tersedia. Workflow GitHub Actions dibundel, bukan bukti workflow telah lulus.

## G. Penerapan dan verifikasi

1. Pastikan repository P1 sudah benar; bila belum, terapkan ZIP P1 terhadap v21 terlebih dahulu, ikuti panduan QR secret removal dan env. Jangan overlay P2 ke v21 tanpa P1. Backup Git, Neon schema/data dan media aktual. Buat branch Neon disposable untuk pengujian; credential tidak boleh ditulis di Git. Jangan hapus data dummy.
2. Dari root repo P1, `git switch -c feat/system-optimization`, ekstrak ZIP P2 langsung ke root. Periksa `git status --short`, `git diff --stat`, `git diff --check`. Jangan `git add .` jika ada secret atau media lokal. Pastikan migration 001–022 sudah lengkap dengan `SELECT filename,applied_at FROM public.schema_migrations ORDER BY filename;`; tidak ada migration baru. Jika belum 022, selesaikan migrasi existing via CLI/direct atau wrapper DBeaver, pilih salah satu. Jangan baseline ledger tanpa bukti. Jalankan `bin/sql/check_integrity.sql` melalui DBeaver sebagai read-only. BLOKIR hentikan penerapan, REVIEW investigasi.
3. Konfigurasi env berdasarkan `docs/environment.md`. Staging HTTPS `TIXORA_ENV=staging`, `APP_ENV=staging`, `TIXORA_PAYMENT_SANDBOX=true`, `TIXORA_PUBLIC_URL=https://domain-aktual`, `TIXORA_QR_SECRET` stabil, `AUTO_MIGRATE=false`. QR key tidak diputar otomatis. Production sandbox selalu nonaktif, gateway live belum ada. Pakai direct Neon; port sesuai hosting; FORCE_HTTPS hanya bila edge TLS benar. Tidak ada env runtime baru.
4. Backup media **sebelum** rebuild: poster/foto aktual berada di `/var/www/html/assets/uploads`. Contoh dari Docker Compose:

```bash
mkdir -p ../tixora-media-backup
docker cp tixora_app:/var/www/html/assets/uploads/. ../tixora-media-backup/
# verifikasi daftar/hash dan hentikan operasi penulisan sebelum cutover
# simpan volume uploads_data lama juga bila berisi data
```

   Untuk hosted managed, backup lewat shell/volume resmi platform; atur persistent disk pada path `/var/www/html/assets/uploads`. Jangan berasumsi platform mendukung persistent disk tanpa konfirmasi. Jika tidak tersedia, media lokal tidak dijamin persisten; selesaikan sebelum deployment yang membutuhkan upload. Jangan gunakan `docker compose down -v`. Rebuild image diperlukan karena Docker/Apache berubah. Setelah rebuild:

```bash
docker compose build app
docker compose up -d --force-recreate app
docker cp ../tixora-media-backup/. tixora_app:/var/www/html/assets/uploads/
docker compose exec -u root app chown -R www-data:www-data /var/www/html/assets/uploads
docker compose exec app php bin/storage-audit.php
```

   Verifikasi missing=0 untuk referensi format yang dikenali dan buka media existing. Backup media mungkin memuat data sensitif, simpan privat di luar repo. Jangan restore backup lama di atas upload baru tanpa rekonsiliasi. `health.php` writable mencerminkan pengguna CLI, entrypoint memeriksa akses www-data.
5. Pada branch database pengujian, cek `php bin/check-config.php`, `php bin/check-config.php --database`, `php bin/health.php`, unit test. Gunakan environment testing dan sandbox true, hanya DB disposable, jalankan tiga script DB guarded:

```bash
TIXORA_LOCATION_TEST_CONFIRM=yes php bin/test-event-location-db.php --isolated
TIXORA_HARDENING_TEST_CONFIRM=yes php bin/test-critical-hardening-db.php --isolated
TIXORA_OPTIMIZATION_TEST_CONFIRM=yes php bin/test-system-optimization-db.php --isolated
```

   Setelah test buang branch disposable, bukan menghapus histori DB aktif. Test dua sesi: (a) owner retirement vs create draft; owner session lock kalah harus melihat akun ditutup atau retirement menolak event nonfinal; (b) user retirement/reset password vs register/settle/cancel; (c) scan vs approve location; (d) dua Admin approval dan stale location revision; (e) dua registrasi slot terakhir, cancel vs settlement vs maintenance. Periksa audit dan integritas setelah masing-masing. Test HTTP CSRF, unauthorized, soft-delete, admin suspension, upload file non-raster. Test staging browser secara manual.
6. Setelah test runtime sukses, deploy branch GitHub yang dipantau hosting, atau build/push Docker Hub immutable tag dan pilih tag itu. GitHub Actions workflow baru hanya verifikasi, bukan auto-deploy. Periksa logs, config, UI, peta, QR, upload dan media backup. Jika staging test gagal jangan merge atau cutover. Jadwalkan maintenance dan cleanup terpisah:

```bash
php bin/maintenance.php --dry-run --limit=100
php bin/maintenance-cleanup.php --dry-run --limit=1000
php bin/health.php
php bin/storage-audit.php
```

   Scheduler runtime: P1 tiap menit `php bin/maintenance.php --limit=100`; P2 tiap hari `php bin/maintenance-cleanup.php --apply --limit=1000`. Gunakan direct DB runtime dengan privilege tepat; `--apply` menghapus hanya cache/rate-limit lama. Cron host Compose `* * * * * cd /path/to/tixora && docker compose exec -T app php bin/maintenance.php --limit=100` dan `15 3 * * * cd /path/to/tixora && docker compose exec -T app php bin/maintenance-cleanup.php --apply --limit=1000`. Jangan menyimpan credential dalam crontab. Verifikasi scheduler benar-benar dipanggil, monitor exit code dan backlog. Tidak otomatis aktif dari patch/push. Jika backlog besar, ulang batch terukur setelah dry-run; tidak menyentuh audit atau media.

### Checklist regression manual (belum lulus runtime)

- Auth: login/logout Admin/Owner/User, suspended/deleted dan password reset session, CSRF, IDOR, akun pending/reject.
- Owner: draf, wizard lokasi/kategori/rundown, submit/review/publish/cancel/complete, edit lokasi direct/request/approve/reject/withdraw, stale revision, peserta/panitia/RAB, audit dan media.
- User: katalog, radius, pendaftaran gratis/berbayar sandbox, kuota, expiry/cancel, settlement, duplicate ticket, QR/e-ticket, check-in dari 60 menit sebelum mulai hingga sebelum selesai. Production sandbox ditolak. QR lama valid selama secret tidak berubah. Tidak ada payment gateway live.
- Admin: active list/count soft-delete, antrean, moderasi, dashboard/analitik, notifikasi, laporan CSV (payload formula aman), geocode/heatmap, admin suspend guard, riwayat audit.
- GIS: marker resmi setelah approval, pending tidak tampil publik, cache hit/miss/empty/error, rate limit, radius bertahan setelah fitBounds, drag kembali ke viewport, focus refresh, batas 400 viewport/100 radius, mobile keyboard/status ARIA.
- Media: poster dan foto profil lama/baru tampil setelah restart/rebuild, invalid file ditolak, `.php/.svg/.html` tidak dilayani di uploads, permission www-data, storage audit. Cek back/restore.
- Operasi: ledger, read-only health, cleanup dry-run dan apply (hanya expired), maintenance idempotent, scheduler nyata, rollback app tanpa kehilangan media/DB.

## H. Rollback dan sisa risiko

Tidak ada migration baru. Stop scheduler P2 (dan P1 sementara saat maintenance deploy), hentikan penulisan, backup DB/media terkini. Revert commit P2, redeploy P1, pertahankan migration 001–022 dan data committed. Jika rollback ke Docker Compose P1, **tambahkan mount `event_media:/var/www/html/assets/uploads` secara eksplisit** sebelum start agar media tidak kembali ephemeral. Jangan mengembalikan secret yang telah terekspos, jangan rollback status yang sudah committed (payment expiry/completion), jangan menghapus volume. Cache/rate-limit lama yang sudah dihapus tidak perlu dikembalikan; jangan restore DB lama in-place. Verifikasi lagi P1 dan scheduler P1. Rollback penuh ke v21 tanpa P1 tidak disarankan.

Sisa risiko: tidak ada pengujian DB/PostGIS/HTTP/Docker/Apache/provider nyata, sehingga tidak ada bukti runtime query, privilege, race, migration, response, atau UI; CI hanya didefinisikan. Kinerja query belum diukur; indeks baru sengaja tidak dibuat. Media orphan perlu kebijakan retensi manual; volume lokal tidak cocok untuk replika terpisah tanpa storage shared. Nominatim rate lock berlaku per database, bukan lintas deployment. Tidak ada antivirus/transcoding, delivery guarantee email, gateway live, monitoring service terpasang, refactor penuh, atau test browser/accessibility menyeluruh. Prioritas utama dan kedua source patch sudah dibuat, bukan sertifikasi siap production. Jika temuan runtime baru muncul, buat hotfix berdasarkan reproduksi, jangan mengabaikan keamanan.

## I. Git dan GitHub (Bahasa Indonesia)

Branch: `feat/system-optimization`

Commit title: `refactor(core): optimalkan konsistensi dan pemeliharaan TIXORA`

Commit body:
- Menyatukan perhitungan kuota, statistik acara dan pendapatan pada helper bersama.
- Memperkuat koordinasi transaksi akun, soft delete, registrasi, pembayaran, workflow dan check-in.
- Mengamankan ekspor CSV dan validasi media serta memperbaiki persistensi upload Docker.
- Memperkuat cache/geocode, request viewport, radius dan penanganan kegagalan peta.
- Menambahkan health, audit storage, cleanup terjadwal, unit test dan CI.
- Menyelaraskan panduan deployment, dokumentasi dan inventaris environment final.
- Mempertahankan migration 001–022, data existing, desain dan arsitektur. 134 unit test PHP lulus; runtime DB/Docker/browser belum diuji.

```bash
git switch -c feat/system-optimization
git status --short
git diff --stat
git diff --check
git add -- \
  .dockerignore \
  .env.example \
  .github/workflows/tixora-verification.yml \
  .gitignore \
  .htaccess \
  DEPLOY.md \
  Dockerfile \
  README.md \
  api/controllers/AdminController.php \
  api/controllers/OwnerController.php \
  api/controllers/ScannerController.php \
  api/controllers/SpatialController.php \
  api/controllers/UserController.php \
  api/helpers/AccountApplicationHelper.php \
  api/helpers/AccountLifecycleHelper.php \
  api/helpers/AdminNotificationHelper.php \
  api/helpers/CsvHelper.php \
  api/helpers/EventHelper.php \
  api/helpers/EventLocationHelper.php \
  api/helpers/EventMetricsHelper.php \
  api/helpers/EventWorkflowHelper.php \
  api/helpers/PaymentHelper.php \
  api/helpers/SpatialHelper.php \
  api/helpers/UploadHelper.php \
  assets/spatial-maps.js \
  assets/uploads/.htaccess \
  bin/health.php \
  bin/maintenance-cleanup.php \
  bin/storage-audit.php \
  bin/test-email.php \
  bin/test-spatial.php \
  bin/test-system-optimization-db.php \
  bin/test-system-optimization.php \
  docker-compose.yml \
  docker/apache.conf \
  docker/docker-entrypoint.sh \
  docs/PASSWORD_RESET.md \
  docs/README.md \
  docs/SPATIAL_FEATURES.md \
  docs/api.md \
  docs/architecture.md \
  docs/business-process.md \
  docs/database.md \
  docs/development.md \
  docs/environment.md \
  docs/performance-operations.md \
  docs/priority-2-manifest.json \
  docs/priority-2-system-optimization.md \
  docs/team-guide.md \
  pages/admin/antrean-acara.php \
  pages/admin/detail-pengguna.php \
  pages/admin/index.php \
  pages/admin/laporan.php \
  pages/admin/notifikasi.php \
  pages/admin/pengguna.php \
  pages/admin/penyelenggara.php \
  pages/admin/permohonan-akun.php \
  pages/admin/sebaran-spasial.php \
  pages/admin/tinjauan-acara.php \
  pages/event-owner/acara-saya.php \
  pages/event-owner/analitik.php \
  pages/event-owner/buat-acara/buat-acara-rundown.php \
  pages/event-owner/buat-acara/buat-acara-tiket.php \
  pages/event-owner/buat-acara/index.php \
  pages/event-owner/event-layout.php \
  pages/event-owner/index.php \
  pages/event-owner/pengaturan-acara.php \
  pages/event-owner/pengaturan.php \
  pages/event-owner/peserta.php \
  pages/event-owner/rab.php \
  pages/user/akun.php \
  pages/user/pendaftaran.php \
  pages/user/tiket-saya.php
git diff --cached --stat
git diff --cached --check
git commit -m "refactor(core): optimalkan konsistensi dan pemeliharaan TIXORA"
git push -u origin feat/system-optimization
```

PR title: `refactor(core): System Optimization & Maintainability TIXORA — Prioritas Kedua`

PR description siap salin:

### Ringkasan
Mengimplementasikan optimasi setelah Prioritas Utama untuk menyelaraskan statistik/kuota, memperkuat transaksi akun, meningkatkan reliabilitas GIS, storage, CSV dan operasi.
### Latar belakang
Audit H15–H21 dan temuan tambahan N01–N03 menunjukkan duplikasi statistik, race akun, cache/viewport dan penyimpanan media yang belum konsisten.
### Perubahan backend & UI
Shared EventMetricsHelper, AccountLifecycleHelper, CsvHelper; filter soft delete, lock actor, geocode TTL/cap/serialisasi, status peta aksesibel dan copy soft delete. Tidak redesign atau ubah URL/response keys existing.
### Database & keamanan
Migration 001–022 identik, tidak ada migration 023. Preserve UUID, histori, lokasi resmi, data peserta, tiket, pembayaran dan audit. Cleanup hanya cache/rate-limit; ekspor formula disanitasi; media tidak otomatis dihapus.
### Deployment & rollback
Terapkan P1 dahulu, backup DB dan media, mount volume aktual assets/uploads, rebuild image, test pada disposable branch, konfigurasi scheduler terpisah. Rollback commit P2 tanpa rollback data committed, pertahankan volume media dan keamanan P1.
### Pengujian & keterbatasan
115 PHP lint, 134 unit tests, 12 JS syntax, 1 shell syntax lulus. Guard CLI ditolak tanpa konfirmasi. ZIP hash dan extraction tervalidasi. Runtime DB, browser, Docker, CI dan concurrency masih diperlukan. Gateway live belum tersedia; tidak ada klaim benchmark.
### Dokumentasi
`docs/priority-2-system-optimization.md`, `docs/priority-2-manifest.json`, `docs/environment.md`, `DEPLOY.md`.

## J. Environment final

Dokumen terpisah `docs/environment.md` berisi seluruh 30 key aktif/alias/CLI/test termasuk TIXORA_TEST_EMPTY internal (29 key konfigurasi dan guard selain internal test), sumber nilai, default, kewajiban, secret, aturan override, contoh development/staging/production, migrator, provisioning dan scheduler. Tidak ada env runtime baru; hanya guard test `TIXORA_OPTIMIZATION_TEST_CONFIRM`. Jangan menyimpan key provisioning/test di runtime. Jika config QR lama pernah ikut arsip, ikuti rotasi P1 secara terencana; signature lama akan invalid jika key berubah.
