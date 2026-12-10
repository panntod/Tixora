# TIXORA — Prioritas Utama: Critical System Hardening

**Status:** patch implementasi tahap 1; siap diuji pada branch disposable, **belum disertifikasi untuk DB aktif**. Baseline tunggal `Tixora-main (21).zip`, SHA-256 `7b3fdb1720f5f0e5a4712102beff19e3117958f46bcc860524436f423008d681`. 182 file baseline (205 entri arsip termasuk direktori), PHP Native OOP, target 8.2 Docker Apache, PDO PostgreSQL/PostGIS Neon, server-rendered PHP dan API Front Controller, PHP session/RBAC. Migration 001–022; 000 reset dan file SQL zona waktu bukan migration normal. Tidak ada akses ke database/hosting aktif, tidak ada pembayaran/email nyata.

## A. Executive summary

Audit menginventarisasi file, routing, konfigurasi, migration, jalur pembayaran/registrasi, autentikasi web/API, lifecycle, scanner, owner, GIS, audit dan deployment. Prioritas ditetapkan berdasarkan dampak keamanan, integritas, kegagalan fungsi inti, dan risiko operasional. Implementasi memusatkan environment, menghilangkan fallback kunci QR, memperkuat sesi/reset/login, menggunakan waktu database aktual setelah lock, mengurangi mutasi expiry dari GET publik, membuat maintenance CLI dan provisioning yang hilang, serta menghindari penghapusan fisik akun/draf. Migration historis 001–022 tidak berubah; tidak diperlukan 023 karena seluruh field, tabel dan constraint utama sudah tersedia. Bukan audit penetrasi lengkap atau bukti bebas bug; hasil runtime SQL, privilege, browser dan concurrency belum diketahui.

## B. Matriks audit kedua prioritas

Baris/fungsi mengacu source **baseline**, bukan nomor baris setelah patch. K = kritis, T = tinggi, S = sedang, R = rendah; probabilitas merupakan estimasi analitis, bukan statistik produksi. `Terimplementasi` berarti kode dibuat, bukan lulus runtime. Dependensi utama semua perubahan SQL adalah skema 022 lengkap, PDO native, sesi WIB.

