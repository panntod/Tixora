# TIXORA: Database Integrity Hardening

## A. Ringkasan eksekutif

Basis patch: `Tixora-main.zip`, migration 001–020, serta seed Polinema revisi. Patch memperkuat relasi lintas tabel, status, transaksi, riwayat dan provisioning. Tidak ada perubahan HTML, CSS, JavaScript, aset, URL atau routing. Tidak ada penghapusan file, reset database, pengisian ulang seed, atau perubahan data bisnis dalam migration 021. Database Neon aktif tidak diakses. Hasil adalah patch implementasi untuk diuji pada branch database terisolasi sebelum deployment, bukan sertifikasi siap production.

## B. Perbaikan dan keputusan desain

| Masalah sebelumnya | Implementasi | Dampak dan kompatibilitas |
|---|---|---|
| FK tunggal mengizinkan kategori dari acara lain, pemilik pembayaran berbeda, PIC atau check-in lintas acara | FK komposit dan unique key pendukung; validasi data lama sebelum DDL | ID lama tetap; FK kategori/pembayaran/check-in tunggal yang tercakup diganti |
| Nilai NULL/status/nominal/waktu tertentu belum terlindungi | NOT NULL, CHECK, validasi CHECK historis; menolak NaN pada nilai uang | Draf tetap boleh berkuota 0 dan jadwal awal=akhir; lokasi dan data opsional tetap nullable |
| Status tiket dan pembayaran dijaga terutama oleh kode | Constraint trigger deferred memeriksa kondisi akhir transaksi; snapshot harga tiket baru dari kategori | Insert tiket lalu order dan pembayaran lalu aktivasi sah dalam transaksi yang sama. Harga lama NULL, bukan tebakan; status BERHASIL pada tiket BATAL tetap sah |
| Riwayat dapat diubah/dihapus atau tiket terminal diaktifkan ulang | Guard tiket, payment dan log check-in; FK RESTRICT pada histori | Riwayat lama tidak dihapus, tidak ada refund otomatis; tiket BATAL dapat diikuti registrasi baru dengan ID baru |
| Check-in dapat berlomba dengan pembatalan; waktu memakai updated_at | Scanner mengunci acara dan memeriksa ulang akses/status, waktu dibaca dari audit jika ada | Check-in historis tanpa audit tetap punya fallback updated_at; log baru wajib sesuai tiket dan waktu daftar |
| Jalur wizard dan transaksi pendaftaran berpotensi memakai data lama | Lock acara dan validasi ulang pada penulisan/pengajuan draf, kategori/rundown, pendaftaran dan pembatalan; pendaftaran API mengecualikan acara soft-deleted | Form dan response dipertahankan; stale form ditolak, tiket terpakai tidak bisa dibatalkan |
| DDL/migration dijalankan saat request | SchemaHelper memeriksa ledger secara read-only; kolom foto_profil masuk 021; fallback DDL dihapus dari helper dan halaman | Migration wajib lebih dahulu; request tidak diberi tanggung jawab perubahan skema |
| Migration awal menyertakan demo dengan kredensial diketahui | Runner melewati bagian seed demo 001 pada provisioning baru tetapi mempertahankan skema dan UUID role; CLI seed eksplisit/admin pertama | File historis tetap utuh; database lama tidak disentuh; jangan jalankan 001 mentah pada production |
| Ledger dapat hilang dan migration lama berpotensi berjalan ulang | Runner mengecek urutan/prefix ledger, advisory lock dan koneksi direct; wrapper DBeaver menulis ledger atomik; baseline recovery terjaga | Ledger kosong pada skema existing ditolak, bukan reset |
| Hak akses DB luas / koneksi tidak aman | TLS untuk Neon, validasi mode SSL; script GRANT opsional dengan guard | Tidak ada hak akses aktif yang diubah; rollout role terpisah wajib diuji |

### Aturan bisnis yang dipertahankan

