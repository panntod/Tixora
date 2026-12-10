# TIXORA — Edit Lokasi Acara (Event Location Editing)

## A. Executive Summary

Baseline implementasi: `Tixora-main (20).zip`. Fitur mengembangkan halaman Edit Informasi Acara yang sudah ada, bukan mengganti arsitektur atau membangun halaman Owner baru. DRAF dan DITOLAK dapat disunting langsung, DISETUJUI dan TERBIT menggunakan pengajuan lokasi terpisah dengan keputusan Admin. Lokasi resmi tidak berubah sebelum persetujuan. Penyimpanan, status pengajuan dan audit dilakukan dalam transaksi, tanpa mengubah status lifecycle, ID acara, peserta, kategori, kuota, pembayaran, tiket, check-in, panitia, rundown atau RAB. Migration 022 bersifat aditif. Tidak ada data Polinema yang dihapus atau seed ulang. Patch dibuat dan diuji secara statis/unit; eksekusi PostgreSQL/PostGIS dan browser belum dapat dilakukan di lingkungan pembuat.

## B. Analisis implementasi existing

- Repository v20 memiliki migration 001–021 dan `bin/migrate.php` dengan ledger `schema_migrations`, advisory lock 727274 serta transaksi per migration. Migration 020 menyediakan `events.location GEOGRAPHY(POINT,4326)`, index GiST dan cache forward geocode. Migration 021 menyediakan hardening tiket, pembayaran, check-in, dan foto profil.
- `events` mempunyai `nama_tempat VARCHAR(255)` dan `kota VARCHAR(100)`, **tidak memiliki kolom alamat terpisah**. Tidak ditambahkan alamat baru. Nama venue bisa memuat informasi alamat yang relevan; query pencarian Nominatim tidak disimpan sebagai alamat resmi.
- `pages/event-owner/edit-informasi.php` sebelumnya dapat menyunting informasi (termasuk lokasi) hanya pada DRAF/DITOLAK, dengan SQL UPDATE tanpa penguncian status saat menulis; wizard `buat-acara/index.php` dan API `OwnerController::updateOwnerEvent` merupakan dua jalur lain. Tidak ada pengajuan perubahan lokasi terpisah untuk DISETUJUI/TERBIT.
- Leaflet/OSM sudah terintegrasi via `pages/_spatial-assets.php`, `assets/spatial-maps.js`, `SpatialHelper::parseCoordinates/pointSql/toFeatureCollection`, endpoint geocode Nominatim dengan CSRF, pembatasan request dan cache. Komponen ini digunakan ulang. `SpatialController` GeoJSON/radius, peta Admin dan analitik membaca `events.location` langsung. Cache geocoding menyimpan hasil pencarian alamat, bukan lokasi acara; tidak perlu dihapus.
- Workflow `EventWorkflowHelper` mengunci baris acara, juga dipakai untuk pembatalan/publikasi. Scanner dalam v20 sudah mengambil lock acara sebelum `markAsPresent` dan audit check-in. Fitur baru memakai lock yang sama; tidak mengubah workflow atau scanner. Role UUID, session, prepared statements dan CSRF dipertahankan. Pemeriksaan khusus fitur menegaskan owner aktif, disetujui dan tidak soft-deleted.
- Audit operasional `EventAuditHelper` menyimpan JSON ke `event_owner_action_logs`; tidak perlu tabel audit kedua. Moderation log lifecycle existing tidak diisi dengan status pengajuan lokasi karena kedua jenis keputusan berbeda. Riwayat lokasi dipisahkan melalui tabel pengajuan dan audit yang sudah tersedia.

## C. Detail implementasi

