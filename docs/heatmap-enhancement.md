# TIXORA — Geospatial Analytics & Heatmap Enhancement

## A. Ringkasan eksekutif

Patch final integrasi terhadap `Tixora-main (22).zip` (SHA-256 `d501fd38a9ebe3e134f8ebe1b34dae96e2631b7dbab47f14eaa080c3dca7718c`). Master prompt pada `Pasted text.txt` diperiksa. Paket fondasi `TIXORA_Geospatial_Analytics_Heatmap_Core_Preliminary.zip` (SHA-256 `9aa9cb854992656e005856528e805e3dd794cc85678c7eb7e76d5ec113d9d600`) CRC valid dan seluruh enam hash file tercatat cocok. Lima file kode/harness dari paket inti digunakan kembali; laporan dan manifest preliminary tidak disalin karena diganti dengan dokumen final ini. Tidak menimpa versi 22 dengan source versi 21. Tidak ada migration, perubahan tipe kolom, index, dependency runtime, file media, env runtime, penghapusan data atau reset. Patch selesai dibuat dan diverifikasi lokal; belum disertifikasi siap production karena pengujian database/HTTP terautentikasi/Leaflet nyata belum dijalankan.

## B. Audit implementasi existing dan perubahan

| Area | Baseline v22 | Implementasi final |
|---|---|---|
| `assets/spatial-admin.js`, `assets/spatial-maps.js` | Gradien merah transparan 0,30/0,28, radius 38/34px, bobot sama | Raster kernel aditif warna biru-hijau-kuning-oranye-merah, alpha maks 210/255; titik persentase nonaditif; DPR dan pane Leaflet |
| `_peta-admin.php` | SSR query hingga 1.000 acara berkoordinat, tanpa statistik tiket | Endpoint Admin read-only, satu dataset lengkap hingga 2.000 acara, penolakan eksplisit jika terlalu luas |
| `sebaran-spasial.php` | Coverage dan kota dari query berbeda, tidak mengikuti filter client | Ringkasan, marker, peringkat, kota dari hasil filter yang sama; statistik viewport terpisah |
| Filter | Status chips dan pencarian lokal | Status multi-select, server-side pencarian, tanggal mulai inklusif, tahun, kategori, kota dan organisasi, reset |
| Layer | Heatmap checkbox saja | Marker/heatmap independen; clustering, popup dan tautan detail dipertahankan |
| User | Heatmap sederhana pada peta khusus | Heatmap event publik dengan legenda, marker independen; radius dan batas endpoint existing dipertahankan |
| Keamanan | Hanya kontrol halaman Admin | Endpoint baru dengan pemeriksaan session fingerprint/role yang existing, rate limit per sesi, validasi input, private/no-store, respons agregat |

Penyebab utama heatmap samar: transparansi rendah, radius terbatas, semua acara berbobot sama, tidak ada legenda atau mode pembanding. API statistik tidak mengubah kuota, transaksi, pembayaran, tiket, atau data kehadiran.

## C. Definisi statistik dan algoritma

| Indikator | Definisi backend dan visualisasi |
|---|---|
| `events` | Satu event non-soft-deleted dalam filter status/periode; setiap acara berbobot 1. |
| `participants` | COUNT DISTINCT `tickets.user_id` per event dengan tiket `AKTIF` atau `SUDAH_PAKAI`, tidak soft-deleted. Reservasi pending (meski valid) dan BATAL tidak dihitung. Satu orang pada dua acara adalah dua partisipasi, bukan dua individu unik. Status terkonfirmasi memanfaatkan integritas pembayaran 021; jalankan check_integrity untuk anomali historis. |
| `occupied` (ringkasan) | `PaymentHelper::OCCUPIED_SQL` existing, COUNT DISTINCT per event: aktif/dipakai atau tiket pending + payment MENUNGGU dengan deadline efektif `LEAST(batas_waktu,tanggal_mulai)>statement_timestamp()`; tiket soft-deleted dikecualikan. Reservasi valid = selisih occupied dan participants pada data konsisten. |
| `occupancy` | 100 × jumlah occupied dari event berkapasitas positif / jumlah kapasitas positif. Kuota NULL/0 dikecualikan dari pembilang dan penyebut persentase, dilaporkan sebagai N/A. Tidak menjumlah atau merata-ratakan persentase tanpa bobot. >100% tidak dipotong pada statistik; warna maksimal merah dan ring gelap/diagnostik. |
| `attendance` | COUNT DISTINCT per event untuk `SUDAH_PAKAI`, status_kehadiran TRUE, tiket non-soft-deleted, EXISTS audit yang cocok pada ticket_id/event_id/participant_id dan checked_in_at >= waktu_daftar. Tiket lama dengan flag hadir tetapi tanpa audit cocok dilaporkan terpisah sebagai `attendance_unverified`, tidak dianggap check-in terverifikasi; tidak ada backfill otomatis. |