| ID / risiko / kemungkinan | Bukti dan akar masalah baseline | Dampak / skenario | Prioritas, solusi, acceptance criteria, status |
|---|---|---|---|
| H01 T / tinggi | `docker/docker-entrypoint.sh:5–9`, `PaymentHelper::isProduction/isSandbox` (26/67), `TicketLinkHelper::isProduction` (21), Mail/Spatial/EnvHelper; normalisasi alias menutupi konflik | Set TIXORA_ENV staging, APP_ENV production; kebijakan tidak seragam, sandbox salah mode | 1. ConfigHelper enum/alias/bool fail closed; stage HTTPS opt-in dan production menolak sandbox; uji murni lulus. |
| H02 K / tidak diketahui | `api/config/qr_secret.key` ada di arsip input; `TicketLinkHelper::secret/publicBaseUrl` (54/103) fallback lokal dan `.env.example` contoh secret tetap | Jika key pernah dipakai, pihak yang memperoleh arsip bisa memalsukan signature QR; konfigurasi berubah dapat merusak QR lama. Tidak ada bukti eksploitasi | 1. Secret/URL eksplisit, hapus fallback; algoritma HMAC tetap. Manifest penghapusan manual dan prosedur rotasi. Verifikasi key stabil dan QR lama; uji HMAC lulus, status paparan/rotasi belum diketahui. |
| H03 T / sedang | `MailHelper::publicUrl` (32), API origin berbasis request host; sumber URL tidak konsisten | Host/forwarded header salah mengarahkan link reset/QR atau origin | 1. URL kanonis, no credentials/query/fragment; trusted proxy IP literal; origin mutasi API diperiksa; no query di Apache access log. Uji fungsi lulus, proxy aktual belum diuji. |
| H04 T / tinggi | `AuthHelper::isSessionUserActive` (104) hanya role/active, `pages/user/atur-ulang-kata-sandi.php` sekitar 51 token dan password | Session lama tetap berfungsi setelah password berubah; akun soft-deleted/status tidak valid | 1. Fingerprint hash server-side, idle 30 menit, revalidasi akun, reset lock user→tokens dan revoke semua token. Uji boolean/role lulus; HTTP/reset race belum diuji. |
| H05 T / sedang | `MailHelper::throttle` (170) count/insert terpisah; login web counter session | Request paralel/restart sesi menghindari batas login; reset abuse | 1. Rate limit DB lock per key, per IP/email bersama web/API, denied tidak menambah row; tidak percaya XFF arbitrer. Uji DB belum dilakukan; NAT/proxy bisa berbagi batas. |
| H06 T / sedang | `pages/user/akun.php:82,106`, `pages/event-owner/pengaturan.php:77`, `OwnerController::deleteEventDraft` (799–806) hard DELETE | Cascade hilangkan draf/operasional atau constraint menolak penghapusan akun historis | 1. Soft delete akun/draf dan filter akses relevan. Email lama tetap reserved; file foto historis dipertahankan. Uji DB/owner race belum dilakukan; admin historis tetap dapat tampil. |
| H07 T / tinggi | `UserController::getActiveEvents/getEventById` (29,82) filter publik status tanpa deleted_at | Acara soft-deleted masih dapat diakses publik | 1. Filter deleted_at di API dan jalur owner utama. Acceptance soft-deleted event 404/tersembunyi. Inspeksi statis; HTTP belum diuji. |
| H08 T / tinggi | `PaymentHelper::expireOverdue` (121) dipanggil GET publik, expiry bergantung trafik; `markPaid` (193), `cancelOrder` (287) waktu/lock tidak seragam | Reservasi kedaluwarsa tahan kursi, lock terlambat meloloskan pembayaran, potensi deadlock | 1. Clock aktual dan event→payment→ticket; cutoff paling awal deadline/order atau awal event; batch SKIP LOCKED; publik read-only count; targeted expiry dan registrasi scoped. Uji integrasi disediakan, belum dijalankan. |
| H09 T / sedang | `UserController::registerEvent` (158), `pages/user/pendaftaran.php` transaksi registrasi menggunakan waktu awal transaksi | Pendaftar menunggu lock melewati cutoff, race slot terakhir | 1. Recheck setelah lock, expiry event sebelum kuota, deadline min 24 jam/start. Existing partial unique dan trigger 021 tidak diubah. Acceptance dua sesi last slot dan cutoff; runtime belum diuji. |
| H10 T / tinggi | `EventWorkflowHelper::transition` (48) memiliki SYSTEM TERBIT→SELESAI tetapi tanpa CLI terjadwal; `cancel` (167) | Acara selesai tetap TERBIT, publish terlalu terlambat | 1. Tolak submit/approve/publish setelah mulai, completion setelah akhir tanpa pending, CLI per-event/audit SYSTEM; scheduler eksternal diperlukan. Uji transisi murni lulus; audit SQL belum diuji. |
| H11 T / sedang | `ScannerController::scanTicket` (105) memeriksa status/owner dan lock, belum jendela waktu | Check-in terlalu awal/terlambat, acara berakhir masih TERBIT | 1. Jendela 60 menit sebelum mulai sampai sebelum akhir, clock setelah event lock dan conditional ticket update; check-in log atomik. Kebijakan operasional sementara, bukan aturan resmi kampus. Uji DB/API belum dilakukan. |
| H12 T / tinggi | `SchemaHelper::requireCurrent` baseline hanya 021; `bin/migrate.php` ledger prefix, tidak semua marker; bin bootstrap/check 021 tidak ada | Fresh install tanpa admin, skema sebagian, runtime tanpa 022 | 1. Pemeriksaan ledger lengkap 001–022, marker 021/022, create-admin/seed/check-config/check_integrity. Guard CLI lulus; migration/fresh DB belum diuji. |
| H13 T / tinggi | `Dockerfile` target PHP 8.2 tidak memasang mbstring meski banyak `mb_*`; entrypoint AUTO_MIGRATE true; database URI/TLS/port policy | Build/runtime fatal, runtime perlu DDL, koneksi pooler kehilangan state session | 1. Tambah mbstring, validasi koneksi/port, direct DB dan TLS publik, default auto migrate false, startup check. Shell lint lulus; build/DB belum diuji. |
| H14 T / sedang | `PaymentHelper::isLiveGatewayConfigured` selalu false | Fitur live belum tersedia, tidak boleh menyamakan demo dengan transaksi resmi | 1. Pertahankan false dan blok sandbox production; gateway resmi terpisah menunggu provider. Uji fungsi lulus; bukan implementasi gateway. |
| H15 S / sedang | `SpatialController::enforceIpRateLimit` (192), `SpatialHelper`, cache/geocode existing; `EventLocationHelper`/022 dan 53 tests | Rate limit geocode dan performa/cache, stale proposal perlu pengujian nyata; tidak ditemukan bukti patch lokasi wajib diganti | 2. Audit rate limit concurrency, provider policy/cache, GeoJSON/radius, stale pending. Uji dan profiling; ditunda, runtime belum terverifikasi. |
| H16 S / tinggi | `OwnerController::getDashboardSummary` (58), `getEventSummaryDetail` (1159), `getEventAnalytics` (1333); banyak agregasi status non-BATAL | Dashboard Owner/Admin dapat menghitung pending expired sampai maintenance; query berulang | 2. Konsistensi metrik historis vs kuota hidup, EXPLAIN/index bila data tersedia, ukur query. Ditunda. |
| H17 S / tinggi | `pages/user/pendaftaran.php`, `UserController::registerEvent`, operasi Owner API/SSR; logic duplicated | Perbedaan kontrak free-only API vs paid web, risiko regresi saat refactor | 2. Refactor bertahap shared service tanpa mengganti URL/form; maintain test parity. Ditunda, perbaikan risiko tinggi waktu/lock sudah masuk tahap 1. |
| H18 S / sedang | `UploadHelper::uploadFile` (40) MIME/getimagesize/size/random name; `EventHelper::storePoster` (268); file serving rules | Proteksi dasar tersedia; upload/storage runtime, orphan cleanup, aksesibilitas belum diuji | 2. Uji file polyglot/oversize, static path rules, storage persisten dan cleanup aman. Tidak ada bukti eksploitasi dari inspeksi; ditunda. |
| H19 S / sedang | `docs/environment.md` SMTP lama, README/DEPLOY/arsitektur dan dokumentasi API; `AppLogger` existing | Panduan usang, trace dan retention belum komprehensif | 1 env dan panduan wajib patch diperbarui; 2 sinkronisasi seluruh docs, observability/retention, backup restore drill. |
| H20 S / sedang | `bin/test-event-location.php`, `bin/test-spatial.php`, fixture DB existing; tidak ada runtime CI pada lingkungan ini | Coverage browser, concurrency, API dan PostgreSQL tidak terbukti | 1 tambahkan test murni dan DB fixture serta SQL read-only; 2 perluas regression/CI, benchmark nyata. |
| H21 S–T / tidak diketahui | Owner creation/soft-delete checks dilakukan sebelum lock akun bersama; beberapa query operasi/historis masih berbeda filter | Race penghapusan akun dengan request yang sudah berjalan; audit tidak membuktikan semua endpoint aman | 1 hard delete dihapus; risiko race masih terbuka. Wajib uji/selesaikan sebelum produksi. Jangan menganggap tahap 1 menutup semua akses. |