| Masalah | Solusi yang diimplementasikan | Dampak/kompatibilitas |
|---|---|---|
| Edit lokasi menyatu dengan edit umum | Form Edit lokasi terpisah pada route Owner existing; tombol dari Ringkasan, anchor `#lokasi` | Edit umum DRAF/DITOLAK tetap tersedia; simpan umum dan lokasi dilakukan terpisah. Tidak ada route Owner baru |
| Acara disetujui/terbit belum bisa dipindahkan | Pengajuan lokasi, Admin review old/new, approve/reject, withdraw oleh Owner | Status event tetap; proposal bukan lokasi resmi |
| Validasi berbeda di tiga jalur update | `EventLocationHelper` sebagai sumber logika bersama untuk form baru, form umum legacy, wizard dan API update draf | Jalur lama tidak dapat mengubah lokasi acara yang tidak layak atau menghapus titik lama |
| Risiko request lama, dua tab dan keputusan ganda | `location_revision` otomatis, lock acara → pengguna terkait → pengajuan; partial unique index satu pending; guarded status; snapshot immutable | Konflik meminta muat ulang. Perubahan jadwal/status membatalkan kelayakan proposal lama; transisi DISETUJUI→TERBIT tetap kompatibel jika tidak ada perubahan lain |
| Venue dan koordinat tidak konsisten | Validasi teks, pasangan lat/lng berhingga WGS84; perubahan teks dengan titik sama memerlukan konfirmasi koreksi venue yang sama; tidak boleh hapus koordinat lama | Acara legacy NULL dapat menerima titik baru; perubahan lokasi baru memerlukan titik; wizard simpan draf belum lengkap tetap boleh tanpa titik jika sebelumnya NULL |
| Check-in/awal acara dapat terjadi ketika Admin meninjau | Validasi ulang setelah row lock, `clock_timestamp()` (bukan waktu awal transaksi), log check-in dan status kehadiran/tiket terpakai; guard DB untuk proposal dan persetujuan | Acara sudah mulai, memiliki check-in, selesai, batal, soft-deleted tidak dapat dipindah. DRAF dengan tanggal mulai=selesai adalah placeholder dari wizard (bukan jadwal riil), satu pengecualian yang dipertahankan |
| Audit perubahan belum lengkap | `location.requested`, `location.approved`, `location.rejected`, `location.withdrawn`, `location.applied`; actor_role, snapshot lama/baru, alasan, referensi dan keputusan JSON | Audit terjadi dalam transaksi; owner melihat 30 pengajuan dan 30 edit langsung terbaru; Admin dapat memfilter semua riwayat pengajuan dengan pagination |
| Peserta perlu mengetahui lokasi terbaru | Indikator persetujuan di detail acara, tiket digital dan e-ticket bertanda tangan; venue/kota terkini; pembacaan waktu approval dan data resmi dalam SELECT yang sama | Tidak mengirim email massal, tidak ada push notification; tiket yang diunduh sebelumnya/PDF/PNG tidak berubah otomatis. Peserta harus membuka ulang tiket atau halaman online |
| Marker/cache bisa memakai data lama | Header no-store GeoJSON/radius, signature marker memuat koordinat dan properties, request viewport berurutan, refresh saat fokus kembali/geser peta, heatmap diperbarui, marker lama dibersihkan jika fetch gagal | Geocode cache dan index GiST tetap; peta Admin/analitik membaca ulang saat halaman dimuat ulang; tidak ada realtime push ke tab yang terus terbuka |
| Antrean Admin belum mencakup perubahan lokasi | Link sidebar + antrean acara, halaman `/admin/pengajuan-lokasi`, pinned notification `PERLU_TINDAKAN` | Antrean lifecycle tetap terpisah; riwayat keputusan tersedia melalui filter, bukan perubahan pada riwayat lifecycle |

### Akses dan kontrak

Form baru memakai POST ke `/event-owner/edit-informasi?id=<uuid>` dengan `action=save_location`, `location_revision`, `nama_tempat`, `kota`, `latitude`, `longitude`, `reason`, `confirm_same_point` (opsional), `csrf_token`. Hanya atribut tersebut diizinkan. Penarikan `action=withdraw_location`, `request_id`, CSRF. Keputusan Admin POST ke `/admin/pengajuan-lokasi` berisi `decision=DISETUJUI|DITOLAK`, `request_id`, `decision_note` (wajib penolakan), CSRF. Tidak ada endpoint REST baru; route dan metode API lama tidak berubah. API `PUT/PATCH /api/owner/update-event/{id}` tetap untuk draf, field lama (`namaTempat` alias tetap) dipertahankan; **perubahan lokasi yang benar-benar berbeda kini memerlukan `location_revision`** dari `GET /api/owner/event-detail/{id}` pada `data.event.location_revision` (kolom baru ikut SELECT *). Klien lama tanpa revisi masih dapat mengirim perubahan nonlokasi atau nilai lokasi yang identik; input aktual berbeda tanpa revisi ditolak demi mencegah lost update. Perubahan teks pada titik yang sama memerlukan `confirm_same_point` bernilai string `"1"` atau boolean `true`. Format respons sukses existing dipertahankan, invalid coordinates tetap menggunakan `INVALID_COORDINATES`, validasi tambahan dapat mengembalikan 422. Form lama yang telah terbuka sebelum deployment perlu dimuat ulang. Route GET Admin/Owner melakukan autentikasi, tidak menulis data; POST CSRF dan RBAC server-side.

## D. Alur proses bisnis

```mermaid
flowchart TD
  A[Owner membuka Ringkasan dan Edit lokasi] --> B[Lokasi resmi, revisi, status dan cek hak akses]
  B --> C[Isi venue, kota, titik, alasan]
  C --> D[POST dan CSRF, lock event, cek akun, status, waktu, check-in, revisi]
  D --> E{Layak dan berubah?}
  E -->|Tidak| F[Tolak atau no-op; tidak ada perubahan resmi]
  E -->|DRAF / DITOLAK| G[UPDATE tiga atribut lokasi dan audit applied]
  E -->|DISETUJUI / TERBIT| H[INSERT pengajuan MENUNGGU dan audit requested]
  H --> I[Lokasi resmi tetap; Admin meninjau]
  I -->|Owner menarik| J[DITARIK dan audit]
  I -->|Admin menolak| K[DITOLAK dan alasan serta audit]
  I -->|Admin menyetujui| L[Lock event lalu pengajuan, cek ulang revisi, waktu, check-in dan owner]
  L -->|Tidak layak| F
  L -->|Layak| M[UPDATE lokasi resmi, keputusan dan audit dalam transaksi]
  G --> N[COMMIT: PostGIS, GeoJSON, radius dan halaman membaca lokasi resmi]
  M --> N
  J --> O[COMMIT tanpa perubahan lokasi]
  K --> O
```