Koordinat diambil dari `ST_Y(events.location::geometry)` (latitude) dan `ST_X(...)` (longitude) pada geography point SRID 4326, bukan data lokasi pengguna atau proposal pending. Koordinat null/nonfinite/di luar rentang tidak dipetakan. Titik 0,0 yang benar-benar tersimpan dianggap koordinat valid, tidak pernah dijadikan fallback. Normalisasi -0 dan +180/-180 dilakukan untuk pengelompokan numerik. Pengelompokan lokasi: koordinat sama persis (bukan rounding, radius gedung, atau nama venue). Label beberapa nama tempat pada titik yang sama tidak membuktikan tempat fisik yang sama. Kota dikelompokkan menurut teks BTRIM (case/spelling yang berbeda tetap kelompok berbeda; kosong ditandai Tidak diketahui). Peringkat 20 kelompok koordinat/kota berdasarkan mode aktif; statistik global tetap seluruh hasil filter. Filter tanggal didasarkan pada tanggal **mulai acara** WIB, bukan tanggal transaksi, interval [from, to+1 hari). Histori menggunakan lokasi resmi terakhir, bukan lokasi pada saat acara berlangsung; approval lokasi mengubah `events.location` dan refresh/focus/reset akan membaca titik baru tanpa menambah titik lama.

### Normalisasi visual

Untuk tiga indikator hitungan, renderer membuat raster langkah awal 4px (adaptif agar <=500.000 sel; target 450.000), radius `clamp(44+2*(zoom-12),32,64)` piksel. Bobot w ialah jumlah acara/partisipasi/kehadiran per titik. Pada sel dengan jarak d < r, kontribusi `w*(1-(d/r)^2)^2`; jumlahkan kontribusi. Intensitas `log(1+F)/log(1+Fmax)` terhadap field maksimum viewport saat itu; jika Fmax=0, kosong. Alpha `round(210*t)`, palet interpolasi biru #2563eb, hijau #16a34a, kuning #facc15, oranye #f97316, merah #dc2626. Nilai asli tidak diubah. Satu acara masih tampak, warna maksimum **tidak berarti banyak acara atau peserta secara absolut**; jangan membandingkan warna antarfilter/zoom sebagai besaran tetap. Untuk occupancy, lingkaran radius 15px, 72% opacity, warna `clamp(p/100,0,1)`, tanpa penjumlahan intensitas; titik N/A tidak digambar, 0% biru; anomali diberi ring gelap meski rata-rata grup <=100%. Titik dekat yang berbeda dapat saling menutupi pada zoom rendah; perbesar peta atau baca tabel. Tidak menggunakan jarak derajat sebagai meter, tidak mengklaim clustering gedung. Marker clustering existing berbasis pixel tetap digunakan.

Canvas dibuat dalam pane Leaflet z-index 350 di antara tile (200) dan marker (600), pointer-events none, aria-hidden. Posisi ditambatkan ke layer origin `containerPointToLayerPoint([0,0])`; saat move/zoom disembunyikan, redraw setelah moveend/resize dengan requestAnimationFrame, DPR <=2 dan bitmap dibatasi 16 juta piksel. Marker/popup tidak digantikan oleh Canvas. Tidak membuat Canvas baru saat ganti indikator. Renderer dipakai juga oleh User, tetapi bobot publik hanya 1 per feature. Tidak menambahkan Leaflet.heat.

## D. Alur dan database

```
Admin page -> GET /api/spatial/admin-analytics -> AuthHelper session/role
 -> SpatialAnalyticsHelper::filters -> SchemaHelper::requireCurrent
 -> SELECT read-only CTE (events + tickets + payments + EXISTS checkin audit)
 -> HeatmapAnalyticsCore::aggregate -> JSON (all modes, mapped/global, city/group)
 -> spatial-admin.js -> marker/cluster + renderer + statistics/ranking
User -> existing public GET events / POST nearby -> existing GeoJSON -> event density only
```