## C. Implementasi aktual dan batasan keputusan

### Konfigurasi dan autentikasi

`ConfigHelper` memusatkan environment, strict boolean, timezone, URL, QR secret, IP proxy. `EnvHelper` mempertahankan env proses termasuk kosong. `Database` validasi URI, port, DSN dan TLS; Neon direct wajib bagi migrator **dan runtime** karena timezone/session state (pilihan konservatif; kelak evaluasi pooled dengan desain timezone transaksi). `SchemaHelper` membandingkan daftar filename 001–022 yang benar-benar ada dengan ledger, cache per PDO dalam request; bukan verifikasi checksum skema di DB. `check-config` memeriksa konfigurasi, `--database` koneksi+ledger. Docker startup gagal bila DB belum siap; tidak menormalisasi konflik alias. `.env.example` tanpa secret bawaan, compose env_file eksplisit, log Apache tanpa query string/Referer. Upstream proxy logs tidak dikendalikan patch ini. API CORS menggunakan origin kanonis; klien lintas origin yang sebelumnya bergantung Host harus disesuaikan.

QR tetap HMAC-SHA256 dipotong 24 hex seperti baseline. Tidak mengubah kode tiket atau UUID. Signed URL publik tetap bearer link sebagaimana kontrak lama; jangan membagikan tautan/QR. Manual code scanner untuk role sah tetap tersedia. Semua environment kini wajib secret eksplisit dan URL kanonis untuk pembuatan QR/reset; staging HTTPS tidak melemahkan QR, sandbox hanya opt-in. Token reset tidak boleh dicetak/logging; lokal dev loopback terbatas untuk fallback pengembangan yang sudah ada. Password Bcrypt 8–72 byte pada perubahan/reset, provisioning 16–72. Session cookie HttpOnly/SameSite, secure sesuai HTTPS, regen saat login, fingerprint dan idle timeout. Session sebelum patch akan diminta login ulang sekali. Session lain batal pada request berikut setelah password berubah; request yang sudah berjalan tidak bisa dicabut retroaktif. Rate limit login 60/IP/5 menit, 10/hash email/5 menit termasuk sukses; kombinasi ini bukan kebijakan kampus. Reverse proxy peer yang sama dapat berbagi kuota; jangan percaya header IP arbitrer. Reset dan login advisory lock per key; cleanup/retention tetap pekerjaan lanjutan. Periksa kelayakan role, is_active, status_pengajuan, soft delete.

### Pembayaran dan lifecycle

Aturan baru order berlaku sebelum `min(batas_waktu, tanggal_mulai event)`; order baru deadline `min(24 jam, tanggal_mulai)`; deadline lama tidak ditulis ulang. Penjualan kategori tetap menentukan kapan registrasi dibuka/ditutup; order yang sudah dibuat sebelum akhir penjualan dapat diselesaikan sampai deadline/start, tidak setelah event mulai. Settlement hanya sandbox dan metode valid; tidak ada gateway/refund live. Lock event→payment→ticket dan recheck waktu aktual, bukan timestamp transaksi yang menunggu lock. Pending yang valid menahan kuota. Pending expired dilepas secara logis di GET publik dan secara fisik/status pada transaksi registration/targeted expiry/maintenance. Fallback batch 20 pada beberapa halaman autentikasi masih mutasi GET; dipertahankan untuk cutover scheduler yang belum aktif. Dashboard historis dapat tetap berbeda sampai maintenance; jangan memakai dashboard sebagai sumber keputusan kuota. Pembayaran sukses tetap tersimpan walau tiket dibatalkan. Cancel tidak menghidupkan kembali tiket final. Event status flow tetap resmi, tidak menambah status. SYSTEM completion dilakukan setelah akhir dan pending selesai; audit event_submission_logs + event_status_audit_logs. Maintenance paralel memakai SKIP LOCKED; tiap event commit sendiri, batch partial sukses mungkin terjadi bila event berikut gagal; rerun idempotent. Tidak ada retry otomatis selain run berikutnya. Check-in window 60 menit sebelum mulai hingga sebelum selesai; role dan owner tetap diverifikasi; duplicate prevented oleh trigger/index 021. Perubahan ini akan menolak scan demo yang dilakukan di luar jadwal; buat acara fixture sesuai waktu pengujian, jangan edit tanggal histori production.