Setiap exception sebelum commit menyebabkan rollback. Admin dapat menolak pengajuan yang tidak lagi layak; Owner dapat menarik pending bila aksesnya masih valid. Proposal stale tidak otomatis dianggap ditolak: status tetap MENUNGGU sehingga riwayat dan keputusan eksplisit terjaga. Jika acara soft-deleted, Admin masih dapat menolak; approval dilarang. Transisi DISETUJUI→TERBIT saat pending tetap mengikuti workflow existing. Tidak ada pemblokiran publikasi, pendaftaran, pembayaran atau pembatalan hanya karena pending. Hard delete draf yang memiliki pengajuan lokasi historis ditolak oleh FK RESTRICT agar riwayat tidak hilang; draf tanpa riwayat tetap mengikuti kebijakan existing. Keputusan ini merupakan tradeoff perlindungan histori.

## E. Daftar file patch

### File baru (11)

| Path file | Status | Perubahan | Tujuan |
|---|---|---|---|
| `api/helpers/EventLocationHelper.php` | Baru | Validasi, lock, pengajuan, keputusan, audit dan SQL indikator bersama | Fitur edit lokasi dan integrasi terkait |
| `api/migrations/022_event_location_editing.sql` | Baru | Kolom revisi, tabel pengajuan, constraint/index/trigger | Fitur edit lokasi dan integrasi terkait |
| `assets/location-forms.js` | Baru | Mencegah double submit di form baru | Fitur edit lokasi dan integrasi terkait |
| `bin/sql/apply_022_dbeaver.sql` | Baru | Wrapper transaksi dan ledger migration | Fitur edit lokasi dan integrasi terkait |
| `bin/sql/check_location_integrity.sql` | Baru | Validasi read-only pasca-migration | Fitur edit lokasi dan integrasi terkait |
| `bin/sql/rollback_022_empty_only.sql` | Baru | Rollback skema hanya tanpa histori lokasi | Fitur edit lokasi dan integrasi terkait |
| `bin/sql/test_022_isolated.sql` | Baru | Fixture SQL rollback terisolasi | Fitur edit lokasi dan integrasi terkait |
| `bin/test-event-location-db.php` | Baru | Integrasi helper pada database disposable | Fitur edit lokasi dan integrasi terkait |
| `bin/test-event-location.php` | Baru | Pengujian aturan murni PHP | Fitur edit lokasi dan integrasi terkait |
| `docs/event-location-editing.md` | Baru | Laporan, deployment, rollback, regression, Git | Fitur edit lokasi dan integrasi terkait |
| `pages/admin/pengajuan-lokasi.php` | Baru | Daftar/filter/review/decision Admin | Fitur edit lokasi dan integrasi terkait |

### File dimodifikasi (13)

| Path file | Status | Perubahan | Tujuan |
|---|---|---|---|
| `api/controllers/OwnerController.php` | Modifikasi | Jalur edit draf menggunakan helper lokasi dan revision token | Fitur edit lokasi dan integrasi terkait |
| `api/controllers/SpatialController.php` | Modifikasi | No-store respons GeoJSON dan radius | Fitur edit lokasi dan integrasi terkait |
| `api/helpers/AdminNotificationHelper.php` | Modifikasi | Ringkasan pending lokasi di feed Admin | Fitur edit lokasi dan integrasi terkait |
| `assets/spatial-maps.js` | Modifikasi | Reuse picker, status gagal peta, refresh marker dan heatmap | Fitur edit lokasi dan integrasi terkait |
| `index.php` | Modifikasi | Route Admin tambahan | Fitur edit lokasi dan integrasi terkait |
| `pages/admin/_sidebar.php` | Modifikasi | Link Pengajuan lokasi | Fitur edit lokasi dan integrasi terkait |
| `pages/admin/antrean-acara.php` | Modifikasi | Aksi ke antrean lokasi | Fitur edit lokasi dan integrasi terkait |
| `pages/event-owner/buat-acara/index.php` | Modifikasi | Selaraskan jalur wizard existing | Fitur edit lokasi dan integrasi terkait |
| `pages/event-owner/edit-informasi.php` | Modifikasi | Form lokasi, request, withdraw dan riwayat | Fitur edit lokasi dan integrasi terkait |
| `pages/event-owner/ringkasan.php` | Modifikasi | Tombol Edit lokasi | Fitur edit lokasi dan integrasi terkait |
| `pages/user/detail-acara.php` | Modifikasi | Indikator lokasi resmi terbaru, no-store | Fitur edit lokasi dan integrasi terkait |
| `pages/user/e-ticket.php` | Modifikasi | Lokasi venue/kota dan indikator approval pada tiket QR | Fitur edit lokasi dan integrasi terkait |
| `pages/user/tiket-digital.php` | Modifikasi | Lokasi venue/kota dan indikator approval pada tiket login | Fitur edit lokasi dan integrasi terkait |

Total 24 file (11 baru, 13 dimodifikasi). File dihapus: tidak ada.

## F. Perubahan database