`SpatialAnalyticsHelper` menggunakan CTE ev MATERIALIZED yang memfilter event, memilih paling banyak 2001 sebagai probe; counts pre-aggregated per event, payment join dengan ticket_id dan user_id; audit EXISTS menghindari fanout. `COUNT(DISTINCT user_id)` menghindari hitungan ganda dalam satu event. Satu statement SELECT memakai waktu statement yang sama; transaksi read-only dengan statement_timeout 8s. Ledger check juga SELECT; PHP session limiter tidak mengubah database. Tidak menambahkan index spekulatif: migration 020 memiliki GiST `idx_events_location_gist`; viewport/radius publik existing memakai `ST_Intersects`/`ST_DWithin`, tetap tersedia. Query admin mencakup event tanpa koordinat, sehingga tidak memerlukan spatial index untuk scan/filter semua event; index FK event_id dan unique payment/ticket/audit existing dimanfaatkan bila planner memilihnya. EXPLAIN dan performa aktual belum diukur. Batas hasil 2.000 adalah keputusan konservatif untuk demo dan perangkat browser, 422 bila >2.000 tanpa mengirim angka parsial. Tidak melakukan pagination analitik global semu. Marker/list menampilkan hingga 2.000 titik mapped; sidebar maks 150, popup cluster maks 12, pending tanpa lokasi maks 50, ranking maks 20, semuanya diberi keterangan. Distribusi dan summary dihitung dari semua rows yang diterima, bukan viewport. Untuk dataset >2.000 gunakan filter periode; agregasi grid server-side/streaming lebih besar merupakan pekerjaan lanjutan jika dibutuhkan.

Migration 001–022 **identik byte-for-byte terhadap v22**; tidak ada 023. Tidak menyentuh `EventLocationHelper`, schema, PaymentHelper, EventMetricsHelper, AuthHelper, ConfigHelper, scheduler, storage, QR, transaksi pembayaran maupun scanner. `PaymentHelper::OCCUPIED_SQL` dipakai kembali; jumlah peserta terkonfirmasi sengaja berbeda dari `EventMetricsHelper` yang menghitung kursi berlaku. Tidak mengklaim semua metrik dashboard lama identik dengan definisi peserta terkonfirmasi.

## E. Kontrak API baru (v1)

`GET /api/spatial/admin-analytics` (path relatif BASE_URL). Hanya Admin dengan sesi yang diverifikasi `AuthHelper::isSessionUserActive()`. Tidak menyediakan endpoint Owner baru karena v22 tidak memiliki dashboard geografis Owner yang relevan; User maupun Owner ditolak. Parameter opsional:

| Parameter | Validasi / makna |
|---|---|
| `mode` | events (default), participants, occupancy, attendance; semua agregat dikembalikan untuk mode switching lokal |
| `from`, `to` | YYYY-MM-DD, 1900–2099, valid kalender dan from <= to |
| `status` atau `statuses` | satu status sah atau CSV beberapa status (DRAF, MENUNGGU_TINJAUAN, DISETUJUI, TERBIT, DITOLAK, SELESAI, BATAL). Default semua, statuses kosong berarti tidak ada; kombinasi keduanya ditolak jika status diisi. |
| `category`, `city` | nama tepat case-insensitive, trim, UTF-8, maks 255 byte |
| `owner_id` | UUID valid, filter organisasi eksak |
| `organizer`, `search` | pencarian substring literal case-insensitive, maks 255 byte; search judul, tempat, kota, organisasi |
| unknown key, role, ownership spoof, bounds | ditolak 422. Admin endpoint mengembalikan dataset global terfilter; viewport dihitung lokal, tidak menerima koordinat dari pemanggil. Bounds/radius public endpoint tetap divalidasi server-side existing. |

Contoh request (dalam browser Admin, cookie session yang sah):

```
GET /api/spatial/admin-analytics?mode=occupancy&from=2026-01-01&to=2026-12-31&statuses=TERBIT%2CSELESAI&city=Malang
```

Contoh respons kosong **ilustrasi kontrak**, bukan hasil DB aktif:

```json
{"success":true,"message":"Analitik geografis berhasil dimuat.","data":{"summary":{"events":0,"participants":0,"occupied":0,"attendance":0,"capacity":0,"occupancy_seats":0,"capacity_unavailable":0,"over_capacity_events":0,"attendance_unverified":0,"occupancy":null,"mapped_events":0,"unmapped_events":0,"unique_coordinate_groups":0},"mapped_summary":{"events":0,"participants":0,"occupied":0,"attendance":0,"capacity":0,"occupancy_seats":0,"capacity_unavailable":0,"over_capacity_events":0,"attendance_unverified":0,"occupancy":null},"locations":[],"items":[],"cities":[],"status_counts":[],"limit":2000,"unmapped_pending":[],"unmapped_pending_total":0},"meta":null}
```