### Database dan data existing

Migration 001–022 dan reset/zona waktu identik byte-for-byte. 021 menyediakan constraint relasi kategori/event, payment/user, check-in, history guard dan snapshot; 022 menyediakan tabel proposal dan revisi lokasi. Tidak ada DDL pada request atau migration baru. `bin/sql/check_integrity.sql` adalah SELECT dalam transaksi read-only; query utama diturunkan dari preflight 021, menambah backlog, ledger, constraint dan trigger; hasil harga legacy perlu review, bukan update otomatis. `bin/sql/check_location_integrity.sql` existing tetap tersedia untuk proposal lokasi. UUID, data Polinema, tiket, payment, check-in, audit, panitia, rundown, RAB dan lokasi tidak dihapus. Soft-delete melindungi histori, termasuk email reserved dan poster/foto lama. Penghapusan draf lewat API kini soft-delete. Tidak ada script reset atau copy seed historis. Fresh install gunakan runner yang melewatkan seed 001, lalu create-admin atau seed-demo (pilih sesuai tujuan). Seed-demo hanya tiga akun, bukan dataset Polinema. Tidak perlu grant skema baru; runtime perlu hak pada tabel existing (termasuk SELECT ledger, INSERT rate_limits dan workflow audit, UPDATE users/password_resets/events/tickets/payments). Least privilege belum dibuktikan di Neon. Jangan memberi DDL ke runtime sekadar agar startup lolos.

## D. Sebelum dan sesudah

| Area | Sebelum | Patch |
|---|---|---|
| Env | Kebijakan terpisah, Docker menutupi konflik | Validasi konsisten dan fail closed |
| QR | Fallback key / host pada sebagian mode | Key eksplisit stabil, URL kanonis; staging + sandbox tetap berfungsi |
| Password/session | Role/active, reset token sendiri | Fingerprint + idle + revoke token dan session lama |
| Login | Counter session/DB tanpa atomic throttle | Advisory lock per key + batas IP/email |
| Event publik | Filter soft delete berbeda | Filter API public dan jalur owner utama |
| Hapus akun/draf | Hard DELETE pada sebagian jalur | Soft delete, histori dipertahankan |
| Settlement | Waktu transaksi, lock tersebar | Clock aktual, event→payment→ticket, cutoff min deadline/start |
| Expiry | Global GET publik | Read-only public count + scoped fallback + maintenance |
| Lifecycle | SYSTEM transisi tanpa job | CLI completion terjadwal dengan audit |
| Check-in | Status/owner, tidak ada window | Window 60 menit sebelum mulai hingga sebelum akhir |
| Provisioning | Bootstrap file tidak tersedia | CLI admin pertama dan seed eksplisit |
| Deployment | Auto migrate default true, mbstring hilang | Opt-in, startup preflight dan mbstring |

## E. File, API dan antarmuka

Daftar file baru/ubah dengan SHA-256 tersedia pada `docs/priority-1-manifest.json`; daftar lengkap juga di bagian akhir laporan. ZIP hanya diff file, tanpa direktori root tambahan. Tidak ada perubahan file JS/CSS, tidak ada redesign, endpoint dan parameter existing dipertahankan. Perubahan perilaku UI: pesan login/expiry/cutoff, no-referrer tiket, session lama login ulang, konfigurasi invalid ditolak. API state-changing request lintas origin ditolak; detail soft-deleted menjadi 404; simulasi diblokir production; filter waktu/role diperketat. Tidak ada migration baru atau dependency PHP library. Docker menambah paket sistem libonig dan ekstensi mbstring yang memang digunakan source.

**Manifest penghapusan manual (tidak ada payload key dalam ZIP):** `api/config/qr_secret.key` — file lokal yang terdapat pada ZIP input, tidak dipakai lagi oleh patch. Jangan tampilkan, salin ke laporan, commit, atau ekspor file ini. Jika key mungkin pernah digunakan, anggap berpotensi terekspos. Simpan secret yang valid secara terbatas hanya untuk cutover/kompatibilitas selama review, buat kunci baru jika pernah terekspos, set semua instance bersamaan, reissue tiket dan QR yang masih aktif, beri tahu peserta, uji scanner, lalu hapus file lokal (`rm -- api/config/qr_secret.key`; Windows `Remove-Item api/config/qr_secret.key`). Jika file sudah pernah masuk Git, lakukan review histori dan rotasi; menghapus file saja tidak mencabut paparan. Jangan otomatis mengganti secret yang valid tanpa rencana. Algoritma sama, secret sama mempertahankan signature lama; secret baru sengaja memutus validitas signature lama. File key tetap ada pada baseline salinan lokal, patch ZIP tidak menyalinnya; penghapusan langkah manual.

