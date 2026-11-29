# TIXORA

TIXORA adalah website pengelolaan event organisasi mahasiswa di lingkungan kampus. Platform mendukung peserta, penyelenggara (Event Owner), dan administrator untuk mengelola publikasi event, pendaftaran tiket, pembayaran, e-ticket QR, check-in, dan operasional internal event.

## Aktor dan fitur

- **USER**: registrasi/login, jelajah event, daftar tiket, pembayaran sesuai mode yang tersedia, e-ticket, dan riwayat.
- **EVENT_OWNER**: pengajuan akun yang disetujui Admin, pengelolaan event milik sendiri, kategori tiket, panitia, rundown, RAB, peserta, scanner, dan analitik.
- **ADMIN**: dashboard, persetujuan akun penyelenggara, suspend/activate, moderasi event, notifikasi admin, dan laporan.

## Technology stack

PHP Native OOP 8.2, PostgreSQL (Neon-compatible), PDO, PHP/HTML/CSS/JavaScript, custom front controller, PHP Session, RBAC, Docker, dan Apache.

## Arsitektur dan struktur

```text
tixora/
├── api/                 # Router API, config, controllers, helpers, models, migrations
├── pages/               # user/, admin/, event-owner/
├── assets/              # CSS, JS, logo, uploads
├── bin/migrate.php      # CLI migration runner
├── docker/              # Apache, PHP, entrypoint
├── tests/               # lightweight PHP CLI tests
├── docs/                # architecture, ERD, API, business process, dev guide
├── index.php            # page front controller
├── Dockerfile
├── docker-compose.yml
├── README.md
└── DEPLOY.md
```

Aplikasi menggunakan Modular Monolith. Detail alur request, auth/RBAC, pembayaran, QR, dan deployment ada di [docs/architecture.md](docs/architecture.md).

## Menjalankan lokal

1. Pastikan PHP 8.2+, `pdo_pgsql`, `pgsql`, `mbstring`, `fileinfo`, dan PostgreSQL tersedia.
2. Untuk native PHP, siapkan koneksi database melalui `api/config/database.local.php` (salin dari `database.local.example.php`) atau export `DATABASE_URL`/`DB_*` ke environment shell. File `.env` tidak dibaca otomatis oleh PHP CLI/built-in server.
3. Export `TIXORA_QR_SECRET` dengan random secret lokal minimal 32 karakter. Sandbox pembayaran hanya untuk development/testing.
4. Jalankan migration dan server dari shell yang sama:

```bash
export DATABASE_URL='postgresql://user:password@localhost:5432/tixora'
export TIXORA_QR_SECRET='ganti-dengan-random-secret-minimal-32-karakter'
php bin/migrate.php
php -S 127.0.0.1:8000 -t . index.php
```

`.env` digunakan oleh Docker Compose; `docker compose up --build` membaca file tersebut melalui konfigurasi `env_file`.

5. Buka `http://127.0.0.1:8000`.

Atau gunakan Docker Compose:

```bash
cp .env.example .env
# Lengkapi .env
# docker compose up -d --build
```

Konfigurasi environment dijelaskan di [docs/environment.md](docs/environment.md); deployment cloud ada di [DEPLOY.md](DEPLOY.md).

## Database migration

Migration bernomor dijalankan berurutan oleh `php bin/migrate.php` dan dicatat di `schema_migrations`. Runner menggunakan advisory lock dan tidak menjalankan `000_reset_dev.sql`. Backup database sebelum production migration. Panduan lengkap: [docs/database.md](docs/database.md) dan [docs/development.md](docs/development.md).

## Testing

```bash
php tests/run.php
```

Pemeriksaan tambahan:

```bash
find api pages -name '*.php' -print0 | xargs -0 -n1 php -l
find assets pages -name '*.js' -print0 | xargs -0 -n1 node --check
bash -n docker/docker-entrypoint.sh
```

Unit test tidak menggantikan PostgreSQL integration, HTTP, concurrency, payment provider, dan Docker build test. Hasil yang belum dijalankan harus dicatat NOT RUN.

## Aturan bisnis utama

- Satu akun peserta hanya boleh memiliki satu tiket hidup per event; tiket BATAL tidak menghalangi pendaftaran ulang.
- Kuota event dan kategori divalidasi di backend/database.
- Event Owner hanya dapat mengelola event miliknya sendiri.
- Event Owner harus disetujui Admin; status pengajuan terpisah dari status suspend/aktif akun.
- Status event, tiket, dan pembayaran mengikuti daftar yang terdokumentasi.

Rincian: [docs/business-process.md](docs/business-process.md).

## Dokumentasi

- [Arsitektur](docs/architecture.md)
- [Database & ERD](docs/database.md)
- [Business process & rules](docs/business-process.md)
- [API reference](docs/api.md)
- [Environment](docs/environment.md)
- [Performance, notifications & logging](docs/performance-operations.md)
- [Development & migration guide](docs/development.md)
- [Team guide](docs/team-guide.md)

## Keamanan operasional

Jangan commit `.env`, `api/config/database.local.php`, database dump, QR/payment secret, atau data peserta. Reset akun demo bawaan sebelum production dan gunakan credential yang unik. Integrasi payment gateway live dan webhook provider belum menjadi bagian dari repository saat ini; jangan mengaktifkan simulasi pembayaran di production.