`items` berisi event ID/judul/venue/kota/kategori/status/tanggal/organisasi/lat/lng + metrics per event; `locations` berisi lat/lng/label/metrics agregat; `cities` berisi label/metrics summary termasuk mapped/unmapped; `status_counts` hitungan per status dalam hasil filter; `unmapped_pending` hanya ID/judul/kota/organisasi yang perlu ditinjau. Tidak mengirim email, telepon, identitas peserta, ID tiket, QR, payment order maupun secret. API memberikan `Cache-Control: private, no-store`. SQL bound params, allowlist status, DOM textContent pada label; tidak ada HTML pengguna disisipkan. Auth/session diperiksa sebelum query analitik; 30 request/60 detik per sesi Admin (rolling, 429 Retry-After: 60); bukan limiter global lintas sesi, dapat dikombinasikan dengan rate limit edge. Timeout statement 8s, request cancellation client dan debounce pencarian 300ms; pergantian mode/pan Admin tidak query ulang. Pembatalan fetch tidak menjamin query server yang sudah berjalan terhenti, sehingga timeout tetap penting.

| HTTP | Kode error |
|---|---|
| 401 | UNAUTHENTICATED |
| 403 | FORBIDDEN (bukan Admin), atau CSRF/Origin policy global bila mutasi |
| 405 | METHOD_NOT_ALLOWED |
| 422 | INVALID_FILTER atau FILTER_TOO_BROAD |
| 429 | RATE_LIMITED |
| 503 | ANALYTICS_UNAVAILABLE (detail internal tidak dikirim) |

Contoh error `{"success":false,"message":"Akses khusus Admin.","error":{"code":"FORBIDDEN","details":null}}`. Kontrak `/api/spatial/events`, `/api/spatial/nearby`, `/api/spatial/geocode` existing tidak diubah; public scope TERBIT non-soft-deleted dengan cutoff akhir existing; maksimum 400 viewport / 100 radius. UI menyebut batas, bukan jumlah populasi. Rate limiter existing endpoint publik memang mencatat teknis rate_limits; endpoint baru tidak melakukan mutasi DB. Tidak menyimpan lokasi pribadi pengguna untuk heatmap.

## F. Pengujian aktual

Lingkungan PHP CLI 8.4.24, Node 22.16.0, Chromium headless dengan Playwright. Tidak ada PostgreSQL/PostGIS server, pdo_pgsql, cURL, mbstring, Docker atau akses hosting/DB aktif. Tidak menggunakan credential asli. Target PHP 8.2 kompatibel secara sintaks statis, belum build image 8.2.

| Pengujian | Hasil aktual |
|---|---:|
| PHP syntax lint seluruh repository | 122/122 |
| JS syntax check | 14/14 |
| Shell syntax check entrypoint | 1/1 |
| Critical hardening existing | 39/39 |
| Event location existing | 53/53 |
| Spatial helper existing | 10/10 |
| System optimization existing | 32/32 |
| Heatmap core PHP | 30/30 |
| Spatial analytics PHP (filter/SQL construction/agregasi/limit) | 34/34 |
| Heatmap core JS (raster + layer adapter mock) | 18/18 |
| Router CLI (anonymous GET 401 / POST 405 tanpa DB) | 2/2 |
| Chromium actual Canvas pixels | 6/6 |
| Chromium UI Admin dengan **mock Leaflet + mock API** dan markup PHP aktual | 6/6 |
| Guard DB test tanpa konfirmasi | exit 2 sesuai |
| CRC, manifest hash, patch extraction diff | diverifikasi saat packaging |

Total **216 pengujian unit** (198 PHP, 18 JS), termasuk 134 existing. Tambahan 14 pemeriksaan router/browser (2+6+6), tidak dicampur sebagai test database. Canvas visual memakai browser nyata; UI mock membuktikan interaksi DOM, empat legenda, ringkasan dari fixture, layer independen, tahun, race respons lama, reset dan tidak ada unhandled error. File URL sempat diblokir kebijakan browser; rerun offline menggunakan set_content dan script inline berhasil, tidak menggunakan provider eksternal. Semua angka fixture hanya test, tidak ada fallback data palsu pada aplikasi.

**Belum teruji:** SQL grammar/execution/EXPLAIN pada PostgreSQL/PostGIS, data Polinema aktif, autentikasi dengan Admin/User/Owner nyata (403 diinspeksi kode, belum HTTP), Leaflet CDN dan tile provider aktual, pan/zoom/cluster/popup/radius di peta nyata, approval lokasi end-to-end, browser mobile/aksesibilitas menyeluruh, concurrency dan beban, Docker build/hosting. Tidak ada angka benchmark yang diklaim. `bin/test-spatial-analytics-db.php` membandingkan total serta maksimal 25 event mapped dari snapshot disposable dengan SELECT independen; tidak menulis fixture. Membutuhkan DB testing, guard dan dataset yang tidak berubah selama pengujian; jangan jalankan pada DB aktif. Hasil empty tidak dianggap bukti akurasi event. Pengujian fixture unit mencakup event sama koordinat, venue sama koordinat berbeda, invalid/null, 0%, >100%, legacy audit, valid dan expired seat predicate, duplikasi; real expired/paid/check-in harus diuji dengan data disposable.