Migration `022_event_location_editing.sql`: tidak mengubah migration 001–021, tidak reset, tidak melakukan DML perubahan nilai bisnis existing. `events.location_revision BIGINT NOT NULL DEFAULT 0 CHECK >=0` untuk optimistic concurrency. Kolom lokasi existing tetap GEOGRAPHY(POINT,4326) dan index GiST tetap digunakan. Trigger `trg_event_location_revision` menambah revisi jika nama tempat, kota, titik, jadwal, owner, deleted_at atau lifecycle berubah, kecuali DISETUJUI→TERBIT tanpa perubahan lain. Trigger tidak menambah revisi pada update unrelated. Nilai lama lokasi tetap utuh.

Tabel `event_location_requests`:
- PK UUID `id`; FK `event_id → events.id`, `owner_id → users.id`, `resolved_by → users.id` dengan RESTRICT. Tidak mengubah UUID existing.
- Snapshot old_venue, old_city, old_lat, old_lng; new_venue, new_city, new_lat, new_lng; `base_revision`, `reason`, `status`, `requested_at`, `resolved_by`, `resolved_at`, `decision_note`. Koordinat lama nullable berpasangan; koordinat baru wajib dan rentang terbatas. Titik resmi dibangun `ST_SetSRID(ST_MakePoint(longitude,latitude),4326)::geography` lewat `SpatialHelper::pointSql()`.
- Status pengajuan terpisah: MENUNGGU, DISETUJUI, DITOLAK, DITARIK. Constraint menjaga old coords, perubahan nonredundan, resolution fields dan alasan penolakan. Trigger `trg_location_request_history` menjaga snapshot/terminal status, memeriksa insert terhadap owner/versi/snapshot resmi dan syarat acara; persetujuan hanya sah setelah lokasi resmi sesuai proposal dan revisi meningkat tepat satu. DELETE riwayat ditolak pada DML biasa. Role dan CSRF dipastikan oleh helper aplikasi; akun DB owner yang memiliki DDL/akses langsung tetap harus dibatasi.
- 5 index eksplisit: `uq_location_request_pending` (unique parsial event_id saat MENUNGGU), `idx_location_request_event_time` (histori per event), `idx_location_request_status_time` (antrean/filter), `idx_location_request_owner`, `idx_location_request_resolved_by` (FK dan histori). PK otomatis berindeks. Tidak menghapus index lama.
- Audit existing `event_owner_action_logs` berisi before/after, reason, request_id, role, event status dan note. Tidak mengubah `moderation_logs`/event status logs. Tidak menyalin peserta atau tiket. Perubahan lokasi berlaku pada semua peserta yang membaca acara yang sama.

## G. Perbandingan sebelum dan sesudah

| Kemampuan | Sebelum | Sesudah patch |
|---|---|---|
| Edit lokasi draf/ditolak | Ada bersama edit umum | Form khusus, validasi dan audit, transaksi dan revision |
| Edit lokasi disetujui/terbit | Tidak tersedia | Pengajuan Admin, lokasi lama berlaku sementara |
| Peninjauan lokasi | Tidak ada | Old/new, koordinat, alasan, approve/reject |
| Pengajuan aktif ganda | Tidak relevan | Unique parsial dan lock |
| Cek mulai/check-in saat mutasi | Belum khusus edit lokasi | Cek backend + trigger request, cek ulang saat apply |
| Audit lokasi | Audit umum pada sebagian jalur | Snapshot before/after dan keputusan atomik |
| Peserta | Membaca lokasi existing | Membaca lokasi resmi terbaru dan indikator persetujuan |
| GIS | Existing | Picker existing, data resmi terkini, refresh dan cache-control |
| Data transaksi/operasional | Existing | Tidak dimutasi oleh lokasi |

## H. Dampak frontend dan API

Tampilan baru terbatas pada bagian lokasi di halaman existing, tombol Ringkasan, link Admin dan halaman peninjauan terpisah, serta indikator pada detail/tiket. CSS tidak diubah; gunakan class `.card`, `.input`, `.button`, `.alert`, `.two-fields`, `.stack` existing dan asset responsive existing. JS baru hanya pencegahan double submit; perubahan `spatial-maps.js` menjaga koordinat valid, status peta gagal, refresh data/marker dan signature yang juga memperhitungkan nama venue/kota. Peta tetap menggunakan Leaflet/OSM/Nominatim existing tanpa dependency baru. Pencarian lokasi memberi titik; Owner tetap memastikan teks venue/kota sesuai. Layout responsif diupayakan dengan width 100%, max-width dan wrap; belum diuji browser desktop/mobile. Route Owner existing dan REST existing dipertahankan; Admin memiliki route tambahan. Tidak mengubah QR signature, pembayaran, ticket registration, lifecycle atau kuota. Indikator persetujuan tidak mengubah tiket historis yang telah dicetak; peserta membuka kembali aplikasi untuk informasi terkini.

## I. Pengujian, acceptance criteria dan keterbatasan

### Aktual