## F. Pengujian aktual

Lingkungan PHP CLI 8.4.24, Node 22.16.0, Bash; tidak tersedia pdo_pgsql, curl, mbstring pada PHP CLI, psql/PostgreSQL/PostGIS server, Docker, kredensial Neon, browser app. Build image target 8.2 belum dijalankan. Tidak menggunakan data production. Hasil tidak mencakup HTTP, SQL grammar/trigger runtime atau concurrency nyata.

| Test | Baseline | Patch |
|---|---:|---:|
| `php -l` semua PHP | 100/100 | 107/107 |
| `node --check` semua JS | 12/12 | 12/12 |
| `bash -n` shell | 1/1 | 1/1 |
| `php bin/test-event-location.php` | 53/53 | 53/53 |
| `php bin/test-spatial.php` | 10/10 | 10/10 |
| `php bin/test-critical-hardening.php` | belum ada | 39/39 |
| CLI guard tanpa konfirmasi fixture/admin/demo, maintenance limit 0 | n/a | exit 2 sesuai |
| check-config staging dummy URL dan key acak per proses | n/a | exit 0, sandbox aktif |
| check-config konflik alias | n/a | exit 1, pesan key aman |
| Migration historis byte compare | baseline | identik |

Test murni sempat menghasilkan warning headers karena output sebelum session pada test CLI; diperbaiki dengan output buffering pada harness lalu rerun 39/39 tanpa warning. Tidak mengubah perilaku web untuk mengatasi harness. Script SQL check read-only diperiksa sumbernya, belum dieksekusi PostgreSQL. `bin/test-critical-hardening-db.php` (fixture pembayaran, cancel, expiry, completion/audit) dan `bin/test-event-location-db.php` existing belum dijalankan; keduanya membuat fixture committed pada branch disposable, jangan jalankan pada data demo aktif. Tidak ada hasil benchmark yang dikarang.

## G. Penerapan tahap 1 — DBeaver, Neon, CLI, Docker