## G. Penerapan (GitHub/Neon/DBeaver)

1. Pastikan source adalah versi 22, **bukan** v21 atau P1/P2 mentah. Backup Git dan Neon (buat branch terisolasi), backup `assets/uploads` dari volume hosting sebelum rebuild jika ada risiko media hilang. Pastikan persistent disk `assets/uploads` hasil P2 terpasang; tidak menggunakan `docker compose down -v`.
2. Buat branch `feat/geospatial-analytics-heatmap`. Ekstrak ZIP final langsung ke root repository v22; Replace file yang sama. Jangan aplikasikan ZIP preliminary lagi; final sudah memuat kode core yang diperlukan. Tidak ada file yang harus dihapus sebagai bagian patch.
3. DBeaver jalankan `SELECT filename, applied_at FROM public.schema_migrations ORDER BY filename;`. Pastikan 001–022 lengkap (terakhir `022_event_location_editing.sql`); jalankan `bin/sql/check_integrity.sql` dan `bin/sql/check_location_integrity.sql` existing pada DB terisolasi. BLOKIR harus ditinjau sebelum deploy. **Tidak ada migration 023, tidak perlu ALTER TABLE, seed, reset, atau perubahan ledger**. Bila schema belum lengkap, terapkan migration existing sesuai panduan P1/P2 sebelum patch; jangan jalankan ulang migration historis yang sudah tercatat.
4. Pertahankan environment yang valid. Untuk demo PBL: `TIXORA_ENV=staging`, `APP_ENV=staging`, `APP_TIMEZONE=Asia/Jakarta`, `TIXORA_PAYMENT_SANDBOX=true`, `TIXORA_PUBLIC_URL` HTTPS aktual, QR secret aman yang sama, direct DATABASE_URL, `AUTO_MIGRATE=false`. `TIXORA_MAP_TILE_URL` dan attribution existing dapat dipertahankan. Tidak ada env runtime baru, tidak ada perubahan .env.example. Guard test menggunakan existing `TIXORA_OPTIMIZATION_TEST_CONFIRM=yes`; `CHROMIUM_PATH` opsional hanya pada harness Python (default /usr/bin/chromium, bukan env aplikasi). Jangan commit .env/secret/media. 
5. Jalankan pengujian lokal:

```bash
php bin/check-config.php
php bin/check-config.php --database
php bin/test-critical-hardening.php
php bin/test-event-location.php
php bin/test-spatial.php
php bin/test-system-optimization.php
php bin/test-heatmap-analytics-core.php
php bin/test-spatial-analytics.php
php bin/test-spatial-analytics-route.php
node bin/test-heatmap-analytics-core.js
# Opsional, hanya jika Python Playwright dan Chromium sudah tersedia:
python bin/test-heatmap-browser.py
```

Pada DB Neon branch disposable: set `TIXORA_ENV=testing APP_ENV=testing`, DB URL testing yang benar, lalu `TIXORA_OPTIMIZATION_TEST_CONFIRM=yes php bin/test-spatial-analytics-db.php --isolated`. Gunakan dataset uji nonaktif dengan acara gratis, berbayar, pending valid/expired, canceled, checked-in dan no-location. Untuk menguji EXPLAIN, jalankan query dari `SpatialAnalyticsHelper::query` dengan params bound dalam transaksi read-only di branch disposable; `EXPLAIN (ANALYZE, BUFFERS)` hanya untuk SELECT dan catat hasil nyata. Jangan menjalankan fixture mutatif pada DB demo aktif. 
6. Verifikasi runtime sesuai checklist H, buat PR dan merge ke branch deployment yang dipantau hosting hanya setelah berhasil. GitHub auto-deploy melakukan rebuild bila dikonfigurasi. Docker Compose: `docker compose build app` kemudian `docker compose up -d --force-recreate app`, tanpa menghapus volume. Periksa `php bin/health.php` dan `php bin/storage-audit.php`; scheduler P1/P2 tetap berjalan (tidak ada scheduler heatmap). Pastikan versi JS/CSS baru termuat via filemtime cache-busting; refresh browser.