- `php bin/test-event-location.php`: **53 PASS**. Skenario no-op, input malformed, NaN, Infinity, range, pasangan koordinat, penolakan penghapusan titik, venue correction confirmation, legacy NULL, status, waktu, check-in, soft delete, revision dan owner conflict, approval berulang, UUID, urutan GeoJSON. Ini test aturan murni, bukan query DB.
- PHP lint, Node `--check`, pemeriksaan SQL leksikal, perbandingan file dengan v20, verifikasi ledger wrapper dan ZIP dilakukan pada akhir packaging; lihat `Hasil verifikasi akhir` di bawah.
- Script integrasi `bin/test-event-location-db.php` tanpa konfirmasi ditolak (exit code 1). Guard teruji; jalur koneksi DB belum diuji.

### Belum dapat dijalankan

Lingkungan CLI PHP 8.4 tidak memiliki `pdo_pgsql`, PostgreSQL server, PostGIS atau browser aplikasi; tidak menggunakan database Neon aktif. SQL/PLpgSQL tidak dijalankan oleh server dan pemeriksaan leksikal bukan validasi grammar. Belum ada bukti runtime migration, rollback, HTTP/CSRF, transaksi aktual, GIS provider/CDN, concurrency nyata, tampilan mobile atau regresi keseluruhan. Tidak mengklaim kelulusan untuk bagian tersebut. Test integrasi yang disediakan juga perlu dijalankan dan bila ada masalah ditindaklanjuti sebelum penerapan aktif.

### Test yang harus dilakukan pada branch disposable

1. Jalankan migration 022, lalu `bin/sql/test_022_isolated.sql` di DBeaver setelah ubah `tixora.location_test_confirmed` dari `no` ke `yes` dan memastikan target terisolasi. Fixture SQL dibatalkan ROLLBACK. Menguji satu pending, immutable snapshot, approval tanpa perubahan resmi, SRID/urutan/`ST_DWithin`, revision, publish kompatibel, terminal decision, perlindungan delete. Jika error, ROLLBACK.
2. Jalankan test helper PHP pada branch **disposable yang boleh dibuang** (fixture memang di-COMMIT karena helper mengelola transaksi; tidak bisa dihapus melalui DML biasa karena proteksi histori). Jangan jalankan pada demo aktif:

```bash
php bin/test-event-location.php
# pastikan DATABASE_URL mengarah ke branch disposable dengan migration 021 dan 022
TIXORA_LOCATION_TEST_CONFIRM=yes php bin/test-event-location-db.php --isolated
```

3. Uji browser dan API dengan akun demo HMTI/WRI, Admin, User: gunakan jadwal di masa depan (tanggal dummy mungkin sudah lewat). Uji dua browser tab dan dua Admin; operasi bersamaan dengan cancel/scan; hasil salah satu transaksi harus ditolak atau diproses berurutan tanpa status ganda. Uji kegagalan audit (di branch disposable, simulasi kegagalan insert audit dengan role/fixture terkontrol) dan pastikan tidak ada perubahan resmi sebagian.

| Skenario manual | Hasil yang harus diperoleh (belum diuji runtime) |
|---|---|
| DRAF/DITOLAK, pilih lokasi baru | Lokasi langsung berubah; audit tercatat; status dan data lain sama |
| Legacy NULL, isi koordinat; batal edit | Titik baru valid; batal tidak menyimpan apa pun |
| Data sama | Tidak menambah pengajuan/audit applied |
| MENUNGGU_TINJAUAN | Edit ditolak; tarik pengajuan acara menggunakan mekanisme existing |
| DISETUJUI dan TERBIT | Pengajuan pending; lokasi resmi/tiket/peta masih lama |
| Admin approve/reject | Approve update 3 atribut resmi + keputusan/audit; reject tetap lama dengan alasan |
| Owner withdraw | Status DITARIK; bisa ajukan lagi bila layak |
| SELESAI/BATAL, mulai, check-in, soft delete | Tidak bisa update/approve; pending stale dapat ditolak |
| User/guest, owner berbeda, suspend, role/pengajuan invalid | Ditolak server-side; tidak hanya UI |
| CSRF invalid, lat/lng salah, null, mass assignment | Ditolak; tidak ada mutasi |
| Double submit, dua Admin, stale tab, jadwal berubah | Satu pending/keputusan, konflik revisi terdeteksi |
| GeoJSON/radius/marker, koreksi teks titik sama | Sebelum approve tetap lama, sesudah reload/refresh lokasi baru; lat/lon tepat |
| Peta/geocoder gagal | Koordinat manual tersedia, informasi official tidak berubah sebelum save valid |
| Ticketing/payment/check-in | ID, status, nominal, peserta dan QR existing tetap; indikator muncul setelah approval |
| Audit gagal/konflik | Rollback utuh |

Checklist regression: login/logout semua role; pengajuan dan moderasi akun; pembuatan acara dari wizard dan edit draf umum; submission, moderation, publish, cancel; pendaftaran gratis/berbayar sandbox, kuota dan satu tiket per akun, QR/check-in; peserta, panitia, rundown, RAB, dashboard/analitik, audit, notifikasi Admin, katalog/peta/radius/heatmap, profil. Bandingkan jumlah serta nilai data bisnis sebelum/sesudah lokasi pada branch dan pastikan perubahan hanya kolom lokasi/revisi/updated_at, request dan audit yang terkait. Check-in sesudah approval berfungsi dengan lokasi baru; check-in sebelum approval membuat approval ditolak.

## J. Panduan penerapan dan rollback