1. Buat branch Git `feat/critical-system-hardening`. Backup DB aktif dengan export/backup Neon atau pg_dump direct (role berhak): `pg_dump --format=custom --no-owner --no-acl --file=tixora_before_priority1.dump "$DATABASE_URL"`; cek `pg_restore --list`. Simpan private. Buat Neon branch disposable dari schema/data yang diizinkan. Pastikan URL runtime/test tidak mengarah DB aktif.
2. Ekstrak ZIP patch langsung ke root baseline v21; jangan ekstrak repo di dalam repo. Review `git status --short`, `git diff --stat` dan `git diff --check`. Jangan hapus data atau migration lama. Review file key sesuai prosedur di atas. Set env staging/test yang benar untuk branch.
3. DBeaver: koneksi direct Neon branch disposable, query `SELECT filename, applied_at FROM public.schema_migrations ORDER BY filename;` harus 001–022 tepat (lihat manifest baseline). Jalankan `bin/sql/check_integrity.sql` sebagai seluruh script (Alt+X) dan `bin/sql/check_location_integrity.sql` existing. BLOKIR -> review dan hentikan deploy; REVIEW -> periksa backlog/constraint/admin. Jangan tandai ledger secara manual tanpa verifikasi struktur. Tidak ada 023, jangan jalankan ulang 021 atau 022. Jika DB tertinggal 021 dengan ledger lengkap 001–021, gunakan existing `bin/sql/apply_022_dbeaver.sql` **atau** `php bin/migrate.php` (pilih satu), stop-on-error dan direct endpoint. Jika lebih lama/ledger parsial, validasi baseline dahulu, lakukan migration berurutan dengan runner pada branch terisolasi; tidak ada reset.
4. Fresh DB saja: export environment direct migrator, `php bin/migrate.php`; setelah sukses, `php bin/create-admin.php --confirm-first-admin` dengan env provisioning, atau `php bin/seed-demo.php --confirm-demo` untuk nonproduction DB kosong. Keduanya tidak untuk DB Polinema existing. Hapus env provisioning segera. Runtime menggunakan role tersendiri dengan akses tabel existing; jangan gunakan role superuser jika tidak perlu. `php bin/check-config.php --database` harus lolos.
5. Isi .env hosting menurut `docs/environment.md`, gunakan staging untuk demo HTTPS/sandbox, production untuk real mode (tanpa gateway). Isi secret asli dan URL kanonis; `AUTO_MIGRATE=false`. Pastikan `PORT` internal 80 jika Compose default mapping. `docker compose build app`, `docker compose run --rm --entrypoint php app bin/check-config.php --database`, `docker compose up -d --force-recreate app`. Jika DB perlu migration, jalankan CLI terpisah memakai credential migrator; contoh `docker compose run --rm --entrypoint php -e DATABASE_URL app bin/migrate.php` dengan DATABASE_URL migrator **dari shell private**, jangan tempel nilai pada command/log. Review upload volume, jangan hapus volume. Di hosting managed rebuild/redeploy sesuai provider, jangan mengandalkan perintah container jika akses shell tidak ada.
6. Uji di DB terisolasi sebelum cutover: `php bin/test-critical-hardening.php`, `php bin/test-event-location.php`, `php bin/test-spatial.php`. Set `TIXORA_ENV=testing APP_ENV=testing TIXORA_PAYMENT_SANDBOX=true`, pastikan URL DB disposable, lalu `TIXORA_HARDENING_TEST_CONFIRM=yes php bin/test-critical-hardening-db.php --isolated` dan `TIXORA_LOCATION_TEST_CONFIRM=yes php bin/test-event-location-db.php --isolated`. Fixture committed; buang branch setelah tes. Jalankan `php bin/maintenance.php --dry-run --limit=100`, catat jumlah, kemudian `php bin/maintenance.php --limit=100` pada branch, dry-run ulang; cek ledger, audit SYSTEM, paid history, kuota; jalankan ulang untuk idempotensi. Jangan membuat fixture di DB aktif.
7. Scheduler: setelah regression lulus, setup cron eksternal setiap menit (contoh `* * * * * cd /srv/tixora && /usr/bin/php bin/maintenance.php --limit=100 >> /var/log/tixora-maintenance.log 2>&1` dengan env proses/private .env, permission log terbatas). Alternatif host Docker `* * * * * cd /srv/tixora && /usr/bin/docker compose exec -T app php bin/maintenance.php --limit=100 >> /var/log/tixora-maintenance.log 2>&1`. Hosting managed: scheduled job dari image yang sama dengan entrypoint override `php bin/maintenance.php --limit=100`, env DB direct/runtime. Tidak mengekspos HTTP job endpoint. Jika backlog besar tingkatkan cadence/limit hingga 500, verifikasi throughput di branch. Exit nonzero alert operator; retry pada run selanjutnya. Cron **belum aktif** oleh patch; konfirmasi jadwal dan log nyata. Dry-run memakai count saja, bukan simulasi locking. Saat cutover, hentikan writer lama, backup, deploy seluruh instance bersama, dry-run dan persetujuan backlog, jalankan batch hingga normal, aktifkan scheduler; public count dan scoped expiry tetap menjaga registration sebelum cron.
8. Uji HTTP/browser dan concurrency dua sesi seperti checklist. Hanya setelah semua penting lulus, buat backup lagi dan terapkan pada DB aktif. Monitor log error, status scheduler, response QR, payment, GIS, sessions; hindari pencetakan secret. Jangan mengaktifkan simulator pada DB resmi.

## H. Regression checklist — belum dinyatakan lulus runtime

- [ ] Admin/Owner/User login/logout, session fixation, cookie TLS, role mismatch, suspended/pending/rejected/deleted account, logout setelah reset dan password berubah; sesi sebelum patch login ulang. Uji CSRF hilang/array/salah, cross-origin API dan rate limit paralel. Reset email pada test provider saja; token satu kali, expired/dua tab/reset bersamaan; jangan mengirim email sungguhan tanpa izin.
- [ ] Pendaftaran akun Owner, review Admin, draf/wizard, kategori/kuota, submit/reject/resubmit, withdraw/approve/publish/cancel/complete; larang soft-delete akses. Uji race akun soft-delete dengan create/event publish yang sudah berjalan (risiko tersisa).
- [ ] Lokasi langsung DRAF/DITOLAK, request pending DISETUJUI/TERBIT, reject/withdraw/approve, stale revision, race dengan check-in, start, cancel, SYSTEM completion; publik hanya lokasi resmi.
- [ ] Gratis web/API, berbayar web sandbox, pilih metode, settlement sukses, duplicate payment, expired, cancel, duplicate ticket, kuota kategori dan event; dua sesi slot terakhir; lock event A pada sesi 1, mulai registrasi/settlement sesi 2, tunggu cutoff, lepaskan lock, pastikan gagal; settlement vs expiry/cancel dua sesi, audit rollback. Status paid tetap historis setelah cancel. Uji scheduler overlap dan backlog.
- [ ] QR valid staging HTTPS, key sama tetap valid setelah redeploy; invalid key/host/signature, public URL subfolder, QR lama setelah rotasi; production sandbox true tetap ditolak. Scan manual role sah, scan di luar window ditolak, tepat dalam window sukses, scan dua kali hanya satu audit, cross-owner ditolak; tiket digital dan PNG; expired/cancel tidak aktif.
- [ ] Peserta, panitia, rundown, RAB, dashboard, audit, notifikasi Admin, GIS geocode/radius/GeoJSON/marker dan lokasi legacy, upload gambar valid/invalid, akses storage langsung, responsivitas. Konfirmasi kuota publik vs metrik historis dashboard setelah maintenance. Uji backup/restore DB terisolasi.

