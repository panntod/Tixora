# Development dan database migration guide

## Persyaratan

- PHP 8.2+
- Ekstensi PHP: `pdo`, `pdo_pgsql`, `pgsql`, `mbstring`, `fileinfo`
- PostgreSQL
- Apache dengan `mod_rewrite` dan `mod_headers`, atau PHP built-in server untuk lokal
- Node.js hanya jika ingin menjalankan pemeriksaan JavaScript (`node --check`)
- Docker/Compose untuk menjalankan konfigurasi container

## Menjalankan lokal

Untuk native PHP, `.env` **tidak dibaca otomatis** oleh PHP CLI/built-in server. Gunakan salah satu opsi:

- Buat `api/config/database.local.php` dari `api/config/database.local.example.php` (jangan commit file lokal); atau
- Export `DATABASE_URL`/`DB_*` ke environment shell sebelum menjalankan PHP.

Contoh:

```bash
export DATABASE_URL='postgresql://user:password@localhost:5432/tixora'
export TIXORA_QR_SECRET='ganti-dengan-random-secret-minimal-32-karakter'
php bin/migrate.php
php -S 127.0.0.1:8000 -t . index.php
```

Untuk Docker Compose, salin `.env.example` menjadi `.env`; Compose memuatnya melalui `env_file`. Buka `http://127.0.0.1:8000`. Jika memakai Apache/Laragon, aktifkan `mod_rewrite` dan gunakan `http://localhost/tixora/` sesuai lokasi project.

## Menambah halaman

1. Buat file di folder role yang sesuai (`pages/user`, `pages/admin`, `pages/event-owner`).
2. Gunakan `ViewHelper` untuk DB/session/CSRF/escaping dan `AuthHelper` untuk role.
3. Tambahkan route pada `$routes` di `index.php`.
4. Jangan membuat halaman bisa diakses langsung dengan menaruh file sensitif di document root; root `.htaccess` memblokir akses folder pages.
5. Uji akses tanpa login, role salah, resource bukan milik user, empty/error state, dan mobile viewport.

## Menambah API endpoint

1. Daftarkan endpoint dan method di `api/index.php`.
2. Tambahkan daftar method ke `$allowedMethods` agar method salah menghasilkan 405.
3. Implementasikan action di controller yang sesuai; controller bukan tempat menyimpan seluruh aturan lintas modul.
4. Validasi method, JSON/form body, tipe, required fields, format, panjang, dan domain rule di server.
5. Gunakan prepared statements; untuk resource Event Owner, periksa ownership sebelum query/mutasi.
6. Mutasi session harus melindungi CSRF.
7. Gunakan HTTP status yang sesuai; jangan mengirim exception/SQL detail ke client.
8. Pertahankan response field `success` dan `message` sampai seluruh frontend siap migrasi ke error envelope baru.
9. Tambahkan dokumentasi endpoint di `docs/api.md` dan test.

## Menambah helper/model

- Helper untuk logika lintas controller yang bisa diuji secara terpisah.
- Model untuk operasi domain/data yang digunakan banyak modul.
- Jangan membuat class hanya untuk membungkus satu query tanpa kebutuhan.
- Hindari mengembalikan kolom sensitif seperti password hash/token/secret.

## Menambah migration

1. Pilih nomor berikutnya; file bernama `NNN_descriptive_name.sql`.
2. Buat perubahan additive dan idempotent bila memungkinkan (`IF NOT EXISTS`, pengecekan constraint/index).
3. Jangan gunakan destructive reset di production.
4. Sebelum unique constraint/index, periksa dan laporkan duplikasi existing data; migration boleh fail closed, jangan hapus/merge otomatis.
5. Gunakan transaksi di runner; migration harus kompatibel dengan eksekusi dalam satu transaction.
6. Uji pada database disposable dengan schema/data representatif.
7. Backup database sebelum production migration dan catat waktu serta migration history.
8. Update `docs/database.md`, `docs/environment.md` bila perlu, dan deployment guide.

### Jalankan migration

```bash
php bin/migrate.php
```

Runner hanya menerima file bernomor `[0-9][0-9][0-9]_*.sql`, mengurutkannya, mencatat `filename` pada `schema_migrations`, menggunakan advisory lock, dan melewati file yang sudah diaplikasikan. `000_reset_dev.sql` tidak dijalankan otomatis.

Periksa status:

```sql
SELECT filename, applied_at FROM schema_migrations ORDER BY filename;
```

Jika gagal, runner rollback migration yang sedang dijalankan dan berhenti. Periksa error pertama, schema state, constraint/data yang disebut, backup, lalu lakukan perbaikan terkontrol. Jangan menandai migration sebagai applied secara manual sebelum semua perubahan diverifikasi.

## Testing

```bash
php tests/run.php
find api pages -name '*.php' -print0 | xargs -0 -n1 php -l
find assets pages -name '*.js' -print0 | xargs -0 -n1 node --check
bash -n docker/docker-entrypoint.sh
```

Pengujian HTTP, database integration, migration, concurrency, payment gateway, dan Docker build tetap perlu dijalankan pada environment terkait; unit test tidak menggantikan pengujian tersebut.

## Git workflow

- Branch terpisah per workstream/priority.
- Commit Conventional Commits (`feat`, `fix`, `refactor`, `perf`, `docs`, `test`, `build`).
- Jangan commit `.env`, database dump, QR/payment secret, `database.local.php`, atau file upload privat.
- Review migration, auth/RBAC, transaksi, dan response contract sebelum merge.


## Catatan comprehensive hardening final

Lihat [laporan Prioritas 2](priority-2-system-optimization.md) dan [environment final](environment.md). Migration terakhir 022, tanpa migration baru pada kedua prioritas. Gunakan `bin/health.php`, `bin/storage-audit.php`, `bin/maintenance-cleanup.php` untuk operasi, dan jalankan test murni `php bin/test-system-optimization.php` sebelum deploy. Aturan check-in tetap 60 menit sebelum mulai sampai sebelum selesai; pembayaran sandbox hanya opt-in nonproduction. Lokasi pengajuan tidak menjadi lokasi resmi sebelum approval. Media pada `assets/uploads` memerlukan volume persisten.