1. **Backup dan uji terisolasi.** Buat branch Neon dari database demo. Jangan mengosongkan database. Simpan backup schema+data melalui DBeaver native backup atau `pg_dump --format=custom --no-owner --no-acl --file=tixora_before_022.dump "$DATABASE_URL_DIRECT"`. Verifikasi `pg_restore --list tixora_before_022.dump` dan lakukan restore test pada target terpisah. Jangan commit dump/kredensial.
2. Buat branch Git dari versi 20: `git switch -c feat/event-location-editing`. Ekstrak ZIP ke root repository yang berisi `api/`, `pages/`, `assets/`, `bin/`. Izinkan penggantian file yang tercantum; tidak perlu menghapus apa pun.
3. Sebelum migration, hentikan writer di target cutover, catat jumlah data dan cek ledger di DBeaver:

```sql
SELECT filename,applied_at FROM public.schema_migrations ORDER BY filename;
SELECT count(*) FROM events;
SELECT count(*) FROM tickets;
SELECT count(*) FROM payments;
SELECT extname,extversion FROM pg_extension WHERE extname='postgis';
```

Harus ada tepat migration 001–021 untuk jalur DBeaver 022. Jika 021 belum diterapkan, gunakan prosedur migration 021 yang benar (periksa integritas terlebih dahulu). Jangan menandai ledger secara manual tanpa verifikasi. Jika 022 sudah tercatat, tidak perlu rerun.

4. Jalankan **salah satu** metode migration, sebelum mengaktifkan kode baru:
   - DBeaver (direct endpoint Neon, stop-on-error, tidak commit per statement): buka `bin/sql/apply_022_dbeaver.sql`, execute SQL script (`Alt+X` umumnya), bukan hanya satu statement. Wrapper mengecek 21 filename, advisory xact lock yang sama dengan runner, migration dan INSERT ledger dalam satu transaksi. Jangan menjalankan 022 mentah terpisah. Jika gagal, `ROLLBACK;` dan periksa SQLSTATE.
   - CLI: gunakan `DATABASE_URL` direct Neon (bukan -pooler), role migrator, PHP dengan pdo_pgsql. `php bin/migrate.php`. Runner existing akan menjalankan 022 dan mencatatnya secara atomik. Jika telah menjalankan wrapper, runner akan skip 022. Tidak perlu menjalankan dua metode.
5. Jika sebelumnya sudah menerapkan role app terbatas, berikan akses **opsional** hanya untuk tabel baru melalui migrator setelah verifikasi role benar. Jangan berikan hak DROP/ALTER/DELETE atau membership owner:

```sql
GRANT SELECT, INSERT ON public.event_location_requests TO tixora_app;
GRANT UPDATE (status,resolved_by,resolved_at,decision_note)
ON public.event_location_requests TO tixora_app;
```

Hak akses existing `events`, `users`, `schema_migrations`, `event_owner_action_logs` dan PostGIS tetap diperlukan. Tidak perlu environment variable baru. Jika app role tidak dipisah, tidak perlu GRANT. Uji privilege pada branch; jangan mencabut akses lama sebelum lulus. `AUTO_MIGRATE=false` bila migration dilakukan manual dan runtime memakai role app terbatas.

6. Verifikasi DBeaver: jalankan `bin/sql/check_location_integrity.sql` (read-only) dan cek `schema_migrations` memuat 022, `events.location_revision` tersedia, tabel request awal kosong, tidak ada pending ganda, SRID invalid atau audit request hilang. Query pending memberi `perlu_review` untuk pengajuan stale (bukan bukti migration gagal). Jumlah data bisnis dibandingkan dengan sebelum cutover, bukan jumlah dummy asumsi. Lakukan SQL dan PHP test pada branch isolated.
7. Deploy kode setelah migration sukses; uji langkah K, regression, dan data/privilege. Setelah lulus, ulangi backup/preflight/migration/verifikasi pada database demo aktif lalu aktifkan kode. Jangan memasukkan secret, file dump, atau dummy data ke commit.

### Rollback

- Jika migration gagal sebelum COMMIT: `ROLLBACK;`; perbaiki penyebab. Ledger 022 tidak boleh tercatat jika transaksi gagal.
- Jika sudah commit tetapi fitur bermasalah: utamakan forward-fix. Hentikan writer, backup dan uji rollback pada branch. Untuk rollback kode dengan histori, kembalikan file yang dimodifikasi/hapus file fitur baru dari deployment **tetapi pertahankan migration 022, skema, ledger dan audit**; runner lama baseline v20 harus tetap bisa membaca file 022, atau nonaktifkan AUTO_MIGRATE untuk rollback. Tidak membalikkan lokasi resmi yang sudah disetujui secara otomatis; keputusan yang telah berlaku adalah histori. Pending dibekukan sampai fitur kembali atau ditangani melalui prosedur Admin yang diuji. Pertahankan akses schema, jangan menjalankan query keputusan langsung tanpa audit. Tidak ada penghapusan histori.
- Rollback DDL hanya jika belum ada pengajuan maupun edit langsung yang tercatat: `bin/sql/rollback_022_empty_only.sql`, konfirmasi `no`→`yes` setelah backup dan stop writer. Script menolak jika ada histori atau migration lebih baru. Script menghapus tabel kosong, trigger, fungsi, kolom revisi dan metadata ledger 022; tidak menghapus lokasi resmi/data lama. Kembalikan kode baseline; jika auto migration aktif, jangan deploy file 022 saat ingin skema tetap rollback. Bila ada data histori, script menolak; jangan DROP/DELETE paksa. Jika harus restore backup, restore ke branch baru dan verifikasi sebelum switching, jangan reset DB aktif.
- Jika grant baru bermasalah, pulihkan konfigurasi koneksi lama dahulu dan kaji revoke khusus grant baru; jangan drop role/ownership.