## I. Rollback

Tidak ada DDL baru untuk rollback. Hentikan scheduler dan writer, backup keadaan sekarang, revert commit/branch melalui Git dan redeploy. Pertahankan migration 001–022, ledger, status transaksi yang telah sah, audit, soft-deleted rows; **jangan** bulk-reactivate atau menghapus histori/fixture pada DB aktif. Status SELESAI/expired/canceled yang sudah committed tidak otomatis dikembalikan saat rollback code, dan histori sukses tidak boleh diubah. Review bisnis bila ada kesalahan data; restore ke branch baru dari backup bila perlu, bukan overwrite aktif tanpa rencana rekonsiliasi. Pertahankan secret yang aman, jangan kembali ke key terekspos; rollback code tidak mengembalikan signature lama setelah rotasi. Session lama mungkin login ulang. Gunakan baseline konfigurasi yang cocok tetapi tetap hindari konflik/auto migrate/credential lemah. Risiko rollback kembali membuka bug keamanan; utamakan forward fix.

## J. Sisa risiko, tahap kedua dan batas penyelesaian

Belum teruji transaksi nyata PDO/PostGIS/Neon, grammar dan trigger, lock contention, privilege, HTTP/browser, Docker build, email, GIS provider, deployment aktif dan data historis. Beberapa jalur owner/admin historis masih memakai agregasi lama; penyesuaian metrik dan query termasuk Prioritas Kedua. Race request yang sudah berjalan ketika akun dihapus belum ditutup sepenuhnya, tidak ada bukti runtime; wajib diselesaikan/dites sebelum penggunaan resmi. Belum ada payment gateway live atau refund. TLS di edge harus benar; `FORCE_HTTPS` tidak melakukan redirect atau sertifikasi. Rate-limit IP reverse proxy bersama dan retention perlu evaluasi. Pembatasan direct endpoint dapat menambah koneksi; uji kapasitas Neon. Validasi konfigurasi tidak menjamin entropi key atau keamanan jaringan. Pengujian DB dan concurrency merupakan gate deployment, bukan sekadar peningkatan opsional. Prioritas Kedua belum dimulai: refactor logika duplikat secara inkremental, optimasi query dan dashboard dengan EXPLAIN, konsistensi status/kuota, GIS rate-limit/cache, upload/aksesibilitas, observability/retention, regression CI, docs lengkap dan inventaris env final. Jika uji menemukan risiko tinggi baru, prioritaskan perbaikan blocker sebelum optimasi; tidak boleh disembunyikan.

## K. Git dan GitHub (bahasa Indonesia)

Branch `feat/critical-system-hardening`. Judul Conventional Commit `fix(core): perkuat keamanan dan integritas sistem TIXORA`.

Deskripsi commit:
- Sentralisasi kebijakan environment, URL publik dan QR secret; tolak konflik dan sandbox production.
- Perkuat validasi session, reset password, rate limiting, origin dan soft delete.
- Konsistenkan lock dan cutoff pembayaran, kuota, lifecycle dan check-in; tambahkan CLI maintenance.
- Pulihkan CLI bootstrap Admin/seed demo, validasi startup dan ledger, mbstring Docker dan pemeriksaan integritas.
- Pertahankan migration 001–022 dan data existing; 39 unit test hardening, 53 lokasi, 10 spatial lulus; runtime DB/browser belum diuji.

PR title: `fix(core): Critical System Hardening TIXORA — Prioritas Utama`.

PR description siap salin:
> Ringkasan: Mengatasi temuan prioritas keamanan konfigurasi, autentikasi, QR, pembayaran, lifecycle, check-in, integritas dan deployment berdasarkan v21. Menambahkan maintenance, provisioning dan pemeriksaan konfigurasi tanpa migration baru.
>
> Perubahan: ConfigHelper dengan fail-closed environment, HMAC secret/URL kanonis, fingerprint sesi dan revoke reset, rate limit atomik, event→payment→ticket, cutoff waktu aktual, completion SYSTEM, soft delete akun/draf, startup ledger 001–022. Tidak mengubah desain atau kontrak URL/parameter. Data Polinema dan histori dipertahankan.
>
> Validasi: PHP lint 107/107, JS 12/12, shell 1/1, unit test 39+53+10 lulus. PostgreSQL/PostGIS, Docker, HTTP/browser dan concurrency belum dijalankan; uji branch Neon disposable wajib sebelum merge/deploy.
>
> Deployment: backup, verifikasi ledger, apply patch, konfigurasi staging/production, jalankan test dan maintenance dry-run, aktifkan scheduler eksternal setelah lulus, verifikasi data. Tidak ada 023. File secret lokal tidak dibundel; review paparan/rotasi dan hapus secara manual.
>
> Rollback: hentikan scheduler/writer, revert kode, pertahankan schema dan histori transaksi; tidak membalik status sah secara otomatis. Risiko dan checklist lengkap di docs/priority-1-critical-hardening.md.

## L. Daftar file dan staging eksplisit