- Partial unique index 014 atas `(event_id,user_id)` untuk AKTIF, MENUNGGU_PEMBAYARAN dan SUDAH_PAKAI tetap berlaku. BATAL tidak menahan kuota dan tidak menghalangi pendaftaran baru. Tidak ada perubahan aturan satu akun satu tiket.
- Kuota adalah agregat lintas baris. Jalur aplikasi tetap memakai transaksi/row locking acara untuk serialisasi pendaftaran dan perubahan kuota, kategori dan pembatalan yang relevan. Tidak dibuat CHECK agregat yang keliru atau trigger kuota baru yang berisiko deadlock. SQL administratif langsung yang mengabaikan protokol lock masih dapat melampaui kuota; pemeriksaan integritas mendeteksinya. Pengujian concurrency wajib dilakukan pada branch terisolasi.
- Tiket baru tanpa kategori hanya diperbolehkan bila acara tidak memiliki kategori; harga nol. Snapshot `harga_saat_daftar` berasal dari kategori yang dikunci. Harga kategori sekarang tidak mengubah harga saat daftar. Untuk legacy tanpa snapshot dan tanpa order, kategori sekarang dipakai sebagai indikator pemeriksaan; bila harga telah berubah dan muncul temuan, telaah bukti transaksi sebelum migration. Tidak ada backfill otomatis.
- MENUNGGU_PEMBAYARAN ↔ MENUNGGU; AKTIF/SUDAH_PAKAI berbayar memerlukan BERHASIL; KEDALUWARSA/DIBATALKAN ↔ BATAL; BERHASIL+BATAL diizinkan sebagai histori pembayaran. Nominal order baru harus cocok dengan snapshot harga. Tiap pembayaran final tidak dapat diubah menjadi status lain; detail identitas/nominal/snapshot dilindungi. Log check-in tidak boleh diubah/dihapus dengan DML biasa. Tidak ada mekanisme purge/refund baru.
- Timestamp audit lama yang tidak wajib dan kolom opsional tidak dipaksa NOT NULL tanpa bukti/kebutuhan. Check-in sebelum pendaftaran ditolak. Check-in sebelum/sesudah jam acara tidak diberi aturan baru karena kebijakan waktu check-in belum ditetapkan. Rundown mempertahankan format teks HH.MM/HH:MM, termasuk jam satu digit; waktu selesai harus lebih besar (rundown lintas tengah malam belum didukung). Bentrok rundown diperiksa sebagai REVIEW, bukan constraint baru.
- Soft delete tetap berlaku. Delete panitia tetap mengosongkan `committee_id` pada rundown; `pic_nama_snapshot` dipertahankan. FK komposit rundown deferred NO ACTION sengaja berjalan bersama FK tunggal SET NULL agar kompatibel dengan skema lama. Cascade operasional draf tanpa tiket tetap tersedia. Audit polimorfik `event_owner_action_logs.event_id` tidak diberi FK paksa agar snapshot audit penghapusan tetap dapat disimpan. ON UPDATE default NO ACTION; UUID tidak perlu diubah.

## C. Daftar file

### File baru

| Path | Status | Perubahan | Tujuan |
|---|---|---|---|
| `api/helpers/SchemaHelper.php` | Baru | Pemeriksaan ledger 021 read-only dengan cache per PDO | Integritas, keamanan atau verifikasi skema |
| `api/migrations/021_database_integrity_hardening.sql` | Baru | Migration constraint, FK, indeks, trigger, preflight | Integritas, keamanan atau verifikasi skema |
| `bin/create-admin.php` | Baru | Provision admin pertama melalui CLI dan environment | Integritas, keamanan atau verifikasi skema |
| `bin/seed-demo.php` | Baru | Seed minimal empat akun opsional non-production | Integritas, keamanan atau verifikasi skema |
| `bin/sql/apply_021_dbeaver.sql` | Baru | Wrapper atomik migration dan ledger | Integritas, keamanan atau verifikasi skema |
| `bin/sql/baseline_020_after_review.sql` | Baru | Pemulihan ledger baseline setelah pembandingan skema | Integritas, keamanan atau verifikasi skema |
| `bin/sql/check_integrity.sql` | Baru | Pemeriksaan baca-saja data, constraint, FK, indeks | Integritas, keamanan atau verifikasi skema |
| `bin/sql/grant_app_optional.sql` | Baru | GRANT opsional, guard konfirmasi dan cek privilege | Integritas, keamanan atau verifikasi skema |
| `bin/sql/rollback_021.sql` | Baru | Rollback skema terjaga tanpa penghapusan histori | Integritas, keamanan atau verifikasi skema |
| `bin/sql/test_021_isolated.sql` | Baru | Uji fixture positif/negatif, ROLLBACK akhir | Integritas, keamanan atau verifikasi skema |
| `bin/verify-demo-source.py` | Baru | Pemeriksaan data seed SQL offline tanpa koneksi DB | Integritas, keamanan atau verifikasi skema |
| `docs/database-integrity-hardening.md` | Baru | Dokumentasi implementasi, penerapan, rollback, regression dan Git/PR | Integritas, keamanan atau verifikasi skema |

### File dimodifikasi