## K. Panduan penggunaan fitur

**Owner DRAF/DITOLAK:** Login → Acara saya → pilih acara → Ringkasan → Edit lokasi. Nama venue/kota dan marker resmi tampil. Isi tempat/kota, cari nama/alamat atau klik/geser marker, lihat lat/lng, tulis alasan, klik Simpan lokasi. Untuk koreksi ejaan dengan titik sama, centang konfirmasi. Batal kembali ke Ringkasan tanpa save. Informasi umum disimpan lewat tombol terpisah. Untuk draf lama tanpa titik, pilih titik pertama; simpan draf wizard belum lengkap tetap didukung.

**Owner DISETUJUI/TERBIT:** langkah sama pada acara belum mulai dan tanpa check-in, tombol Ajukan perubahan lokasi. Setelah dikirim lokasi resmi tidak berubah; lihat riwayat, status dan alasan penolakan. Tarik pengajuan jika masih pending dan akan mengajukan ulang. Jika lokasi/jadwal/status berubah, pengajuan lama tidak dapat disetujui; tarik atau minta Admin menolak. Publikasi DISETUJUI→TERBIT masih dimungkinkan.

**Admin:** Login → Pengajuan lokasi di sidebar atau Antrean acara → Tinjau perubahan lokasi. Pilih filter MENUNGGU, lihat perbandingan lokasi lama/baru, koordinat (tautan titik), venue resmi, alasan dan status. Klik Setujui dan perbarui lokasi, atau isi alasan dan Tolak perubahan lokasi. Riwayat dapat dilihat melalui filter. Pinned notification muncul bila ada pending.

**Peserta:** buka detail acara atau tiket digital/e-ticket online; lihat venue/kota resmi, indikator persetujuan, tab Lokasi dengan marker/navigasi. Refresh peta/tiket bila halaman lama masih terbuka; pencarian radius baru menggunakan lokasi yang telah berlaku. Tidak ada pemberitahuan push/email; tiket lama yang disimpan lokal tidak otomatis berubah.

## L. Dokumentasi Git dan GitHub

Branch: `feat/event-location-editing`

Commit title: `feat(event): tambah pengajuan dan edit lokasi acara`

Commit description:
- Tambah form lokasi khusus Event Owner dan proses peninjauan Admin untuk DISETUJUI/TERBIT.
- Tambah migration 022 untuk revisi lokasi, snapshot pengajuan, constraint, index dan guard riwayat; gunakan lock, CSRF, RBAC dan audit atomik.
- Integrasikan picker GIS existing dan informasi resmi pada detail/tiket, notifikasi Admin serta refresh marker. Pertahankan data transaksi, lifecycle, migration lama, kuota dan UUID.
- Tambah wrapper DBeaver, verifikasi read-only, rollback terjaga dan test terisolasi; unit rules 53 PASS, runtime PostgreSQL/PostGIS/browser belum diuji.

Perintah Git (Git Bash; jalankan `git switch -c ...` sebelum ekstrak bila belum membuat branch):

```bash
git switch -c feat/event-location-editing
git status --short
git add -- \
  api/controllers/OwnerController.php \
  api/controllers/SpatialController.php \
  api/helpers/AdminNotificationHelper.php \
  api/helpers/EventLocationHelper.php \
  api/migrations/022_event_location_editing.sql \
  assets/location-forms.js \
  assets/spatial-maps.js \
  bin/sql/apply_022_dbeaver.sql \
  bin/sql/check_location_integrity.sql \
  bin/sql/rollback_022_empty_only.sql \
  bin/sql/test_022_isolated.sql \
  bin/test-event-location-db.php \
  bin/test-event-location.php \
  docs/event-location-editing.md \
  index.php \
  pages/admin/_sidebar.php \
  pages/admin/antrean-acara.php \
  pages/admin/pengajuan-lokasi.php \
  pages/event-owner/buat-acara/index.php \
  pages/event-owner/edit-informasi.php \
  pages/event-owner/ringkasan.php \
  pages/user/detail-acara.php \
  pages/user/e-ticket.php \
  pages/user/tiket-digital.php
git diff --cached --stat
git diff --cached --check
git commit -m "feat(event): tambah pengajuan dan edit lokasi acara" -m "Integrasikan perubahan lokasi dengan moderasi Admin, GIS, audit dan migration 022; pertahankan data serta lifecycle. Unit rule lulus; pengujian runtime database dan browser masih diperlukan."
git push -u origin feat/event-location-editing
```

### Pull Request Title

**feat(event): Implementasi edit lokasi dan peninjauan perubahan lokasi acara**