**Apakah cukup commit/push/redeploy?** Dari sisi perubahan source, ya bila baseline v22 dan schema 022 sudah siap, environment, storage dan scheduler existing valid. Tetap lakukan backup dan runtime acceptance sebelum cutover; tidak diperlukan tindakan SQL/env khusus heatmap.

## H. Checklist acceptance dan regression (manual, belum diklaim lulus runtime)

- [ ] Login Admin, buka Sebaran Event dan peta dashboard. Default seluruh status non-soft-deleted; bandingkan total dengan SELECT events. Uji semua empat indikator, legenda, peringkat dan ringkasan, marker on/off, heatmap on/off, cluster dan popup.
- [ ] Filter tahun, tanggal (termasuk akhir hari), kategori, status multi termasuk semua off, organisasi, kota, pencarian, reset; pastikan marker, kota, statistik, rank dan no-location list mengikuti filter yang sama. >2.000 ditolak eksplisit; dataset kosong dan semua tanpa lokasi tidak menampilkan heat palsu.
- [ ] Pada fixture disposable, bandingkan peserta terkonfirmasi, pending valid vs expired, BATAL, paid/unpaid, used/check-in audit, kapasitas NULL/0/overflow, duplicate ticket protection. Bandingkan global vs viewport, exact-coordinate groups; jangan menganggap warna relatif sebagai nilai absolut.
- [ ] Pending proposal lokasi tidak muncul, approval memindahkan event resmi tanpa menggandakan jumlah; refresh/focus peta. Reject/withdraw dan audit tetap. Test pan/zoom, resize, popup tidak tertutup, mobile/keyboard, provider tile/CDN error, tidak ada marker duplikat.
- [ ] Buka peta User, hanya acara publik; heatmap density saja; marker dan cluster, radius GPS pilihan pengguna dan manual point, limit 400/100 jelas; uji drag keluar radius, stale requests, geocoding, detail/navigasi. Tidak ada data identitas peserta atau lokasi pribadi yang dipakai untuk heatmap.
- [ ] API anonymous 401 (router CLI sudah lulus), User dan Owner live session 403, Admin 200, metode salah 405, filter rusak/role spoof/array/SQL injection 422 atau literal bound, request berlebihan 429, no-store dan error generik. Uji revoked/suspended session, inspect Network JSON untuk data pribadi.
- [ ] Regression P1/P2: login/logout/reset/registrasi akun, pengajuan Owner, profil, create/submit/approve/publish/cancel/complete, edit lokasi, tiket gratis/berbayar sandbox, payment expiry, QR/digital ticket, check-in, kuota, peserta/panitia/rundown/RAB, dashboard, laporan/CSV, audit, upload persistent, maintenance, health/storage. Jalankan integration test existing pada disposable branch. Tidak mengubah rule bisnis atau konfigurasi scheduler.
- [ ] Benchmark data realistis dengan query time, payload, browser memory/render, repeated filtering dan pan/zoom; jangan mengklaim lebih cepat sebelum mengukur. Uji lint/CI dan rebuild target PHP 8.2.

SQL referensi baca-saja DBeaver untuk total default dan cakupan fisik (semua koordinat valid menurut schema geography point; helper tetap memvalidasi rentang):

```sql
SELECT COUNT(*) AS acara,
       COUNT(*) FILTER (WHERE location IS NOT NULL) AS bertitik,
       COUNT(*) FILTER (WHERE location IS NULL) AS tanpa_titik
FROM public.events
WHERE deleted_at IS NULL
  AND status_verifikasi IN ('DRAF','MENUNGGU_TINJAUAN','DISETUJUI','TERBIT','DITOLAK','SELESAI','BATAL');
```

## I. Panduan pengguna

Admin: login, pilih Analitik / Sebaran event (atau peta dashboard), centang Heatmap. Pilih mode di dropdown; ringkasan menyorot indikator aktif dan peringkat berubah. Centang Marker agar lokasi dan cluster dapat diklik. Jika ingin melihat warna tanpa marker, matikan Marker. Pilih tahun atau rentang tanggal mulai, kategori/kota nama tepat, organisasi kata kunci, klik Terapkan filter; status chips dan pencarian langsung memuat ulang. Reset filter mengembalikan periode/teks dan seluruh status (mode/layer dipertahankan). Ringkasan di atas peta mencakup semua event yang memenuhi filter termasuk tanpa koordinat; teks viewport hanya titik dalam batas peta. Warna relatif tiga hitungan bukan ukuran absolut; lihat angka tabel. Occupancy skala 0–100%, N/A tidak digambar, ring gelap anomali. Peringkat koordinat bukan peringkat identitas gedung. Kehadiran terverifikasi tidak sama dengan total peserta. Daftar pengajuan tanpa koordinat tetap dapat dibuka melalui tautan tinjauan.