| Path | Status | Perubahan | Tujuan |
|---|---|---|---|
| `api/config/Database.php` | Modifikasi | Validasi konfigurasi/TLS Neon dan koneksi aman | Integritas, keamanan atau verifikasi skema |
| `api/controllers/OwnerController.php` | Modifikasi | Transaksi pembuatan draf/audit, hapus fallback DDL, tolak pembatalan tiket terpakai | Integritas, keamanan atau verifikasi skema |
| `api/controllers/ScannerController.php` | Modifikasi | Lock acara dan validasi ulang sebelum check-in | Integritas, keamanan atau verifikasi skema |
| `api/controllers/UserController.php` | Modifikasi | Pendaftaran: filter soft delete | Integritas, keamanan atau verifikasi skema |
| `api/helpers/AccountApplicationHelper.php` | Modifikasi | Ganti runtime migration dengan validasi ledger | Integritas, keamanan atau verifikasi skema |
| `api/helpers/AdminNotificationHelper.php` | Modifikasi | Ganti runtime DDL dengan validasi ledger | Integritas, keamanan atau verifikasi skema |
| `api/helpers/EventHelper.php` | Modifikasi | Validasi ledger dan alokasi kategori saat review | Integritas, keamanan atau verifikasi skema |
| `api/helpers/MailHelper.php` | Modifikasi | Hilangkan pembuatan tabel rate_limits saat request | Integritas, keamanan atau verifikasi skema |
| `api/helpers/PaymentHelper.php` | Modifikasi | Ganti runtime migration dengan validasi ledger | Integritas, keamanan atau verifikasi skema |
| `api/models/Ticket.php` | Modifikasi | Gunakan waktu audit check-in, fallback legacy | Integritas, keamanan atau verifikasi skema |
| `bin/migrate.php` | Modifikasi | Direct connection, lock, ledger berurutan, provisioning tanpa demo | Integritas, keamanan atau verifikasi skema |
| `pages/event-owner/buat-acara/buat-acara-rundown.php` | Modifikasi | Lock draf sebelum simpan rundown | Integritas, keamanan atau verifikasi skema |
| `pages/event-owner/buat-acara/buat-acara-tiket.php` | Modifikasi | Lock draf sebelum mutasi kategori | Integritas, keamanan atau verifikasi skema |
| `pages/event-owner/buat-acara/buat-acara-tinjau.php` | Modifikasi | Validasi ulang di bawah lock sebelum submit | Integritas, keamanan atau verifikasi skema |
| `pages/event-owner/buat-acara/index.php` | Modifikasi | Lock draf sebelum pembaruan informasi | Integritas, keamanan atau verifikasi skema |
| `pages/event-owner/pengaturan.php` | Modifikasi | Hapus ALTER TABLE runtime | Integritas, keamanan atau verifikasi skema |
| `pages/user/pendaftaran.php` | Modifikasi | Validasi kategori/akun aktual, lock, sanitasi error | Integritas, keamanan atau verifikasi skema |
| `pages/user/tiket-saya.php` | Modifikasi | Pembatalan atomik event → payment → ticket | Integritas, keamanan atau verifikasi skema |

File dihapus: tidak ada. Total 30 file: 12 baru, 18 dimodifikasi.

## D. Perubahan database terperinci

Migration `021_database_integrity_hardening.sql` dijalankan dalam satu transaksi. Advisory lock runner/wrapper menggunakan key yang sama. Lock tabel mencegah penulisan yang mengubah hasil preflight; `lock_timeout` 10 detik menghindari antrean tanpa batas, tetapi pembangunan indeks/validasi tetap dapat memerlukan waktu. Hentikan writer saat maintenance. Jika temuan atau DDL gagal, transaksi dibatalkan termasuk ledger. Tidak ada DML penghapusan/pembaruan baris bisnis dalam 021. Tidak ada perubahan PostGIS.

| Jenis | Detail |
|---|---|
| Kolom | `users.foto_profil VARCHAR(255)` IF NOT EXISTS; `tickets.harga_saat_daftar NUMERIC(12,2)` nullable untuk histori lama |
| 4 FK komposit | `fk_tickets_category_event`, `fk_payments_ticket_user`, `fk_rundowns_committee_event`, `fk_checkin_ticket_event_user` |
| 2 FK diganti kebijakan delete | `tickets_event_id_fkey`, `payments_user_id_fkey`: CASCADE → RESTRICT; FK komposit payment juga RESTRICT |
| 4 UNIQUE pendukung FK | `uq_categories_id_event`, `uq_tickets_id_user`, `uq_tickets_id_event_user`, `uq_committees_id_event` |
| 9 NOT NULL | `users.is_active`, `events.status_verifikasi`, `ticket_categories.wajib_ktm`, `tickets.status_tiket/status_kehadiran/waktu_daftar`, `payments.created_at`, `rab_details.rencana/realisasi` |
| 9 CHECK baru | `chk_events_ready_dates_quota`, `chk_rundowns_valid_time`, `chk_tickets_kehadiran_consistent`, `chk_tickets_harga_saat_daftar`, `chk_categories_sale_period`, `chk_categories_harga_finite`, `chk_payments_time_consistent`, `chk_payments_amount_finite`, `chk_rab_finite` |
| CHECK status pengajuan | `users_status_pengajuan_check` dibuat hanya jika belum ada dengan nama tersebut, lalu divalidasi; NULL tetap sah untuk akun tanpa pengajuan |
| 10 CHECK historis divalidasi | status/kuota/tanggal event; kuota/harga kategori; status tiket; status/jumlah/jumlah positif pembayaran; nilai RAB |
| 7 trigger | `trg_ticket_insert_price`, `trg_ticket_history_guard`, `trg_payment_history_guard`, `trg_ticket_payment_consistency`, `trg_payment_ticket_consistency`, `trg_ticket_attendance_consistency`, `trg_checkin_attendance_consistency` |
| 3 indeks eksplisit | `idx_checkin_participant` untuk FK peserta; `idx_application_logs_admin` untuk FK admin opsional; `idx_users_ditinjau_oleh` untuk FK peninjau opsional. Empat UNIQUE otomatis memiliki indeks pendukung |