### Pull Request Description (siap disalin)

#### Ringkasan
Menambahkan fasilitas edit lokasi langsung pada draf/ditolak dan pengajuan perubahan lokasi untuk acara disetujui/terbit. Lokasi resmi berubah hanya setelah transaksi yang sah, tanpa perubahan lifecycle.

#### Latar Belakang
Halaman edit informasi versi 20 memiliki picker lokasi tetapi hanya dapat digunakan pada DRAF/DITOLAK. Acara terbit perlu mekanisme pemindahan lokasi yang tidak melewati persetujuan Admin dan tidak membatalkan peserta/tiket.

#### Fitur yang Diimplementasikan
Form lokasi, edit langsung, pengajuan, withdraw, review old/new, approval/rejection, alasan, status dan histori, indikator lokasi pada peserta.

#### Perubahan Backend
Helper bersama untuk jalur edit existing, revision token, lock acara/pengajuan, validasi akun/kepemilikan/status/waktu/check-in, penyimpanan dan audit atomik. API lama tetap tersedia; perubahan lokasi aktual memerlukan revision token dari detail event.

#### Perubahan Frontend
Tombol Ringkasan, form pada halaman existing, antrean Admin dengan filter, notifikasi, indikator detail/tiket. CSS dan desain utama dipertahankan. JS double-submit dan refresh marker ditambahkan/diperbaiki.

#### Integrasi GIS
Reuse Leaflet/OSM/Nominatim, `SpatialHelper`, PostGIS SRID 4326 dan GiST. GeoJSON/radius memakai lokasi resmi. Pending tidak memengaruhi marker. Data geocode cache tetap; refresh halaman/fokus peta, bukan realtime push.

#### Perubahan Database
Migration 022 menambah `events.location_revision`, tabel `event_location_requests`, 3 FK, CHECK, 5 index eksplisit termasuk satu unique parsial, 2 trigger. Migration historis dan data lama tidak diubah/dihapus.

#### Keamanan dan Integritas Data
Prepared statements, CSRF, allowlist, role/owner/keaktifan/persetujuan akun, WGS84 finite, status/waktu/check-in, stale token, satu pending, keputusan terminal, riwayat terlindungi. Tidak mengubah transaksi/tiket/kuota/peserta/operasional. Tidak ada refund atau email massal.

#### Kompatibilitas
Baseline v20, PHP Native OOP, PostgreSQL/PostGIS, schema 021, route/API existing; revision wajib hanya untuk lokasi yang berubah. Tidak ada alamat baru karena skema tidak memiliki kolom alamat. Draf dengan request historis tidak dapat hard delete. Placeholder draf belum memiliki jadwal riil; wizard tetap bisa simpan draf tanpa koordinat yang belum ada.

#### Pengujian dan Validasi
53 unit rule PHP lulus, PHP lint, JS syntax, pemeriksaan statis SQL dan paket. Test SQL dan integrasi helper disertakan untuk branch disposable. Migration runtime, browser, GIS provider, concurrency dan regresi nyata belum diuji karena keterbatasan environment.

#### Panduan Deployment
Backup, branch Neon, periksa ledger 001–021, ekstrak patch, jalankan wrapper DBeaver atau runner CLI, verifikasi ledger 022 dan data; uji SQL/PHP/browser di branch isolasi lalu deploy. Grant tabel baru jika memakai app role terbatas. Tidak perlu seed ulang.

#### Rencana Rollback
Rollback transaksi bila gagal sebelum commit. Bila ada histori, rollback kode/forward-fix dengan mempertahankan skema/ledger/audit/keputusan. DDL rollback hanya bila tabel request dan histori fitur kosong; guard menolak selain kondisi itu.

#### Keterbatasan yang Diketahui
PostgreSQL/PostGIS dan PHP 8.2 runtime belum diuji; test concurrency dan UI wajib. Pending stale tidak otomatis ditutup; Admin dapat menolak atau Owner menarik. Tidak ada push/email atau perubahan otomatis terhadap tiket offline yang sudah diunduh. Peta Admin dan analitik perlu refresh. Klien API lama wajib menyediakan revisi saat mengubah lokasi. Posisi fisik venue tetap perlu dipastikan oleh penyelenggara; sistem tidak dapat membuktikan kebenaran alamat hanya dari koordinat.

## Hasil verifikasi akhir

- PHP lint: 100/100 file lolos pada PHP CLI 8.4.24 (16 file PHP baru/berubah).
- Node `--check`: 2/2 file JS baru/berubah lolos (Node v22.16.0).
- Unit rule PHP: 53/53 PASS. Guard konfirmasi test integrasi: PASS (exit 1 tanpa konfirmasi).
- SQL: 5 file lolos pemeriksaan leksikal termasuk blok dollar-quoted; wrapper mengandung isi migration 022 identik dan 21 nama ledger tepat. Bukan eksekusi PostgreSQL.
- Migration historis, seluruh CSS, API router, workflow dan scanner byte-identik. Tidak ada file dihapus.
- ZIP: 24 file (11 baru, 13 modifikasi), path relatif root, CRC dan byte dibandingkan sumber patch. Tidak ada data dummy/secret/dependency.