ZIP: 55 file (10 baru, 45 dimodifikasi), 0 penghapusan otomatis; 1 file key lokal dihapus manual sesuai prosedur.

### File baru

- `api/helpers/ConfigHelper.php`
- `bin/check-config.php`
- `bin/create-admin.php`
- `bin/maintenance.php`
- `bin/seed-demo.php`
- `bin/sql/check_integrity.sql`
- `bin/test-critical-hardening-db.php`
- `bin/test-critical-hardening.php`
- `docs/priority-1-critical-hardening.md`
- `docs/priority-1-manifest.json`

### File dimodifikasi

- `.env.example`
- `Dockerfile`
- `api/config/Database.php`
- `api/controllers/AuthController.php`
- `api/controllers/OwnerController.php`
- `api/controllers/ScannerController.php`
- `api/controllers/UserController.php`
- `api/helpers/AuthHelper.php`
- `api/helpers/EnvHelper.php`
- `api/helpers/EventHelper.php`
- `api/helpers/EventWorkflowHelper.php`
- `api/helpers/MailHelper.php`
- `api/helpers/PaymentHelper.php`
- `api/helpers/SchemaHelper.php`
- `api/helpers/SpatialHelper.php`
- `api/helpers/TicketLinkHelper.php`
- `api/helpers/ViewHelper.php`
- `api/index.php`
- `api/models/Ticket.php`
- `bin/migrate.php`
- `docker-compose.yml`
- `docker/apache.conf`
- `docker/docker-entrypoint.sh`
- `docs/environment.md`
- `index.php`
- `pages/admin/detail-pengguna.php`
- `pages/event-owner/acara-saya.php`
- `pages/event-owner/buat-acara/buat-acara-tiket.php`
- `pages/event-owner/event-layout.php`
- `pages/event-owner/index.php`
- `pages/event-owner/pengaturan.php`
- `pages/user/akun.php`
- `pages/user/atur-ulang-kata-sandi.php`
- `pages/user/detail-acara.php`
- `pages/user/e-ticket.php`
- `pages/user/jelajah-acara.php`
- `pages/user/konfirmasi.php`
- `pages/user/landing-page.php`
- `pages/user/login.php`
- `pages/user/lupa-kata-sandi/index.php`
- `pages/user/pembayaran.php`
- `pages/user/pendaftaran.php`
- `pages/user/riwayat-pendaftaran.php`
- `pages/user/tiket-digital.php`
- `pages/user/tiket-saya.php`

### Perintah Git (Bash)

```bash
git switch -c feat/critical-system-hardening # sebelum ekstraksi
git status --short
git diff --check
git add -- \
  .env.example \
  Dockerfile \
  api/config/Database.php \
  api/controllers/AuthController.php \
  api/controllers/OwnerController.php \
  api/controllers/ScannerController.php \
  api/controllers/UserController.php \
  api/helpers/AuthHelper.php \
  api/helpers/ConfigHelper.php \
  api/helpers/EnvHelper.php \
  api/helpers/EventHelper.php \
  api/helpers/EventWorkflowHelper.php \
  api/helpers/MailHelper.php \
  api/helpers/PaymentHelper.php \
  api/helpers/SchemaHelper.php \
  api/helpers/SpatialHelper.php \
  api/helpers/TicketLinkHelper.php \
  api/helpers/ViewHelper.php \
  api/index.php \
  api/models/Ticket.php \
  bin/check-config.php \
  bin/create-admin.php \
  bin/maintenance.php \
  bin/migrate.php \
  bin/seed-demo.php \
  bin/sql/check_integrity.sql \
  bin/test-critical-hardening-db.php \
  bin/test-critical-hardening.php \
  docker-compose.yml \
  docker/apache.conf \
  docker/docker-entrypoint.sh \
  docs/environment.md \
  docs/priority-1-critical-hardening.md \
  docs/priority-1-manifest.json \
  index.php \
  pages/admin/detail-pengguna.php \
  pages/event-owner/acara-saya.php \
  pages/event-owner/buat-acara/buat-acara-tiket.php \
  pages/event-owner/event-layout.php \
  pages/event-owner/index.php \
  pages/event-owner/pengaturan.php \
  pages/user/akun.php \
  pages/user/atur-ulang-kata-sandi.php \
  pages/user/detail-acara.php \
  pages/user/e-ticket.php \
  pages/user/jelajah-acara.php \
  pages/user/konfirmasi.php \
  pages/user/landing-page.php \
  pages/user/login.php \
  pages/user/lupa-kata-sandi/index.php \
  pages/user/pembayaran.php \
  pages/user/pendaftaran.php \
  pages/user/riwayat-pendaftaran.php \
  pages/user/tiket-digital.php \
  pages/user/tiket-saya.php
git diff --cached --stat
git diff --cached --check
git commit -m "fix(core): perkuat keamanan dan integritas sistem TIXORA"
git push -u origin feat/critical-system-hardening
```

Jika key ternyata tracked, review prosedur insiden dan lakukan staging penghapusan secara terpisah; jangan `git add .`.