Indeks 017 dan GiST lokasi 020 dipertahankan. Index pembayaran nonunique yang tumpang tindih dengan unique tidak dihapus tanpa profiling. Indeks untuk FK nullable dipilih parsial agar baris NULL tidak membebani indeks. Tidak ada index pencarian/analitik spekulatif. Periksa `pg_stat_user_indexes` dan `EXPLAIN (ANALYZE, BUFFERS)` pada query nyata sebelum optimasi lanjutan. Pemeriksaan indeks tidak merupakan benchmark.

## E. Sebelum dan sesudah

| Sebelum | Sesudah patch |
|---|---|
| Relasi individual dapat menunjuk konteks berbeda | FK komposit menolak lintas konteks |
| Status/nominal/kehadiran terutama dijaga kode | CHECK dan constraint trigger pada COMMIT |
| Riwayat harga kategori dapat berubah | Snapshot harga baru immutable, legacy tidak ditebak |
| Request dapat membuat struktur | DDL hanya melalui migration/provisioning CLI |
| Fresh install otomatis seed akun demo | Fresh install runner hanya skema + role; seed opsional |
| Pemulihan ledger berisiko rerun | Prefix check, baseline recovery eksplisit, DBeaver atomik |
| Timestamp check-in memakai updated_at | Waktu audit menjadi sumber utama |
| Pembatalan dapat mengenai tiket digunakan | Tiket terminal ditolak; pembayaran sukses dipertahankan |
| Tidak ada satu script pre/post | Pemeriksaan read-only dengan daftar BLOKIR/REVIEW |

## F. Hasil pengujian aktual dan batasan

| Pemeriksaan | Hasil |
|---|---|
| PHP lint (`php -l`, PHP 8.4.24) | 98/98 file repository patch lolos, termasuk 21 file PHP baru/berubah. Target PHP 8.2 belum diuji runtime |
| Pemeriksaan token PHP | HTML inline dan short-echo pada 8 file terkait tampilan identik dengan baseline |
| Perbandingan byte | Aset, semua migration historis, router web/API identik; tidak ada CSS/JS/HTML baru/berubah |
| Pemeriksaan SQL leksikal | 7 file SQL: kutip, komentar, dollar quote dan tanda kurung luar seimbang; bukan parser PostgreSQL/PLpgSQL |
| Wrapper DBeaver | Isi migration sama persis; ledger dan transaksi tambahan di wrapper |
| Pemeriksaan DDL runtime | Tidak ditemukan CREATE TABLE/ALTER TABLE atau pemuatan migration pada PHP di api/pages |
| Seed revisi (offline) | 3.406 baris; 5.699 pemeriksaan per simulasi waktu, 3 simulasi (00:10, 12:10, 23:10 tanggal 7 Desember 2026), 0 pelanggaran dalam aturan yang diperiksa |
| Kontrak API | Review statis diff controller dan halaman; router identik, struktur respons dipertahankan; HTTP runtime belum diuji |
| ZIP | Hanya file berbeda/baru, path relatif root, CRC dan byte diverifikasi saat pembuatan |

Seed: 111 pengguna, 33 acara, 66 kategori, 898 tiket, 303 payment, 264 panitia, 231 rundown, 198 RAB, 284 check-in, 121 submission log, 27 moderation log, 2 admin action log, 88 event status audit, 16 account application log, 759 owner action log, 2 notification state, 3 role. `bin/verify-demo-source.py` membaca file SQL tersebut secara offline; bukan query database dan tidak membuktikan kondisi DB Neon saat ini. Jalankan ulang dengan Python 3 dan path seed revisi bila perlu.

**Belum dijalankan:** migration SQL/PLpgSQL di server PostgreSQL, PostGIS, fresh install, baseline recovery, rollback SQL, test fixture, HTTP/PHP 8.2, concurrency, privilege Neon, dan benchmark. Lingkungan tidak memiliki server PostgreSQL/PostGIS atau driver `pdo_pgsql`, juga cURL; tidak menggunakan database aktif. Pengujian SQL leksikal tidak dapat memastikan sintaks grammar PostgreSQL/PLpgSQL maupun keberhasilan trigger. Jangan menerapkan langsung ke database demo tanpa uji branch.

### Pengujian SQL terisolasi