User: buka halaman Peta Acara, centang Heatmap kepadatan acara, aktif/nonaktif marker, pilih radius dan cari sekitar atau pilih titik. Hanya event publik dan bobot jumlah event. Legend relatif terhadap hasil viewport/radius yang dimuat, tidak berarti jumlah peserta; hasil radius maksimal 100, viewport 400. Event Owner: tidak ada dashboard analitik geografis baru; tetap gunakan fitur lokasi/edit acara dan analitik acara milik sendiri existing, tidak memiliki akses API Admin.

## J. Temuan audit tambahan v22 dan keputusan scope

Baseline v22 sudah memiliki komponen P1/P2, tetapi bukan salinan persis patch sebelumnya. Temuan sebelumnya dipertahankan sebagai pekerjaan terpisah: workflow `.github/workflows/tixora-verification.yml` tidak tersedia; `assets/uploads/.htaccess` berbeda dari hasil P2; `docs/environment.md` kembali bertajuk P1; `api/config/qr_secret.key` masih ada di arsip; migration historis `001_database.sql` mendefinisikan `committees.email` sementara jalur existing memakai `surel`. **Tidak mengubah file-file tersebut** karena tidak dibutuhkan integrasi heatmap dan user meminta scope sempit/migration historis tidak diubah. Secret tidak dibundel/dibaca nilainya; lakukan review paparan dan rotasi terencana terpisah, reissue QR jika key berubah, hapus file lokal/tracked sesuai prosedur P1. Restore keamanan upload/CI/dokumentasi dari sumber P2 yang tepercaya dan audit schema committees instalasi baru secara terpisah. Tidak mengklaim menutup temuan di luar scope. Perubahan docs hanya API dan GIS plus laporan/manifest. No runtime env atau migration baru.

## K. Rollback

Jika gagal: hentikan sementara penulisan bila perlu, backup media/DB keadaan terkini, revert commit heatmap dan redeploy v22; pertahankan P1/P2, ledger 001–022, data committed, media persisten, scheduler, QR secret yang aman. Tidak perlu reverse migration/SQL. Jangan menghapus volume, reset database, mengembalikan status transaksi, atau rotasi QR sebagai bagian rollback heatmap. Browser reload agar aset lama termuat. Jika ingin menghapus kode preliminary yang tidak pernah menjadi baseline, jangan gunakan ZIP preliminary lagi; final sudah mencakup code yang digunakan.

## L. Dokumentasi Git dan GitHub

Branch `feat/geospatial-analytics-heatmap`

Commit title: `feat(gis): tambahkan analitik geografis dan heatmap multiindikator`

Commit description:
- Tambahkan endpoint analitik read-only khusus Admin dengan filter, batas hasil, validasi sesi dan rate limit.
- Integrasikan empat indikator, pembobotan keterisian berdasarkan kapasitas, verifikasi audit check-in dan statistik global/viewport.
- Tambahkan legenda dinamis, pengaturan layer, filter periode/organisasi/kategori/kota/status dan peringkat lokasi.
- Tingkatkan renderer Canvas Leaflet, pertahankan marker clustering dan pencarian radius publik.
- Tambahkan pengujian PHP/JS, router, Canvas, UI mock dan integrasi read-only disposable.
- Pertahankan migration 001–022, aturan bisnis dan perbaikan P1/P2 yang tersedia pada v22; tanpa env baru.
- 216 unit test, 2 router CLI, 6 Canvas dan 6 UI mock lulus; database/Leaflet nyata/Docker belum diuji.

PR title: `feat(gis): Geospatial Analytics & Heatmap Enhancement TIXORA`

PR description siap salin:

**Overview / Background:** memperjelas heatmap v22 yang samar dan menyelaraskan analitik geografis berdasarkan event resmi dan aturan kuota existing.

**Changes Implemented:** endpoint Admin read-only, empat mode, weighted occupancy, audit-verified attendance, legend, layer, server-side filters, summary, peringkat koordinat/kota; renderer bersama publik tanpa statistik internal. No migration/env runtime baru.

**Security & Data Integrity:** live Admin session, RBAC, prepared statements, no-store, batas 2.000, rate limit per sesi, timeout, tidak mengirim identitas peserta atau memutasi data bisnis. Existing location approval, PaymentHelper, QR, scheduler dipertahankan.

**Testing:** 122 PHP lint, 14 JS syntax, shell lint, 216 unit tests, 2 router CLI, 6 Canvas dan 6 mock UI checks lulus; DB, HTTP live session, Leaflet nyata, Docker dan concurrency belum diuji. 

