# Arsitektur aplikasi

## Ringkasan

TIXORA menggunakan **Modular Monolith** dengan PHP Native OOP 8.2, PostgreSQL, PDO, PHP Session, custom front controller, dan Apache. Satu aplikasi/deployment menjalankan modul User, Event Owner, Admin, dan Scanner. Tidak ada microservice, message broker, Redis, atau worker queue yang teridentifikasi pada repository ini.

## Diagram komponen

```mermaid
flowchart TD
    Browser[Browser: PHP pages + CSS + JS] --> Apache[Apache / .htaccess]
    Apache --> Front[index.php: page front controller]
    Apache --> API[api/index.php: API router]
    Front --> Pages[pages/user, pages/event-owner, pages/admin]
    API --> Auth[AuthHelper: session, CSRF, RBAC]
    API --> Controllers[Auth / User / Owner / Admin / Scanner Controllers]
    Controllers --> Helpers[Business helpers: Payment, EventWorkflow, Notification, Upload, Audit]
    Controllers --> Models[Models: e.g. Ticket]
    Helpers --> PDO[Database.php / PDO]
    Models --> PDO
    PDO --> PG[(PostgreSQL / Neon)]
    Pages --> Assets[assets: CSS, JS, uploads]
    Controllers --> Assets
```

## Struktur dan tanggung jawab

- `index.php`: normalisasi path, deteksi `BASE_URL`, session, route halaman, dan pemuatan file di `pages/`.
- `api/index.php`: route API berdasarkan segmen endpoint/action, pemeriksaan CSRF untuk mutasi sesi, header JSON, serta request/error logging dasar.
- `api/controllers/`: orkestrasi request dan response. `OwnerController` dan `AdminController` menerapkan role check di constructor; endpoint owner juga memeriksa kepemilikan event.
- `api/helpers/`: logika lintas controller, validasi, workflow event, pembayaran, upload, notifikasi, audit, dan response/logging.
- `api/models/`: akses data domain yang dipisahkan bila dibutuhkan; `Ticket` menangani operasi tiket/check-in.
- `api/domain/statuses/`: definisi status event/tiket/pembayaran yang dipakai beberapa modul.
- `api/config/Database.php`: singleton PDO PostgreSQL, `DATABASE_URL` atau `DB_*`, dan penyetelan timezone sesi DB.
- `api/migrations/`: perubahan schema bernomor yang dijalankan `bin/migrate.php`.
- `pages/`: tampilan berbasis role; sebagian halaman operasional mengambil data langsung dengan PDO, sehingga query page-level juga perlu diaudit.
- `assets/`: aset statis dan `assets/uploads/` untuk poster/banner.
- `docker/`, `Dockerfile`, `docker-compose.yml`: runtime PHP 8.2 + Apache.

## Request lifecycle

### Halaman

1. Browser mengakses URL bersih.
2. Apache `.htaccess` melayani file statis yang memang ada atau meneruskan request ke `index.php`.
3. `index.php` menghapus base path, memvalidasi path, mencocokkan `$routes`, dan memuat halaman.
4. `ViewHelper`/`AuthHelper` mengelola akses halaman dan sesi.

### API

1. `/api/...` diteruskan ke `api/index.php`.
2. Router menetapkan JSON content type, memproses preflight `OPTIONS`, session, dan CSRF untuk request mutasi dari sesi login.
3. Router memilih controller/action dari `endpoint/action/{param}`.
4. Controller memeriksa role dan resource ownership, lalu memanggil helper/model dan PDO.
5. Response tetap menggunakan envelope lama `success`/`message`/`data` pada sebagian besar controller. `meta` ditambahkan pada endpoint yang sudah memiliki pagination. Helper `ApiResponse` dan error router mendukung error code baru, tetapi kontrak lama belum dimigrasikan seluruhnya.

## Authentication dan authorization

- Session PHP adalah mekanisme autentikasi browser/API.
- `AuthHelper` memverifikasi status akun dan role dari database; request mutasi dengan sesi login harus membawa CSRF token.
- Role ID tetap didefinisikan di `AuthHelper`: `ADMIN`, `EVENT_OWNER`, `USER`.
- `OwnerController` memverifikasi bahwa event terkait benar-benar milik Event Owner aktif. Scanner juga memeriksa kepemilikan event dan status tiket.
- `is_active` adalah status aktivasi/suspend akun; `status_pengajuan` adalah status onboarding Event Owner. Keduanya berbeda.

## Alur pembayaran dan tiket

```mermaid
sequenceDiagram
    participant U as USER
    participant P as Page / UserController
    participant DB as PostgreSQL
    participant PH as PaymentHelper
    U->>P: Daftar event + kategori
    P->>DB: Lock event/category, validasi kuota & aturan satu tiket
    P->>DB: Buat ticket
    alt Tiket gratis
        DB-->>U: Ticket AKTIF
    else Tiket berbayar
        P->>PH: Buat order pembayaran
        PH->>DB: Simpan payment MENUNGGU + ticket MENUNGGU_PEMBAYARAN
        DB-->>U: Instruksi pembayaran / status order
    end
```

`PaymentHelper` mengelola masa berlaku order, status pembayaran, dan konsistensi tiket. `TIXORA_PAYMENT_SANDBOX` hanya boleh aktif pada development/testing/staging dengan opt-in eksplisit. Repository belum menunjukkan adapter gateway live dan verifikasi webhook provider.

## QR ticket dan check-in

QR ticket menggunakan HMAC dari `TicketLinkHelper`/secret environment. `ScannerController` membatasi scanner ke Event Owner pemilik event atau Admin. Check-in dilakukan secara atomik pada tiket dan dicatat di `ticket_checkin_logs` (migration 015). Data peserta yang dikembalikan scanner dibatasi pada nama, kode tiket, jenis tiket, dan judul event.

## Upload

`EventHelper::storePoster()` memakai `UploadHelper` dan menyimpan file ke `assets/uploads/`. MIME dibaca dari konten file, file harus berasal dari upload PHP, ekstensi dibuat server, nama acak, dan dimensi dibatasi. `.htaccess` folder upload melarang eksekusi script.

## Deployment

Docker image menggunakan `php:8.2-apache`, ekstensi `pdo_pgsql`, `pgsql`, `mbstring`, modul Apache `rewrite` dan `headers`. `docker/docker-entrypoint.sh` menolak konflik environment, memeriksa QR secret/public URL pada seluruh mode, lalu menjalankan migration runner hanya bila `AUTO_MIGRATE=true` (default false). Kegagalan migrasi menghentikan container.


## Catatan comprehensive hardening final

Lihat [laporan Prioritas 2](priority-2-system-optimization.md) dan [environment final](environment.md). Migration terakhir 022, tanpa migration baru pada kedua prioritas. Gunakan `bin/health.php`, `bin/storage-audit.php`, `bin/maintenance-cleanup.php` untuk operasi, dan jalankan test murni `php bin/test-system-optimization.php` sebelum deploy. Aturan check-in tetap 60 menit sebelum mulai sampai sebelum selesai; pembayaran sandbox hanya opt-in nonproduction. Lokasi pengajuan tidak menjadi lokasi resmi sebelum approval. Media pada `assets/uploads` memerlukan volume persisten.