Setelah migration di branch/database pengujian, buka `bin/sql/test_021_isolated.sql`. Ubah `tixora.isolated_test` dari `no` menjadi `yes` (lihat nama setting dalam file), jalankan script utuh dengan stop-on-error. Fixture memakai transaksi dan diakhiri ROLLBACK; memeriksa pelanggaran FK, duplicate ticket, paid ticket tanpa order, pembayaran salah pemilik, waktu settlement, status pembayaran valid, check-in tanpa audit/salah event, check-in valid, status terminal, histori BERHASIL+BATAL, PIC lintas event, snapshot setelah panitia dihapus, RAB negatif dan delete event yang memiliki tiket. Hanya jalankan di database terisolasi. Bila gagal, ROLLBACK dan telaah SQLSTATE. Uji dua sesi simultan via aplikasi: satu slot tersisa, dua peserta mencoba daftar; satu akun mencoba dua jalur; check-in paralel; pembatalan versus pembayaran; perubahan kuota vs pendaftaran. Periksa tidak ada overbooking, hanya satu ticket aktif, dan status konsisten. Deadlock/timeout harus diuji termasuk kemampuan retry; tidak ada klaim hasil runtime.

## G. Frontend

HTML, CSS, JS, aset, router tetap byte/token-identik dalam pemeriksaan tersebut. Bagian PHP backend tujuh halaman berubah, bukan markup. Struktur kontrak API dan parameter form dipertahankan. Perilaku validasi yang dikoreksi: data lintas acara, stale draf/kategori, tiket terpakai yang hendak dibatalkan, status tidak konsisten ditolak; pesan/HTTP error dapat berbeda. Saat schema belum 021, helper yang membutuhkan schema akan gagal dengan petunjuk migration; jangan deploy kode baru lebih dahulu pada layanan aktif. Periksa UI secara manual karena browser belum diuji.

## H. Penerapan dan rollback

### 1. Backup dan branch pengujian

Hentikan semua writer untuk cutover. Pada Neon, buat branch terisolasi dari database demo yang berisi seed revisi; pastikan nama database/host target benar. Simpan backup full (schema+data). Gunakan direct endpoint, bukan hostname `-pooler`. Contoh shell dengan connection string dari secret environment yang sudah diatur:

```bash
pg_dump --format=custom --no-owner --no-acl --file=tixora_before_021.dump "$DATABASE_URL_DIRECT"
pg_restore --list tixora_before_021.dump
```

Jangan commit dump, URL atau secret. Uji restore ke database kosong terpisah; jangan gunakan `--clean` pada database demo aktif. Alternatif DBeaver: backup native PostgreSQL (schema dan data, semua tabel; perlu client pg_dump). Catat jumlah row tabel inti sebelum/ sesudah; lakukan dalam maintenance tanpa request yang dapat memicu expiry.

### 2. Preflight di DBeaver

Ekstrak ZIP di root repository (folder yang berisi `api/`, `bin/`, `pages/`). Buka `bin/sql/check_integrity.sql` di koneksi branch. Jalankan seluruh script (`Alt+X` umumnya), stop on error. Query menggunakan transaksi READ ONLY. Jika ada BLOKIR, jangan lanjut. Catat ID dan data terkait; periksa bukti, backup, dan tentukan koreksi bersama pemilik data. Jangan menghapus tiket, mengubah paid menjadi gagal atau mengarang check-in hanya agar lolos. REVIEW berarti perlu telaah: legacy tanpa log, constraint NOT VALID, expiry terlambat, bentrok rundown, dan konteks role. NOT VALID historis akan diproses 021; expiry/lifecycle otomatis bukan cakupan tahap ini.

```sql
SELECT to_regclass('public.schema_migrations');
-- Jalankan berikut hanya jika ledger tersedia:
SELECT filename, applied_at FROM public.schema_migrations ORDER BY filename;
SELECT 'users' AS tabel, count(*) FROM users
UNION ALL SELECT 'events', count(*) FROM events
UNION ALL SELECT 'tickets', count(*) FROM tickets
UNION ALL SELECT 'payments', count(*) FROM payments
UNION ALL SELECT 'ticket_checkin_logs', count(*) FROM ticket_checkin_logs;
```

Ledger harus memuat tepat 001–020 untuk penerapan 021 pertama. Jika ledger hilang/kosong/sebagian karena database dikosongkan, **jangan rerun 001–020**. Bandingkan schema aktual dengan baseline dari database kosong terisolasi yang dibuat oleh `php bin/migrate.php --through=020` menggunakan koneksi yang benar-benar terpisah. Gunakan `pg_dump --schema-only --no-owner --no-acl` atau perbandingan struktur DBeaver: seluruh kolom/default, constraints, indeks, function/trigger, extension PostGIS dan UUID roles; bedakan kolom `foto_profil` legacy yang boleh sudah ada. Setelah hasil perbandingan membuktikan seluruh migration 001–020 sudah berlaku, jalankan `bin/sql/baseline_020_after_review.sql` dengan konfirmasi eksplisit `no` → `yes`. Script menambah hanya catatan ledger yang hilang, bukan menjalankan ulang skema historis. Waktu ledger yang direkonstruksi bukan tanggal penerapan asli. Jika skema berbeda, hentikan dan susun migration korektif non-destruktif; guard script bukan pengganti perbandingan skema penuh.

### 3. Jalankan migration dengan salah satu cara