**Deployment:** backup DB/media, patch v22, verifikasi 022, uji disposable, commit/push dan redeploy setelah acceptance. No migration/env baru, storage/scheduler existing dipertahankan. 

**Rollback / Known Limitations:** revert commit dan redeploy v22, preserve schema/data/media; batas 2.000 event, grouping koordinat eksak, histori menggunakan lokasi resmi terakhir, relative colors, legacy attendance tanpa audit dipisah. Temuan v22 di luar scope belum diperbaiki. 

## M. Manifest perubahan dan staging eksplisit

ZIP berisi **23 file: 12 baru dan 11 dimodifikasi; 0 penghapusan**. Semua path relatif root v22.

| Path | Status | Tujuan |
|---|---|---|
| `api/controllers/SpatialController.php` | Diubah | API Admin, session/role, validation/rate limit |
| `api/helpers/HeatmapAnalyticsCore.php` | Baru | Inti perhitungan preliminary dengan validasi tanggal diperkuat |
| `api/helpers/SpatialAnalyticsHelper.php` | Baru | Read-only SQL, filter, agregasi dan batas hasil |
| `api/index.php` | Diubah | Routing GET Admin analytics |
| `assets/heatmap-analytics-core.js` | Baru | Renderer Canvas/pane, normalisasi dan pembobotan |
| `assets/spatial-admin.js` | Diubah | Integrasi data API, controls, layer, filter, statistik, rank |
| `assets/spatial-maps.css` | Diubah | Style kontrol/legenda/ringkasan scoped |
| `assets/spatial-maps.js` | Diubah | Renderer publik, marker toggle, viewport/radius state |
| `bin/test-heatmap-analytics-core.js` | Baru | Unit raster/pane JS |
| `bin/test-heatmap-analytics-core.php` | Baru | Unit PHP core |
| `bin/test-heatmap-browser.py` | Baru | Harness offline Chromium Canvas dan mock UI |
| `bin/test-heatmap-canvas.html` | Baru | Fixture pixel Canvas browser |
| `bin/test-spatial-analytics-db.php` | Baru | Guarded integration read-only snapshot disposable |
| `bin/test-spatial-analytics-route.php` | Baru | CLI route 401/405 no DB |
| `bin/test-spatial-analytics.php` | Baru | PHP SQL/filter/summary tests |
| `docs/SPATIAL_FEATURES.md` | Diubah | Sinkronisasi dokumentasi GIS |
| `docs/api.md` | Diubah | Dokumentasi kontrak endpoint |
| `docs/heatmap-enhancement-manifest.json` | Baru | Manifest diff dan SHA-256 |
| `docs/heatmap-enhancement.md` | Baru | Laporan lengkap |
| `pages/_spatial-assets.php` | Diubah | Muat renderer bersama sebelum map scripts |
| `pages/admin/_peta-admin.php` | Diubah | Markup analitik bersama Admin |
| `pages/admin/sebaran-spasial.php` | Diubah | Hilangkan statistik terpisah; gunakan data satu sumber |
| `pages/user/_peta-acara.php` | Diubah | Kontrol layer dan legenda publik |

```bash
git switch -c feat/geospatial-analytics-heatmap # sebelum ekstraksi
git status --short
git diff --stat
git diff --check
git add -- \
  api/controllers/SpatialController.php \
  api/helpers/HeatmapAnalyticsCore.php \
  api/helpers/SpatialAnalyticsHelper.php \
  api/index.php \
  assets/heatmap-analytics-core.js \
  assets/spatial-admin.js \
  assets/spatial-maps.css \
  assets/spatial-maps.js \
  bin/test-heatmap-analytics-core.js \
  bin/test-heatmap-analytics-core.php \
  bin/test-heatmap-browser.py \
  bin/test-heatmap-canvas.html \
  bin/test-spatial-analytics-db.php \
  bin/test-spatial-analytics-route.php \
  bin/test-spatial-analytics.php \
  docs/SPATIAL_FEATURES.md \
  docs/api.md \
  docs/heatmap-enhancement-manifest.json \
  docs/heatmap-enhancement.md \
  pages/_spatial-assets.php \
  pages/admin/_peta-admin.php \
  pages/admin/sebaran-spasial.php \
  pages/user/_peta-acara.php
git diff --cached --stat
git diff --cached --check
git commit -m "feat(gis): tambahkan analitik geografis dan heatmap multiindikator"
git push -u origin feat/geospatial-analytics-heatmap
```

Jangan git add . untuk menghindari ikut commit media/kredensial/QR secret. Manifest sendiri tidak menghitung hash dirinya.