**Pilihan A — direkomendasikan untuk DBeaver:** hubungkan direct endpoint target; pastikan stop-on-error dan tidak ada commit per statement yang memecah transaksi. Buka `bin/sql/apply_021_dbeaver.sql`, jalankan seluruh file sebagai SQL Script, bukan per statement. Wrapper memverifikasi daftar filename 001–020, mengunci migration, menjalankan 021, mencatat filename ke `schema_migrations` lalu COMMIT. Jika error, `ROLLBACK;` dan investigasi. Jangan menjalankan file 021 mentah secara terpisah. Wrapper menolak ledger 021 yang sudah tercatat.

**Pilihan B — CLI:** gunakan role owner/migrator dengan `DATABASE_URL` direct yang benar, PHP 8.2 dan pdo_pgsql tersedia. Jalankan dari root:

```bash
php bin/migrate.php
```

Runner menulis ledger dan migration dalam satu transaksi per file, skip file yang tercatat, mengunci eksekusi bersamaan. Koneksi Neon pooled ditolak untuk runner. Apabila wrapper telah berhasil, runner akan skip 021; tidak perlu menjalankan keduanya. Pada Docker gunakan PHP CLI container dengan environment direct yang disetel aman. Untuk mencegah auto migration saat deployment dengan app role non-owner, set `AUTO_MIGRATE=false` setelah migration manual berhasil. Dokumentasi provisioning ini mengungguli instruksi lama di README/DEPLOY yang menyarankan seed historis atau migration otomatis tanpa preflight.

### 4. Verifikasi, baru deploy kode

```sql
SELECT filename, applied_at FROM public.schema_migrations
WHERE filename = '021_database_integrity_hardening.sql';
SELECT conrelid::regclass AS tabel, conname, convalidated
FROM pg_constraint WHERE connamespace = 'public'::regnamespace
  AND NOT convalidated;
SELECT count(*) AS tiket_legacy_tanpa_snapshot
FROM tickets WHERE harga_saat_daftar IS NULL;
```

Jalankan kembali `check_integrity.sql`; jumlah baris bisnis harus sama dengan baseline selama writer berhenti. NULL pada snapshot tiket lama adalah hasil yang diharapkan. Periksa foto_profil lama masih ada. Jalankan fixture hanya di branch terisolasi, lalu deploy source code ke branch pengujian dan regression manual. Setelah branch lolos, lakukan backup/preflight/migration/verifikasi yang sama pada database demo, baru aktifkan kode baru. Jangan menjalankan seed ulang. Password akun Polinema tidak diubah. `DATABASE_URL` tetap secret environment; gunakan TLS (`sslmode=require` minimal untuk Neon, `verify-full` jika CA/hostname verification telah dikonfigurasi). Jangan masukkan password/URL ke Git.

### 5. Provisioning baru dan privilege opsional

Untuk database **baru benar-benar kosong**, jalankan runner tanpa `--through`; 001 historis dipotong pada marker seed oleh runner sehingga hanya schema+role UUID tetap, kemudian 002–021. Raw 001 masih mengandung seed historis dan tidak boleh dijalankan langsung di production. `bin/create-admin.php --confirm-first-admin` hanya untuk admin pertama, dengan `TIXORA_INITIAL_ADMIN_EMAIL`, `TIXORA_INITIAL_ADMIN_NAME`, `TIXORA_INITIAL_ADMIN_PASSWORD` (16–72 byte) dari secret environment. `php bin/seed-demo.php --confirm-demo` alternatif development/testing/staging kosong, membutuhkan environment non-production eksplisit dan `TIXORA_DEMO_PASSWORD` (12–72 byte); membuat empat akun minimal tanpa acara. Kedua perintah tidak perlu untuk DB Polinema existing, tidak boleh dijalankan berurutan untuk DB yang sama. Hapus secret provisioning dari environment sesudah selesai. Seed besar Polinema tidak dibundel ulang. Production yang sudah memiliki demo password dikenal perlu audit dan rotasi/penonaktifan terencana terpisah; patch tidak memodifikasi akun existing.

Opsional: gunakan owner/migrator existing untuk DDL, buat login `tixora_app` dan `tixora_readonly` melalui SQL dengan kredensial aman, tanpa membership owner/neon_superuser. Tidak perlu transfer ownership. Jalankan `bin/sql/grant_app_optional.sql` setelah review dan konfirmasi `no` → `yes`; script tidak mencabut akses lama. Periksa privilege efektif termasuk inheritance/PUBLIC; app tidak boleh CREATE schema, INSERT ledger atau DELETE tiket/payment. Readonly diberikan akses terbatas ke acara, kategori, RAB/rundown (tetap data internal; review kebutuhan). Uji login, CRUD, spatial, audit dan seluruh regression dengan app role baru; pastikan PostGIS schema/extension pada instance nyata sesuai. Bila hak akses tidak mencukupi, kembali ke koneksi lama yang aman terlebih dahulu, perbaiki grant pada branch, jangan cabut hak owner. Jangan memberi GRANT role berlebihan untuk mengatasi kegagalan. Tidak ada role/grant otomatis oleh 021, belum diuji di Neon.

### 6. Rollback

Jika 021 gagal sebelum COMMIT, `ROLLBACK;`, perbaiki penyebab dan ulangi hanya setelah preflight bersih. Jika 021 sudah commit tetapi aplikasi gagal: hentikan writer, backup lagi, pertimbangkan rollback kode dahulu hanya jika kompatibilitas teruji (constraint baru dapat menolak perilaku lama). Untuk rollback skema, gunakan `bin/sql/rollback_021.sql` pada branch terlebih dahulu, setelah verifikasi 021 adalah migration terakhir, konfirmasi `no` → `yes`. Script menghapus trigger/constraint/index baru, memulihkan FK lama dan nullable sebelumnya, menghapus **hanya** catatan ledger 021. Kolom foto_profil dan harga_saat_daftar (beserta nilai baru) serta validasi CHECK historis sengaja tetap ada agar data tidak hilang. Restore kode versi 17 dan konfigurasi sebelumnya, lakukan preflight dan regression. Jika rollback SQL gagal, jangan reset; restore backup ke branch/database baru, verifikasi, lalu arahkan aplikasi secara terencana. Rollback grant: kembalikan koneksi/config lama dahulu; cabut hanya grant yang baru diberikan setelah analisis dependency, jangan drop role/ownership sembarangan. Perhatikan snapshot harga yang tersimpan sebelum rollback tidak akan dihitung ulang otomatis.

## I. Checklist regression manual (belum dijalankan)

- [ ] Admin, Event Owner HMTI/WRI dan User login; akun suspend ditolak; logout.
- [ ] Pengajuan akun EO, Admin approve/reject, audit.
- [ ] Buat draf (termasuk kuota 0), simpan detail; stale draf ditolak; submit/moderasi/publikasi.
- [ ] Pendaftaran gratis, QR digital dan tiket aktif; API dan form konsisten.
- [ ] Pendaftaran berbayar sandbox, pilih metode, bayar, order BERHASIL + tiket AKTIF; tidak aktif tanpa order.
- [ ] Tiket ganda ditolak lintas jalur; kategori acara lain ditolak; BATAL boleh daftar ulang.
- [ ] Uji dua peserta pada slot terakhir, pengurangan kuota, alokasi kategori; pending menahan kursi.
- [ ] Pembatalan tiket pending mengubah order/tiket dalam satu transaksi; expiry sesuai existing; batal acara mempertahankan transaksi BERHASIL.
- [ ] Check-in QR valid, salah acara, check-in ganda, scan owner lain, tiket terpakai tidak dapat dibatalkan; waktu audit tidak berubah.
- [ ] Kelola peserta dan filter, laporan; status benar.
- [ ] CRUD panitia; PIC event lain ditolak; hapus panitia tetap menampilkan snapshot rundown.
- [ ] CRUD rundown (jam valid, selesai setelah mulai), RAB (nilai nonnegatif).
- [ ] Dashboard Admin/EO, analitik, agregasi kuota dan payment sesuai.
- [ ] Audit log moderasi/status/owner/check-in; notifikasi Admin.
- [ ] Peta acara, lokasi PostGIS, pencarian radius/GeoJSON, geocode dan heatmap; koordinat lama tidak hilang.
- [ ] Pengaturan foto profil, email reset, session/CSRF, upload existing tetap bekerja.
- [ ] Uji privilege app role hanya jika memilih rollout opsional, dan rollback pada branch.

## J. Git dan GitHub

Branch: `feat/database-integrity-hardening`

Commit: `feat(db): harden database integrity and migration workflow`

Deskripsi commit:
- Tambah migration 021 untuk FK komposit, CHECK/NOT NULL, indeks pendukung dan pemeriksaan deferred tiket–payment/check-in.
- Lindungi histori, snapshot harga baru, transaksi pendaftaran/pembatalan/draf dan validasi check-in; hilangkan DDL runtime.
- Pisahkan seed demo dari provisioning baru, pertahankan UUID role dan migration historis; tambahkan wrapper DBeaver, preflight, rollback dan panduan privilege opsional.
- Pertahankan data existing dan frontend; PHP lint, pemeriksaan statis dan validasi seed offline lulus; runtime PostgreSQL/PostGIS masih perlu pengujian terisolasi.

Jalankan `git switch -c feat/database-integrity-hardening` sebelum ekstrak patch bila belum membuat branch. Periksa `git status --short`, lalu stage hanya daftar berikut (Bash; di PowerShell gunakan satu baris atau backtick):

```bash
git add -- \
  api/config/Database.php \
  api/controllers/OwnerController.php \
  api/controllers/ScannerController.php \
  api/controllers/UserController.php \
  api/helpers/AccountApplicationHelper.php \
  api/helpers/AdminNotificationHelper.php \
  api/helpers/EventHelper.php \
  api/helpers/MailHelper.php \
  api/helpers/PaymentHelper.php \
  api/helpers/SchemaHelper.php \
  api/migrations/021_database_integrity_hardening.sql \
  api/models/Ticket.php \
  bin/create-admin.php \
  bin/migrate.php \
  bin/seed-demo.php \
  bin/sql/apply_021_dbeaver.sql \
  bin/sql/baseline_020_after_review.sql \
  bin/sql/check_integrity.sql \
  bin/sql/grant_app_optional.sql \
  bin/sql/rollback_021.sql \
  bin/sql/test_021_isolated.sql \
  bin/verify-demo-source.py \
  docs/database-integrity-hardening.md \
  pages/event-owner/buat-acara/buat-acara-rundown.php \
  pages/event-owner/buat-acara/buat-acara-tiket.php \
  pages/event-owner/buat-acara/buat-acara-tinjau.php \
  pages/event-owner/buat-acara/index.php \
  pages/event-owner/pengaturan.php \
  pages/user/pendaftaran.php \
  pages/user/tiket-saya.php
git diff --cached --stat
git diff --cached --check
git commit -m "feat(db): harden database integrity and migration workflow" -m "Add migration 021, protect ticket/payment/check-in history, remove request-time DDL, and add safe provisioning and validation scripts. Preserve existing data and frontend. Static checks passed; PostgreSQL integration remains pending."
git push -u origin feat/database-integrity-hardening
```

### Pull request title

**feat(db): Strengthen database integrity and safe migration provisioning**

### Pull request description (siap disalin)

#### Overview
Penguatan integritas database TIXORA tanpa perubahan tampilan frontend. Patch berfokus pada migration 021, konsistensi transaksi, proteksi histori dan pengelolaan schema migration.

#### Background
FK terpisah belum selalu menjamin konsistensi konteks acara/peserta. Sebagian DDL masih dijalankan saat request, dan provisioning historis memuat akun demo. Integritas status tiket, pembayaran dan check-in perlu perlindungan tambahan di database.

#### Changes Implemented
- FK komposit dan constraint pendukung; validasi data existing sebelum perubahan.
- Snapshot harga tiket baru, guard histori, constraint trigger deferred untuk tiket/payment/check-in.
- Penguatan transaksi draf, pendaftaran, pembatalan dan check-in; penggunaan waktu audit.
- Penghapusan runtime DDL; ledger read-only dari aplikasi; migration runner terurut dan seed CLI eksplisit.
- Script pre/post, DBeaver, baseline recovery, rollback dan pengujian terisolasi; grant opsional.

#### Database Changes
Migration 021 menambah kolom foto_profil jika belum ada dan harga_saat_daftar, 4 FK komposit, 4 UNIQUE pendukung, 9 NOT NULL, 9 CHECK, validasi 10 CHECK historis dan CHECK status pengajuan, 7 trigger serta 3 indeks pendukung. Tidak ada reset, penghapusan data bisnis atau perubahan PostGIS. Migration historis tetap utuh.

#### Security and Data Integrity
Pembayaran berhasil tetap menjadi histori setelah pembatalan acara. Tiket terminal, identitas dan audit dilindungi. TLS Neon diperkuat. Pemisahan role DB opsional tidak diterapkan otomatis. Preflight memblokir data yang melanggar, bukan memperbaikinya diam-diam.

#### Backward Compatibility
Data Polinema, UUID role, aset, markup dan router dipertahankan. Snapshot harga lama tetap NULL bila tidak diketahui. Perilaku input tidak valid dan stale form menjadi lebih ketat. Migration wajib sebelum kode aktif.

#### Testing and Validation
PHP lint 98/98; token HTML/short-echo identik pada 8 file terkait; migration historis/aset/router identik. Pemeriksaan SQL leksikal 7 file, validasi seed offline 3.406 baris dan 5.699 pemeriksaan per simulasi (3 simulasi, nol pelanggaran). PostgreSQL/PostGIS, migration/rollback runtime, HTTP, concurrency dan privilege belum diuji; fixture disertakan untuk branch terisolasi.

#### Deployment Instructions
Backup, jalankan check_integrity pada branch, pastikan ledger 001–020 lengkap, jalankan wrapper DBeaver atau CLI migrate, periksa ledger 021 dan pre/post, lakukan regression, lalu deploy kode. Tidak perlu seed ulang. Ikuti docs/database-integrity-hardening.md.

#### Rollback Plan
Hentikan writer dan backup; rollback transaksi jika belum commit. Untuk skema 021 yang sudah commit, uji script rollback terlebih dahulu, pulihkan kode lama dan konfigurasi. Kolom data baru serta validasi historis dipertahankan. Jika diperlukan, restore backup pada branch baru, bukan reset database aktif.

#### Known Limitations
Belum ada eksekusi nyata PostgreSQL/PostGIS atau pengujian concurrency. Kuota agregat tetap dijaga protokol transaksi aplikasi; arbitrary privileged SQL dapat mengabaikannya. Harga legacy tidak ditebak; temuan memerlukan rekonsiliasi. Scheduler lifecycle/expiry, payment gateway, refactor service besar, benchmark dan kebijakan periode check-in ditunda.
